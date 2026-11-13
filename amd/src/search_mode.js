// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <https://www.gnu.org/licenses/>.

/**
 * Search mode of the image editor: one page of open-licence results in a 3x3 grid.
 *
 * Result text is written with textContent only, and thumbnails only take the data URLs the
 * server has validated.
 *
 * Web service calls follow the local_dixeo/network policy. Result reads are polled with a retry
 * window. The start of a search is the one call that may be resent after a lost connection: it
 * carries a client request id that local_dixeo turns into an idempotency key, and the id is
 * reused only for the same search. Applying a result is sent once; when its answer is lost, the
 * caller follows the image location status instead.
 *
 * @module     filter_dixeo_imageeditor/search_mode
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([
    'core/notification',
    'core/str',
    'local_dixeo/network',
    'filter_dixeo_imageeditor/connection',
], function(Notification, Str, Network, Connection) {
    'use strict';

    const COMPONENT = 'filter_dixeo_imageeditor';
    const POLL_INTERVAL_MS = 1500;
    /** Longest wait for the results of one search, from its first read; covers the API's worst case and queue time. */
    const SEARCH_POLL_TIMEOUT_MS = 600000;
    const DATA_URL = /^data:image\/jpeg;base64,[A-Za-z0-9+/]+={0,2}$/;

    /**
     * A random version 4 UUID, also on sites served without HTTPS where crypto.randomUUID() is missing.
     *
     * @returns {string}
     */
    const newRequestId = () => {
        if (typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        const bytes = window.crypto.getRandomValues(new Uint8Array(16));
        const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        const variant = '89ab'.charAt(bytes[8] % 4);
        return [hex.slice(0, 8), hex.slice(8, 12), '4' + hex.slice(13, 16), variant + hex.slice(17, 20), hex.slice(20)].join('-');
    };

    /**
     * Wire the search panel.
     *
     * @param {HTMLElement} root Modal root.
     * @param {Function} getLocationArgs Returns the image location arguments.
     * @param {Function} onApplyStarted Called once the chosen result is queued, or may be, with
     *     {lostStart: boolean}; lostStart is true when the answer of the apply request was lost.
     */
    const init = (root, getLocationArgs, onApplyStarted) => {
        const panel = root.querySelector('[data-region="search-panel"]');
        if (!(panel instanceof HTMLElement)) {
            return;
        }
        const form = panel.querySelector('[data-region="search-form"]');
        const queryInput = panel.querySelector('[data-region="search-query"]');
        const submit = panel.querySelector('[data-region="search-submit"]');
        const grid = panel.querySelector('[data-region="search-grid"]');
        const live = panel.querySelector('[data-region="search-live"]');
        const message = panel.querySelector('[data-region="search-message"]');
        const apply = panel.querySelector('[data-region="search-apply"]');
        const state = {jobid: '', query: '', selected: -1, busy: false, requestid: '', requestquery: '', polltimer: 0};

        const announce = (text) => {
            live.textContent = text;
        };

        const showMessage = (text) => {
            message.textContent = text;
            message.hidden = text === '';
        };

        const setBusy = (busy) => {
            state.busy = busy;
            submit.disabled = busy;
            apply.disabled = busy || state.selected < 0;
        };

        const items = () => Array.from(grid.querySelectorAll('[role="radio"]'));

        const select = async(index, focus) => {
            state.selected = index;
            items().forEach((item) => {
                const isSelected = Number(item.dataset.index) === index;
                item.setAttribute('aria-checked', isSelected ? 'true' : 'false');
                item.tabIndex = isSelected ? 0 : -1;
                item.classList.toggle('selected', isSelected);
                if (isSelected && focus) {
                    item.focus();
                }
            });
            apply.disabled = state.busy || index < 0;
            const chosen = items().find((item) => Number(item.dataset.index) === index);
            if (chosen) {
                announce(await Str.getString('search_result_selected', COMPONENT, chosen.getAttribute('aria-label')));
            }
        };

        const renderResults = async(results) => {
            grid.replaceChildren();
            state.selected = -1;
            apply.disabled = true;
            for (const result of results.slice(0, 9)) {
                if (!DATA_URL.test(result.thumbnail)) {
                    continue;
                }
                const item = document.createElement('div');
                item.className = 'dixeo-imageeditor-search__item';
                item.setAttribute('role', 'radio');
                item.setAttribute('aria-checked', 'false');
                item.tabIndex = -1;
                item.dataset.index = String(result.index);
                item.setAttribute('aria-label', await Str.getString('search_result_name', COMPONENT, {
                    title: result.title,
                    creator: result.creator,
                }));
                const img = document.createElement('img');
                img.src = result.thumbnail;
                img.alt = result.title;
                const title = document.createElement('span');
                title.className = 'dixeo-imageeditor-search__title';
                title.textContent = result.title;
                const meta = document.createElement('span');
                meta.className = 'dixeo-imageeditor-search__meta';
                meta.textContent = result.creator + ' · ' + result.licence;
                item.append(img, title, meta);
                grid.append(item);
            }
            const first = items()[0];
            if (first) {
                first.tabIndex = 0;
            }
            const count = items().length;
            if (count === 0) {
                const empty = await Str.getString('search_empty', COMPONENT);
                showMessage(empty);
                announce(empty);
            } else {
                showMessage('');
                announce(await Str.getString('search_results_count', COMPONENT, count));
            }
        };

        const fail = async(text) => {
            const error = text || await Str.getString('search_error', COMPONENT);
            showMessage(error);
            announce(error);
            setBusy(false);
        };

        const stopPolling = () => {
            if (state.polltimer) {
                window.clearTimeout(state.polltimer);
                state.polltimer = 0;
            }
        };

        /**
         * Read the results of a search job until it completes, fails or runs out of time.
         *
         * One read runs at a time and the next is armed once it settles. Connection failures are
         * retried within the retry window; past it, or on a server error, polling stops.
         *
         * @param {string} jobid Browse job id.
         */
        const startPolling = (jobid) => {
            stopPolling();
            const retryWindow = Network.createRetryWindow();
            const startedAt = Date.now();
            const read = Network.singleFlight(() => Network.call({
                methodname: 'filter_dixeo_imageeditor_get_search_results',
                args: {...getLocationArgs(), jobid},
            }, {timeout: Network.TIMEOUT_STATUS_MS}));

            const schedule = () => {
                state.polltimer = window.setTimeout(tick, POLL_INTERVAL_MS);
            };

            /**
             * Read the results once, then decide whether to read again.
             */
            function tick() {
                state.polltimer = 0;
                if (jobid !== state.jobid) {
                    return;
                }
                if (Date.now() - startedAt >= SEARCH_POLL_TIMEOUT_MS) {
                    fail('').catch(Notification.exception);
                    return;
                }
                read().then((response) => {
                    retryWindow.succeeded();
                    if (jobid !== state.jobid) {
                        return null;
                    }
                    if (response.status === 'running') {
                        schedule();
                        return null;
                    }
                    if (response.status === 'failed') {
                        return fail(response.error);
                    }
                    setBusy(false);
                    return renderResults(response.items || []);
                }, (failure) => {
                    if (jobid !== state.jobid) {
                        return null;
                    }
                    if (retryWindow.shouldRetry(failure)) {
                        schedule();
                        return null;
                    }
                    setBusy(false);
                    return Connection.exception(failure);
                }).catch(Notification.exception);
            }

            tick();
        };

        form.addEventListener('submit', async(event) => {
            event.preventDefault();
            const query = queryInput.value.trim();
            if (query === '') {
                const required = await Str.getString('search_query_required', COMPONENT);
                showMessage(required);
                announce(required);
                queryInput.focus();
                return;
            }
            // A request id still set belongs to a start whose answer was lost: resending the same
            // search with it returns the job that start may have created, without a second charge.
            if (state.requestid === '' || state.requestquery !== query) {
                state.requestid = newRequestId();
                state.requestquery = query;
            }
            const requestid = state.requestid;
            stopPolling();
            state.jobid = '';
            setBusy(true);
            showMessage('');
            grid.replaceChildren();
            Network.retryRead(() => Network.call({
                methodname: 'filter_dixeo_imageeditor_start_search',
                args: {...getLocationArgs(), query, requestid},
            }, {timeout: Network.TIMEOUT_ACTION_MS}), {
                isCancelled: () => state.requestid !== requestid,
            }).then((response) => {
                state.requestid = '';
                state.jobid = response.jobid;
                state.query = query;
                startPolling(response.jobid);
                return null;
            }).catch((error) => {
                setBusy(false);
                if (!Network.isConnectionError(error)) {
                    state.requestid = '';
                }
                return Connection.exception(error);
            });
        });

        grid.addEventListener('click', (event) => {
            const item = event.target instanceof HTMLElement ? event.target.closest('[role="radio"]') : null;
            if (item instanceof HTMLElement) {
                select(Number(item.dataset.index), true).catch(Notification.exception);
            }
        });

        grid.addEventListener('keydown', (event) => {
            const all = items();
            if (all.length === 0) {
                return;
            }
            const current = all.findIndex((item) => item.tabIndex === 0);
            const steps = {ArrowRight: 1, ArrowDown: 3, ArrowLeft: -1, ArrowUp: -3};
            if (event.key === ' ' || event.key === 'Enter') {
                event.preventDefault();
                select(Number(all[Math.max(0, current)].dataset.index), true).catch(Notification.exception);
                return;
            }
            if (!(event.key in steps)) {
                return;
            }
            event.preventDefault();
            const next = Math.min(all.length - 1, Math.max(0, current + steps[event.key]));
            select(Number(all[next].dataset.index), true).catch(Notification.exception);
        });

        apply.addEventListener('click', () => {
            if (state.selected < 0 || state.jobid === '') {
                return;
            }
            setBusy(true);
            // Sent once: selecting a result queues a job that replaces the image.
            Network.call({
                methodname: 'filter_dixeo_imageeditor_apply_search_result',
                args: {...getLocationArgs(), searchjobid: state.jobid, index: state.selected, query: state.query},
            }, {timeout: Network.TIMEOUT_ACTION_MS}).then(() => {
                setBusy(false);
                onApplyStarted({lostStart: false});
                return null;
            }).catch((error) => {
                setBusy(false);
                if (Network.isConnectionError(error)) {
                    // The job may be queued: follow the location status instead of sending it again.
                    onApplyStarted({lostStart: true});
                    return null;
                }
                // A failed download keeps the grid so another result can be picked.
                return Connection.exception(error);
            });
        });
    };

    return {init};
});
