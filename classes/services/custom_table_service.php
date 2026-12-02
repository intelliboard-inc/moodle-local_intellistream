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
 * Adding a Moodle table as a custom export entity.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream\services;

use local_intellistream\exporter;
use local_intellistream\repositories\config_repository;

/**
 * The steps that add a table, shared by the site administrator's Add table page
 * (config/addtable.php) and a table request from IntelliBoard
 * ({@see remote_table_requests}), so both add a table the same way.
 */
class custom_table_service {
    /** @var string Refusal: a row of that name already exports another table. */
    const REASON_REPOINT = 'repoint';
    /** @var string Refusal: another datatype already exports the table. */
    const REASON_DUPLICATE = 'duplicate';

    /**
     * Check that adding $table does not clash with a stored row.
     *
     * @param config_repository $repo
     * @param string $table Unprefixed Moodle table name (passed check_add()).
     * @return string|null Null when there is no clash, else a REASON_* code.
     */
    public static function check_conflicts(config_repository $repo, string $table): ?string {
        global $DB;
        $existing = $repo->get($table);
        if ($existing && !empty($existing->custom_table) && $existing->custom_table !== $table) {
            // A row of that name already exports another table; repointing it would merge
            // two tables' rows under one entity downstream.
            return self::REASON_REPOINT;
        }
        $others = $DB->get_records_select(
            config_repository::TABLE,
            'custom_table = :t AND datatype <> :d',
            ['t' => $table, 'd' => $table],
            '',
            'datatype'
        );
        if ($others) {
            // Another entity already exports this table; a second would send it twice.
            return self::REASON_DUPLICATE;
        }
        return null;
    }

    /**
     * Sort the live columns of $table into those never exported and the numeric ones
     * that can be a change-time or user column.
     *
     * @param string $table Unprefixed Moodle table name (known to exist).
     * @return array{stripped: string[], numeric: array<string,string>}
     */
    public static function classify_columns(string $table): array {
        global $DB;
        $live = $DB->get_columns($table);
        $tableforbidden = array_map('strtolower', exporter::FORBIDDEN_TABLE_COLUMNS[$table] ?? []);
        $stripped = [];
        $numeric = [];
        foreach ($live as $name => $col) {
            $lower = strtolower((string)$name);
            $never = in_array($lower, exporter::FORBIDDEN_COLUMNS, true) || in_array($lower, $tableforbidden, true)
                || exporter::is_admin_table_credential((string)$name);
            if ($never) {
                $stripped[] = (string)$name;
                continue;
            }
            if ($lower !== 'id' && in_array($col->meta_type, ['I', 'N', 'R'], true)) {
                $numeric[(string)$name] = (string)$name;
            }
        }
        return ['stripped' => $stripped, 'numeric' => $numeric];
    }

    /**
     * The default user columns of an added table: every numeric column named like a
     * user id.
     *
     * @param array $numeric Numeric column names, from classify_columns().
     * @return string[]
     */
    public static function default_usercols(array $numeric): array {
        return array_values(array_filter($numeric, function ($c) {
            return preg_match('/userid$/', $c) === 1;
        }));
    }

    /**
     * What the InForm catalog would leave out once $table is in it, as the newest entry.
     *
     * The catalog is built quiet: in a web request (the add page, or the control
     * webhook, whose reply is JSON) its report of skipped tables would reach the
     * response.
     *
     * @param string $table Unprefixed Moodle table name.
     * @param string $datatype Datatype that exports $table; empty = $table (a new row).
     * @return string[] Entities that would be dropped; empty when everything fits.
     */
    public static function catalog_drops(string $table, string $datatype = ''): array {
        global $CFG;
        $datatype = ($datatype !== '') ? $datatype : $table;
        $prospective = exporter::registry_with_overrides();
        $prospective[$datatype] = ['table' => $table, 'columns' => '*', 'admintable' => true];
        // Same envelope fields as the real record, so the size check is the real one.
        $catalog = exporter::inform_dyn_schema_catalog($prospective, true);
        $record = [
            'id'             => str_repeat('0', 36),
            'site_id'        => \local_intellistream\config::site_id(),
            'captured_at'    => \local_intellistream\clock::now(),
            'plugin_version' => (int)\local_intellistream\config::plugin_version(),
            'moodle_version' => (int)$CFG->version,
            'record_type'    => 'entity_snapshot',
            'entity'         => 'inform_dyn_schema',
            'snapshot_batch' => str_repeat('0', 36),
            'entity_data'    => $catalog,
        ];
        return exporter::fit_inform_catalog($record, [$datatype]);
    }

    /**
     * Save the config row that adds $table, and log it.
     *
     * @param config_repository $repo
     * @param string $table Unprefixed Moodle table name (passed every check).
     * @param \stdClass $tosave Row fields (enabled, discovered, custom_table, ...).
     * @param string $actor One of the config_repository::ACTOR_* constants.
     * @return void
     */
    public static function save(config_repository $repo, string $table, \stdClass $tosave, string $actor): void {
        try {
            $repo->save($table, $tosave, $actor);
        } catch (\dml_write_exception $e) {
            // Discovery registered the same table between the read and the write: the
            // row exists now, so save again as an update.
            $repo->save($table, $tosave, $actor);
        }
        log_service::record(
            log_service::TYPE_CONFIG,
            $table,
            log_service::ACTION_SAVE,
            'added custom_table=' . $table . ' custom_columns_len=' . strlen((string)($tosave->custom_columns ?? ''))
                . ' wmcol=' . ($tosave->wmcol ?? '') . ' usercols=' . ($tosave->usercols ?? '')
                . ((($tosave->origin ?? '') === 'ib') ? ' origin=ib' : '')
        );
    }
}
