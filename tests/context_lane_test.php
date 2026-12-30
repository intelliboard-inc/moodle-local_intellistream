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

namespace local_intellistream;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\exporter::class)]
/**
 * Tests for the incremental lane of the `context` table, which has no change time.
 *
 * A role assignment is resolved to its course through its context. The lane sends new
 * contexts by id, so that a new course's roles do not wait for the daily verification.
 *
 * @package    local_intellistream
 * @category   test
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\exporter::export_incremental
 * @covers     \local_intellistream\exporter::export_new_ids
 */
final class context_lane_test extends \advanced_testcase {
    /**
     * Pair the site with a destination, and release the new-install hold, so the
     * lane runs.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        buffer::flush();
        set_config('siteid', 'phpunit-context-site', 'local_intellistream');
        set_config('endpoint', 'https://s3.example.com', 'local_intellistream');
        set_config('bucket', 'phpunit-bucket', 'local_intellistream');
        set_config('accesskey', 'phpunit-access', 'local_intellistream');
        set_config('secretkey', 'phpunit-secret', 'local_intellistream');
        set_config('backfillgate', 0, 'local_intellistream');
    }

    /**
     * Release this process's buffer handle, whatever a test left open.
     */
    protected function tearDown(): void {
        buffer::flush();
        $this->end_cap_cooldown();
        parent::tearDown();
    }

