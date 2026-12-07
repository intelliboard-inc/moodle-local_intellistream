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

#[CoversClass(\local_intellistream\delivery_proof::class)]
/**
 * Tests that a verification-sweep pass is confirmed only once its buffer files are uploaded.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\delivery_proof
 * @covers     \local_intellistream\buffer::record_begin
 * @covers     \local_intellistream\change_ledger::settle
 */
final class delivery_proof_test extends \advanced_testcase {
    /** Entity used for the ledger rows. */
    const ENTITY = 'phpunit_proof';

    /** @var string Buffer directory. */
    private $dir;

    /** @var int Sequence for unique record ids. */
    private $seq = 0;

    /**
     * Pair the site with object storage and empty the buffer.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        buffer::flush();
        set_config('siteid', 'phpunit-proof-site', 'local_intellistream');
        set_config('endpoint', 'https://s3.example.com', 'local_intellistream');
        set_config('bucket', 'phpunit-bucket', 'local_intellistream');
        set_config('accesskey', 'phpunit-access', 'local_intellistream');
        set_config('secretkey', 'phpunit-secret', 'local_intellistream');
        set_config('backfillgate', 0, 'local_intellistream');
        exporter::reset_registry_cache();
        $this->dir = config::buffer_dir();
        $this->clear_buffer();
    }

    /**
     * Release the buffer handle and remove the files.
     */
    protected function tearDown(): void {
        buffer::record_end();
        buffer::flush();
        $this->clear_buffer();
        exporter::reset_registry_cache();
        parent::tearDown();
    }

    /**
     * Remove every buffer file.
     */
    private function clear_buffer(): void {
        foreach (glob($this->dir . '/events-*.jsonl*') ?: [] as $path) {
            @unlink($path);
        }
    }

    /**
     * Append records, as a sweep window does.
     *
     * @param int $n
     */
    private function write(int $n): void {
        for ($i = 0; $i < $n; $i++) {
            $this->seq++;
            $record = ['id' => 'proof-' . $this->seq, 'site_id' => config::site_id(),
                'record_type' => 'phpunit_probe', 'x' => str_repeat('y', 200)];
            $this->assertTrue(buffer::append(json_encode($record) . "\n"));
        }
    }

    /**
     * Buffer files on disk, any lifecycle name.
     *
     * @return string[]
     */
    private function files(): array {
        clearstatcache();
        return glob($this->dir . '/events-*.jsonl*') ?: [];
    }

    /**
     * A transport double that accepts (or refuses) every PUT.
     *
     * @param bool $ok
     * @return object
     */
    private function stub(bool $ok = true) {
        return new class ($ok) {
            /** @var bool */
            private $ok;

            /**
             * Accept or refuse.
             *
             * @param bool $ok
             */
            public function __construct(bool $ok) {
                $this->ok = $ok;
            }

            /**
             * Same signature shipper::ship_batch() calls.
             *
             * @param string $key
             * @param string $body
             * @param string $type
             * @param array $headers
             * @return array
             */
            public function put(string $key, string $body, string $type = '', array $headers = []): array {
                return $this->ok ? ['ok' => true, 'status' => 200, 'category' => null, 'detail' => 'ok']
                    : ['ok' => false, 'status' => 503, 'category' => 'server', 'detail' => 'HTTP 503', 'code' => ''];
            }
        };
    }

    /**
     * Upload files through the shipper's own batch code and remove them on a 2xx.
     *
     * @param string[] $paths
     * @param bool $ok Whether object storage accepts.
     * @return array ship_batch() result.
     */
    private function ship(array $paths, bool $ok = true): array {
        $method = new \ReflectionMethod(shipper::class, 'ship_batch');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $run = ['s3' => $this->stub($ok), 'encsvc' => new services\encryption_service(), 'encenabled' => false,
            'expected' => config::site_id(), 'dir' => $this->dir, 'files' => 0, 'events' => 0, 'objects' => 0,
            'badrecords' => 0, 'badfiles' => 0, 'undeletable' => []];
        $inv = ['current' => buffer::measure_dir($this->dir), 'prev' => []];
        $sizes = [];
        foreach ($paths as $path) {
            $sizes[$path] = (int)filesize($path);
        }
        $result = $method->invokeArgs(null, [&$run, &$inv, gmdate('Y/m/d'), $paths, $sizes]);
        clearstatcache();
        return $result;
    }

    /**
     * Stage a pending set for the entity, as a finished pass leaves it.
     *
     * @param int $passstart
     */
    private function stage(int $passstart): void {
        change_ledger::stage(self::ENTITY, change_ledger::entry(0, str_repeat('a', change_ledger::HASH_BYTES)), $passstart);
    }

    /**
     * Rows of the delivery table for the entity.
     *
     * @return array
     */
    private function rows(): array {
        global $DB;
        return array_values($DB->get_records(delivery_proof::TABLE, ['entity' => self::ENTITY], 'id'));
    }

