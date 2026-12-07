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

/**
 * Proof that the buffer files of a verification-sweep pass reached object storage.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream;

/**
 * Which buffer files each verification-sweep pass wrote, how many bytes it wrote to each,
 * and how many bytes of each the shipper uploaded.
 *
 * A pass's fingerprints say "these blocks are downstream" (change_ledger). Without this
 * table they were confirmed when none of the pass's files was left on the host, which
 * also holds when a file left the host without its whole content being uploaded: a
 * write through a handle to a file the shipper had already taken lands in a removed
 * file, and those rows were never sent again. With it, change_ledger::settle() confirms
 * a pass only when every file the pass wrote was uploaded with at least the bytes the
 * pass wrote to it; otherwise the pass is suspect and its next pass sends again what it
 * saw change.
 *
 * Only a sweep window writes rows here (buffer::record_begin()), and only while the
 * site ships to object storage and setting `deliveryproof` is on; live capture never
 * does. Rows go with their pass when the entity's next pass settles it.
 */
class delivery_proof {
    /** Table: one row per (entity, pass, buffer file). */
    const TABLE = 'local_intellistream_passfile';

    /** Seconds a shipper run keeps its list of files waiting for proof before reading it again. */
    const NAMES_TTL_SEC = 60;

    /**
     * Whether passes are proven: setting `deliveryproof` is on and the site ships to object
     * storage. A pull-only site has no upload to confirm and keeps the rule without proof.
     * Read live, so turning the setting off takes effect at the next run of every lane.
     *
     * @return bool
     */
    public static function on(): bool {
        return (int)config::get('deliveryproof', 1) === 1 && s3_client::from_config()->is_configured();
    }

    /**
     * A buffer file's name without its lifecycle suffix (`.closed`, `.closed.parked`,
     * `.pulled`), so the writer's name and the shipper's name are the same.
     *
     * @param string $path Full path or basename.
     * @return string
     */
    public static function base_name(string $path): string {
        return (string)preg_replace('/\.jsonl(?:\.closed(?:\.parked)?|\.pulled)$/', '.jsonl', basename($path));
    }

    /**
     * Record that a pass writes to a file. Committed at once (no transaction is open while
     * a window writes), so the row exists before the file can be closed and shipped.
     *
     * @param string $entity
     * @param int $passstart
     * @param string $name base_name() of the file.
     * @param int $bytes Bytes in the file after the pass's first write to it.
     * @return int Row id.
     */
    public static function open_file(string $entity, int $passstart, string $name, int $bytes): int {
        global $DB;
        return (int)$DB->insert_record(self::TABLE, (object)[
            'entity' => $entity,
            'passstart' => $passstart,
            'name' => $name,
            'writtenbytes' => $bytes,
            'deliveredbytes' => 0,
            'deliveredat' => 0,
        ]);
    }

    /**
     * Set how many bytes the file held after the pass's last write to it.
     *
     * @param int $id Row id from open_file().
     * @param int $bytes
     * @return void
     */
    public static function set_written(int $id, int $bytes): void {
        global $DB;
        $DB->set_field(self::TABLE, 'writtenbytes', $bytes, ['id' => $id]);
    }

    /**
     * Names of the files some pass is still waiting to see uploaded, as keys. Small: only
     * sweep files of passes not yet settled.
     *
     * @return array<string, true>
     */
    public static function pending_names(): array {
        global $DB;
        $names = $DB->get_fieldset_select(self::TABLE, 'DISTINCT name', 'deliveredat = 0');
        return array_fill_keys(array_map('strval', $names), true);
    }

    /**
     * Note what the shipper uploaded: for each file, the bytes it read from it.
     *
     * @param array $delivered base_name() => bytes uploaded (int).
     * @return void
     */
    public static function confirm(array $delivered): void {
        global $DB;
        $now = time();
        foreach ($delivered as $name => $bytes) {
            $DB->execute(
                'UPDATE {' . self::TABLE . '} SET deliveredbytes = :b, deliveredat = :t WHERE name = :n',
                ['b' => (int)$bytes, 't' => $now, 'n' => (string)$name]
            );
        }
    }

    /**
     * The files of a pass that were not uploaded with all the bytes the pass wrote to them.
     *
     * @param string $entity
     * @param int $passstart
     * @return array{0:int, 1:int} [files, bytes missing]
     */
    public static function undelivered(string $entity, int $passstart): array {
        global $DB;
        $row = $DB->get_record_sql(
            'SELECT COUNT(1) AS files, SUM(writtenbytes - deliveredbytes) AS missing
               FROM {' . self::TABLE . '}
              WHERE entity = :e AND passstart = :p AND deliveredbytes < writtenbytes',
            ['e' => $entity, 'p' => $passstart]
        );
        return [(int)($row->files ?? 0), (int)($row->missing ?? 0)];
    }

    /**
     * Drop an entity's rows: its pass has been settled (or its fingerprints dropped), so
     * nothing reads them again. At most one row per file the entity's last pass wrote.
     *
     * @param string $entity
     * @return void
     */
    public static function prune(string $entity): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['entity' => $entity]);
    }
}