    /**
     * Let the buffer measure itself again now, not after the pause that follows a refusal.
     */
    private function end_cap_cooldown(): void {
        $property = new \ReflectionProperty(buffer::class, 'capretryat');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, 0);
    }

    /**
     * Run the incremental lane once.
     *
     * The buffer files are consumed, so each run is counted on its own.
     *
     * @return array Entity => ids of the rows it buffered, in buffer order.
     */
    private function run_lane(): array {
        ob_start();
        try {
            exporter::export_incremental();
        } finally {
            buffer::flush();
            ob_end_clean();
        }
        return $this->drain();
    }

    /**
     * The rows buffered since the last call, consuming the files.
     *
     * @return array Entity => ids, in buffer order.
     */
    private function drain(): array {
        $ids = ['context' => [], 'role_assignments' => []];
        $paths = glob(config::buffer_dir() . '/events-*.jsonl*');
        sort($paths);
        foreach ($paths as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $rec = json_decode($line, true);
                if (is_array($rec) && ($rec['record_type'] ?? '') === 'entity_snapshot') {
                    $ids[$rec['entity']][] = (int)$rec['entity_data']['id'];
                }
            }
            unlink($path);
        }
        return $ids;
    }

    /**
     * Run the lane until it has nothing more to send for the contexts that exist now.
     */
    private function settle(): void {
        $this->run_lane();
        $this->run_lane();
        $this->assertSame([], $this->run_lane()['context'], 'an idle run sends no context');
    }

    /**
     * The lane's stored position for `context`.
     *
     * @return int|null
     */
    private function position(): ?int {
        $state = json_decode((string)get_config('local_intellistream', exporter::CDC_STATE_KEY), true);
        return $state['idwm']['context'] ?? null;
    }

    /**
     * Highest context id now.
     *
     * @return int
     */
    private function max_id(): int {
        global $DB;
        return (int)$DB->get_field_sql('SELECT MAX(id) FROM {context}');
    }

    /**
     * Add module contexts of modules that do not exist.
     *
     * @param int $count
     * @return int[] Their ids.
     */
    private function add_contexts(int $count): array {
        global $DB;
        $before = $this->max_id();
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['contextlevel' => CONTEXT_MODULE, 'instanceid' => 5000000 + $before + $i, 'path' => null, 'depth' => 0];
        }
        $DB->insert_records('context', $rows);
        return array_map('intval', $DB->get_fieldset_select('context', 'id', 'id > ? ORDER BY id', [$before]));
    }

    /**
     * A new course, category and activity are sent in the next run, with the course's
     * role assignments, once more in the run after, and then no more.
     */
    public function test_new_contexts_are_sent_with_their_role_assignments(): void {
        global $DB;
        $this->settle();

        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $course = $generator->create_course(['category' => $category->id]);
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');
        $page = $generator->create_module('page', ['course' => $course->id]);
        $coursecontext = \context_course::instance($course->id)->id;
        $expected = [
            \context_coursecat::instance($category->id)->id,
            $coursecontext,
            \context_module::instance($page->cmid)->id,
        ];

        $sent = $this->run_lane();
        foreach ($expected as $id) {
            $this->assertContains((int)$id, $sent['context']);
        }
        $roles = $DB->get_fieldset_select('role_assignments', 'id', 'contextid = ?', [$coursecontext]);
        $this->assertCount(2, $roles);
        foreach ($roles as $id) {
            $this->assertContains((int)$id, $sent['role_assignments']);
        }

        // User contexts are left to the verification sweep.
        $this->assertNotContains((int)\context_user::instance($teacher->id)->id, $sent['context']);
        $this->assertNotContains((int)\context_user::instance($student->id)->id, $sent['context']);

        $this->assertSame($sent['context'], $this->run_lane()['context'], 'sent again once');
        $this->assertSame([], $this->run_lane()['context'], 'and then no more');
        $this->assertSame($this->max_id(), $this->position());
    }

    /**
     * A context whose transaction commits after a run read past its id is sent by the
     * next run.
     */
    public function test_a_late_commit_is_sent(): void {
        global $DB;
        $this->settle();
        [$first, $late, $last] = $this->add_contexts(3);
        $row = $DB->get_record('context', ['id' => $late]);
        $DB->delete_records('context', ['id' => $late]);

        $this->assertSame([$first, $last], $this->run_lane()['context']);
        $DB->insert_record_raw('context', $row, false, false, true);
        $this->assertContains($late, $this->run_lane()['context']);
    }

    /**
     * The newest contexts deleted: nothing is sent again, and the next one is sent.
     */
    public function test_deleted_newest_contexts_do_not_restart_the_lane(): void {
        global $DB;
        $added = $this->add_contexts(3);
        $this->settle();
        $DB->delete_records_list('context', 'id', array_slice($added, 1));

        $this->assertSame([], $this->run_lane()['context']);
        $this->assertSame($added[0], $this->position());
        $new = $this->add_contexts(1);
        $this->assertSame($new, $this->run_lane()['context']);
    }

    /**
     * An upgraded site starts a bounded number of ids below the newest, also when the
     * historical backfill left an old position; a recent position is used as it is.
     */
    public function test_first_run_starts_a_bounded_distance_back(): void {
        global $DB;
        $old = $this->add_contexts(1)[0];
        $high = $old + exporter::CLOCKLESS_ID_CHUNK + 10;
        $row = ['contextlevel' => CONTEXT_MODULE, 'path' => null, 'depth' => 0];
        $DB->insert_record_raw('context', $row + ['id' => $high - 5, 'instanceid' => 9000001], false, false, true);
        $DB->insert_record_raw('context', $row + ['id' => $high, 'instanceid' => 9000002], false, false, true);

        $this->assertSame([$high - 5, $high], $this->run_lane()['context'], 'no backfill position');

        unset_config(exporter::CDC_STATE_KEY, 'local_intellistream');
        set_config('backfill_wm_context', $old - 1, 'local_intellistream');
        $this->assertSame([$high - 5, $high], $this->run_lane()['context'], 'an old position');

        unset_config(exporter::CDC_STATE_KEY, 'local_intellistream');
        set_config('backfill_wm_context', $high - 5, 'local_intellistream');
        $this->assertSame([$high], $this->run_lane()['context'], 'a recent position');
    }

    /**
     * A new install: nothing is sent while the historical backfill holds the entity, and
     * after it only what the backfill did not send.
     */
    public function test_new_install_starts_where_the_backfill_ended(): void {
        set_config('enabled', 1, 'local_intellistream');
        set_config('backfillgate', 1, 'local_intellistream');
        backfill::arm_gate();
        $before = $this->add_contexts(2);
        $this->assertSame([], $this->run_lane()['context']);
        $this->assertNull($this->position());

        ob_start();
        backfill::run(['context'], 60);
        ob_end_clean();
        $sent = $this->drain()['context'];
        $this->assertContains($before[1], $sent, 'the backfill sends the whole table');

        $new = $this->add_contexts(2);
        $this->assertSame($new, $this->run_lane()['context']);
    }

    /**
     * A buffer that fills part-way: the run stops there, and the next one goes on from
     * the last id sent.
     */
    public function test_buffer_refusal_is_resumed(): void {
        set_config('maxbuffergb', 1, 'local_intellistream');
        set_config('rotatesizemb', 1, 'local_intellistream');
        $this->settle();
        $start = $this->position();
        $added = $this->add_contexts(5000);

        // A sparse file, half a megabyte under the cap: the first 1 MB file is opened and
        // the second is refused.
        $dir = config::buffer_dir();
        $big = $dir . '/events-1-1-phpunit-h' . buffer::host_id() . '.jsonl.closed';
        $fh = fopen($big, 'c');
        ftruncate($fh, 1024 * 1024 * 1024 - 512 * 1024);
        fclose($fh);
        buffer::measure($dir);
        ob_start();
        try {
            exporter::export_incremental();
        } finally {
            unlink($big);
            buffer::flush();
            $this->end_cap_cooldown();
            ob_end_clean();
        }
        $first = $this->drain()['context'];
        $this->assertNotEmpty($first);
        $this->assertLessThan(count($added), count($first), 'the buffer filled part-way');
        $this->assertSame($start, $this->position(), 'held at the highest id the run before saw');

        buffer::measure($dir);
        $second = $this->run_lane()['context'];
        $this->assertSame($added, $second);
        $this->assertSame($added[4999], $this->position());
        $this->assertSame([], $this->run_lane()['context']);
    }

    /**
     * With no time to page, each run sends one page and the next goes on after it.
     */
    public function test_pages_continue_in_the_next_run(): void {
        set_config('pagerowsmax', exporter::PAGE_ROWS_MIN, 'local_intellistream');
        $this->settle();
        set_config('pagebudgetsec', 0, 'local_intellistream');
        $added = $this->add_contexts(2 * exporter::PAGE_ROWS_MIN + 50);

        $pages = array_chunk($added, exporter::PAGE_ROWS_MIN);
        // The first run may not move past ids nothing had seen before it.
        $this->assertSame($pages[0], $this->run_lane()['context']);
        $this->assertSame($pages[0], $this->run_lane()['context']);
        $this->assertSame($pages[1], $this->run_lane()['context']);
        $this->assertSame($pages[2], $this->run_lane()['context']);
        $this->assertSame([], $this->run_lane()['context']);
    }

    /**
     * A new site id leaves the position where it is, as for every entity of the lane: the
     * verification sweep sends the whole table to the new site.
     */
    public function test_site_id_change_keeps_the_position(): void {
        $this->settle();
        $position = $this->position();
        $this->assertSame($this->max_id(), $position);
        set_config('siteid', 'phpunit-other-site', 'local_intellistream');
        $this->assertSame([], $this->run_lane()['context']);
        $this->assertSame($position, $this->position());
    }
}
