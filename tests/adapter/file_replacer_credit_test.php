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

use local_dixeo\service\image\content\location;
use local_dixeo\service\image\search\attribution;
use local_dixeo\service\image_credit_service;

/**
 * Credits of searched images through every image write of the filter.
 *
 * @package    filter_dixeo_imageeditor
 * @category   test
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \filter_dixeo_imageeditor\adapter\file_replacer
 */
final class file_replacer_credit_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * An upload replaces the image and removes its caption.
     */
    public function test_upload_removes_the_caption(): void {
        [$page, $location] = $this->captioned_page('by');

        file_replacer::apply_binary($location, $this->jpeg([200, 10, 10]), (int) get_admin()->id, file_replacer::SOURCE_UPLOAD);

        $this->assertStringNotContainsString('dixeo-image-credit', $this->content($page));
    }

    /**
     * A manual edit keeps the credit, marked as adapted.
     */
    public function test_manual_edit_keeps_the_credit_as_adapted(): void {
        [$page, $location] = $this->captioned_page('by');

        file_replacer::apply_binary($location, $this->jpeg([10, 200, 10]), (int) get_admin()->id, file_replacer::SOURCE_MANUAL);

        $content = $this->content($page);
        $this->assertStringContainsString('Adapted from: ', $content);
        $this->assertStringContainsString('Green leaf', $content);
        $this->assertStringNotContainsString('Shared under the same licence.', $content);
    }

    /**
     * An AI edit of a CC BY-SA image keeps the credit, adapted and shared alike.
     */
    public function test_ai_edit_keeps_the_credit_as_adapted_and_shared_alike(): void {
        [$page, $location] = $this->captioned_page('by-sa');

        file_replacer::apply_binary($location, $this->jpeg([10, 10, 200]), (int) get_admin()->id, file_replacer::SOURCE_EDITED);

        $content = $this->content($page);
        $this->assertStringContainsString('Adapted from: ', $content);
        $this->assertStringContainsString('Shared under the same licence.', $content);
    }

    /**
     * Reverting to the version before the searched image removes the caption; reverting back restores it.
     */
    public function test_revert_removes_then_restores(): void {
        global $DB;
        [$page, $location] = $this->captioned_page('by', false);
        $searched = $this->jpeg([40, 160, 60]);
        image_credit_service::record($this->attribution('by'), sha1($searched));
        file_replacer::apply_binary($location, $searched, (int) get_admin()->id, file_replacer::SOURCE_GENERATED);
        $this->assertStringContainsString('dixeo-image-credit', $this->content($page));
        $versions = $DB->get_records('filter_dixeo_imageeditor_version', ['locationhash' => $location->hash()], 'id ASC');
        $original = reset($versions);

        file_replacer::revert_to_version($location, (int) $original->id, (int) get_admin()->id);
        $this->assertStringNotContainsString('dixeo-image-credit', $this->content($page));

        $versions = $DB->get_records('filter_dixeo_imageeditor_version', ['locationhash' => $location->hash()], 'id ASC');
        $searchedversion = null;
        foreach ($versions as $version) {
            if ($version->contenthash === sha1($searched)) {
                $searchedversion = $version;
            }
        }
        file_replacer::revert_to_version($location, (int) $searchedversion->id, (int) get_admin()->id);
        $this->assertStringContainsString('dixeo-image-credit', $this->content($page));
    }

    /**
     * The file takes the author and license of a searched image; an edit and a revert keep those of the work.
     */
    public function test_file_author_and_license_follow_the_image(): void {
        global $DB;
        [, $location] = $this->captioned_page('by', false);
        $location->get_stored_file()->set_author('Teacher');
        $location->get_stored_file()->set_license('allrightsreserved');
        $userid = (int) get_admin()->id;

        file_replacer::apply_binary($location, $this->jpeg([7, 7, 7]), $userid, file_replacer::SOURCE_MANUAL);
        $this->assert_author_and_license('Teacher', 'allrightsreserved', $location);

        file_replacer::apply_binary(
            $location,
            $this->jpeg([40, 160, 60]),
            $userid,
            file_replacer::SOURCE_GENERATED,
            $this->attribution('by')
        );
        $this->assert_author_and_license('Jane Doe', 'cc-4.0', $location);

        file_replacer::apply_binary($location, $this->jpeg([1, 2, 3]), $userid, file_replacer::SOURCE_EDITED);
        $this->assert_author_and_license('Jane Doe', 'cc-4.0', $location);

        file_replacer::apply_binary($location, $this->jpeg([200, 200, 0]), $userid, file_replacer::SOURCE_UPLOAD);
        $this->assert_author_and_license(null, null, $location);

        $versions = $DB->get_records('filter_dixeo_imageeditor_version', ['locationhash' => $location->hash()], 'id ASC', 'id');
        file_replacer::revert_to_version($location, (int) array_key_first($versions), $userid);
        $this->assert_author_and_license('Teacher', 'allrightsreserved', $location);
    }

    /**
     * Assert the author and license of the live file.
     *
     * @param string|null $author Author.
     * @param string|null $license License short name.
     * @param location $location Image location.
     */
    private function assert_author_and_license(?string $author, ?string $license, location $location): void {
        $file = $location->get_stored_file();
        $this->assertSame([$author, $license], [$file->get_author(), $file->get_license()]);
    }

    /**
     * Slideshow featured image: an upload hides the line by hash, a manual edit carries it.
     */
    public function test_slideshow_featured_image(): void {
        global $DB;
        if (!class_exists('\\mod_slideshow\\featured_image_credit')) {
            $this->markTestSkipped('mod_slideshow with the featured image credit API is not installed.');
        }
        $course = $this->getDataGenerator()->create_course();
        $slideshow = $this->getDataGenerator()->create_module('slideshow', ['course' => $course->id]);
        $slideid = (int) $DB->insert_record('slideshow_slide', (object) [
            'slideshow' => $slideshow->id, 'name' => 'Leaves', 'content' => '', 'contentformat' => FORMAT_HTML,
            'layout' => 'contentright', 'hidden' => 0, 'sortorder' => 0, 'timemodified' => time(), 'hidetitle' => 0,
        ]);
        $searched = $this->jpeg([40, 160, 60]);
        $file = get_file_storage()->create_file_from_string(['contextid' => \context_module::instance($slideshow->cmid)->id,
            'component' => 'mod_slideshow', 'filearea' => 'image', 'itemid' => $slideid, 'filepath' => '/',
            'filename' => 'featured.jpg'], $searched);
        image_credit_service::record($this->attribution('by'), $file->get_contenthash());
        $location = location::from_stored_file($file);
        image_credit_service::sync_content_caption($location);

        file_replacer::apply_binary($location, $this->jpeg([1, 2, 3]), (int) get_admin()->id, file_replacer::SOURCE_MANUAL);
        $slide = $DB->get_record('slideshow_slide', ['id' => $slideid]);
        $this->assertStringContainsString('Adapted from: ', $slide->imagecredit);
        $this->assertSame($location->get_stored_file()->get_contenthash(), $slide->imagecredithash);

        file_replacer::apply_binary($location, $this->jpeg([200, 200, 0]), (int) get_admin()->id, file_replacer::SOURCE_UPLOAD);
        $slide = $DB->get_record('slideshow_slide', ['id' => $slideid]);
        $this->assertNull(\mod_slideshow\featured_image_credit::for_file($slide, $location->get_stored_file()));
    }

    /**
     * A slide that hides its image credit still has the credit stored and kept in step with the image.
     */
    public function test_slideshow_credit_is_stored_when_hidden(): void {
        global $DB;
        if (!method_exists('\\mod_slideshow\\featured_image_credit', 'from_file_fields')) {
            $this->markTestSkipped('mod_slideshow with the image credit checkbox is not installed.');
        }
        $course = $this->getDataGenerator()->create_course();
        $slideshow = $this->getDataGenerator()->create_module('slideshow', ['course' => $course->id]);
        $slideid = (int) $DB->insert_record('slideshow_slide', (object) [
            'slideshow' => $slideshow->id, 'name' => 'Leaves', 'content' => '', 'contentformat' => FORMAT_HTML,
            'layout' => 'contentright', 'hidden' => 0, 'sortorder' => 0, 'timemodified' => time(), 'hidetitle' => 0,
            'showimagecredit' => 0,
        ]);
        $file = get_file_storage()->create_file_from_string(['contextid' => \context_module::instance($slideshow->cmid)->id,
            'component' => 'mod_slideshow', 'filearea' => 'image', 'itemid' => $slideid, 'filepath' => '/',
            'filename' => 'featured.jpg'], $this->jpeg([40, 160, 60]));
        image_credit_service::record($this->attribution('by'), $file->get_contenthash());
        $location = location::from_stored_file($file);
        image_credit_service::sync_content_caption($location);
        $stored = (string) $DB->get_field('slideshow_slide', 'imagecredit', ['id' => $slideid]);
        $this->assertStringContainsString('Green leaf', $stored);

        file_replacer::apply_binary($location, $this->jpeg([1, 2, 3]), (int) get_admin()->id, file_replacer::SOURCE_MANUAL);

        $slide = $DB->get_record('slideshow_slide', ['id' => $slideid]);
        $this->assertSame('0', (string) $slide->showimagecredit);
        $this->assertStringContainsString('Adapted from: ', $slide->imagecredit);
        $this->assertSame($location->get_stored_file()->get_contenthash(), $slide->imagecredithash);
    }

    /**
     * Page with a searched image (credited and captioned when asked).
     *
     * @param string $licence Licence code.
     * @param bool $credited Whether the image is a credited searched image.
     * @return array{0: \stdClass, 1: location}
     */
    private function captioned_page(string $licence, bool $credited = true): array {
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'content' => '<p><img src="@@PLUGINFILE@@/photo.jpg" alt=""></p>',
            'contentformat' => FORMAT_HTML,
        ]);
        $bytes = $this->jpeg($credited ? [40, 160, 60] : [90, 90, 90]);
        $file = get_file_storage()->create_file_from_string(
            ['contextid' => \context_module::instance($page->cmid)->id,
            'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'photo.jpg'],
            $bytes
        );
        $location = location::from_stored_file($file);
        if ($credited) {
            image_credit_service::record($this->attribution($licence), $file->get_contenthash());
            image_credit_service::sync_content_caption($location);
            $this->assertStringContainsString('dixeo-image-credit', $this->content($page));
        }
        return [$page, $location];
    }

    /**
     * Stored page content.
     *
     * @param \stdClass $page Page module.
     * @return string
     */
    private function content(\stdClass $page): string {
        global $DB;
        return (string) $DB->get_field('page', 'content', ['id' => $page->id]);
    }

    /**
     * Searched image attribution.
     *
     * @param string $licence Licence code.
     * @return attribution
     */
    private function attribution(string $licence): attribution {
        return attribution::from_untrusted([
            'title' => 'Green leaf', 'creator' => 'Jane Doe', 'license' => $licence, 'license_version' => '4.0',
            'license_url' => 'https://creativecommons.org/licenses/' . $licence . '/4.0/',
            'source_url' => 'https://example.org/leaf',
        ]);
    }

    /**
     * Small JPEG of one colour.
     *
     * @param int[] $rgb Colour.
     * @return string
     */
    private function jpeg(array $rgb): string {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
        ob_start();
        imagejpeg($image);
        return (string) ob_get_clean();
    }
}
