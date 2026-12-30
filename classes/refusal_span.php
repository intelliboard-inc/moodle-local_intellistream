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
 * Time spans in which live capture had records refused by the buffer.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream;

/**
 * Records when live capture (activity events and time-on-page records) had records
 * refused by the buffer, so the lost time can be shown and recovered from the standard
 * log. A refused live record is never sent again, so without this nothing says which
 * time was lost.
 *
 * Costs nothing per record: a refusal only notes its time and kind in this process.
 * The process writes once, when it ends (a web request) or at once on the command line,
 * and then only when no write was made in the last THROTTLE_SEC on this site. The time
 * of the last write is kept in an application cache, not in plugin config, so a write
 * does not clear the config cache.
 *
 * Because of that limit, a span's start and end are approximate, by up to THROTTLE_SEC,
 * and recovery widens them by that much. Records refused by entity export or recovery are not live capture
 * and are not recorded: those lanes keep their own position and send again.
 */
class refusal_span {
    /** Table. */
    const TABLE = 'local_intellistream_refusal';

    /** The plugin version that creates TABLE; below it nothing is read or written. */
    const SINCE_VERSION = 2026120101;

    /** Least time between two writes on one site (seconds). */
    const THROTTLE_SEC = 300;

    /** A refusal this close after a span's end extends that span (seconds). */
    const MERGE_SEC = 900;

    /** How many spans are kept; older ones are deleted when a new one is added. */
    const KEEP = 100;

    /** Application cache (db/caches.php) and key holding when the last write was made. */
    const CACHE = 'refusal_note';

    /** Key in CACHE. */
    const CACHE_KEY = 'at';

    /** Source: an activity event. */
    const SOURCE_ACTIVITY = 1;

    /** Source: a time-on-page record. */
    const SOURCE_DWELL = 2;

    /** Reasons, as bits, by buffer::$lastrefusal. */
    const REASONS = ['cap' => 1, 'writefail' => 2, 'openfail' => 4];

    /** Reason bit when the buffer gave none. */
    const REASON_OTHER = 8;

    /** @var int First refusal this process has not yet written. */
    private static $first = 0;

    /** @var int Last refusal this process has not yet written. */
    private static $last = 0;

    /** @var int Reason bits not yet written. */
    private static $reasons = 0;

    /** @var int Source bits not yet written. */
    private static $sources = 0;

    /** @var bool Whether the shutdown write is registered. */
    private static $registered = false;

    /** @var int When this process last went past the cached check (lock and table read). */
    private static $lastattempt = 0;

