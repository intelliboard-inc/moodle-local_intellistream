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

#[CoversClass(\local_intellistream\shipper::class)]
#[CoversClass(\local_intellistream\sweep::class)]
#[CoversClass(\local_intellistream\external\get_status::class)]
/**
 * Tests for a site that runs the plugin's tasks rarely.
 *
 * The ship task must know from its own schedule (or the measured gap) that it runs
 * rarely, without a database read; the sweep budget grows with a rare refresh schedule
 * and stays exactly as before on the default one.
 *
 * @package    local_intellistream
 * @category   test
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\shipper
 * @covers     \local_intellistream\sweep
 * @covers     \local_intellistream\external\get_status
 */
final class rare_schedule_test extends \advanced_testcase {
    /** @var string Buffer directory. */
    private $dir;

    /**
     * Pair the site and create the buffer directory.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('siteid', 'phpunit-rare-site', 'local_intellistream');
        $this->dir = config::buffer_dir();
        $this->assertNotFalse(make_writable_directory($this->dir));
    }

    /**
     * Clear the capacity file.
     */
    protected function tearDown(): void {
        @unlink($this->dir . '/' . buffer::CAPACITY_FILE);
        parent::tearDown();
    }

    /**
     * A private static method of the shipper.
     *
     * @param string $name
     * @return \ReflectionMethod
     */
    private function method(string $name): \ReflectionMethod {
        $method = new \ReflectionMethod(shipper::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method;
    }

    /**
     * The ship task with the given minute and hour fields.
     *
     * @param string $minute
     * @param string $hour
     * @return \core\task\scheduled_task
     */
    private function ship_task(string $minute, string $hour): \core\task\scheduled_task {
        $task = new \local_intellistream\task\ship_events();
        $task->set_minute($minute);
        $task->set_hour($hour);
        return $task;
    }

    /**
     * The longest gap wraps round midnight and is 0 with no starts.
     */
    public function test_longest_gap(): void {
        $this->assertSame(0, sweep::longest_gap_of([]));
        $this->assertSame(86400, sweep::longest_gap_of([3600]));
        $this->assertSame(43200, sweep::longest_gap_of([4 * 3600, 16 * 3600]));
        // Every 5 minutes, only from 01:00 to 05:55: the shortest gap is 300 s, the longest ~19 h.
        $starts = sweep::starts_of($this->ship_task('*/5', '1-5'));
        $this->assertSame(300, sweep::gap_of($starts));
        $this->assertSame(86400 - 5 * 3600 - 55 * 60 + 3600, sweep::longest_gap_of($starts));
    }

    /**
     * The default every-minute schedule is not rare; twice a day and a daytime-only one are.
     */
    public function test_rare_gap_from_the_schedule(): void {
        $gap = $this->method('rare_gap');
        $this->assertSame(60, $gap->invoke(null, $this->ship_task('*', '*'), $this->dir));
        $this->assertSame(43200, $gap->invoke(null, $this->ship_task('0', '4,16'), $this->dir));
        $this->assertGreaterThan(shipper::RUN_MAX_SECONDS, $gap->invoke(null, $this->ship_task('*/5', '1-5'), $this->dir));
        // No task (inline and CLI runs) and no measurement: unknown, so not rare.
        $this->assertSame(0, $gap->invoke(null, null, $this->dir));
    }

    /**
     * The measured gap that ended at this run counts too (cron itself running late).
     */
    public function test_rare_gap_from_the_measurement(): void {
        $gap = $this->method('rare_gap');
        $now = time();
        buffer::publish_capacity($this->dir, ['bytes' => 0], null, $now - 700, buffer::PUBLISH_RUN_START);
        buffer::publish_capacity($this->dir, ['bytes' => 0], buffer::read_capacity($this->dir), $now, buffer::PUBLISH_RUN_START);
        $this->assertSame(700, $gap->invoke(null, $this->ship_task('*', '*'), $this->dir));
        $this->assertSame(700, $gap->invoke(null, null, $this->dir));
    }

    /**
     * The waiting age is the oldest file's, leaving out files set aside as suspect.
     */
    public function test_waiting_age_skips_suspects(): void {
        $age = $this->method('waiting_age');
        $now = time();
        $inv = ['closed' => [[$now - 30000, '/x/a.jsonl.closed', 1], [$now - 100, '/x/b.jsonl.closed', 1]]];
        $this->assertEqualsWithDelta(30000, $age->invoke(null, $inv, []), 2);
        $this->assertEqualsWithDelta(100, $age->invoke(null, $inv, ['a.jsonl.closed' => 1]), 2);
        $this->assertSame(0, $age->invoke(null, $inv, ['a.jsonl.closed' => 1, 'b.jsonl.closed' => 1]));
        $this->assertSame(0, $age->invoke(null, ['closed' => []], []));
    }

    /**
     * On the default interval, and shorter, the sweep budget is exactly the unscaled one.
     */
    public function test_budget_unchanged_at_the_default_interval(): void {
        foreach ([240, 3000] as $setting) {
            set_config('sweepbudget', $setting, 'local_intellistream');
            foreach ([0.0, 600.0, 790.0] as $spent) {
                foreach ([300, 900] as $interval) {
                    $this->assertSame(
                        sweep::budget($spent, $interval),
                        sweep::budget($spent, $interval, true),
                        "setting {$setting}, spent {$spent}, interval {$interval}"
                    );
                }
            }
        }
    }

    /**
     * A rare refresh schedule gets the setting times interval / 900, capped at 1800 s for
     * the extra only, and still under its own interval less what it spent.
     */
    public function test_budget_scales_with_a_rare_interval(): void {
        set_config('sweepbudget', 240, 'local_intellistream');
        $this->assertSame([480.0, false], sweep::budget(0.0, 1800, true));
        $this->assertSame([1800.0, false], sweep::budget(0.0, 43200, true));
        $this->assertSame([1800.0, false], sweep::budget(0.0, 86400, true));
        $this->assertSame([240.0, false], sweep::budget(0.0, 43200), 'the unscaled caller (userlogins) is unchanged');
        // A setting above the cap is never cut.
        set_config('sweepbudget', 2400, 'local_intellistream');
        $this->assertSame([2400.0, false], sweep::budget(0.0, 43200, true));
        // Still under the interval less what the run already spent.
        $this->assertSame([1080.0, false], sweep::budget(600.0, 1800, true));
    }

    /**
     * The outlook warns when one gap's inflow is over a quarter of the cap, or the cap
     * is less than two gaps away; with no rate it is unknown and quiet.
     */
    public function test_schedule_outlook(): void {
        set_config('maxbuffergb', 1, 'local_intellistream');
        $cap = config::max_buffer_bytes();
        $this->assertSame(['hours_to_cap' => null, 'warning' => false], shipper::schedule_outlook(null, 43200));
        $quiet = ['rate' => 1000.0, 'bytes' => 0];
        $this->assertFalse(shipper::schedule_outlook($quiet, 60)['warning'], 'default schedule, low rate');
        $this->assertEqualsWithDelta($cap / 1000 / 3600, shipper::schedule_outlook($quiet, 60)['hours_to_cap'], 0.1);
        // 10 KB/s over 12 h is about 432 MB: over a quarter of 1 GiB.
        $this->assertTrue(shipper::schedule_outlook(['rate' => 10000.0, 'bytes' => 0], 43200)['warning']);
        // Nearly full: the cap is less than two gaps away even at a low rate.
        $this->assertTrue(shipper::schedule_outlook(['rate' => 1000.0, 'bytes' => $cap - 100000], 60)['warning']);
    }

    /**
     * get_status carries the schedule, the outlook and the refusal spans.
     */
    public function test_get_status_reports_schedule_and_spans(): void {
        global $DB;
        $DB->insert_record(refusal_span::TABLE, (object)['timestart' => 1700000000, 'timeend' => 1700000600,
            'reasons' => 1, 'sources' => 1, 'timemodified' => 1700000600]);
        $this->setAdminUser();
        $status = external\get_status::clean_returnvalue(
            external\get_status::execute_returns(),
            external\get_status::execute()
        );
        $this->assertSame(60, $status['ship_interval_sec'], 'default ship schedule: every minute');
        $this->assertGreaterThan(0, $status['refresh_interval_sec']);
        $this->assertSame(0, $status['schedule_warning']);
        $this->assertCount(1, $status['refusal_spans']);
        $this->assertSame('2023-11-14T22:13:20Z', $status['refusal_spans'][0]['start']);
        $this->assertSame(1, $status['refusal_spans'][0]['reasons']);
    }
}
