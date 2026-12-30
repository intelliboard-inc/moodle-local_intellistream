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

#[CoversClass(\local_intellistream\sweep::class)]
/**
 * Tests the verification sweep's floor share while the buffer is over half its cap.
 *
 * At or under half the cap the sweep runs as before. Between half and three quarters it
 * reads sweep::FLOOR_WINDOWS windows a run, given to the entities served least recently.
 * Over three quarters, or with setting `sweepfloor` off over half, it adds nothing.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\sweep
 * @covers     \local_intellistream\exporter::sweep_admission
 */
final class sweep_floor_test extends \advanced_testcase {
    /** @var string Buffer directory. */
    private $dir;

    /** @var string[] Sparse files this test made. */
    private $made = [];

    /**
     * Pair the site, cap the buffer at 1 GB and let the sweep run.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        buffer::flush();
        set_config('siteid', 'phpunit-floor-site', 'local_intellistream');
        set_config('endpoint', 'https://127.0.0.1:9', 'local_intellistream');
        set_config('bucket', 'phpunit-bucket', 'local_intellistream');
        set_config('accesskey', 'phpunit-access', 'local_intellistream');
        set_config('secretkey', 'phpunit-secret', 'local_intellistream');
        set_config('maxbuffergb', 1, 'local_intellistream');
        set_config('backfillgate', 0, 'local_intellistream');   // No new-install hold on the sweep.
        exporter::reset_registry_cache();
        $this->dir = config::buffer_dir();
        $this->assertNotFalse(make_writable_directory($this->dir));
        foreach (glob($this->dir . '/events-*.jsonl*') as $path) {
            unlink($path);
        }
    }

    /**
     * Remove the sparse files and release the buffer handle.
     */
    protected function tearDown(): void {
        buffer::flush();
        foreach ($this->made as $path) {
            @unlink($path);
        }
        foreach (glob($this->dir . '/events-*.jsonl*') as $path) {
            @unlink($path);
        }
        exporter::reset_registry_cache();
        parent::tearDown();
    }

    /**
     * A sparse buffer file of the given size, counted by the cap without being written.
     *
     * @param int $mb Size in MB.
     * @param string $suffix '.jsonl.closed' or '.jsonl.closed.parked'.
     */
    private function backlog(int $mb, string $suffix = '.jsonl.closed'): void {
        $path = $this->dir . '/events-1-' . count($this->made) . '-phpunit-h' . buffer::host_id() . $suffix;
        $fh = fopen($path, 'c');
        ftruncate($fh, $mb * 1024 * 1024);
        fclose($fh);
        $this->made[] = $path;
        buffer::measure($this->dir);
    }

    /**
     * One sweep run, its output captured.
     *
     * @return array{0:array, 1:string} [summary, output]
     */
    private function run_sweep(): array {
        ob_start();
        try {
            $summary = sweep::run();
        } finally {
            buffer::flush();
            $out = (string)ob_get_clean();
        }
        return [$summary, $out];
    }

    /**
     * Entities the floor served, from the state table.
     *
     * @return string[]
     */
    private function served(): array {
        global $DB;
        return array_values($DB->get_fieldset_select(sweep::TABLE, 'entity', 'floorservedat > 0'));
    }

    /**
     * Under half the cap the sweep runs more than the floor share and reports ok.
     */
    public function test_under_half_runs_as_before(): void {
        $this->backlog(100);
        [$summary] = $this->run_sweep();
        $this->assertSame('ok', $summary['status']);
        $this->assertGreaterThan(sweep::FLOOR_WINDOWS, $summary['windows']);
        $this->assertSame([], $this->served(), 'the floor is not used under half');
    }

    /**
     * Between half and three quarters the sweep reads exactly the floor share.
     */
    public function test_floor_band_reads_the_floor_share(): void {
        $this->backlog(600);
        [$summary, $out] = $this->run_sweep();
        $this->assertSame('backpressure_floor', $summary['status']);
        $this->assertSame(sweep::FLOOR_WINDOWS, $summary['windows']);
        $this->assertCount(sweep::FLOOR_WINDOWS, $this->served());
        $this->assertStringContainsString('floor share: ' . sweep::FLOOR_WINDOWS . ' window(s)', $out);
    }

    /**
     * Over three quarters the sweep adds nothing.
     */
    public function test_over_three_quarters_stops(): void {
        $this->backlog(800);
        [$summary, $out] = $this->run_sweep();
        $this->assertSame('backpressure', $summary['status']);
        $this->assertSame(0, $summary['windows']);
        $this->assertStringContainsString('the buffer is over half its cap; the ship_events task sends it', $out);
    }

    /**
     * With the floor switched off the sweep stops over half, as before the floor existed.
     */
    public function test_floor_switched_off_stops_over_half(): void {
        set_config('sweepfloor', 0, 'local_intellistream');
        $this->backlog(600);
        [$summary] = $this->run_sweep();
        $this->assertSame('backpressure', $summary['status']);
        $this->assertSame(0, $summary['windows']);
        $this->assertSame([], $this->served());
    }

