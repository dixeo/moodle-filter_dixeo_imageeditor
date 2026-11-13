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

namespace filter_dixeo_imageeditor\adapter;

use local_dixeo\service\image\content\asset_helper;
use local_dixeo\service\image\content\in_place_writer;
use local_dixeo\service\image\content\location;
use local_dixeo\service\image\result_helper;
use local_dixeo\service\image\search\attribution;
use local_dixeo\service\image_credit_service;
use filter_dixeo_imageeditor\event\content_image_updated;
use filter_dixeo_imageeditor\event\content_image_version_deleted;

/**
 * Archives versions and performs in-place file replacement.
 *
 * @package    filter_dixeo_imageeditor
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class file_replacer {
    /** @var string File area for archived version blobs in filter storage. */
    public const FILEAREA_HISTORY = 'history';

    /** @var string Archived version created by AI generation. */
    public const SOURCE_GENERATED = 'generated';
    /** @var string Archived version created by AI edit. */
    public const SOURCE_EDITED = 'edited';
    /** @var string Archived version created by revert. */
    public const SOURCE_REVERTED = 'reverted';
    /** @var string Archived version created by manual edit. */
    public const SOURCE_MANUAL = 'manual';
    /** @var string Archived version created by upload. */
    public const SOURCE_UPLOAD = 'uploaded';

    /** @var int Archived versions kept per image; older ones are deleted when a new one is archived. */
    public const MAX_VERSIONS_PER_LOCATION = 20;

    /** @var int Seconds an archived version is kept, unless it matches the current image. */
    public const MAX_VERSION_AGE = 365 * DAYSECS;

    /**
     * Return version history rows for a content image location, newest first.
     *
     * At most {@see self::MAX_VERSIONS_PER_LOCATION} rows are returned.
     *
     * @param location $location
     * @return array<int, array<string, mixed>>
     */
    public static function get_history_for_location(location $location): array {
        global $DB;

        $records = $DB->get_records(
            'filter_dixeo_imageeditor_version',
            ['locationhash' => $location->hash()],
            'timecreated DESC, id DESC',
            '*',
            0,
            self::MAX_VERSIONS_PER_LOCATION
        );
        $history = [];
        foreach ($records as $record) {
            // Never expose placeholder/error stubs even if they were archived earlier.
            if (self::is_status_asset_hash((string) $record->contenthash)) {
                continue;
            }
            $history[] = self::format_version_record($record, $location);
        }
        return $history;
    }

    /**
     * Format a version database record for API output.
     *
     * @param \stdClass $record
     * @param location $location
     * @return array<string, mixed>
     */
    private static function format_version_record(\stdClass $record, location $location): array {
        $systemcontext = \context_system::instance();
        $filepath = self::history_filepath($location);
        $url = \moodle_url::make_pluginfile_url(
            $systemcontext->id,
            'filter_dixeo_imageeditor',
            self::FILEAREA_HISTORY,
            (int) $record->id,
            $filepath,
            self::history_filename($record)
        )->out(false);

        return [
            'id' => (int) $record->id,
            'source' => (string) $record->source,
            'contenthash' => (string) $record->contenthash,
            'timecreated' => (int) $record->timecreated,
            'usermodified' => (int) $record->usermodified,
            'previewurl' => $url,
        ];
    }

    /**
     * Return the current stored file contenthash for a location.
     *
     * @param location $location
     * @return string
     */
    public static function get_current_contenthash(location $location): string {
        $file = $location->get_stored_file();
        return $file ? $file->get_contenthash() : '';
    }

    /**
     * Append a stable cache-busting query param derived from file contenthash.
     *
     * @param string $url Image src URL (may already include a rev param).
     * @param string $contenthash Stored file contenthash.
     * @return string
     */
    public static function append_image_rev(string $url, string $contenthash): string {
        if ($contenthash === '') {
            return $url;
        }

        $url = preg_replace('/([?&])rev=[^&]*/', '', $url) ?? $url;
        $url = rtrim($url, '?&');
        $separator = (strpos($url, '?') !== false) ? '&' : '?';

        return $url . $separator . 'rev=' . rawurlencode($contenthash);
    }

    /**
     * Pluginfile URL for the current image with a contenthash rev query param.
     *
     * @param location $location
     * @return string
     */
    public static function get_current_image_url(location $location): string {
        return self::append_image_rev(
            $location->get_pluginfile_url(),
            self::get_current_contenthash($location)
        );
    }

    /**
     * Delete one archived version from history.
     *
     * @param int $versionid
     * @param location $location
     * @param int $userid
     * @return void
     */
    public static function delete_version(int $versionid, location $location, int $userid): void {
        global $DB;

        $version = $DB->get_record('filter_dixeo_imageeditor_version', ['id' => $versionid], '*', MUST_EXIST);
        if ((string) $version->locationhash !== $location->hash()) {
            throw new \moodle_exception('error_not_eligible', 'filter_dixeo_imageeditor');
        }

        $currenthash = self::get_current_contenthash($location);
        if ($currenthash !== '' && (string) $version->contenthash === $currenthash) {
            throw new \moodle_exception('error_delete_current', 'filter_dixeo_imageeditor');
        }

        $systemcontext = \context_system::instance();
        $fs = get_file_storage();
        $historyfile = $fs->get_file(
            $systemcontext->id,
            'filter_dixeo_imageeditor',
            self::FILEAREA_HISTORY,
            $versionid,
            self::history_filepath($location),
            self::history_filename($version)
        );
        if ($historyfile) {
            $historyfile->delete();
        }

        $DB->delete_records('filter_dixeo_imageeditor_version', ['id' => $versionid]);

        content_image_version_deleted::create_from_location($location, $userid, $versionid)->trigger();
    }

    /**
     * Whether a contenthash is the pending placeholder or the failure image.
     *
     * @param string $contenthash
     * @return bool
     */
    public static function is_status_asset_hash(string $contenthash): bool {
        return asset_helper::is_status_asset_hash($contenthash);
    }

    /**
     * Archive the current file bytes into version history.
     *
     * The current image always becomes the newest version: a version already holding the
     * same bytes is replaced by a new row and blob. History is not pruned here: callers prune
     * after the new bytes are written, so the version matching the live image is known and kept.
     *
     * @param location $location
     * @param string $source
     * @param int $userid
     * @return int|null Version row id, or null when the current file is a status asset
     */
    private static function archive_current(location $location, string $source, int $userid): ?int {
        global $DB;

        $file = $location->get_stored_file();
        if (!$file) {
            throw new \moodle_exception('error_not_eligible', 'filter_dixeo_imageeditor');
        }

        $fs = get_file_storage();
        $systemcontextid = \context_system::instance()->id;

        $contenthash = $file->get_contenthash();
        // Pending/failure stubs must not enter version history (e.g. retry after error.png).
        if (self::is_status_asset_hash($contenthash)) {
            return null;
        }

        // The image being replaced becomes the newest version, even if it was archived before.
        // The live file shares the same file-pool content, so deleting the old blob keeps the bytes.
        $existing = $DB->get_records(
            'filter_dixeo_imageeditor_version',
            ['locationhash' => $location->hash(), 'contenthash' => $contenthash],
            '',
            'id'
        );
        foreach ($existing as $row) {
            $fs->delete_area_files($systemcontextid, 'filter_dixeo_imageeditor', self::FILEAREA_HISTORY, (int) $row->id);
            $DB->delete_records('filter_dixeo_imageeditor_version', ['id' => $row->id]);
        }

        $now = time();
        $fields = $location->to_record_fields();
        unset($fields['courseid']);

        $versionid = $DB->insert_record('filter_dixeo_imageeditor_version', (object) array_merge($fields, [
            'contenthash' => $contenthash,
            'source' => $source,
            'usermodified' => $userid,
            'timecreated' => $now,
        ]));

        $record = [
            'contextid' => $systemcontextid,
            'component' => 'filter_dixeo_imageeditor',
            'filearea' => self::FILEAREA_HISTORY,
            'itemid' => $versionid,
            'filepath' => self::history_filepath($location),
            'filename' => self::history_filename((object) ['id' => $versionid, 'timecreated' => $now]),
            'userid' => $userid,
            'mimetype' => $file->get_mimetype(),
        ];
        $fs->create_file_from_string($record, $file->get_content());

        return (int) $versionid;
    }

    /**
     * Delete archived versions beyond the newest {@see self::MAX_VERSIONS_PER_LOCATION}.
     *
     * The version that matches the image's current content is never deleted. The image that was
     * live before the latest write is never deleted either: it was just archived as the newest row
     * (by timecreated, then id), and only rows beyond the newest
     * {@see self::MAX_VERSIONS_PER_LOCATION} are candidates.
     *
     * @param location $location Image whose history is pruned.
     * @param string $currenthash Content hash of the image's current bytes.
     * @return void
     */
    private static function prune_history(location $location, string $currenthash): void {
        global $DB;

        $records = $DB->get_records(
            'filter_dixeo_imageeditor_version',
            ['locationhash' => $location->hash()],
            'timecreated DESC, id DESC',
            'id, contenthash'
        );
        $excess = array_slice($records, self::MAX_VERSIONS_PER_LOCATION);
        if ($excess === []) {
            return;
        }
        $fs = get_file_storage();
        $systemcontextid = \context_system::instance()->id;
        foreach ($excess as $record) {
            if ((string) $record->contenthash === $currenthash) {
                continue;
            }
            $fs->delete_area_files($systemcontextid, 'filter_dixeo_imageeditor', self::FILEAREA_HISTORY, (int) $record->id);
            $DB->delete_records('filter_dixeo_imageeditor_version', ['id' => $record->id]);
        }
    }

    /**
     * Apply a completed AI job result to the stored file.
     *
     * @param location $location
     * @param array $jobresult
     * @param int $userid
     * @param string $source
     * @return void
     */
    public static function apply_job_result(
        location $location,
        array $jobresult,
        int $userid,
        string $source = self::SOURCE_GENERATED
    ): void {
        $binary = result_helper::extract_image_binary_from_result($jobresult);
        if ($binary === '') {
            throw new \moodle_exception('dixeo_image_job_empty_result', 'local_dixeo');
        }
        self::apply_binary($location, $binary, $userid, $source);
    }

    /**
     * Replace stored file content with new image bytes.
     *
     * @param location $location
     * @param string $binary
     * @param int $userid
     * @param string $source
     * @param attribution|null $attribution Credit of a searched image, or null for an image with none.
     * @return void
     */
    public static function apply_binary(
        location $location,
        string $binary,
        int $userid,
        string $source,
        ?attribution $attribution = null
    ): void {
        $file = $location->get_stored_file();
        if (!$file) {
            // Icon tiles have no photo yet. The first image creates the file
            // and records it as the section photo, which replaces the icon.
            image_util::assert_valid_web_image_content($binary);
            tiles_section_photo::create($location, $binary, $userid, $attribution);
            content_image_updated::create_from_location($location, $userid, $source)->trigger();
            return;
        }

        self::replace_with_history($location, $file, $binary, $source, $userid, 'error_upload_invalid_image', $attribution);
    }

    /**
     * Validate new image bytes, archive the current image, write the bytes and prune history.
     *
     * AI job results and restored versions skip the upload externals; the bytes are validated
     * here so every write path rejects SVG and non-images before course files are replaced.
     * History is pruned only after the write: the image being replaced is archived as the newest
     * version; the version matching the live image is never pruned.
     *
     * @param location $location Image being replaced.
     * @param \stored_file $target Stored file of $location.
     * @param string $binary New image bytes.
     * @param string $source Version source recorded for the archived image.
     * @param int $userid User making the change.
     * @param string $errorstring Language string key when the bytes are not a valid image.
     * @param attribution|null $attribution Credit of a searched image, or null for an image with none.
     * @return void
     * @throws \moodle_exception $errorstring, or local_dixeo error:image_dimensions.
     */
    private static function replace_with_history(
        location $location,
        \stored_file $target,
        string $binary,
        string $source,
        int $userid,
        string $errorstring = 'error_upload_invalid_image',
        ?attribution $attribution = null
    ): void {
        $mimetype = image_util::assert_valid_web_image_content($binary, $errorstring);

        $previoushash = $target->get_contenthash();
        self::archive_current($location, $source, $userid);
        in_place_writer::replace_content($target, $binary, $userid, $mimetype);
        $newhash = $target->get_contenthash();

        // The credit follows the bytes: a manual or AI edit is an adaptation of the credited work,
        // and an upload, a new image or a revert simply carries the credit of its own content, if any.
        // Credit rows are shared by every course, so none is ever deleted here.
        if ($source === self::SOURCE_MANUAL || $source === self::SOURCE_EDITED) {
            image_credit_service::carry_over($previoushash, $newhash);
        }
        image_credit_service::record($attribution, $newhash);
        image_credit_service::sync_content_caption($location);

        self::prune_history($location, $newhash);

        content_image_updated::create_from_location($location, $userid, $source)->trigger();
    }

    /**
     * Revert the stored file to a historical version.
     *
     * @param location $location
     * @param int $versionid
     * @param int $userid
     * @return string New pluginfile URL
     */
    public static function revert_to_version(location $location, int $versionid, int $userid): string {
        global $DB;

        $version = $DB->get_record('filter_dixeo_imageeditor_version', ['id' => $versionid], '*', MUST_EXIST);
        if ((string) $version->locationhash !== $location->hash()) {
            throw new \moodle_exception('error_not_eligible', 'filter_dixeo_imageeditor');
        }

        $target = $location->get_stored_file();
        if (!$target) {
            throw new \moodle_exception('error_not_eligible', 'filter_dixeo_imageeditor');
        }

        $systemcontext = \context_system::instance();
        $fs = get_file_storage();
        $historyfile = $fs->get_file(
            $systemcontext->id,
            'filter_dixeo_imageeditor',
            self::FILEAREA_HISTORY,
            $versionid,
            self::history_filepath($location),
            self::history_filename($version)
        );
        if (!$historyfile) {
            throw new \moodle_exception('error_not_eligible', 'filter_dixeo_imageeditor');
        }

        $currenthash = $target->get_contenthash();
        $versionhash = (string) $version->contenthash;
        if ($currenthash === $versionhash) {
            return self::get_current_image_url($location);
        }

        // Restored bytes are validated like any new image: older history was archived unchecked.
        $content = $historyfile->get_content();
        self::replace_with_history($location, $target, $content, self::SOURCE_REVERTED, $userid, 'error_not_eligible');

        return self::get_current_image_url($location);
    }

    /**
     * Return the file path for archived history blobs.
     *
     * @param location $location
     * @return string
     */
    private static function history_filepath(location $location): string {
        return '/' . $location->contextid . '/' . $location->hash() . '/';
    }

    /**
     * Return the filename for an archived history blob.
     *
     * @param \stdClass $record
     * @return string
     */
    private static function history_filename(\stdClass $record): string {
        return 'version-' . (int) $record->id . '-' . (int) $record->timecreated . '.bin';
    }
}
