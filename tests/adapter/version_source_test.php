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

use local_dixeo\searched_image_fixture;
use local_dixeo\service\image\apply\registry;
use local_dixeo\service\image\content\location;
use local_dixeo\service\image\content_target;
use local_dixeo\repository\image\job_repository;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/dixeo/tests/fixtures/searched_image_fixture.php');

/**
 * Each version records how its own image was made, on every write path.
 *
 * @package    filter_dixeo_imageeditor
 * @category   test
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \filter_dixeo_imageeditor\adapter\file_replacer
 * @covers     \filter_dixeo_imageeditor\adapter\modal_apply_handler
 */
final class version_source_test extends \advanced_testcase {
    /** @var string Version table. */
    private const TABLE = 'filter_dixeo_imageeditor_version';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Write paths of the editor and the version source each one records for the new image.
     *
     * @return array<string, array{0: string}>
     */
    public static function write_source_provider(): array {
        return [
            'upload' => [file_replacer::SOURCE_UPLOAD],
            'manual edit' => [file_replacer::SOURCE_MANUAL],
            'AI edit' => [file_replacer::SOURCE_EDITED],
            'AI generation' => [file_replacer::SOURCE_GENERATED],
        ];
    }

    /**
     * The new image is the current version with the write's source; the image it replaced is "original".
     *
     * @dataProvider write_source_provider
     * @param string $source Version source of the write.
     */
    public function test_write_records_the_new_image_with_its_source(string $source): void {
        $location = $this->page_image();
        $originalhash = $location->get_stored_file()->get_contenthash();

        file_replacer::apply_binary($location, searched_image_fixture::jpeg(40, 30, [200, 10, 10]), (int) get_admin()->id, $source);

        $livehash = file_replacer::get_current_contenthash($location);
        $this->assertSame($source, $this->source_of($location, $livehash));
        $this->assertSame(file_replacer::SOURCE_ORIGINAL, $this->source_of($location, $originalhash));
        $history = file_replacer::get_history_for_location($location);
        $this->assertSame($livehash, $history[0]['contenthash']);
        $this->assertSame(file_replacer::source_label($source), $history[0]['sourcelabel']);
    }

    /**
     * A search applied through the modal handler is "searched"; later writes keep that label on its version.
     */
    public function test_search_apply_then_edit_then_restore(): void {
        $location = $this->page_image();
        $originalhash = $location->get_stored_file()->get_contenthash();

        registry::apply(
            content_target::from_location($location),
            searched_image_fixture::result('by'),
            (int) get_admin()->id,
            'generated',
            job_repository::create_job($location, 'remote-select', (int) get_admin()->id)
        );
        $searchedhash = file_replacer::get_current_contenthash($location);
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $this->source_of($location, $searchedhash));
        $this->assertSame(file_replacer::SOURCE_ORIGINAL, $this->source_of($location, $originalhash));
        $this->assertSame(
            get_string('version_source_original', 'filter_dixeo_imageeditor'),
            file_replacer::get_history_for_location($location)[1]['sourcelabel']
        );

        file_replacer::apply_binary(
            $location,
            searched_image_fixture::jpeg(40, 30, [10, 10, 200]),
            (int) get_admin()->id,
            file_replacer::SOURCE_MANUAL
        );
        $editedhash = file_replacer::get_current_contenthash($location);
        $this->assertSame(file_replacer::SOURCE_MANUAL, $this->source_of($location, $editedhash));
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $this->source_of($location, $searchedhash));

        // Restoring moves the version to the top and keeps its source; the event still reports a restore.
        $sink = $this->redirectEvents();
        $searchedid = (int) $this->row_of($location, $searchedhash)->id;
        file_replacer::revert_to_version($location, $searchedid, (int) get_admin()->id);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($event): bool => $event instanceof \filter_dixeo_imageeditor\event\content_image_updated
        ));
        $this->assertSame(file_replacer::SOURCE_REVERTED, $events[0]->other['source']);

        $history = file_replacer::get_history_for_location($location);
        $this->assertSame($searchedhash, $history[0]['contenthash']);
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $history[0]['source']);
        $this->assertSame(file_replacer::SOURCE_MANUAL, $history[1]['source']);
        $this->assertSame(file_replacer::SOURCE_ORIGINAL, $history[2]['source']);
        $this->assertCount(3, $history);
    }

    /**
     * An image that already has a version keeps its row and source when it is replaced.
     */
    public function test_replaced_image_keeps_its_version(): void {
        $location = $this->page_image();
        file_replacer::apply_binary(
            $location,
            searched_image_fixture::jpeg(40, 30, [1, 2, 3]),
            (int) get_admin()->id,
            file_replacer::SOURCE_GENERATED
        );
        $generatedhash = file_replacer::get_current_contenthash($location);
        $generatedid = (int) $this->row_of($location, $generatedhash)->id;

        file_replacer::apply_binary(
            $location,
            searched_image_fixture::jpeg(40, 30, [4, 5, 6]),
            (int) get_admin()->id,
            file_replacer::SOURCE_UPLOAD
        );

        $row = $this->row_of($location, $generatedhash);
        $this->assertSame($generatedid, (int) $row->id);
        $this->assertSame(file_replacer::SOURCE_GENERATED, $row->source);
    }

    /**
     * Page image referenced by its page content.
     *
     * @return location
     */
    private function page_image(): location {
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'content' => '<p><img src="@@PLUGINFILE@@/photo.jpg" alt=""></p>',
            'contentformat' => FORMAT_HTML,
        ]);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($page->cmid)->id,
            'component' => 'mod_page',
            'filearea' => 'content',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'photo.jpg',
        ], searched_image_fixture::jpeg(40, 30, [90, 90, 90]));
        return location::from_stored_file($file);
    }

    /**
     * Version row of a content hash at a location.
     *
     * @param location $location
     * @param string $contenthash
     * @return \stdClass
     */
    private function row_of(location $location, string $contenthash): \stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['locationhash' => $location->hash(), 'contenthash' => $contenthash], '*', MUST_EXIST);
    }

    /**
     * Version source of a content hash at a location.
     *
     * @param location $location
     * @param string $contenthash
     * @return string
     */
    private function source_of(location $location, string $contenthash): string {
        return (string) $this->row_of($location, $contenthash)->source;
    }
}