    /**
     * Files that do not ship (parked) still count: a buffer full of them is never full admission.
     */
    public function test_parked_bytes_count_against_the_sweep(): void {
        $this->backlog(550, '.jsonl.closed' . buffer::PARKED_SUFFIX);
        [$summary] = $this->run_sweep();
        $this->assertSame('backpressure_floor', $summary['status']);
        $this->assertSame(sweep::FLOOR_WINDOWS, $summary['windows']);

        $this->backlog(250, '.jsonl.closed' . buffer::PARKED_SUFFIX);   // 800 MB parked: over three quarters.
        [$summary] = $this->run_sweep();
        $this->assertSame('backpressure', $summary['status']);
        $this->assertSame(0, $summary['windows']);
    }

    /**
     * The floor share goes to the entities served least recently, so runs take turns.
     */
    public function test_floor_share_rotates(): void {
        $this->backlog(600);
        $this->run_sweep();
        $first = $this->served();
        $this->assertCount(sweep::FLOOR_WINDOWS, $first);

        $this->run_sweep();
        $second = array_diff($this->served(), $first);
        $this->assertCount(sweep::FLOOR_WINDOWS, $second, 'the second run served two other entities');
    }

    /**
     * An entity with no window size known yet is admitted only with an eighth of the cap free.
     */
    public function test_unknown_window_size_needs_an_eighth_free(): void {
        $this->backlog(700);   // 68 MB under the ceiling: less than an eighth (128 MB).
        [$summary] = $this->run_sweep();
        $this->assertSame('backpressure_floor', $summary['status']);
        $this->assertSame(0, $summary['windows']);
    }

    /**
     * A window of known size is admitted when it fits under the ceiling, refused when not.
     */
    public function test_known_window_size_must_fit(): void {
        global $DB;
        $this->backlog(100);
        $this->run_sweep();   // Creates the state rows at full admission.
        $DB->set_field_select(sweep::TABLE, 'lastwindowbytes', 1000, 'id > 0');
        $DB->set_field_select(sweep::TABLE, 'floorservedat', 0, 'id > 0');

        $this->backlog(600);   // 700 MB in all: 68 MB of room.
        [$summary] = $this->run_sweep();
        $this->assertSame(sweep::FLOOR_WINDOWS, $summary['windows'], 'small windows fit');

        $DB->set_field_select(sweep::TABLE, 'lastwindowbytes', 100 * 1024 * 1024, 'id > 0');
        [$summary] = $this->run_sweep();
        $this->assertSame(0, $summary['windows'], 'a 100 MB window does not fit in 68 MB');
    }

    /**
     * A floor window that fails is not counted as served, so it keeps its place in the order.
     */
    public function test_failed_floor_window_is_not_served(): void {
        global $DB;
        // Every window fails: the passes begin with the delivery check on, and their
        // buffer files cannot be noted for it.
        $dbman = $DB->get_manager();
        $dbman->drop_table(new \xmldb_table(delivery_proof::TABLE));
        try {
            $this->backlog(600);   // The floor band.
            [$summary, $out] = $this->run_sweep();
        } finally {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/../db/install.xml', delivery_proof::TABLE);
        }
        $this->assertSame('backpressure_floor', $summary['status']);
        $this->assertStringContainsString('verification sweep failed', $out);
        $this->assertGreaterThan(0, $DB->count_records_select(sweep::TABLE, 'failures > 0'));
        $this->assertSame([], $this->served(), 'a failed window is not served');
    }

    /**
     * A window that ends in an error is not counted as a floor window: the share goes to
     * entities that can run.
     */
    public function test_error_window_does_not_use_the_floor_share(): void {
        global $DB;
        $registry = exporter::registry_with_overrides();
        $runnable = ['course', 'course_categories'];
        foreach ($registry as $entity => $def) {
            if (!in_array($entity, $runnable, true)) {
                $registry[$entity]['columns'] = 'phpunit_no_such_column';   // The window returns 'error'.
            }
        }
        $cache = new \ReflectionProperty(exporter::class, 'registrycache');
        if (PHP_VERSION_ID < 80100) {
            $cache->setAccessible(true);
        }
        $cache->setValue(null, $registry);

        $this->backlog(600);   // The floor band.
        [$summary, $out] = $this->run_sweep();
        $this->assertSame('backpressure_floor', $summary['status']);
        $this->assertStringContainsString('verification sweep failed', $out);
        $served = $this->served();
        sort($served);
        $this->assertSame($runnable, $served, 'only the entities that ran are served');
        $this->assertSame(0, $DB->count_records_select(sweep::TABLE, 'floorservedat > 0 AND failures > 0'));
    }

    /**
     * A window records how many bytes it wrote, for the fit check.
     */
    public function test_window_records_its_size(): void {
        global $DB;
        $this->getDataGenerator()->create_course();
        $this->backlog(100);
        $this->run_sweep();
        $this->assertGreaterThan(0, (int)$DB->get_field_sql(
            'SELECT MAX(lastwindowbytes) FROM {' . sweep::TABLE . '}'
        ));
    }
}
