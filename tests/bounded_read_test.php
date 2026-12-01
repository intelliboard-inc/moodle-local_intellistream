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

use local_intellistream\repositories\config_repository;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\exporter::class)]
#[CoversClass(\local_intellistream\sweep::class)]
/**
 * Tests the bounded reads of tables a site administrator added.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\exporter::bounded_read_ranges
 * @covers     \local_intellistream\exporter::sweep_window
 */
final class bounded_read_test extends \advanced_testcase {
    /** Fixture table. */
    private const TABLE = 'lis_phpunit_bounded';

    /**
     * Pair the site and create the fixture table.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        buffer::flush();
        set_config('siteid', 'phpunit-bounded-site', 'local_intellistream');
        set_config('endpoint', 'https://s3.example.com', 'local_intellistream');
        set_config('bucket', 'phpunit-bucket', 'local_intellistream');
        set_config('accesskey', 'phpunit-access', 'local_intellistream');
        set_config('secretkey', 'phpunit-secret', 'local_intellistream');
        $table = new \xmldb_table(self::TABLE);
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('name', XMLDB_TYPE_CHAR, '32', null, null, null, null);
        $table->add_field('message', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $DB->get_manager()->create_temp_table($table);
        $DB->get_tables(false);
        exporter::reset_registry_cache();
    }

    /**
     * Drop the fixture and release the buffer.
     */
    protected function tearDown(): void {
        global $DB;
        buffer::flush();
        $table = new \xmldb_table(self::TABLE);
        if ($DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->drop_table($table);
        }
        exporter::reset_registry_cache();
        parent::tearDown();
    }

    /**
     * Insert rows with message sizes, ids 1..n in order.
     *
     * @param int[] $sizes Message length per row.
     */
    private function rows(array $sizes): void {
        global $DB;
        foreach ($sizes as $i => $size) {
            $DB->insert_record(self::TABLE, (object)['name' => 'r' . $i, 'message' => str_repeat('m', $size)]);
        }
    }

    /**
     * Ranges are contiguous over the window and ascending.
     *
     * @param array $ranges
     * @param int $lo
     * @param int $hi
     */
    private function assert_contiguous(array $ranges, int $lo, int $hi): void {
        $this->assertSame($lo, $ranges[0][0]);
        $this->assertSame($hi, $ranges[count($ranges) - 1][1]);
        for ($i = 1; $i < count($ranges); $i++) {
            $this->assertSame($ranges[$i - 1][1], $ranges[$i][0]);
            $this->assertLessThan($ranges[$i][1], $ranges[$i][0]);
        }
    }

    /**
     * Small rows under the budget stay one read.
     */
    public function test_small_rows_one_read(): void {
        $this->rows(array_fill(0, 250, 10));
        $ranges = exporter::bounded_read_ranges(self::TABLE, '*', 0, 1000, 100, 1000000);
        $this->assertSame([[0, 1000]], $ranges);
    }

    /**
     * Units are cut where the running total would pass the budget, on unit starts.
     */
    public function test_cut_on_unit_boundaries(): void {
        // About 99 rows of 1000 bytes in ids 1..99, 100 rows in 100..199, and so on.
        $this->rows(array_fill(0, 350, 1000));
        $ranges = exporter::bounded_read_ranges(self::TABLE, 'id, message', 0, 1000, 100, 150000);
        $this->assert_contiguous($ranges, 0, 1000);
        $this->assertGreaterThan(1, count($ranges));
        foreach (array_slice($ranges, 1) as $r) {
            $this->assertSame(0, $r[0] % 100, 'cuts are on unit starts');
        }
    }

    /**
     * A unit over the budget on its own is cut by row; a huge row is read alone.
     */
    public function test_oversize_unit_cut_by_row(): void {
        $sizes = array_fill(0, 120, 10);
        $sizes[49] = 500000;   // Row id 50.
        $this->rows($sizes);
        $ranges = exporter::bounded_read_ranges(self::TABLE, '*', 0, 1000, 100, 100000);
        $this->assert_contiguous($ranges, 0, 1000);
        $this->assertContains([50, 51], $ranges, 'the huge row is read alone');
    }

    /**
     * No text column selected: one read.
     */
    public function test_no_text_column_one_read(): void {
        $this->rows(array_fill(0, 50, 100000));
        $this->assertSame([[0, 1000]], exporter::bounded_read_ranges(self::TABLE, 'id, name', 0, 1000, 100, 10));
    }

    /**
     * A window read in small ranges gives the same ids and fingerprints as one read.
     */
    public function test_sweep_window_same_result_as_one_read(): void {
        $sizes = [];
        for ($i = 0; $i < 900; $i++) {
            $sizes[] = ($i % 37) * 300;
        }
        $this->rows($sizes);
        (new config_repository())->save(self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE,
        ]);
        exporter::reset_registry_cache();
        $def = exporter::registry_with_overrides()[self::TABLE];
        $this->assertTrue($def['admintable']);

