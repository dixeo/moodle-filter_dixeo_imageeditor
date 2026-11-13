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

namespace filter_dixeo_imageeditor\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use filter_dixeo_imageeditor\adapter\feature_gate;
use filter_dixeo_imageeditor\adapter\file_replacer;
use filter_dixeo_imageeditor\event\content_image_job_started;
use local_dixeo\dto\job_binding_metadata;
use local_dixeo\external\service_factory;
use local_dixeo\repository\image\job_repository;
use local_dixeo\service\image_search_service;

/**
 * Use one result of the current user's open-licence image search for an eligible image.
 *
 * The result is fetched by a free select job and applied through the modal path, which keeps
 * version history and records the credit. No attribution is accepted from the client: it comes
 * only from the select job's API result.
 *
 * @package    filter_dixeo_imageeditor
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class apply_search_result extends external_api {
    use location_parameters;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $location = self::location_parameters_definition();
        return new external_function_parameters(array_merge($location->keys, [
            'searchjobid' => new external_value(PARAM_ALPHANUMEXT, 'Browse search job id', VALUE_REQUIRED),
            'index' => new external_value(PARAM_INT, 'Result index, 0 to 8', VALUE_REQUIRED),
            'query' => new external_value(PARAM_TEXT, 'Search term, kept as the history label', VALUE_DEFAULT, ''),
        ]));
    }

    /**
     * Apply the result.
     *
     * @param int $contextid
     * @param string $component
     * @param string $filearea
     * @param int $itemid
     * @param string $filepath
     * @param string $filename
     * @param int $courseid
     * @param string $searchjobid
     * @param int $index
     * @param string $query
     * @return array
     */
    public static function execute(
        int $contextid,
        string $component,
        string $filearea,
        int $itemid,
        string $filepath,
        string $filename,
        int $courseid,
        string $searchjobid,
        int $index,
        string $query = ''
    ): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), compact(
            'contextid',
            'component',
            'filearea',
            'itemid',
            'filepath',
            'filename',
            'courseid',
            'searchjobid',
            'index',
            'query'
        ));
        $location = self::validate_location($params);
        feature_gate::require_content_generate($location->courseid);
        if ($params['index'] < 0 || $params['index'] > 8) {
            throw new \invalid_parameter_exception('Search result index out of range');
        }
        if (job_repository::has_blocking_job($location)) {
            throw new \moodle_exception('error_locked', 'filter_dixeo_imageeditor');
        }

        $file = $location->get_stored_file();
        $binding = $file ? job_binding_metadata::for_stored_file($file) : job_binding_metadata::for_course($location->courseid);
        $result = (new image_search_service(service_factory::get_job_service(), null, 'filter_dixeo_imageeditor'))
            ->submit_select($location->courseid, $params['searchjobid'], $params['index'], $binding);
        $jobid = trim((string) $result->jobid);
        if ($jobid === '') {
            throw new \moodle_exception('dixeo_image_job_empty_result', 'local_dixeo');
        }

        $label = \core_text::substr(trim($params['query']), 0, 200);
        $queued = self::queue_content_image_job(
            $location,
            $jobid,
            (int) $USER->id,
            file_replacer::SOURCE_SEARCHED,
            $label !== '' ? $label : null,
            null,
            job_repository::MODE_SEARCH
        );
        content_image_job_started::create_from_location($location, (int) $USER->id, $jobid, 'search')->trigger();

        return $queued;
    }

    /**
     * Returns description of method results.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'jobid' => new external_value(PARAM_RAW, 'Select job id'),
            'status' => new external_value(PARAM_ALPHA, 'Lock status'),
        ]);
    }
}
