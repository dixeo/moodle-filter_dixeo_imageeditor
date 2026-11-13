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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use filter_dixeo_imageeditor\adapter\feature_gate;
use local_dixeo\external\service_factory;
use local_dixeo\service\image\failure_message;
use local_dixeo\service\image_search_service;

/**
 * Results of the current user's open-licence image search for an eligible image.
 *
 * The search is bound to the user and the course of the image: nothing is sent, and another
 * user's search, or one from another course, reads as not found.
 *
 * @package    filter_dixeo_imageeditor
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class get_search_results extends external_api {
    use location_parameters;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $location = self::location_parameters_definition();
        return new external_function_parameters(array_merge($location->keys, [
            'jobid' => new external_value(PARAM_ALPHANUMEXT, 'Browse search job id', VALUE_REQUIRED),
        ]));
    }

    /**
     * Read the results.
     *
     * @param int $contextid
     * @param string $component
     * @param string $filearea
     * @param int $itemid
     * @param string $filepath
     * @param string $filename
     * @param int $courseid
     * @param string $jobid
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
        string $jobid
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
            'jobid'
        ));
        $location = self::validate_location($params);
        feature_gate::require_content_generate($location->courseid);
        service_factory::get_settings_config()->require_enabled_for_course($location->courseid);

        $results = (new image_search_service(service_factory::get_job_service(), null, 'filter_dixeo_imageeditor'))
            ->get_browse_results($params['jobid'], $location->courseid, (int) $USER->id);
        if ($results === null) {
            return ['status' => 'running', 'items' => [], 'error' => ''];
        }
        if ($results->failed) {
            return ['status' => 'failed', 'items' => [], 'error' => failure_message::for_display($results->failurecode)];
        }

        $items = [];
        foreach ($results->items as $item) {
            $a = $item->attribution;
            $items[] = [
                'index' => $item->index,
                'thumbnail' => $item->thumbnaildataurl,
                'width' => $item->width,
                'height' => $item->height,
                'title' => $a->title,
                'creator' => $a->creator,
                'licence' => $a->licence_label(),
                'licenceurl' => $a->licenceurl,
                'sourceurl' => $a->sourceurl,
            ];
        }
        return ['status' => 'completed', 'items' => $items, 'error' => ''];
    }

    /**
     * Returns description of method results.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'running, completed or failed'),
            'items' => new external_multiple_structure(new external_single_structure([
                'index' => new external_value(PARAM_INT, 'Result index'),
                'thumbnail' => new external_value(PARAM_RAW, 'JPEG data URL of the thumbnail'),
                'width' => new external_value(PARAM_INT, 'Image width'),
                'height' => new external_value(PARAM_INT, 'Image height'),
                'title' => new external_value(PARAM_TEXT, 'Work title'),
                'creator' => new external_value(PARAM_TEXT, 'Author'),
                'licence' => new external_value(PARAM_TEXT, 'Licence name'),
                'licenceurl' => new external_value(PARAM_URL, 'Licence URL'),
                'sourceurl' => new external_value(PARAM_URL, 'Source page URL'),
            ])),
            'error' => new external_value(PARAM_TEXT, 'Message when the search failed'),
        ]);
    }
}