        $plain = $def;
        unset($plain['admintable']);
        $one = exporter::sweep_window(self::TABLE, $plain, 0, 1, 'phpunit-batch');
        buffer::flush();

        $small = $def + ['readbytes' => 20000];
        $split = exporter::sweep_window(self::TABLE, $small, 0, 1, 'phpunit-batch');
        buffer::flush();

        $this->assertSame('ok', $one['status']);
        $this->assertSame('ok', $split['status']);
        $this->assertSame($one['ids'], $split['ids']);
        $this->assertSame($one['entries'], $split['entries']);
        $this->assertSame($one['rows'], $split['rows']);
        $this->assertCount(900, $split['ids']);
    }

    /**
     * A sweep state row for the fixture, with a pass in progress.
     *
     * @return \stdClass
     */
    private function state(): \stdClass {
        $new = new \ReflectionMethod(sweep::class, 'new_state');
        if (PHP_VERSION_ID < 80100) {
            $new->setAccessible(true);
        }
        $st = $new->invoke(null, self::TABLE);
        $st->passstart = time();
        $st->passbatch = 'phpunit-batch';
        $st->scanstarted = clock::now();
        return $st;
    }

    /**
     * Run one sweep step.
     *
     * @param \stdClass $st
     * @return array
     */
    private function step(\stdClass $st): array {
        exporter::reset_registry_cache();
        $def = exporter::registry_with_overrides()[self::TABLE];
        $step = new \ReflectionMethod(sweep::class, 'step');
        if (PHP_VERSION_ID < 80100) {
            $step->setAccessible(true);
        }
        return $step->invoke(null, self::TABLE, $def, $st);
    }

    /**
     * A mark left by a read that did not finish is reported and cleared; the
     * window is then read and the mark does not stay.
     */
    public function test_unfinished_read_mark(): void {
        global $DB;
        $this->rows(array_fill(0, 20, 50));
        (new config_repository())->save(self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE,
        ]);
        $st = $this->state();
        $st->readstart = 1;
        $this->expectOutputRegex('/did not finish/');
        $this->step($st);
        buffer::flush();
        $this->assertSame(0, (int)$DB->get_field('local_intellistream_sweep', 'readstart', ['entity' => self::TABLE]));
        $this->assertSame(0, (int)$st->parkeduntil);
    }

    /**
     * The third unfinished read in a row reads the window's ids only: they go into
     * the census, no row is sent, the skip is logged and the pass moves on.
     */
    public function test_repeated_unfinished_reads_send_ids_only(): void {
        global $DB;
        $this->rows(array_fill(0, 20, 50));
        (new config_repository())->save(self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE,
        ]);
        $st = $this->state();
        $st->readstart = 1;
        $st->failures = 2;
        $this->expectOutputRegex('/did not finish/');
        $r = $this->step($st);
        buffer::flush();
        $this->assertFalse($r['done']);
        $this->assertSame(0, $r['rows']);
        $this->assertSame(0, (int)$st->parkeduntil);
        $this->assertSame(0, (int)$st->failures);
        $this->assertGreaterThan(0, (int)$st->nextblock, 'the pass moved on');
        $this->assertSame(20, (int)$st->idcount, 'the census lists every id');
        $this->assertSame(0, (int)$DB->get_field('local_intellistream_sweep', 'readstart', ['entity' => self::TABLE]));
        $this->assertTrue($DB->record_exists('local_intellistream_logs', [
            'datatype' => self::TABLE, 'action' => 'skipped',
        ]));
    }

    /**
     * A keyset page of an added table is cut where its stored text passes the
     * budget; when every row fits the page size is unchanged.
     */
    public function test_page_rows_within_bytes(): void {
        $sizes = array_fill(0, 30, 1000);
        $this->rows($sizes);
        (new config_repository())->save(self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE,
        ]);
        exporter::reset_registry_cache();
        $def = exporter::registry_with_overrides()[self::TABLE];
        $this->assertSame(10, exporter::page_rows_within_bytes($def + ['readbytes' => 10500], 'id > :x', ['x' => 0], 100));
        $this->assertSame(100, exporter::page_rows_within_bytes($def + ['readbytes' => 10000000], 'id > :x', ['x' => 0], 100));
        $this->assertSame(1, exporter::page_rows_within_bytes($def + ['readbytes' => 10], '', [], 100));
        $plain = $def;
        unset($plain['admintable']);
        $this->assertSame(100, exporter::page_rows_within_bytes($plain + ['readbytes' => 10], '', [], 100));
    }
}
