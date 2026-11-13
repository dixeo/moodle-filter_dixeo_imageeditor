<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Behat steps for filter_dixeo_imageeditor.
 *
 * @package    filter_dixeo_imageeditor
 * @category   test
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Behat steps for filter_dixeo_imageeditor.
 */
class behat_filter_dixeo_imageeditor extends behat_base {
    /**
     * Put an embedded image into a page so the image editor offers its control.
     *
     * @Given the page :name shows an editable image
     * @param string $name Page name.
     */
    public function the_page_shows_an_editable_image(string $name): void {
        global $CFG, $DB;

        $page = $DB->get_record('page', ['name' => $name], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('page', $page->id, 0, false, MUST_EXIST);
        get_file_storage()->create_file_from_pathname([
            'contextid' => context_module::instance($cm->id)->id,
            'component' => 'mod_page',
            'filearea' => 'content',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'photo.png',
        ], $CFG->dirroot . '/lib/filestorage/tests/fixtures/testimage.png');
        $DB->set_field('page', 'content', '<p><img src="@@PLUGINFILE@@/photo.png" alt="Photo"></p>', ['id' => $page->id]);
        rebuild_course_cache((int) $page->course, true);
    }

    /**
     * Replace the image of a page with an open-licence search result, as Use this image does.
     *
     * The result is the "Green leaf" image by "Jane Doe" under CC BY 4.0. It is applied through
     * the image editor's version history, with its credit and the caption under the image.
     *
     * @Given the image of the page :name was replaced by a searched image
     * @param string $name Page name.
     */
    public function the_image_of_the_page_was_replaced_by_a_searched_image(string $name): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/dixeo/tests/fixtures/searched_image_fixture.php');

        $page = $DB->get_record('page', ['name' => $name], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('page', $page->id, 0, false, MUST_EXIST);
        $file = get_file_storage()->get_file(context_module::instance($cm->id)->id, 'mod_page', 'content', 0, '/', 'photo.png');
        $location = \local_dixeo\service\image\content\location::from_stored_file($file);
        \local_dixeo\service\image\apply\registry::apply(
            \local_dixeo\service\image\content_target::from_location($location),
            \local_dixeo\searched_image_fixture::result('by'),
            (int) get_admin()->id,
            'searched',
            (object) ['origin' => \local_dixeo\repository\image\job_repository::ORIGIN_MODAL]
        );
        rebuild_course_cache((int) $page->course, true);
    }

    /**
     * Answer the search web services of the image editor in the browser, losing no answer.
     *
     * @Given the image editor search answers in the browser
     */
    public function the_image_editor_search_answers_in_the_browser(): void {
        $this->the_image_editor_search_answers_in_the_browser_and_loses_the_first_answer('');
    }

    /**
     * Answer the search web services of the image editor in the browser, and lose one answer.
     *
     * The answers are those of a Dixeo API with one open-licence result: the search start returns
     * a job, its results hold one "Green leaf" image by "Jane Doe", and applying it queues a job
     * that the location status reports as processing once, then as applied with an image whose
     * revision is "dixeosearchedstub". Once applied, the editor context reports that image as the
     * current "Searched" version with its "Photo: Green leaf" caption. Location status and editor
     * context reads made before the apply go to the server. The first answer of the named web
     * service is lost: the call rejects the way core/ajax does when the connection drops, although
     * the request counts as received. Run it once the page has loaded; a page load removes it.
     *
     * @Given the image editor search answers in the browser and loses the first :methodname answer
     * @param string $methodname Web service whose first answer is lost.
     */
    public function the_image_editor_search_answers_in_the_browser_and_loses_the_first_answer(string $methodname): void {
        $image = imagecreatetruecolor(32, 24);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 160, 60));
        ob_start();
        imagejpeg($image);
        $config = json_encode([
            'lost' => $methodname,
            'thumbnail' => 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean()),
        ]);
        $this->execute_script('(function(config) {' . <<<'JS'
            require(['core/ajax'], function(Ajax) {
                var original = Ajax.call;
                var lost = {};
                lost[config.lost] = 1;
                var applied = false;
                var statusreads = 0;
                var answers = {
                    filter_dixeo_imageeditor_start_search: function() {
                        return {jobid: '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b'};
                    },
                    filter_dixeo_imageeditor_get_search_results: function() {
                        return {status: 'completed', error: '', items: [{index: 0, thumbnail: config.thumbnail,
                            width: 800, height: 600, title: 'Green leaf', creator: 'Jane Doe', licence: 'CC BY 4.0',
                            licenceurl: 'https://creativecommons.org/licenses/by/4.0/',
                            sourceurl: 'https://example.org/leaf'}]};
                    },
                    filter_dixeo_imageeditor_apply_search_result: function() {
                        applied = true;
                        return {jobid: '0a1b2c3d-4e5f-4a6b-8c7d-8e9f0a1b2c3d', status: 'pending'};
                    },
                    filter_dixeo_imageeditor_get_location_status: function() {
                        if (!applied) {
                            return null;
                        }
                        statusreads++;
                        if (statusreads === 1) {
                            return {status: 'processing'};
                        }
                        var img = document.querySelector('[data-dixeo-imageeditor="1"] img');
                        return {status: 'applied', imageurl: img ? img.getAttribute('src') : '',
                            current_contenthash: 'dixeosearchedstub'};
                    },
                    filter_dixeo_imageeditor_get_editor_context: function() {
                        if (statusreads < 2) {
                            return null;
                        }
                        var img = document.querySelector('[data-dixeo-imageeditor="1"] img');
                        return {current_contenthash: 'dixeosearchedstub',
                            credithtml: '<span class="dixeo-image-credit">Photo: Green leaf by Jane Doe, CC BY 4.0'
                                + ' (via Openverse)</span>',
                            history: [{id: 990001, source: 'searched', sourcelabel: 'Searched',
                                contenthash: 'dixeosearchedstub', timecreated: Math.floor(Date.now() / 1000),
                                usermodified: 0, previewurl: img ? img.getAttribute('src') : ''}]};
                    },
                };
                Ajax.call = function(requests) {
                    var self = this;
                    var rest = Array.prototype.slice.call(arguments, 1);
                    return requests.map(function(request) {
                        var answer = answers[request.methodname] ? answers[request.methodname](request.args) : null;
                        if (answer === null) {
                            return original.apply(self, [[request]].concat(rest))[0];
                        }
                        var drop = lost[request.methodname] > 0;
                        if (drop) {
                            lost[request.methodname]--;
                        }
                        return new Promise(function(resolve, reject) {
                            setTimeout(function() {
                                if (drop) {
                                    reject('');
                                } else {
                                    resolve(answer);
                                }
                            }, 50);
                        });
                    });
                };
                window.dixeoImageEditorSearchStubbed = true;
            });
        JS . '})(' . $config . ');');
        $this->spin(
            fn($context) => $context->evaluate_script('return window.dixeoImageEditorSearchStubbed === true;'),
            false,
            false,
            new \Behat\Mink\Exception\ExpectationException('The search answers were not set up in the browser', $this->getSession())
        );
    }
}
