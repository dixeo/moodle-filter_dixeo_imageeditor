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
 * Tests for apply_upload external.
 *
 * @package    filter_dixeo_imageeditor
 * @category   test
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace filter_dixeo_imageeditor;

use context_module;
use filter_dixeo_imageeditor\external\apply_upload;
use filter_dixeo_imageeditor\adapter\file_replacer;
use local_dixeo\service\image\content\location;
use local_dixeo\repository\image\job_repository;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/page/lib.php');

/**
 * Tests for the apply_upload external function.
 *
 * @covers \filter_dixeo_imageeditor\external\apply_upload
 */
final class apply_upload_test extends \advanced_testcase {
    /**
     * Return PNG bytes from core filestorage fixtures.
     */
    private static function fixture_png_bytes(): string {
        global $CFG;
        return (string) file_get_contents($CFG->dirroot . '/lib/filestorage/tests/fixtures/testimage.png');
    }

    /**
     * Return JPEG bytes from core filestorage fixtures.
     */
    private static function fixture_jpeg_bytes(): string {
        global $CFG;
        return (string) file_get_contents($CFG->dirroot . '/lib/filestorage/tests/fixtures/testimage.jpg');
    }

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        // Courses created by the tests start with Dixeo on.
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->enable_dixeo();
    }

    /**
     * Create a page module with an embedded PNG for tests.
     *
     * @return array{0: location, 1: int}
     */
    private function create_page_image_location(): array {
        global $USER;

        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id]);
        $context = context_module::instance($page->cmid);

        $draftitemid = file_get_unused_draft_itemid();
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => 'embedded.png',
        ], self::fixture_png_bytes());

        file_save_draft_area_files(
            $draftitemid,
            $context->id,
            'mod_page',
            'content',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );

        $file = $fs->get_file($context->id, 'mod_page', 'content', 0, '/', 'embedded.png');
        $this->assertNotFalse($file);

        return [location::from_stored_file($file), (int) $course->id];
    }

    public function test_apply_upload_replaces_file_and_archives(): void {
        global $DB, $USER;

        [$location, $courseid] = $this->create_page_image_location();
        $originalhash = $location->get_stored_file()->get_contenthash();
        $jpegb64 = base64_encode(self::fixture_jpeg_bytes());

        $result = apply_upload::execute(
            $location->contextid,
            $location->component,
            $location->filearea,
            $location->itemid,
            $location->filepath,
            $location->filename,
            $courseid,
            $jpegb64
        );

        $this->assertNotEmpty($result['imageurl']);
        $this->assertNotSame($originalhash, $result['current_contenthash']);

        $version = $DB->get_record('filter_dixeo_imageeditor_version', [
            'locationhash' => $location->hash(),
            'contenthash' => $originalhash,
        ]);
        $this->assertNotFalse($version);
        $this->assertSame(file_replacer::SOURCE_UPLOAD, $version->source);
    }

    public function test_apply_upload_rejects_empty_payload(): void {
        [$location, $courseid] = $this->create_page_image_location();

        try {
            apply_upload::execute(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                $location->filepath,
                $location->filename,
                $courseid,
                ''
            );
            $this->fail('Expected moodle_exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_upload_invalid_image', $e->errorcode);
        }
    }

    public function test_apply_upload_rejects_invalid_mime(): void {
        [$location, $courseid] = $this->create_page_image_location();

        try {
            apply_upload::execute(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                $location->filepath,
                $location->filename,
                $courseid,
                base64_encode('not-a-web-image')
            );
            $this->fail('Expected moodle_exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_upload_invalid_image', $e->errorcode);
        }
    }

    public function test_apply_upload_rejects_when_locked(): void {
        global $USER;

        [$location, $courseid] = $this->create_page_image_location();
        job_repository::create_job($location, 'job-locked', (int) $USER->id);
        job_repository::update_status(
            (int) job_repository::get_active_job_for_location($location)->id,
            job_repository::STATUS_PROCESSING
        );

        try {
            apply_upload::execute(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                $location->filepath,
                $location->filename,
                $courseid,
                base64_encode(self::fixture_jpeg_bytes())
            );
            $this->fail('Expected moodle_exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_upload_blocked', $e->errorcode);
        }
    }

    public function test_apply_upload_uses_location_course_for_size_limit(): void {
        global $DB;

        [$location, $courseid] = $this->create_page_image_location();
        $png = self::fixture_png_bytes();
        $DB->set_field('course', 'maxbytes', strlen($png) - 1, ['id' => $courseid]);

        // Client-supplied course with a larger limit must not relax the check.
        $othercourse = $this->getDataGenerator()->create_course(['maxbytes' => max(10485760, strlen($png) * 10)]);
        $teacher = $this->getDataGenerator()->create_and_enrol(get_course($courseid), 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
        $this->setUser($teacher);

        try {
            apply_upload::execute(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                $location->filepath,
                $location->filename,
                (int) $othercourse->id,
                base64_encode($png)
            );
            $this->fail('Expected moodle_exception');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_upload_too_large', $e->errorcode);
            $this->assertSame('filter_dixeo_imageeditor', $e->module);
        }
    }

    public function test_apply_upload_refuses_an_oversized_payload_before_decoding(): void {
        global $DB;

        [$location, $courseid] = $this->create_page_image_location();
        $originalhash = $location->get_stored_file()->get_contenthash();
        $DB->set_field('course', 'maxbytes', 1024, ['id' => $courseid]);
        $teacher = $this->getDataGenerator()->create_and_enrol(get_course($courseid), 'editingteacher');
        $this->setUser($teacher);

        try {
            apply_upload::execute(
                $location->contextid,
                $location->component,
                $location->filearea,
                $location->itemid,
                $location->filepath,
                $location->filename,
                $courseid,
                str_repeat('!', 2000)
            );
            $this->fail('Expected moodle_exception');
        } catch (\moodle_exception $e) {
            // Invalid base64 too: the size error shows the decoder was not reached.
            $this->assertSame('error_upload_too_large', $e->errorcode);
        }
        $this->assertSame($originalhash, $location->get_stored_file()->get_contenthash());
    }

    /**
     * Store a PNG in a file area and return its location.
     *
     * @param \context $context File context.
     * @param string $component Frankenstyle component.
     * @param string $filearea File area.
     * @param int $itemid Item id.
     * @return location
     */
    private function store_image(\context $context, string $component, string $filearea, int $itemid = 0): location {
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => $component,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'owned.png',
        ], self::fixture_png_bytes());
        return location::from_stored_file($file);
    }

    /**
     * Prohibit a capability for the editing teacher role in a context.
     *
     * @param string $capability
     * @param \context $context
     */
    private function prohibit_for_teachers(string $capability, \context $context): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability($capability, CAP_PROHIBIT, $roleid, $context->id, true);
    }

    /**
     * Upload a JPEG to a location as the current user.
     *
     * @param location $location
     * @return array External result.
     */
    private function upload_jpeg(location $location): array {
        return apply_upload::execute(
            $location->contextid,
            $location->component,
            $location->filearea,
            $location->itemid,
            $location->filepath,
            $location->filename,
            $location->courseid,
            base64_encode(self::fixture_jpeg_bytes())
        );
    }

    /**
     * Assert an upload is refused for a missing capability and leaves the file unchanged.
     *
     * @param location $location
     */
    private function assert_upload_refused_for_capability(location $location): void {
        $originalhash = $location->get_stored_file()->get_contenthash();
        try {
            $this->upload_jpeg($location);
            $this->fail('Expected required_capability_exception');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertSame($originalhash, $location->get_stored_file()->get_contenthash());
    }

    public function test_apply_upload_refuses_page_without_manageactivities(): void {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = context_module::instance($page->cmid);
        $location = $this->store_image($context, 'mod_page', 'content');
        $this->prohibit_for_teachers('moodle/course:manageactivities', $context);
        $this->setUser($teacher);

        $this->assert_upload_refused_for_capability($location);
    }

    public function test_apply_upload_refuses_html_block_without_block_edit(): void {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $block = $this->getDataGenerator()->create_block('html', [
            'parentcontextid' => \context_course::instance($course->id)->id,
        ]);
        $context = \context_block::instance($block->id);
        $location = $this->store_image($context, 'block_html', 'content');
        $this->prohibit_for_teachers('moodle/block:edit', $context);
        $this->setUser($teacher);

        $this->assert_upload_refused_for_capability($location);
    }

    public function test_apply_upload_refuses_slideshow_image_without_manageslides(): void {
        if (!\core_component::get_component_directory('mod_slideshow')) {
            $this->markTestSkipped('mod_slideshow is not installed.');
        }
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $slideshow = $this->getDataGenerator()->create_module('slideshow', ['course' => $course->id]);
        $context = context_module::instance($slideshow->cmid);
        $location = $this->store_image($context, 'mod_slideshow', 'image', 1);
        $this->prohibit_for_teachers('mod/slideshow:manageslides', $context);
        $this->setUser($teacher);

        $this->assert_upload_refused_for_capability($location);
    }

    public function test_apply_upload_allows_default_teacher_on_page_and_block(): void {
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $pagelocation = $this->store_image(context_module::instance($page->cmid), 'mod_page', 'content');
        $block = $this->getDataGenerator()->create_block('html', [
            'parentcontextid' => \context_course::instance($course->id)->id,
        ]);
        $blocklocation = $this->store_image(\context_block::instance($block->id), 'block_html', 'content');
        $this->setUser($teacher);

        foreach ([$pagelocation, $blocklocation] as $location) {
            $originalhash = $location->get_stored_file()->get_contenthash();
            $result = $this->upload_jpeg($location);
            $this->assertNotSame($originalhash, $result['current_contenthash']);
        }
    }

    public function test_apply_upload_allows_teacher_without_ai_capabilities(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $location = $this->store_image(context_module::instance($page->cmid), 'mod_page', 'content');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $coursecontextid = \context_course::instance($course->id)->id;
        assign_capability('local/dixeo:contentimagegenerate', CAP_PROHIBIT, $roleid, $coursecontextid, true);
        assign_capability('local/dixeo:contentimageedit', CAP_PROHIBIT, $roleid, $coursecontextid, true);
        $this->setUser($teacher);
        $originalhash = $location->get_stored_file()->get_contenthash();

        $result = $this->upload_jpeg($location);

        $this->assertNotSame($originalhash, $result['current_contenthash']);
    }
}
