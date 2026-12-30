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
/**
 * Tests that a table a site administrator added reads a value too long for any
 * record only as far as it can be exported, and exports exactly the record a whole
 * read gives.
 *
 * The expected records (fixtures/capped_read_expected.json, one set per database and
 * PHP version) were made by the plugin before this change, which read every value
 * whole, from the same rows (see test_same_records_as_a_whole_read()).
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\exporter::sweep_window
 * @covers     \local_intellistream\exporter::export_entity
 * @covers     \local_intellistream\exporter::export_entity_window
 */
final class capped_read_test extends \advanced_testcase {
    /** Fixture table. */
    private const TABLE = 'lis_phpunit_capped';

    /** Expected records, made before this change. */
    private const EXPECTED = __DIR__ . '/fixtures/capped_read_expected.json';

    /** Cases whose result differs from a whole read, by design (see exporter::resolve_cut_value()). */
    private const DIFFERENT = ['jsonwhitespace2mib'];

    /**
     * Pair the site and create the fixture table.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        buffer::flush();
        set_config('siteid', 'phpunit-capped-site', 'local_intellistream');
        set_config('endpoint', 'https://s3.example.com', 'local_intellistream');
        set_config('bucket', 'phpunit-bucket', 'local_intellistream');
        set_config('accesskey', 'phpunit-access', 'local_intellistream');
        set_config('secretkey', 'phpunit-secret', 'local_intellistream');
        $table = new \xmldb_table(self::TABLE);
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('name', XMLDB_TYPE_CHAR, '32', null, null, null, null);
        $table->add_field('message', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('data', XMLDB_TYPE_BINARY, null, null, null, null, null);
        for ($i = 1; $i <= 6; $i++) {
            $table->add_field('c' . $i, XMLDB_TYPE_TEXT, null, null, null, null, null);
        }
        $table->add_field('modified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        // A real table, not a temporary one: MySQL does not list temporary tables in
        // information_schema, where the character sets are read.
        $DB->get_manager()->create_table($table);
        $DB->get_tables(false);
        (new config_repository())->save(self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE,
        ]);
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
     * The rows of each case: column => value. Every value is made here, the same on
     * every run.
     *
     * @return array<string, array>
     */
    private static function cases(): array {
        $x = str_repeat('x', 1100000);
        $bin = '';
        for ($i = 0; $i < 300000; $i++) {
            // Bytes that are not UTF-8, among them the old 5- and 6-byte lead bytes.
            $bin .= chr(0xF8 + ($i % 6)) . chr(0x80 + ($i % 64)) . chr($i % 256) . 'a';
        }
        $medium = [];
        for ($i = 1; $i <= 6; $i++) {
            // 4-byte characters, under SHRINK_FIELD_CHARS each: only emptied, largest first.
            $medium['c' . $i] = str_repeat("\u{1F600}", 49000 - 10 * $i);
        }
        return [
            'plain' => ['message' => $x],
            'twohuge' => ['message' => str_repeat('a', 1200000), 'note' => str_repeat('b', 1100000)],
            'hugeandmedium' => ['message' => $x] + $medium,
            'jsonobject' => ['message' => '{"a":"' . $x . '"}', 'name' => 'j'],
            'jsonarray' => ['message' => "\n  [1," . str_repeat('2,', 600000) . "3]\n"],
            'jsontrailingspace' => ['message' => '{"a":"' . $x . '"}' . str_repeat(' ', 5000)],
            'jsonleadingspace' => ['message' => str_repeat(' ', 60000) . '{"a":"' . $x . '"}'],
            'jsonspaceinside' => ['message' => '{' . str_repeat(' ', 60000) . '"a":1,"b":"' . $x . '"}'],
            'truexnotjson' => ['message' => '{' . str_repeat(' ', 49995) . 'truex' . $x . '}'],
            'numeric' => ['message' => str_repeat('7', 1100000), 'note' => 'n'],
            'numeric2mib' => ['message' => str_repeat('7', 2200000)],
            'digitsthenletter' => ['message' => str_repeat('1', 1100000) . 'x'],
            'atcap' => ['message' => str_repeat('a', 1048576)],
            'overcap' => ['message' => str_repeat('a', 1048577)],
            'twobytechars' => ['message' => str_repeat('é', 1100000)],
            'emojiundercap' => ['message' => str_repeat("\u{1F600}", 300000)],
            'binary' => ['data' => $bin, 'message' => 'm'],
            'nullandempty' => ['message' => null, 'note' => ''],
            'bbcode' => ['message' => '[quote]' . $x . '[/quote]'],
            'bracketnotjson' => ['message' => '[x' . $x],
            'jsonwhitespace2mib' => ['message' => '{"a":"' . $x . '"}' . str_repeat(' ', 1100000)],
            'huge2mibplain' => ['message' => str_repeat('p', 2300000)],
        ];
    }

