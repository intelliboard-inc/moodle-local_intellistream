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
 * Table requests from IntelliBoard.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream\services;

use local_intellistream\exporter;
use local_intellistream\repositories\config_repository;

/**
 * An IntelliBoard user asks for a Moodle table to be exported, over the control
 * webhook. This works only while a site administrator has switched on the
 * locally managed setting `allowremotetables` (off by default). The table then
 * goes through the same rules and steps as the site administrator's Add table
 * page ({@see custom_table_service}); there is no approval step.
 *
 * A table switched off on this site (`lockedoff`) is never switched on by a
 * request. Each request and its answer are stored in `local_intellistream_tblreq`.
 *
 * Every answer is HTTP 200 with status `ok` and the result in `detail` and
 * `data`, because the IntelliBoard relay treats any other status as a failure to
 * deliver and keeps only `status`, `detail` and `data`.
 */
class remote_table_requests {
    /** @var string The locally managed setting that allows table requests. */
    const SETTING = 'allowremotetables';
    /** @var string Request table. */
    const TABLE = 'local_intellistream_tblreq';

    /** @var string Result: the table is added (or switched on) and exports. */
    const RESULT_ADDED = 'added';
    /** @var string Result: the table already exports. */
    const RESULT_EXISTS = 'exists';
    /** @var string Result: refused, see the reason. */
    const RESULT_REFUSED = 'refused';

    /** @var string Refusal: the site does not allow table requests. */
    const REASON_DISABLED = 'disabled';
    /** @var string Refusal: the request id was already used for another table. */
    const REASON_BADREQUEST = 'badrequest';
    /** @var string Refusal: the table was switched off on this site. */
    const REASON_LOCKEDOFF = 'lockedoff';
    /** @var string Refusal: the table would not be exported. */
    const REASON_NOTEXPORTABLE = 'notexportable';
    /** @var string Refusal: the table does not fit in the InForm table catalog. */
    const REASON_CATALOGFULL = 'catalogfull';

    /**
     * Whether a site administrator allows table requests from IntelliBoard.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return (int)get_config('local_intellistream', self::SETTING) === 1;
    }

    /**
     * The tables an IntelliBoard user can ask for (names only), and whether requests
     * are allowed.
     *
     * While the setting is off nothing is listed: the names would show IntelliBoard
     * which plugins the site has. While it is on, IntelliBoard lists them as Disabled
     * tables (as with the IntelliData plugin). Only names leave the site: no columns,
     * no rows. Left out: tables that export
     * today, tables switched off on this site, tables that dynamic discovery manages,
     * and tables a request would only be refused for (repoint/duplicate).
     *
     * @return array{allowremotetables:int, names:string[], generated_at:int}
     */
    public static function requestable(): array {
        if (!self::enabled()) {
            return ['allowremotetables' => 0, 'names' => [], 'generated_at' => time()];
        }
        $skip = [];
        foreach (exporter::registry_with_overrides() as $def) {
            if (!empty($def['table'])) {
                $skip[(string)$def['table']] = true;
            }
        }
        foreach ((new config_repository())->get_all() as $datatype => $row) {
            $table = trim((string)($row->custom_table ?? ''));
            if ($table !== '' && (!empty($row->lockedoff) || !empty($row->discovered))) {
                $skip[$table] = true;
            }
            // The same clash checks as a request (custom_table_service::check_conflicts), from
            // the rows already read: a table another datatype points at, and a datatype name
            // that already points at another table, would only be refused.
            if ($table !== '' && $table !== (string)$datatype) {
                $skip[$table] = true;
                $skip[(string)$datatype] = true;
            }
        }
        $names = array_values(array_filter(custom_table_policy::choosable_tables(), function ($t) use ($skip) {
            return !isset($skip[$t]);
        }));
        return ['allowremotetables' => 1, 'names' => $names, 'generated_at' => time()];
    }

    /**
     * Handle one table request.
     *
     * @param array $payload {table, request_id, requester_id, requester_name}
     * @return array{0:int,1:array}
     */
    public static function request(array $payload): array {
        global $DB;

        $table = is_string($payload['table'] ?? null) ? strtolower(trim($payload['table'])) : '';
        $requestid = is_string($payload['request_id'] ?? null) ? strtolower(trim($payload['request_id'])) : '';
        $requesterid = is_string($payload['requester_id'] ?? null)
            ? trim(clean_param($payload['requester_id'], PARAM_TEXT)) : '';
        $requestername = is_string($payload['requester_name'] ?? null)
            ? trim(clean_param($payload['requester_name'], PARAM_TEXT)) : '';
        if ($table === '' || \core_text::strlen($table) > 64) {
            return [400, ['status' => 'error', 'detail' => 'invalid_table']];
        }
        if (!\local_intellistream\window_tool::valid_request_id($requestid)) {
            return [400, ['status' => 'error', 'detail' => 'invalid_request_id']];
        }
        if ($requesterid === '' || \core_text::strlen($requesterid) > 64 || $requestername === '') {
            return [400, ['status' => 'error', 'detail' => 'invalid_requester']];
        }
        $requestername = \core_text::substr($requestername, 0, 255);

        // A repeated delivery gets the stored answer; nothing is done again.
        $stored = $DB->get_record(self::TABLE, ['requestid' => $requestid]);
        if ($stored) {
            return self::stored_reply($stored, $table);
        }

        [$result, $reason] = self::decide($table, $requestername);

        $rec = (object)[
            'requestid'     => $requestid,
            'tablename'     => $table,
            'requesterid'   => $requesterid,
            'requestername' => $requestername,
            'result'        => $result,
            'reason'        => $reason,
            'timecreated'   => time(),
        ];
        try {
            $DB->insert_record(self::TABLE, $rec);
        } catch (\dml_write_exception $e) {
            // The same request arrived twice at the same time: answer with the stored one.
            // No stored row means the write failed for another reason: report that error.
            $stored = $DB->get_record(self::TABLE, ['requestid' => $requestid]);
            if (!$stored) {
                throw $e;
            }
            return self::stored_reply($stored, $table);
        }
        return self::reply($result, $reason, $table);
    }

