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

use local_dixeo\service\image\policy;
use local_dixeo\service\image\content\capability;

/**
 * Feature gate checks for the filter and its externals.
 *
 * Combines the Moodle filter active state, {@see \local_dixeo\service\image\policy} modes, and
 * Moodle capabilities. Paid AI actions need filter/dixeo_imageeditor:edit and the matching
 * local_dixeo capability from {@see \local_dixeo\service\image\content\capability}
 * (local/dixeo:contentimagegenerate or local/dixeo:contentimageedit); the UI flags follow the same rule.
 *
 * @package    filter_dixeo_imageeditor
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class feature_gate {
    /**
     * Whether the filter is not disabled site-wide on the Manage filters page.
     *
     * Off (but available) still returns true so a course can turn the filter on.
     *
     * @return bool
     */
    public static function is_globally_enabled(): bool {
        return filter_is_enabled('dixeo_imageeditor');
    }

    /**
     * Require the filter edit capability in a course.
     *
     * @param int $courseid
     * @return void
     */
    public static function require_filter_edit(int $courseid): void {
        require_capability('filter/dixeo_imageeditor:edit', \context_course::instance($courseid));
    }

    /**
     * Policy flags for UI.
     *
     * @param int $courseid Course whose content-image override applies. Zero uses the Dixeo layer.
     * @return array{can_generate: bool, can_edit: bool}
     */
    public static function policy_flags(int $courseid = 0): array {
        $context = $courseid > 0 ? \context_course::instance($courseid) : null;
        return [
            'can_generate' => policy::is_enabled(
                policy::ENTITY_CONTENT,
                policy::ACTION_GENERATE,
                $context
            ),
            'can_edit' => policy::is_enabled(
                policy::ENTITY_CONTENT,
                policy::ACTION_EDIT,
                $context
            ),
        ];
    }

    /**
     * Return generate and edit capability flags for the current user in a course.
     *
     * Each flag needs filter/dixeo_imageeditor:edit and the matching local_dixeo capability,
     * as {@see self::require_content_generate()} and {@see self::require_content_edit()} enforce.
     *
     * @param int $courseid
     * @return array{can_generate: bool, can_edit: bool}
     */
    public static function capability_flags(int $courseid): array {
        global $USER;

        $context = \context_course::instance($courseid);
        $hasfilteredit = has_capability('filter/dixeo_imageeditor:edit', $context);
        $userid = (int) $USER->id;

        return [
            'can_generate' => $hasfilteredit && capability::can_generate($courseid, $userid),
            'can_edit' => $hasfilteredit && capability::can_edit($courseid, $userid),
        ];
    }

    /**
     * Require permission to start a content image generate job.
     *
     * Needs filter/dixeo_imageeditor:edit and local/dixeo:contentimagegenerate in the course.
     *
     * @param int $courseid
     * @return void
     * @throws \required_capability_exception When either capability is missing.
     */
    public static function require_content_generate(int $courseid): void {
        self::require_filter_edit($courseid);
        capability::require_generate($courseid);
    }

    /**
     * Require permission to start a content image edit job.
     *
     * Needs filter/dixeo_imageeditor:edit and local/dixeo:contentimageedit in the course.
     *
     * @param int $courseid
     * @return void
     * @throws \required_capability_exception When either capability is missing.
     */
    public static function require_content_edit(int $courseid): void {
        self::require_filter_edit($courseid);
        capability::require_edit($courseid);
    }
}