    /**
     * Insert one case's row, always as id 1 (the id is part of the record).
     *
     * @param array $values Column => value.
     * @return int Row id.
     */
    private function insert(array $values): int {
        global $DB;
        $DB->delete_records(self::TABLE);
        $id = $DB->insert_record(self::TABLE, (object)($values + ['name' => 'row', 'modified' => 1]));
        $DB->execute('UPDATE {' . self::TABLE . '} SET id = 1 WHERE id = ?', [$id]);
        return 1;
    }

    /**
     * Key of the expected records for this database and PHP version: how mbstring counts
     * invalid UTF-8 changed between PHP versions, so a binary value is cut differently.
     *
     * @return string
     */
    private static function environment(): string {
        global $DB;
        return $DB->get_dbfamily() . '-php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /**
     * Records buffered for the fixture entity, and its shortened/oversize log rows,
     * consuming both.
     *
     * @return array [list of entity_data JSON, list of "action details"]
     */
    private function take(): array {
        global $DB;
        buffer::flush();
        $records = [];
        foreach (glob(config::buffer_dir() . '/events-*.jsonl*') as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $rec = json_decode($line, true);
                if (is_array($rec) && ($rec['entity'] ?? '') === self::TABLE) {
                    $records[] = json_encode($rec['entity_data'], buffer::JSON_FLAGS);
                }
            }
            unlink($path);
        }
        $logs = [];
        foreach ($DB->get_records('local_intellistream_logs', ['datatype' => self::TABLE], 'id') as $log) {
            $logs[] = $log->action . ' ' . $log->details;
        }
        $DB->delete_records('local_intellistream_logs', ['datatype' => self::TABLE]);
        return [$records, $logs];
    }

    /**
     * The fixture's effective registry entry.
     *
     * @return array
     */
    private function def(): array {
        exporter::reset_registry_cache();
        return exporter::registry_with_overrides()[self::TABLE];
    }

    /**
     * Export the current row through the sweep and through the change lane.
     *
     * @return array ['sweep' => summary, 'lane' => summary]
     */
    private function export_both(): array {
        $out = [];
        $window = exporter::sweep_window(self::TABLE, $this->def(), 0, 1, 'phpunit-batch');
        $this->assertSame('ok', $window['status'], (string)$window['error']);
        $out['sweep'] = $this->summary(...$this->take());
        $registry = exporter::registry_with_overrides();
        exporter::export_entity(self::TABLE, 'phpunit-batch', $registry, 'id > :lo', ['lo' => 0], $outcome);
        $this->assertNull($outcome['error']);
        $out['lane'] = $this->summary(...$this->take());
        return $out;
    }

    /**
     * A short, comparable form of what was exported.
     *
     * @param array $records entity_data JSON.
     * @param array $logs Log rows.
     * @return array
     */
    private function summary(array $records, array $logs): array {
        return [
            'records' => array_map(function (string $json): string {
                return strlen($json) . ':' . hash('sha256', $json);
            }, $records),
            'logs' => $logs,
        ];
    }

    /**
     * Every case exports exactly what a whole read exported before this change.
     */
    public function test_same_records_as_a_whole_read(): void {
        $this->expectOutputRegex('/record cap/');
        $got = [];
        foreach (self::cases() as $name => $values) {
            $this->insert($values);
            $got[$name] = $this->export_both();
            $this->assertSame($got[$name]['sweep'], $got[$name]['lane'], "{$name}: sweep and change lane agree");
        }
        $all = json_decode(file_get_contents(self::EXPECTED), true);
        if (!isset($all[self::environment()])) {
            $this->markTestSkipped('no expected records for ' . self::environment());
        }
        $expected = $all[self::environment()];
        $this->assertSame(array_keys($expected), array_keys($got));
        foreach ($expected as $name => $want) {
            if (in_array($name, self::DIFFERENT, true)) {
                $this->assertNotSame($want, $got[$name], "{$name} is the documented difference");
                continue;
            }
            $this->assertSame($want, $got[$name], $name);
        }
    }