    /**
     * Settle the entity's last pass, its output captured.
     *
     * @param int $passstart
     * @param bool $proven
     * @return array{0:string, 1:string} [outcome, output]
     */
    private function settle(int $passstart, bool $proven = true): array {
        buffer::forget_written_inventory();
        ob_start();
        try {
            $out = change_ledger::settle(self::ENTITY, $passstart, time(), $proven);
        } finally {
            $text = (string)ob_get_clean();
        }
        return [$out, $text];
    }

    /**
     * The file a window writes to gets a row before it can ship, with the bytes written.
     */
    public function test_window_notes_its_file(): void {
        $start = time() - 60;
        buffer::record_begin(self::ENTITY, $start);
        $this->write(5);
        $rows = $this->rows();
        $this->assertCount(1, $rows, 'the row exists while the file is still open');
        $this->assertTrue(buffer::record_end());
        $rows = $this->rows();
        [$path] = $this->files();
        $this->assertSame(delivery_proof::base_name($path), $rows[0]->name);
        $this->assertSame((int)filesize($path), (int)$rows[0]->writtenbytes);
        $this->assertSame(0, (int)$rows[0]->deliveredbytes);
    }

    /**
     * Outside a window nothing is noted (live capture, the incremental lane).
     */
    public function test_live_writes_are_not_noted(): void {
        $this->write(5);
        buffer::flush();
        $this->assertSame([], $this->rows());
    }

    /**
     * A window that crosses a rotation notes both files, each with its own bytes; the
     * closed file's bytes are stored before it is renamed for shipping.
     */
    public function test_rotation_notes_every_file(): void {
        $start = time() - 60;
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        buffer::flush();   // Rotation: the first file becomes .closed.
        $closed = $this->files();
        $this->assertCount(1, $closed);
        $this->assertSame(
            (int)filesize($closed[0]),
            (int)$this->rows()[0]->writtenbytes,
            'stored before the file could ship'
        );
        $this->write(4);
        $this->assertTrue(buffer::record_end());
        buffer::flush();
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $sizes = [];
        foreach ($this->files() as $path) {
            $sizes[delivery_proof::base_name($path)] = (int)filesize($path);
        }
        foreach ($rows as $row) {
            $this->assertSame($sizes[$row->name], (int)$row->writtenbytes);
        }
    }

    /**
     * Another window of the same pass writing to the same file updates its row.
     */
    public function test_same_file_same_pass_one_row(): void {
        $start = time() - 60;
        buffer::record_begin(self::ENTITY, $start);
        $this->write(2);
        buffer::record_end();
        buffer::record_begin(self::ENTITY, $start);
        $this->write(2);
        buffer::record_end();
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        [$path] = $this->files();
        $this->assertSame((int)filesize($path), (int)$rows[0]->writtenbytes);
    }

    /**
     * An accepted upload records the bytes read; the file is then removed.
     */
    public function test_upload_confirms_bytes(): void {
        $start = time() - 60;
        buffer::record_begin(self::ENTITY, $start);
        $this->write(5);
        buffer::record_end();
        buffer::flush();
        $paths = $this->files();
        $this->assertTrue($this->ship($paths)['ok']);
        $this->assertSame([], $this->files());
        $row = $this->rows()[0];
        $this->assertSame((int)$row->writtenbytes, (int)$row->deliveredbytes);
        $this->assertGreaterThan(0, (int)$row->deliveredat);
    }

    /**
     * A refused upload confirms nothing and keeps the file.
     */
    public function test_refused_upload_confirms_nothing(): void {
        buffer::record_begin(self::ENTITY, time() - 60);
        $this->write(5);
        buffer::record_end();
        buffer::flush();
        $paths = $this->files();
        $this->assertFalse($this->ship($paths, false)['ok']);
        $this->assertCount(1, $this->files());
        $this->assertSame(0, (int)$this->rows()[0]->deliveredbytes);
    }

    /**
     * Every file uploaded in full: the pass is confirmed, as before, and its rows go.
     */
    public function test_all_delivered_promotes(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        buffer::flush();
        $this->write(3);
        buffer::record_end();
        buffer::flush();
        $this->ship($this->files());
        [$out] = $this->settle($start);
        $this->assertSame('promoted', $out);
        $this->assertSame([], $this->rows());
    }

    /**
     * The 10758 case: the shipper uploads and removes a file the window still holds, and
     * the window's later rows land in the removed file. The rule without proof confirms
     * the pass (no file left); with the proof the pass is suspect.
     */
    public function test_rows_written_after_upload_make_the_pass_suspect(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        $this->ship($this->files());   // Taken while still held open.
        $this->assertSame([], $this->files());
        $this->write(3);               // Lands in the removed file.
        $this->assertTrue(buffer::record_end());
        buffer::flush();
        $this->assertSame([], $this->files(), 'nothing left on the host: the old rule would confirm');

        [$out, $text] = $this->settle($start);
        $this->assertSame('suspect', $out);
        $this->assertStringContainsString('without being uploaded in full', $text);
        $this->assertSame([], $this->rows());
    }

