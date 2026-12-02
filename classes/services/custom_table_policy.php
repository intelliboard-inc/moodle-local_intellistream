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
 * Which Moodle tables may back a custom export entity.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream\services;

use local_intellistream\exporter;
use local_intellistream\local\system_tables;

/**
 * The one rule set for custom entities (a `custom_table` row that is not a
 * built-in registry entry).
 *
 * It runs where a custom row becomes an export entity
 * ({@see config_service::apply_overrides_to_registry()}), where the datatype
 * catalog reports it, and when a site administrator adds a table. So a row that
 * reached the config table by any route (the add page, discovery, or a direct
 * database insert) is held to the same rules.
 */
class custom_table_policy {
    /** Name is not a plain lower-case Moodle table name of at most 49 characters. */
    const REASON_NAME = 'name';
    /** No such table on this site. */
    const REASON_MISSING = 'missing';
    /** The table already backs a built-in entity. */
    const REASON_BUILTIN = 'builtin';
    /** The table is reserved for another export path. */
    const REASON_RESERVED = 'reserved';
    /** The table holds credentials, configuration, messages, logs or plugin state. */
    const REASON_SYSTEM = 'system';
    /** The table has no numeric `id` primary key, which the export pages by. */
    const REASON_NOID = 'noid';

    /**
     * Longest table name accepted on add. The downstream table name is
     * `in_form_table_` plus this name, and must stay within PostgreSQL's
     * 63-character identifier limit (see exporter::inform_dyn_schema_catalog()).
     */
    const MAX_NAME = 49;

    /** @var array<string,bool>|null Tables used by built-in registry entities. */
    protected static $builtintables = null;

    /**
     * Check a table before a site administrator adds it.
     *
     * @param string $table Unprefixed Moodle table name.
     * @return string|null Null when the table may be added, else a REASON_* code.
     */
    public static function check_add(string $table): ?string {
        if (!preg_match('/^[a-z][a-z0-9_]{0,' . (self::MAX_NAME - 1) . '}$/', $table)) {
            return self::REASON_NAME;
        }
        return self::check($table, $table);
    }

    /**
     * Check a stored custom row's table, wherever the row is used.
     *
     * The name rule is not applied here: rows whose datatype differs from their
     * table already exist and stay valid.
     *
     * @param string $datatype Datatype (entity) name of the row.
     * @param string $table Unprefixed Moodle table name.
     * @return string|null Null when the table may be exported, else a REASON_* code.
     */
    public static function check(string $datatype, string $table): ?string {
        if (!config_service::table_is_real($table)) {
            return self::REASON_MISSING;
        }
        if (config_service::is_reserved($datatype, $table)) {
            return self::REASON_RESERVED;
        }
        if (isset(self::builtin_tables()[$table])) {
            return self::REASON_BUILTIN;
        }
        if (system_tables::is_excluded($table)) {
            return self::REASON_SYSTEM;
        }
        if (!self::has_numeric_id_key($table)) {
            return self::REASON_NOID;
        }
        return null;
    }

    /**
     * Tables a site administrator can choose from on the add page.
     *
     * Applies the name, built-in, reserved and system rules, which need no
     * column read; check_add() runs the full set again on save.
     *
     * @return string[] Sorted table names.
     */
    public static function choosable_tables(): array {
        global $DB;
        $out = [];
        foreach (array_keys($DB->get_tables(false)) as $table) {
            $table = (string)$table;
            if (
                !preg_match('/^[a-z][a-z0-9_]{0,' . (self::MAX_NAME - 1) . '}$/', $table)
                    || isset(self::builtin_tables()[$table])
                    || config_service::is_reserved($table, $table)
                    || system_tables::is_excluded($table)
            ) {
                continue;
            }
            $out[] = $table;
        }
        sort($out);
        return $out;
    }

    /**
     * Tables that back a built-in registry entity.
     *
     * @return array<string,bool>
     */
    public static function builtin_tables(): array {
        if (self::$builtintables === null) {
            self::$builtintables = [];
            foreach (exporter::registry() as $def) {
                if (!empty($def['table'])) {
                    self::$builtintables[(string)$def['table']] = true;
                }
            }
        }
        return self::$builtintables;
    }

    /**
     * Whether `id` is the table's numeric primary key.
     *
     * The export reads every custom entity in `id` order and casts the id to an
     * integer, so a table without one would fail on every run.
     *
     * @param string $table Unprefixed Moodle table name (known to exist).
     * @return bool
     */
    protected static function has_numeric_id_key(string $table): bool {
        global $DB;
        try {
            $columns = $DB->get_columns($table);
        } catch (\Throwable $e) {
            return false;
        }
        if (!isset($columns['id'])) {
            return false;
        }
        $id = $columns['id'];
        return !empty($id->primary_key) && in_array($id->meta_type, ['I', 'R'], true);
    }
}