    /**
     * The answer to a request id that is stored already.
     *
     * @param \stdClass $stored Row of the request table.
     * @param string $table The table asked for in this delivery.
     * @return array{0:int,1:array}
     */
    private static function stored_reply(\stdClass $stored, string $table): array {
        if ($stored->tablename !== $table) {
            // The same request id for another table: not a repeat of the stored request.
            return self::reply(self::RESULT_REFUSED, self::REASON_BADREQUEST, $table);
        }
        return self::reply((string)$stored->result, $stored->reason !== null ? (string)$stored->reason : null, $table);
    }

    /**
     * Decide and apply one request.
     *
     * @param string $table Requested table (lower case, trimmed).
     * @param string $requestername IntelliBoard user name, stored on an added row.
     * @return array{0:string,1:?string} [result, reason]
     */
    private static function decide(string $table, string $requestername): array {
        if (!self::enabled()) {
            return [self::RESULT_REFUSED, self::REASON_DISABLED];
        }
        $refusal = custom_table_policy::check_add($table);
        if ($refusal !== null) {
            return [self::RESULT_REFUSED, $refusal];
        }
        $repo = new config_repository();
        $refusal = custom_table_service::check_conflicts($repo, $table);
        if ($refusal !== null) {
            return [self::RESULT_REFUSED, $refusal];
        }
        if (self::will_export($table)) {
            return [self::RESULT_EXISTS, null];
        }

        $existing = $repo->get($table);
        if ($existing) {
            if (!empty($existing->discovered) || (int)$existing->enabled !== 0) {
                // Discovery manages the row, or it is on and still not exported: a
                // request cannot change why.
                return [self::RESULT_REFUSED, self::REASON_NOTEXPORTABLE];
            }
            if (!empty($existing->lockedoff)) {
                return [self::RESULT_REFUSED, self::REASON_LOCKEDOFF];
            }
        }

        if (in_array($table, custom_table_service::catalog_drops($table), true)) {
            return [self::RESULT_REFUSED, self::REASON_CATALOGFULL];
        }

        if ($existing) {
            // Switched off by IntelliBoard earlier, not on this site: switch it on again.
            $record = (array)$existing;
            unset($record['id']);
            $record['enabled'] = 1;
            $repo->save($table, $record, config_repository::ACTOR_REMOTE);
        } else {
            $columns = custom_table_service::classify_columns($table);
            $usercols = custom_table_service::default_usercols($columns['numeric']);
            custom_table_service::save($repo, $table, (object)[
                'enabled'        => 1,
                'discovered'     => 0,
                'custom_table'   => $table,
                // Every column except the credential columns; the site administrator
                // can narrow it on the edit page.
                'custom_columns' => '',
                'wmcol'          => null,
                'usercols'       => $usercols ? implode(',', $usercols) : null,
                'notes'          => '',
                'origin'         => 'ib',
                'addedby'        => $requestername,
            ], config_repository::ACTOR_REMOTE);
        }

        if (!self::will_export($table)) {
            // Should not happen after the checks above; undo rather than leave a row
            // that IntelliBoard thinks is exported.
            if ($existing) {
                $record = (array)$existing;
                unset($record['id']);
                $repo->save($table, $record, config_repository::ACTOR_REMOTE);
            } else {
                $repo->delete($table);
            }
            return [self::RESULT_REFUSED, self::REASON_NOTEXPORTABLE];
        }
        return [self::RESULT_ADDED, null];
    }

    /**
     * Whether $table is exported, under its own name, from the next run.
     *
     * @param string $table
     * @return bool
     */
    private static function will_export(string $table): bool {
        $registry = exporter::registry_with_overrides();
        return isset($registry[$table]) && (string)($registry[$table]['table'] ?? '') === $table;
    }

    /**
     * Build the webhook answer.
     *
     * @param string $result RESULT_* constant.
     * @param string|null $reason Refusal reason, else null.
     * @param string $table Requested table, for the message.
     * @return array{0:int,1:array}
     */
    private static function reply(string $result, ?string $reason, string $table): array {
        if ($result !== self::RESULT_REFUSED) {
            $message = get_string('remotetable_result_' . $result, 'local_intellistream', s($table));
        } else if (get_string_manager()->string_exists('customtable_reason_' . $reason, 'local_intellistream')) {
            $message = get_string('customtable_reason_' . $reason, 'local_intellistream', s($table));
        } else {
            $message = get_string('remotetable_reason_' . $reason, 'local_intellistream', s($table));
        }
        return [200, [
            'status' => 'ok',
            'action' => 'request_datatype',
            'detail' => $result,
            'data'   => ['result' => $result, 'reason' => $reason, 'message' => $message],
        ]];
    }
}
