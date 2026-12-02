<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_intellistream;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\refusal_span::class)]
#[CoversClass(\local_intellistream\observer::class)]
/**
 * Tests for the record of time spans in which live capture was refused.
 *
 * A refused live record is never sent again, so the time it was refused is the only
 * thing that says what to recover. It must cost nothing per record, write at most once
 * per THROTTLE_SEC on a site, merge into one span per outage, and record nothing for
 * refusals that are not live capture or not a loss (unpaired).
 *
 * @package    local_intellistream
 * @category   test
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\refusal_span
 * @covers     \local_intellistream\observer
 */
final class refusal_span_test extends \advanced_testcase {
    /**
     * Pair the site and start with no spans.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('siteid', 'phpunit-refusal-site', 'local_intellistream');
        refusal_span::reset_process_state();
        \cache::make('local_intellistream', refusal_span::CACHE)->purge();
    }

    /**
     * Put the buffer's process handle back.
     */
    protected function tearDown(): void {
        $this->set_handle(null);
        refusal_span::reset_process_state();
        parent::tearDown();
    }

    /**
     * Set buffer's private process handle (false = opening failed for this process).
     *
     * @param mixed $value
     * @return void
     */
    private function set_handle($value): void {
        $prop = new \ReflectionProperty(buffer::class, 'handle');
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $prop->setValue(null, $value);
    }

    /**
     * Forget when this process last went past the cached check, as a new process would.
     *
     * @return void
     */
    private function new_attempt_window(): void {
        $prop = new \ReflectionProperty(refusal_span::class, 'lastattempt');
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $prop->setValue(null, 0);
    }

    /**
     * A refusal of kind $reason, as the buffer leaves it, then a note.
     *
     * @param string $reason
     * @param int $source
     * @return void
     */
    private function refuse(string $reason, int $source = refusal_span::SOURCE_ACTIVITY): void {
        buffer::$lastrefusal = $reason;
        refusal_span::note($source);
    }

    /**
     * The table exists after install and the version gate is open.
     */
    public function test_active_after_install(): void {
        global $DB;
        $this->assertTrue(refusal_span::active());
        $this->assertTrue($DB->get_manager()->table_exists(refusal_span::TABLE));
    }

    /**
     * Many refusals in one process write one span; another write within the throttle
     * changes nothing; after it the same span is extended.
     */
    public function test_one_write_per_throttle_window(): void {
        global $DB;
        for ($i = 0; $i < 1000; $i++) {
            $this->refuse('cap');
        }
        refusal_span::flush();
        $this->assertSame(1, $DB->count_records(refusal_span::TABLE));
        $row = $DB->get_record(refusal_span::TABLE, []);
        $this->assertSame(1, (int)$row->reasons);
        $this->assertSame(refusal_span::SOURCE_ACTIVITY, (int)$row->sources);

        $this->refuse('writefail', refusal_span::SOURCE_DWELL);
        refusal_span::flush();
        $this->assertSame(
            (int)$row->timemodified,
            (int)$DB->get_field(refusal_span::TABLE, 'timemodified', ['id' => $row->id]),
            'throttled: not written'
        );

        // A cache miss (store restarted) with a recent write in the table: still throttled.
        \cache::make('local_intellistream', refusal_span::CACHE)->purge();
        $this->new_attempt_window();
        refusal_span::flush();
        $this->assertSame(
            (int)$row->timemodified,
            (int)$DB->get_field(refusal_span::TABLE, 'timemodified', ['id' => $row->id]),
            'cache miss: answered from the table, not written'
        );
        $this->assertSame(
            (int)$row->timemodified,
            (int)\cache::make('local_intellistream', refusal_span::CACHE)->get(refusal_span::CACHE_KEY)
        );

        // The throttle window passes: the last write is older, and the cache has expired.
        $DB->set_field(refusal_span::TABLE, 'timemodified', time() - refusal_span::THROTTLE_SEC - 1, ['id' => $row->id]);
        \cache::make('local_intellistream', refusal_span::CACHE)->purge();
        $this->new_attempt_window();
        refusal_span::flush();
        $this->assertSame(1, $DB->count_records(refusal_span::TABLE), 'extended, not a second span');
        $after = $DB->get_record(refusal_span::TABLE, ['id' => $row->id]);
        $this->assertSame(1 | 2, (int)$after->reasons);
        $this->assertSame(refusal_span::SOURCE_ACTIVITY | refusal_span::SOURCE_DWELL, (int)$after->sources);
    }

    /**
     * With no cached time (a cache store that fails), one process still goes past the
     * cached check at most once per THROTTLE_SEC: a cron process refused once per record
     * does not take the lock and read the table each time.
     */
    public function test_one_attempt_per_process_window_without_cache(): void {
        global $DB;
        $this->refuse('cap');   // First attempt: writes the span.
        $this->assertSame(1, $DB->count_records(refusal_span::TABLE));
        $DB->set_field(refusal_span::TABLE, 'timemodified', time() - refusal_span::THROTTLE_SEC - 1, []);
        \cache::make('local_intellistream', refusal_span::CACHE)->purge();
        $before = (int)$DB->get_field(refusal_span::TABLE, 'timemodified', []);
        $this->refuse('writefail');
        refusal_span::flush();
        $this->assertSame(
            $before,
            (int)$DB->get_field(refusal_span::TABLE, 'timemodified', []),
            'the same process does not try again within the window'
        );
        $this->new_attempt_window();
        refusal_span::flush();
        $this->assertGreaterThan(
            $before,
            (int)$DB->get_field(refusal_span::TABLE, 'timemodified', []),
            'after the window it writes what it kept'
        );
    }

