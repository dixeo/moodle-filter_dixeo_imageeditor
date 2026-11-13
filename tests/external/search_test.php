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

use filter_dixeo_imageeditor\adapter\file_replacer;
use local_dixeo\dto\job_status;
use local_dixeo\dto\operation_result;
use local_dixeo\external\service_factory;
use local_dixeo\repository\image\job_repository as image_job_repository;
use local_dixeo\repository\job_repository;
use local_dixeo\service\image\apply\registry;
use local_dixeo\service\image\content\location;
use local_dixeo\service\image\content_target;
use local_dixeo\service\image\failure_message;
use local_dixeo\service\image\policy;
use local_dixeo\service\image\poll\client_poll;
use local_dixeo\service\job_service;
use local_dixeo\task\poll_image_job;

/**
 * Search mode externals of the image editor.
 *
 * @package    filter_dixeo_imageeditor
 * @category   test
 * @copyright  2026 Dixeo
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \filter_dixeo_imageeditor\external\start_search
 * @covers     \filter_dixeo_imageeditor\external\get_search_results
 * @covers     \filter_dixeo_imageeditor\external\apply_search_result
 * @covers     \filter_dixeo_imageeditor\external\revert_version
 * @covers     \filter_dixeo_imageeditor\adapter\file_replacer
 */