    /**
     * The same loss with setting `deliveryproof` off: confirmed, as before the proof existed.
     */
    public function test_proof_off_keeps_the_old_rule(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        $this->ship($this->files());
        $this->write(3);
        buffer::record_end();
        buffer::flush();
        set_config('deliveryproof', 0, 'local_intellistream');
        [$out] = $this->settle($start);
        $this->assertSame('promoted', $out);
    }

    /**
     * A pass that did not note its files (begun before the upgrade) keeps the old rule.
     */
    public function test_unproven_pass_keeps_the_old_rule(): void {
        global $DB;
        $start = time() - 60;
        $this->stage($start);
        $DB->insert_record(delivery_proof::TABLE, (object)['entity' => self::ENTITY, 'passstart' => $start,
            'name' => 'events-1-1-a-h0.jsonl', 'writtenbytes' => 100, 'deliveredbytes' => 0, 'deliveredat' => 0]);
        [$out] = $this->settle($start, false);
        $this->assertSame('promoted', $out);
        $this->assertSame([], $this->rows(), 'rows go with the pass either way');
    }

    /**
     * Fewer bytes uploaded than written (partial) is a loss.
     */
    public function test_partial_upload_is_suspect(): void {
        global $DB;
        $start = time() - 60;
        $this->stage($start);
        $DB->insert_record(delivery_proof::TABLE, (object)['entity' => self::ENTITY, 'passstart' => $start,
            'name' => 'events-1-1-a-h0.jsonl', 'writtenbytes' => 100, 'deliveredbytes' => 99, 'deliveredat' => time()]);
        [$out, $text] = $this->settle($start);
        $this->assertSame('suspect', $out);
        $this->assertStringContainsString('(1 byte(s) missing)', $text);
    }

    /**
     * A file of the pass still on the host: wait, as before, and keep the rows.
     */
    public function test_file_on_host_waits_and_keeps_rows(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        buffer::record_end();
        buffer::flush();
        [$out] = $this->settle($start);
        $this->assertSame('wait', $out);
        $this->assertCount(1, $this->rows());
    }

    /**
     * The shipper uploads a closed file between the window and the step's commit: the row
     * already holds the final bytes, so the pass is confirmed.
     */
    public function test_ship_before_window_ends_confirms(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        buffer::flush();
        $this->ship($this->files());
        $this->assertTrue(buffer::record_end());
        [$out] = $this->settle($start);
        $this->assertSame('promoted', $out);
    }

    /**
     * A loss marker still clears the fingerprints first, and the rows go.
     */
    public function test_loss_marker_takes_precedence(): void {
        $start = time() - 60;
        $this->stage($start);
        buffer::record_begin(self::ENTITY, $start);
        $this->write(3);
        buffer::record_end();
        buffer::flush();
        $this->clear_buffer();
        set_config('last_erasure_time', time(), 'local_intellistream');
        [$out] = $this->settle($start);
        $this->assertSame('cleared', $out);
        $this->assertSame([], $this->rows());
    }

    /**
     * A site that does not ship to object storage (pull-only) proves nothing.
     */
    public function test_pull_only_site_is_not_proven(): void {
        set_config('endpoint', '', 'local_intellistream');
        $this->assertFalse(delivery_proof::on());
        set_config('endpoint', 'https://s3.example.com', 'local_intellistream');
        $this->assertTrue(delivery_proof::on());
        set_config('deliveryproof', 0, 'local_intellistream');
        $this->assertFalse(delivery_proof::on());
    }

    /**
     * The suffixes the shipper and the pull service add are stripped.
     */
    public function test_base_name(): void {
        $n = 'events-12-1700000000000000-2a0aa299-h0badf00.jsonl';
        foreach (['', '.closed', '.closed.parked', '.pulled'] as $suffix) {
            $this->assertSame($n, delivery_proof::base_name('/x/y/' . $n . $suffix));
        }
    }

    /**
     * A real sweep run: each pass begun with the proof on notes its files, and the state
     * row carries proofsince = passstart.
     */
    public function test_sweep_run_notes_files(): void {
        global $DB;
        $this->getDataGenerator()->create_course();
        ob_start();
        try {
            sweep::run();
        } finally {
            buffer::flush();
            ob_end_clean();
        }
        $states = $DB->get_records_select(sweep::TABLE, 'passstart > 0 OR pendstart > 0');
        $this->assertNotEmpty($states);
        foreach ($states as $st) {
            $start = (int)$st->passstart ?: (int)$st->pendstart;
            $this->assertSame($start, (int)$st->proofsince);
        }
        $this->assertGreaterThan(0, $DB->count_records(delivery_proof::TABLE));
        $this->assertSame(0, $DB->count_records_select(delivery_proof::TABLE, 'writtenbytes <= 0'));
    }
}