    /**
     * Over MAX_EVENT_BYTES characters, a value is read as a prefix: the select list
     * caps it, and PHP never holds more than the prefix.
     */
    public function test_a_long_value_is_read_as_a_prefix(): void {
        global $DB;
        $id = $this->insert(['message' => str_repeat('a', 1100000), 'note' => 'short']);
        $cap = $this->call('read_cap', [$this->def(), self::TABLE, '*']);
        $this->assertNotNull($cap);
        $this->assertStringContainsString('CASE WHEN', $cap['fields']);
        $this->assertSame(['message', 'note', 'data', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6'], array_keys($cap['cols']));
        $row = $DB->get_record_select(self::TABLE, 'id = :id', ['id' => $id], $cap['fields']);
        $this->assertSame(exporter::SHRINK_FIELD_CHARS + exporter::SHRINK_MIN_BYTES, strlen($row->message));
        $this->assertSame('short', $row->note);
        $cut = $this->call('apply_read_cap', [self::TABLE, $row, $cap]);
        $this->assertSame(['cut' => ['message' => 1100000], 'refuse' => false], $cut);
        $this->assertSame(str_repeat('a', exporter::SHRINK_FIELD_CHARS), $row->message);
        $this->assertSame(
            ['id', 'name', 'message', 'note', 'data', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'modified'],
            array_keys((array)$row),
            'the helper columns are removed and the column order is that of SELECT *'
        );
    }

    /**
     * A value at or under MAX_EVENT_BYTES characters is read whole, and so is every
     * value of a table that is not admin-added.
     */
    public function test_short_values_and_other_tables_are_read_whole(): void {
        global $DB;
        $id = $this->insert(['message' => str_repeat('a', 1048576)]);
        $cap = $this->call('read_cap', [$this->def(), self::TABLE, '*']);
        $row = $DB->get_record_select(self::TABLE, 'id = :id', ['id' => $id], $cap['fields']);
        $this->assertSame([], $this->call('apply_read_cap', [self::TABLE, $row, $cap]));
        $this->assertSame(1048576, strlen($row->message));

        $def = $this->def();
        unset($def['admintable']);
        $this->assertNull($this->call('read_cap', [$def, self::TABLE, '*']));
        $this->assertNull($this->call('read_cap', [['table' => 'user', 'columns' => '*'], 'user', '*']));
    }

    /**
     * Over MAX_EVENT_BYTES characters, each lane really reads a prefix: the sweep,
     * its re-read of a changed block, the change lane and the historical backfill.
     */
    public function test_every_lane_reads_a_prefix(): void {
        $this->insert(['message' => str_repeat('a', 1100000)]);
        $lanes = [
            'sweep' => function () {
                exporter::sweep_window(self::TABLE, $this->def(), 0, 1, 'phpunit-batch');
            },
            'reread' => function () {
                // A block the ledger trusts with another fingerprint: the sweep re-reads it.
                $insert = new \ReflectionMethod(change_ledger::class, 'insert_row');
                if (PHP_VERSION_ID < 80100) {
                    $insert->setAccessible(true);
                }
                $insert->invoke(
                    null,
                    change_ledger::fingerprint(),
                    self::TABLE,
                    change_ledger::COMMITTED,
                    change_ledger::entry(0, str_repeat("\0", 32)),
                    time()
                );
                $window = exporter::sweep_window(self::TABLE, $this->def(), 0, 1, 'phpunit-batch');
                $this->assertSame('ok', $window['status']);
            },
            'lane' => function () {
                $registry = exporter::registry_with_overrides();
                exporter::export_entity(self::TABLE, 'phpunit-batch', $registry, 'id > :lo', ['lo' => 0], $outcome);
            },
            'backfill' => function () {
                exporter::export_entity_window(self::TABLE, 'phpunit-batch', null, 'phpunit_capped_wm', true);
            },
        ];
        foreach ($lanes as $lane => $run) {
            $sql = $this->queries($run);
            $over = '/CASE WHEN OCTET_LENGTH\(message\) > \d+ AND (CHAR_)?LENGTH\(message\) > \d+/';
            $this->assertSame(1, preg_match($over, $sql), $lane);
            [$records] = $this->take();
            $this->assertCount(1, $records, $lane);
            $message = json_decode($records[0], true)['message'];
            $this->assertSame(exporter::SHRINK_FIELD_CHARS, \core_text::strlen($message), $lane);
        }
    }

    /**
     * A built-in entity is read with the same SQL as before: no capped columns.
     */
    public function test_builtin_entity_sql_unchanged(): void {
        $this->getDataGenerator()->create_course(['summary' => str_repeat('s', 1100000)]);
        $registry = exporter::registry_with_overrides();
        $sql = $this->queries(function () use ($registry) {
            exporter::export_entity('course', 'phpunit-batch', $registry, 'id > :lo', ['lo' => 0], $outcome);
        });
        $this->assertStringContainsString('course', $sql);
        $this->assertStringNotContainsString('lisreadcap', $sql);
        $this->assertSame(0, preg_match('/CASE WHEN OCTET_LENGTH\(summary\)/', $sql));
        $this->take();
    }

    /**
     * The SQL a callable runs, from Moodle's debug output.
     *
     * @param callable $run
     * @return string
     */
    private function queries(callable $run): string {
        global $DB;
        ob_start();
        $DB->set_debug(true);
        try {
            $run();
        } finally {
            $DB->set_debug(false);
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    /**
     * The fingerprint the backfill seeds for a block with a long value is the one the
     * sweep computes, so the sweep does not send that block again.
     */
    public function test_backfill_seed_matches_sweep(): void {
        global $DB;
        $this->expectOutputRegex('/record cap/');
        $this->insert(['message' => str_repeat('a', 1100000), 'note' => 'n']);
        $window = exporter::sweep_window(self::TABLE, $this->def(), 0, 1, 'phpunit-batch');
        $this->take();
        exporter::export_entity_window(self::TABLE, 'phpunit-batch', null, 'phpunit_capped_wm2', true);
        $this->take();
        $seeded = '';
        $pending = $DB->get_records('local_intellistream_blkhash', ['entity' => self::TABLE, 'kind' => 'pending'], 'part');
        foreach ($pending as $r) {
            $seeded .= base64_decode($r->blocks);
        }
        $this->assertNotSame('', $window['entries']);
        $this->assertSame(bin2hex($window['entries']), bin2hex($seeded));
    }

    /**
     * A row edited between the read and a further read of one of its values is not
     * exported from mixed values: the lane reports an error and reads it again later.
     */
    public function test_value_changed_between_reads_is_an_error(): void {
        global $DB;
        // All digits: its first and last characters cannot say whether it is numeric,
        // so the value is read again.
        $id = $this->insert(['message' => str_repeat('1', 1100000)]);
        $cap = $this->call('read_cap', [$this->def(), self::TABLE, '*']);
        $row = $DB->get_record_select(self::TABLE, 'id = :id', ['id' => $id], $cap['fields']);
        $DB->set_field(self::TABLE, 'message', str_repeat('1', 1100001), ['id' => $id]);
        $this->expectException(\local_intellistream\exception\export_exception::class);
        $this->call('apply_read_cap', [self::TABLE, $row, $cap]);
    }

    /**
     * A further read that starts from an empty prefix still ends: the read size grows
     * from one byte until the prefix is long enough.
     */
    public function test_further_read_from_an_empty_prefix_ends(): void {
        $id = $this->insert(['message' => str_repeat('a', 1100000)]);
        $prefix = $this->call('cut_prefix', [self::TABLE, $id, 'message', 1100000, '']);
        $this->assertSame(str_repeat('a', exporter::SHRINK_FIELD_CHARS), $prefix);
    }

    /**
     * On an unpaired site a row with a long value is refused for now (the buffer would
     * refuse the whole row the same way), and nothing is logged.
     */
    public function test_unpaired_site_refusal_is_transient(): void {
        global $DB;
        $this->expectOutputRegex('/0 rows exported/');
        $this->insert(['message' => str_repeat('a', 1100000)]);
        $registry = exporter::registry_with_overrides();
        set_config('siteid', '', 'local_intellistream');
        exporter::export_entity(self::TABLE, 'phpunit-batch', $registry, 'id > :lo', ['lo' => 0], $outcome, true);
        $this->assertTrue($outcome['stopped']);
        $this->assertSame(0, $outcome['rows']);
        $this->assertSame(0, $DB->count_records('local_intellistream_logs', ['datatype' => self::TABLE]));
    }

    /**
     * A MySQL text column whose character set does not keep its byte length on the way
     * to PHP is read whole, as before.
     */
    public function test_other_mysql_character_set_is_read_whole(): void {
        global $DB, $CFG;
        if ($DB->get_dbfamily() !== 'mysql') {
            $this->markTestSkipped('MySQL only');
        }
        $DB->execute('ALTER TABLE ' . $CFG->prefix . self::TABLE . ' MODIFY note LONGTEXT CHARACTER SET latin1');
        $DB->reset_caches();
        exporter::reset_registry_cache();
        $cap = $this->call('read_cap', [$this->def(), self::TABLE, '*']);
        $this->assertArrayHasKey('message', $cap['cols']);
        $this->assertArrayNotHasKey('note', $cap['cols']);
    }

    /**
     * A column name that would need quoting (upper case here) leaves the table read
     * whole, as before, whether the columns are `*` or a list.
     */
    public function test_name_needing_quotes_is_read_whole(): void {
        global $DB, $CFG;
        if ($DB->get_dbfamily() !== 'mysql') {
            $this->markTestSkipped('MySQL only (a column renamed in place)');
        }
        $DB->execute('ALTER TABLE ' . $CFG->prefix . self::TABLE . ' CHANGE note Note LONGTEXT');
        $DB->reset_caches();
        exporter::reset_registry_cache();
        $this->assertNull($this->call('read_cap', [$this->def(), self::TABLE, '*']));
        $this->assertNull($this->call('read_cap', [$this->def(), self::TABLE, 'id, message, note']));
    }

    /**
     * A column named with a word only the running server reserves (MySQL 8 `lateral`,
     * not in Moodle's own list) leaves the table read whole, as before.
     */
    public function test_name_reserved_by_the_server_is_read_whole(): void {
        global $DB, $CFG;
        if ($DB->get_dbfamily() !== 'mysql') {
            $this->markTestSkipped('MySQL only');
        }
        require_once($CFG->libdir . '/ddl/sql_generator.php');
        $moodle = array_change_key_case(\sql_generator::getAllReservedWords(), CASE_LOWER);
        $server = $DB->get_fieldset_sql("SELECT word FROM information_schema.keywords WHERE word = 'LATERAL' AND reserved = 1");
        if (in_array('mysql', $moodle['lateral'] ?? [], true) || !$server) {
            $this->markTestSkipped('needs a server that reserves LATERAL where Moodle does not');
        }
        // MySQL takes a reserved word as a column name only in backticks.
        // phpcs:ignore moodle.Strings.ForbiddenStrings.Found
        $DB->execute('ALTER TABLE ' . $CFG->prefix . self::TABLE . ' CHANGE note `lateral` LONGTEXT');
        $DB->reset_caches();
        exporter::reset_registry_cache();
        $this->assertNull($this->call('read_cap', [$this->def(), self::TABLE, '*']));
    }

    /**
     * The fingerprint of a row with no long value is what it was before this change.
     */
    public function test_hash_row_digest_unchanged(): void {
        $data = ['id' => 7, 'name' => 'x', 'message' => str_repeat("\u{00E9}a", 40000), 'n' => null];
        $ctx = hash_init('sha256');
        $this->call('hash_row', [$ctx, $data, null]);
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->assertSame(hash('sha256', strlen($json) . ':' . $json), hash_final($ctx));
        $this->assertSame($data, $this->call('hashed_data', [$data, []]));
    }

    /**
     * Call a private static method of the exporter.
     *
     * @param string $name
     * @param array $args
     * @return mixed
     */
    private function call(string $name, array $args) {
        $method = new \ReflectionMethod(exporter::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invokeArgs(null, $args);
    }
}