    /**
     * A refusal long after the last span starts a new one.
     */
    public function test_a_later_outage_is_a_new_span(): void {
        global $DB;
        $old = time() - 3 * refusal_span::MERGE_SEC;
        $DB->insert_record(refusal_span::TABLE, (object)['timestart' => $old - 600, 'timeend' => $old, 'reasons' => 1,
            'sources' => 1, 'timemodified' => $old]);
        $this->refuse('openfail');
        refusal_span::flush();
        $this->assertSame(2, $DB->count_records(refusal_span::TABLE));
        $spans = refusal_span::recent();
        $this->assertCount(2, $spans);
        $this->assertSame(4, $spans[1]['reasons']);
    }

    /**
     * An unpaired site refuses by design: nothing is recorded.
     */
    public function test_unpaired_is_not_recorded(): void {
        global $DB;
        $this->refuse('unpaired');
        refusal_span::flush();
        $this->assertSame(0, $DB->count_records(refusal_span::TABLE));
    }

    /**
     * A record refused because the site is unpaired, through append_record() as the
     * time-on-page endpoint calls it, is not recorded either.
     */
    public function test_unpaired_through_append_record_is_not_recorded(): void {
        global $DB;
        buffer::$lastrefusal = 'cap';   // A stale reason from an earlier refusal.
        set_config('siteid', '', 'local_intellistream');
        $this->assertFalse(buffer::append_record(['id' => 'x', 'record_type' => 'page_dwell'], $reason));
        $this->assertSame(buffer::REFUSED_TRANSIENT, $reason);
        refusal_span::note(refusal_span::SOURCE_DWELL);
        refusal_span::flush();
        $this->assertSame(0, $DB->count_records(refusal_span::TABLE));
    }

    /**
     * Before the upgrade that adds the table has run, nothing is read or written.
     */
    public function test_nothing_before_the_upgrade(): void {
        global $DB;
        set_config('version', refusal_span::SINCE_VERSION - 1, 'local_intellistream');
        $this->assertFalse(refusal_span::active());
        $this->refuse('cap');
        refusal_span::flush();
        $this->assertSame([], refusal_span::recent());
        set_config('version', refusal_span::SINCE_VERSION, 'local_intellistream');
        $this->assertSame(0, $DB->count_records(refusal_span::TABLE));
    }

    /**
     * Rows from two nodes for one outage show as one span; only the newest KEEP rows stay.
     */
    public function test_recent_merges_and_old_rows_are_pruned(): void {
        global $DB;
        $t = time() - 86400;
        $DB->insert_record(refusal_span::TABLE, (object)['timestart' => $t, 'timeend' => $t + 600, 'reasons' => 1,
            'sources' => 1, 'timemodified' => $t]);
        $DB->insert_record(refusal_span::TABLE, (object)['timestart' => $t + 300, 'timeend' => $t + 1200, 'reasons' => 2,
            'sources' => 2, 'timemodified' => $t]);
        $spans = refusal_span::recent();
        $this->assertCount(1, $spans);
        $this->assertSame(['timestart' => $t, 'timeend' => $t + 1200, 'reasons' => 3, 'sources' => 3], $spans[0]);

        for ($i = 0; $i < refusal_span::KEEP + 5; $i++) {
            $at = $t - ($i + 10) * 10000;
            $DB->insert_record(refusal_span::TABLE, (object)['timestart' => $at, 'timeend' => $at, 'reasons' => 1,
                'sources' => 1, 'timemodified' => $at]);
        }
        $this->refuse('cap');
        refusal_span::flush();
        $this->assertSame(refusal_span::KEEP, $DB->count_records(refusal_span::TABLE));
        $this->assertTrue($DB->record_exists_select(refusal_span::TABLE, 'timeend >= ?', [time() - 60]), 'the new span is kept');
    }

    /**
     * A live event the buffer refuses is recorded by the observer; an entity record the
     * buffer refuses is not live capture and is not.
     */
    public function test_observer_records_a_refused_event_and_entities_do_not(): void {
        global $DB;
        // On PostgreSQL each test runs in a transaction, and Moodle calls an observer that
        // is not internal only when the transaction commits: without this, it never runs.
        $this->preventResetByRollback();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        set_config('enabled', 1, 'local_intellistream');
        $this->setUser($user);
        $this->set_handle(false);   // Opening a buffer file failed for this process.
        buffer::$lastrefusal = 'openfail';
        $DB->delete_records(refusal_span::TABLE);
        \cache::make('local_intellistream', refusal_span::CACHE)->purge();
        refusal_span::reset_process_state();

        $this->assertFalse(buffer::append_record(['id' => 'x', 'site_id' => config::site_id(), 'record_type' => 'entity_probe']));
        refusal_span::flush();
        $this->assertSame(0, $DB->count_records(refusal_span::TABLE), 'an entity refusal records nothing');

        \core\event\course_viewed::create(['context' => \context_course::instance($course->id)])->trigger();
        $this->assertSame(1, $DB->count_records(refusal_span::TABLE), 'the refused event is recorded');
        $this->assertSame(4, (int)$DB->get_field(refusal_span::TABLE, 'reasons', []));
    }
}
