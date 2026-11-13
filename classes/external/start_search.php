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
use local_dixeo\dto\job_binding_metadata;
use local_dixeo\external\service_factory;
use local_dixeo\service\image_search_service;
use local_dixeo\util\input_limits;

/**
 * Start an open-licence image search (one page of results) for an eligible image.
 *
 * @package    filter_dixeo_imageeditor
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class start_search extends external_api {
    use location_parameters;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $location = self::location_parameters_definition();
        return new external_function_parameters(array_merge($location->keys, [
            'query' => new external_value(PARAM_TEXT, 'Search term', VALUE_REQUIRED),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'Client id of this search submission (UUID)', VALUE_REQUIRED),
        ]));
    }

    /**
     * Start the search.
     *
     * @param int $contextid
     * @param string $component
     * @param string $filearea
     * @param int $itemid
     * @param string $filepath
     * @param string $filename
     * @param int $courseid
     * @param string $query
     * @param string $requestid Client id of this search submission, reused only to resend it after a lost answer.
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
        string $query,
        string $requestid
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'contextid',
            'component',
            'filearea',
            'itemid',
            'filepath',
            'filename',
            'courseid',
            'query',
            'requestid'
        ));

        $location = self::validate_location($params);
        feature_gate::require_content_generate($location->courseid);
        $query = trim($params['query']);
        if ($query === '') {
            throw new \moodle_exception('search_query_required', 'filter_dixeo_imageeditor');
        }
        input_limits::require_max_chars(
            $query,
            input_limits::MAX_IMAGE_SEARCH_QUERY_CHARS,
            'error:search_query_too_long',
            'local_dixeo'
        );

        $file = $location->get_stored_file();
        $binding = $file ? job_binding_metadata::for_stored_file($file) : job_binding_metadata::for_course($location->courseid);
        $result = (new image_search_service(service_factory::get_job_service(), null, 'filter_dixeo_imageeditor'))
            ->submit_browse($location, $query, $binding, $params['requestid']);
        $jobid = trim((string) $result->jobid);
        if ($jobid === '') {
            throw new \moodle_exception('dixeo_image_job_empty_result', 'local_dixeo');
        }

        return ['jobid' => $jobid];
    }

    /**
     * Returns description of method results.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'jobid' => new external_value(PARAM_RAW, 'Browse search job id'),
        ]);
    }
}