    /**
     * Note that the buffer refused a live record. Call only after a refusal.
     *
     * @param int $source SOURCE_ACTIVITY or SOURCE_DWELL.
     * @return void
     */
    public static function note(int $source): void {
        $reason = buffer::$lastrefusal;
        if ($reason === 'unpaired') {
            // Refused by design: nothing is lost that the backfill does not recover.
            return;
        }
        $now = time();
        if (self::$first === 0) {
            self::$first = $now;
        }
        self::$last = $now;
        self::$reasons |= self::REASONS[$reason] ?? self::REASON_OTHER;
        self::$sources |= $source;
        if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
            // A cron runner or worker can live for hours: write as soon as allowed.
            self::flush();
        }
        if (!self::$registered) {
            self::$registered = true;
            \core_shutdown_manager::register_function([self::class, 'flush']);
        }
    }

    /**
     * Write what this process noted, unless this site wrote in the last THROTTLE_SEC.
     * Catches every database, lock and cache failure: it runs at shutdown and after a
     * refusal on the capture path.
     *
     * The cached time of the last write answers most calls with no database work. On a
     * miss (or if the cache store fails) only the process that takes the lock, without
     * waiting, reads the newest span's time from the table (at most KEEP rows).
     *
     * @return void
     */
    public static function flush(): void {
        if (self::$first === 0 || !self::active()) {
            return;
        }
        $now = time();
        $cache = null;
        try {
            $cache = \cache::make(config::COMPONENT, self::CACHE);
            $cached = $cache->get(self::CACHE_KEY);
        } catch (\Throwable $e) {
            $cached = false;
        }
        if ($cached !== false && $now - (int)$cached < self::THROTTLE_SEC) {
            // Another process (or this one) wrote recently; a web request ends here and its
            // times are covered by that write's span within THROTTLE_SEC. A command-line
            // process keeps them for its next try.
            return;
        }
        if ($now - self::$lastattempt < self::THROTTLE_SEC) {
            // This process tried within THROTTLE_SEC (a long cron process, refused once per
            // record): at most one lock attempt and table read per process per window, even
            // when the cache store fails.
            return;
        }
        self::$lastattempt = $now;
        $lock = null;
        try {
            // Many requests can pass the check above at the same moment. Only the one that
            // takes the lock (without waiting) goes on; it reads the time of the newest
            // span, so a write another process just made is not repeated.
            $factory = \core\lock\lock_config::get_lock_factory(config::COMPONENT);
            $lock = $factory->get_lock('refusal_span', 0, 60);
            if (!$lock) {
                return;
            }
            global $DB;
            $stored = (int)$DB->get_field_sql('SELECT MAX(timemodified) FROM {' . self::TABLE . '}');
            if ($now - $stored < self::THROTTLE_SEC) {
                // Try again a window after that write, not after this attempt.
                self::$lastattempt = $stored;
                if ($cache) {
                    $cache->set(self::CACHE_KEY, $stored);
                }
                return;
            }
            self::write(self::$first, self::$last, self::$reasons, self::$sources, $now);
            if ($cache) {
                $cache->set(self::CACHE_KEY, $now);
            }
            self::$first = 0;
            self::$last = 0;
            self::$reasons = 0;
            self::$sources = 0;
        } catch (\Throwable $e) {
            // Losing this note loses no record; capture must not fail because of it.
            debugging('local_intellistream: could not record a capture refusal span: ' . $e->getMessage(), DEBUG_DEVELOPER);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Extend the newest span that ends within MERGE_SEC of $first, or add a new one.
     *
     * @param int $first
     * @param int $last
     * @param int $reasons
     * @param int $sources
     * @param int $now
     * @return void
     */
    private static function write(int $first, int $last, int $reasons, int $sources, int $now): void {
        global $DB;
        $rows = $DB->get_records_select(
            self::TABLE,
            'timeend >= :since',
            ['since' => $first - self::MERGE_SEC],
            'timeend DESC, id DESC',
            '*',
            0,
            1
        );
        $row = $rows ? reset($rows) : null;
        if ($row) {
            $row->timestart = min((int)$row->timestart, $first);
            $row->timeend = max((int)$row->timeend, $last);
            $row->reasons = (int)$row->reasons | $reasons;
            $row->sources = (int)$row->sources | $sources;
            $row->timemodified = $now;
            $DB->update_record(self::TABLE, $row);
            return;
        }
        $DB->insert_record(self::TABLE, (object)['timestart' => $first, 'timeend' => $last, 'reasons' => $reasons,
            'sources' => $sources, 'timemodified' => $now]);
        $keep = $DB->get_records(self::TABLE, null, 'id DESC', 'id', self::KEEP, 1);
        if ($keep) {
            $DB->delete_records_select(self::TABLE, 'id <= :id', ['id' => (int)reset($keep)->id]);
        }
    }

    /**
     * Whether the table exists: the installed version has run the upgrade that adds it.
     * From the plugin's cached config, so code deployed before the upgrade runs writes
     * and reads nothing.
     *
     * @return bool
     */
    public static function active(): bool {
        return (int)config::plugin_version() >= self::SINCE_VERSION;
    }

    /**
     * The newest spans, oldest first, with spans that overlap or nearly touch merged
     * (two nodes can add a span for the same outage).
     *
     * @param int $limit
     * @return array[] Each: timestart, timeend, reasons, sources.
     */
    public static function recent(int $limit = 10): array {
        global $DB;
        if (!self::active()) {
            return [];
        }
        $rows = array_reverse($DB->get_records(
            self::TABLE,
            null,
            'timeend DESC, id DESC',
            'id, timestart, timeend, reasons, sources',
            0,
            $limit * 2
        ));
        usort($rows, function ($a, $b) {
            return (int)$a->timestart <=> (int)$b->timestart;
        });
        $out = [];
        foreach ($rows as $r) {
            $n = count($out);
            if ($n > 0 && (int)$r->timestart <= $out[$n - 1]['timeend'] + self::MERGE_SEC) {
                $out[$n - 1]['timeend'] = max($out[$n - 1]['timeend'], (int)$r->timeend);
                $out[$n - 1]['reasons'] |= (int)$r->reasons;
                $out[$n - 1]['sources'] |= (int)$r->sources;
                continue;
            }
            $out[] = ['timestart' => (int)$r->timestart, 'timeend' => (int)$r->timeend,
                'reasons' => (int)$r->reasons, 'sources' => (int)$r->sources];
        }
        return array_slice($out, -$limit);
    }

    /**
     * Forget what this process noted (tests).
     *
     * @return void
     */
    public static function reset_process_state(): void {
        self::$lastattempt = 0;
        self::$first = 0;
        self::$last = 0;
        self::$reasons = 0;
        self::$sources = 0;
    }
}