final class search_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Teacher. */
    private \stdClass $teacher;

    /** @var \stdClass Page. */
    private \stdClass $page;

    /** @var location Image location. */
    private location $location;

    /** @var array Posted payloads: [endpoint, payload]. */
    private array $posted = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        filter_set_global_state('dixeo_imageeditor', TEXTFILTER_ON);
        set_config('image_generation_enabled', 1, 'local_dixeo');
        set_config('image_generation_content_mode', policy::MODE_GENERATE_EDIT, 'local_dixeo');
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->teacher($this->course);
        $this->page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => '<p><img src="@@PLUGINFILE@@/photo.jpg" alt=""></p>',
            'contentformat' => FORMAT_HTML,
        ]);
        $file = get_file_storage()->create_file_from_string(
            ['contextid' => \context_module::instance($this->page->cmid)->id,
            'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'photo.jpg'],
            $this->jpeg([90, 90, 90])
        );
        $this->location = location::from_stored_file($file);
        $this->setUser($this->teacher);
        $this->use_job_service();
    }

    protected function tearDown(): void {
        service_factory::reset();
        parent::tearDown();
    }

    /**
     * Search is refused while content images are disabled and while Dixeo is off; an empty term is refused.
     */
    public function test_gates_and_empty_query(): void {
        set_config('image_generation_content_mode', policy::MODE_DISABLED, 'local_dixeo');
        $this->assert_refused(fn() => $this->start('leaf'));
        set_config('image_generation_content_mode', policy::MODE_GENERATE_EDIT, 'local_dixeo');

        $this->assert_refused(fn() => $this->start('   '));
        $this->assertSame([], $this->posted);

        $this->start('leaf');
        $this->assertSame('browse', $this->posted[0][1]['mode']);
    }

    /**
     * A missing or malformed request id is refused before anything is posted.
     */
    public function test_start_requires_a_valid_request_id(): void {
        $args = array_combine(
            ['contextid', 'component', 'filearea', 'itemid', 'filepath', 'filename', 'courseid'],
            $this->locationargs()
        );
        try {
            start_search::validate_parameters(start_search::execute_parameters(), $args + ['query' => 'leaf']);
            $this->fail('A missing request id must be refused');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('requestid', $e->debuginfo);
        }

        try {
            $this->start('leaf', 'not-a-uuid');
            $this->fail('A malformed request id must be refused');
        } catch (\invalid_parameter_exception $e) {
            $this->assertSame('Invalid search request id', $e->debuginfo);
        }
        $this->assertSame([], $this->posted);

        $requestid = \core\uuid::generate();
        $this->start('leaf', $requestid);
        $this->assertCount(1, $this->posted);
    }

    /**
     * Results are read for the user's own search.
     */
    public function test_results(): void {
        $jobid = $this->browse_job((int) $this->teacher->id);

        $out = get_search_results::execute(...array_merge($this->locationargs(), [$jobid]));

        $this->assertSame('completed', $out['status']);
        $this->assertCount(1, $out['items']);
        $this->assertSame('Green leaf', $out['items'][0]['title']);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $out['items'][0]['thumbnail']);
    }

    /**
     * Another user's search and a location in another course are refused, and nothing is posted.
     */
    public function test_other_user_and_other_course_are_refused(): void {
        $jobid = $this->browse_job((int) $this->teacher->id);
        $other = $this->teacher($this->course);
        $this->setUser($other);

        $this->assert_refused(fn() => get_search_results::execute(...array_merge($this->locationargs(), [$jobid])));
        $this->assert_refused(fn() => apply_search_result::execute(...array_merge($this->locationargs(), [$jobid, 0, 'leaf'])));

        $this->setUser($this->teacher);
        $othercourse = $this->getDataGenerator()->create_course();
        $args = $this->locationargs();
        $args[6] = (int) $othercourse->id;
        $this->assert_refused(fn() => get_search_results::execute(...array_merge($args, [$jobid])));
        $this->assertSame([], $this->posted);
    }

    /**
     * Applying while an AI job runs on the image is refused as locked.
     */
    public function test_locked(): void {
        $jobid = $this->browse_job((int) $this->teacher->id);
        image_job_repository::upsert(content_target::from_location($this->location), 'running-job', (int) $this->teacher->id, [
            'origin' => image_job_repository::ORIGIN_MODAL,
        ]);

        try {
            apply_search_result::execute(...array_merge($this->locationargs(), [$jobid, 0, 'leaf']));
            $this->fail('A running job must lock the image');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_locked', $e->errorcode);
        }
    }

    /**
     * A search job that could not reach the catalogue fails with a sentence asking to try again.
     */
    public function test_failed_search_asks_to_try_again(): void {
        $this->use_job_service(new job_status(
            jobid: 'x',
            type: 'search_image',
            status: job_status::STATUS_FAILED,
            progress: 0,
            createdat: time(),
            errorcode: failure_message::CODE_SEARCH_UNAVAILABLE,
        ));
        $jobid = $this->browse_job((int) $this->teacher->id);

        $out = get_search_results::execute(...array_merge($this->locationargs(), [$jobid]));

        $this->assertSame('failed', $out['status']);
        $this->assertSame([], $out['items']);
        $this->assertSame(get_string('error:image_search_retry', 'local_dixeo'), $out['error']);
    }

    /**
     * Applying gives a "searched" history version and a caption; restoring the previous version removes it.
    public function test_apply_and_revert(): void {
        global $DB;
        $jobid = $this->browse_job((int) $this->teacher->id);

        $queued = apply_search_result::execute(...array_merge($this->locationargs(), [$jobid, 0, 'leaf']));
        $this->assertSame(\local_dixeo\service\image_search_service::SELECT_ENDPOINT, end($this->posted)[0]);
        $row = image_job_repository::get_by_target(content_target::from_location($this->location));
        $this->assertSame('leaf', $row->prompt);

        registry::apply(
            content_target::from_location($this->location),
            $this->searched_result(),
            (int) $this->teacher->id,
            file_replacer::SOURCE_SEARCHED,
            $row
        );

        $content = $DB->get_field('page', 'content', ['id' => $this->page->id]);
        $this->assertStringContainsString('dixeo-image-credit', $content);
        $history = file_replacer::get_history_for_location($this->location);
        $this->assertSame(file_replacer::get_current_contenthash($this->location), $history[0]['contenthash']);
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $history[0]['source']);
        $this->assertSame(get_string('version_source_searched', 'filter_dixeo_imageeditor'), $history[0]['sourcelabel']);
        $this->assertSame(file_replacer::SOURCE_ORIGINAL, $history[1]['source']);
        $this->assertSame('pending', $queued['status']);
        $searchedhash = $history[0]['contenthash'];
        image_job_repository::update_status((int) $row->id, image_job_repository::STATUS_APPLIED);

        // Restoring the original removes the caption; the searched version still reads "Searched".
        $restored = revert_version::execute(...array_merge($this->locationargs(), [(int) $history[1]['id']]));
        $this->assertSame('', $restored['credithtml']);
        $this->assertStringNotContainsString('dixeo-image-credit', $DB->get_field('page', 'content', ['id' => $this->page->id]));
        $history = file_replacer::get_history_for_location($this->location);
        $this->assertSame(file_replacer::SOURCE_ORIGINAL, $history[0]['source']);
        $this->assertSame($searchedhash, $history[1]['contenthash']);
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $history[1]['source']);

        // Restoring the searched version brings its caption back, as stored in the page.
        $restored = revert_version::execute(...array_merge($this->locationargs(), [(int) $history[1]['id']]));
        $this->assertStringContainsString('dixeo-image-credit', $restored['credithtml']);
        $this->assertStringContainsString('dixeo-image-credit', $DB->get_field('page', 'content', ['id' => $this->page->id]));
        $this->assertSame(file_replacer::SOURCE_SEARCHED, file_replacer::get_history_for_location($this->location)[0]['source']);
    }

    /**
     * A manual edit of a searched image is labelled "Edited", keeps the searched version, and its
     * caption reads as an adaptation; an upload over it has no caption.
     */
    public function test_edit_and_upload_after_a_search_apply(): void {
        registry::apply(
            content_target::from_location($this->location),
            $this->searched_result(),
            (int) $this->teacher->id,
            file_replacer::SOURCE_SEARCHED,
            (object) ['origin' => image_job_repository::ORIGIN_MODAL]
        );
        $searchedhash = file_replacer::get_current_contenthash($this->location);

        $edited = apply_manual_edit::execute(...array_merge(
            $this->locationargs(),
            [base64_encode($this->jpeg([200, 30, 30]))]
        ));
        $this->assertSame(file_replacer::SOURCE_MANUAL, $edited['history'][0]['source']);
        $this->assertSame($searchedhash, $edited['history'][1]['contenthash']);
        $this->assertSame(file_replacer::SOURCE_SEARCHED, $edited['history'][1]['source']);
        $adapted = strip_tags(get_string('image_credit_caption_modified', 'local_dixeo', (object) [
            'title' => 'Green leaf',
            'creator' => 'Jane Doe',
            'licence' => 'CC BY 4.0',
        ]));
        $this->assertStringContainsString($adapted, strip_tags($edited['credithtml']));

        $uploaded = apply_upload::execute(...array_merge(
            $this->locationargs(),
            [base64_encode($this->jpeg([30, 30, 200]))]
        ));
        $this->assertSame(file_replacer::SOURCE_UPLOAD, $uploaded['history'][0]['source']);
        $this->assertSame('', $uploaded['credithtml']);
    }

    /**
     * The browser poll and the poll task apply a completed search job with the same source and credit.
     */
    public function test_both_poll_paths_record_a_searched_image_alike(): void {
        global $DB;
        $this->use_job_service(new job_status(
            jobid: 'remote-select',
            type: 'search_image',
            status: job_status::STATUS_COMPLETED,
            progress: 100,
            createdat: time(),
            result: $this->searched_result(),
        ));
        $sink = $this->redirectEvents();

        // Browser poll, as get_location_status runs it.
        $bybrowser = $this->location;
        image_job_repository::create_job($bybrowser, 'remote-select', (int) $this->teacher->id);
        client_poll::poll_once('remote-select', content_target::from_location($bybrowser), (int) $this->teacher->id);

        // Poll task, queued with the generic source.
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => '<p><img src="@@PLUGINFILE@@/photo.jpg" alt=""></p>',
            'contentformat' => FORMAT_HTML,
        ]);
        $file = get_file_storage()->create_file_from_string(
            ['contextid' => \context_module::instance($page->cmid)->id,
            'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'photo.jpg'],
            $this->jpeg([90, 90, 90])
        );
        $bytask = location::from_stored_file($file);
        image_job_repository::create_job($bytask, 'remote-select', (int) $this->teacher->id);
        $task = new poll_image_job();
        $task->set_custom_data((object) array_merge(
            content_target::from_location($bytask)->to_poll_custom_data(),
            ['jobid' => 'remote-select', 'userid' => (int) $this->teacher->id, 'chainseq' => 0, 'source' => 'generated']
        ));
        $task->execute();

        $sources = [];
        foreach ($sink->get_events() as $event) {
            if ($event instanceof \filter_dixeo_imageeditor\event\content_image_updated) {
                $sources[] = $event->other['source'];
            }
        }
        $this->assertSame([file_replacer::SOURCE_SEARCHED, file_replacer::SOURCE_SEARCHED], $sources);
        foreach ([$bybrowser, $bytask] as $location) {
            $history = file_replacer::get_history_for_location($location);
            $this->assertSame(file_replacer::SOURCE_SEARCHED, $history[0]['source']);
            $credit = \local_dixeo\repository\image\credit_repository::get_by_hash($history[0]['contenthash']);
            $this->assertNotNull($credit);
            $this->assertSame('Green leaf', $credit->title);
            $this->assertSame(0, (int) $credit->modified);
        }
        $this->assertSame(1, $DB->count_records('local_dixeo_image_credit'));
    }

    /**
     * A searched tile photo's credit appears in the course-page credit block.
     */
    public function test_tile_photo_credit_is_listed_in_the_block(): void {
        global $DB;
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $this->course->id, 'section' => 0]);
        $file = get_file_storage()->create_file_from_string(['contextid' => \context_course::instance($this->course->id)->id,
            'component' => 'format_tiles', 'filearea' => 'tilephoto', 'itemid' => $sectionid, 'filepath' => '/tilephoto/',
            'filename' => 'tile.jpg'], $this->jpeg([1, 1, 1]));
        $location = location::from_stored_file($file);

        registry::apply(
            content_target::from_location($location),
            $this->searched_result(),
            (int) $this->teacher->id,
            file_replacer::SOURCE_SEARCHED,
            (object) ['origin' => image_job_repository::ORIGIN_MODAL]
        );

        \local_dixeo\repository\image\credit_repository::reset_caches();
        $rows = \local_dixeo\repository\image\credit_repository::list_structure_credits((int) $this->course->id);
        $this->assertCount(1, $rows);
        $this->assertSame('Green leaf', $rows[0]->title);
    }

    /**
     * The privacy metadata names the search term.
     */
    public function test_privacy_metadata_names_the_search_term(): void {
        $items = \filter_dixeo_imageeditor\privacy\provider::get_metadata(
            new \core_privacy\local\metadata\collection('filter_dixeo_imageeditor')
        )->get_collection();
        $fields = [];
        foreach ($items as $item) {
            if ($item->get_name() === 'local_dixeo') {
                $fields = $item->get_privacy_fields();
            }
        }
        $this->assertSame('privacy:metadata:image_job:searchterm', $fields['searchterm'] ?? null);
    }

    /**
     * Location arguments of the externals.
     *
     * @return array
     */
    private function locationargs(): array {
        return [
            $this->location->contextid,
            $this->location->component,
            $this->location->filearea,
            $this->location->itemid,
            $this->location->filepath,
            $this->location->filename,
            (int) $this->course->id,
        ];
    }

    /**
     * Start a search.
     *
     * @param string $query Term.
     * @param string|null $requestid Client id of the submission, a new one when null.
     * @return array
     */
    private function start(string $query, ?string $requestid = null): array {
        return start_search::execute(...array_merge($this->locationargs(), [$query, $requestid ?? \core\uuid::generate()]));
    }

    /**
     * Register a completed browse search of a user in the course.
     *
     * @param int $userid User id.
     * @return string Job id.
     */
    private function browse_job(int $userid): string {
        $jobid = 'browse-' . random_string(8);
        (new job_repository())->register(
            $jobid,
            (int) $this->course->id,
            $userid,
            'phpunit',
            'image_search_browse',
            'filter_dixeo_imageeditor'
        );
        return $jobid;
    }

    /**
     * Use a job service that records posts and answers a completed browse search, or the given status.
     *
     * @param job_status|null $status Status returned for every job; null for a completed browse search.
     * @return void
     */
    private function use_job_service(?job_status $status = null): void {
        $jobs = $this->getMockBuilder(job_service::class)
            ->setConstructorArgs([$this->createMock(\local_dixeo\api\client::class)])
            ->onlyMethods(['submit_job', 'get_job_status'])
            ->getMock();
        $jobs->method('submit_job')->willReturnCallback(function (string $endpoint, array $payload): operation_result {
            $this->posted[] = [$endpoint, $payload];
            return operation_result::pending('remote-' . count($this->posted), 'pending', 0);
        });
        $jobs->method('get_job_status')->willReturn($status ?? new job_status(
            jobid: 'x',
            type: 'search_image',
            status: job_status::STATUS_COMPLETED,
            progress: 100,
            createdat: time(),
            result: ['source' => 'browse', 'results' => [[
                'index' => 0,
                'thumbnail_base64' => base64_encode($this->jpeg([40, 160, 60], 32, 24)),
                'width' => 800,
                'height' => 600,
                'attribution' => $this->attribution(),
            ]]],
        ));
        service_factory::set_test_job_service($jobs);
    }

    /**
     * Completed select job result.
     *
     * @return array
     */
    private function searched_result(): array {
        return [
            'source' => 'searched',
            'image_base64' => base64_encode($this->jpeg([40, 160, 60], 400, 300)),
            'format' => 'jpeg',
            'alt' => 'Green leaf',
            'attribution' => $this->attribution(),
        ];
    }

    /**
     * API attribution.
     *
     * @return array
     */
    private function attribution(): array {
        return [
            'title' => 'Green leaf', 'creator' => 'Jane Doe', 'license' => 'by', 'license_version' => '4.0',
            'license_url' => 'https://creativecommons.org/licenses/by/4.0/', 'source_url' => 'https://example.org/leaf',
            'provider' => 'openverse', 'source' => 'flickr',
        ];
    }

    /**
     * Teacher with the editor capability who accepted the terms.
     *
     * @param \stdClass $course Course.
     * @return \stdClass
     */
    private function teacher(\stdClass $course): \stdClass {
        $user = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->get_plugin_generator('local_dixeo')->create_terms_acceptance(['userid' => $user->id]);
        return $user;
    }

    /**
     * Assert the call is refused.
     *
     * @param callable $call Call.
     * @return void
     */
    private function assert_refused(callable $call): void {
        try {
            $call();
            $this->fail('The call must be refused');
        } catch (\moodle_exception $e) {
            $this->assertNotEmpty($e->errorcode);
        }
    }

    /**
     * JPEG of one colour.
     *
     * @param int[] $rgb Colour.
     * @param int $width Width.
     * @param int $height Height.
     * @return string
     */
    private function jpeg(array $rgb, int $width = 40, int $height = 30): string {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
        ob_start();
        imagejpeg($image);
        return (string) ob_get_clean();
    }
}
