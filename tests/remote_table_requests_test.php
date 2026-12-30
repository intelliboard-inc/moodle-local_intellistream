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
use local_intellistream\services\custom_table_policy;
use local_intellistream\services\custom_table_service;
use local_intellistream\services\remote_table_requests;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\services\remote_table_requests::class)]
#[CoversClass(\local_intellistream\services\custom_table_service::class)]
#[CoversClass(\local_intellistream\webhook_commands::class)]
#[CoversClass(\local_intellistream\repositories\config_repository::class)]
/**
 * Tests table requests from IntelliBoard (list_requestable_tables, request_datatype)
 * and the related save_datatype_config and lock rules.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\services\remote_table_requests
 * @covers     \local_intellistream\services\custom_table_service
 * @covers     \local_intellistream\webhook_commands::save_datatype_config
 * @covers     \local_intellistream\repositories\config_repository::save
 */
final class remote_table_requests_test extends \advanced_testcase {
    /** @var string A core table that passes the Add table rules. */
    const TABLE = 'comments';
    /** @var string Another one. */
    const TABLE2 = 'groupings_groups';

    /**
     * Route an action through the webhook dispatcher (signature checks are covered elsewhere).
     *
     * @param string $action
     * @param array $payload
     * @return array [http status, body]
     */
    private function dispatch(string $action, array $payload = []): array {
        $method = new \ReflectionMethod(webhook_commands::class, 'dispatch');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $action, $payload);
    }

    /**
     * A table request payload.
     *
     * @param string $table
     * @param string|null $requestid
     * @return array
     */
    private function req(string $table, ?string $requestid = null): array {
        return [
            'table' => $table,
            'request_id' => $requestid ?? \core\uuid::generate(),
            'requester_id' => '42',
            'requester_name' => 'Jane <b>Doe</b>',
        ];
    }

    /**
     * Whether $table is in the export registry under its own name.
     *
     * @param string $table
     * @return bool
     */
    private function exported(string $table): bool {
        $registry = exporter::registry_with_overrides();
        return isset($registry[$table]) && $registry[$table]['table'] === $table;
    }

    /**
     * The fixture tables pass the Add table rules on this Moodle.
     */
    public function test_fixture_tables_are_eligible(): void {
        $this->resetAfterTest();
        $this->assertNull(custom_table_policy::check_add(self::TABLE));
        $this->assertNull(custom_table_policy::check_add(self::TABLE2));
    }

    /**
     * With the setting off (the default) no name is listed and every request is refused.
     */
    public function test_off_by_default(): void {
        $this->resetAfterTest();
        [$code, $body] = $this->dispatch('list_requestable_tables');
        $this->assertSame(200, $code);
        $this->assertSame('ok', $body['status']);
        $this->assertSame(0, $body['data']['allowremotetables']);
        $this->assertSame([], $body['data']['names']);

        [$code, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame(200, $code);
        $this->assertSame('ok', $body['status']);
        $this->assertSame('refused', $body['detail']);
        $this->assertSame('disabled', $body['data']['reason']);
        $this->assertNotEmpty($body['data']['message']);
        $this->assertNull((new config_repository())->get(self::TABLE));
    }

    /**
     * The setting cannot be written over the control webhook.
     */
    public function test_setting_is_locally_managed(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$code, $body] = $this->dispatch('set_plugin_config', ['name' => 'allowremotetables', 'value' => 1]);
        $this->assertSame(422, $code);
        $this->assertSame('not_writable', $body['detail']);
        $this->assertFalse(remote_table_requests::enabled());
    }

    /**
     * A new eligible table is added at once, marked as added from IntelliBoard, and exports.
     */
    public function test_request_adds_table(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');

        [$code, $list] = $this->dispatch('list_requestable_tables');
        $this->assertSame(200, $code);
        $this->assertSame(1, $list['data']['allowremotetables']);
        $this->assertContains(self::TABLE, $list['data']['names']);
        $this->assertNotContains('user', $list['data']['names']);
        $this->assertNotContains('config_plugins', $list['data']['names']);

        [$code, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame(200, $code);
        $this->assertSame('added', $body['detail']);
        $this->assertNull($body['data']['reason']);
        $this->assertTrue($this->exported(self::TABLE));

        $row = (new config_repository())->get(self::TABLE);
        $this->assertSame('ib', $row->origin);
        $this->assertSame('Jane Doe', $row->addedby);
        $this->assertSame(0, (int)$row->discovered);
        $this->assertSame(0, (int)$row->lockedoff);
        $this->assertSame('', (string)$row->custom_columns);

        // Exporting now, so it leaves the list; a new request answers "exists".
        [, $list] = $this->dispatch('list_requestable_tables');
        $this->assertNotContains(self::TABLE, $list['data']['names']);
        [$code, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame(200, $code);
        $this->assertSame('exists', $body['detail']);

        // The datatype list sent to IntelliBoard does not carry the requester's name.
        foreach (exporter::datatype_config_catalog() as $c) {
            if ($c['datatype'] === self::TABLE) {
                $this->assertArrayNotHasKey('added_by', $c);
            }
        }
    }

    /**
     * Tables the rules refuse are refused with their reason; nothing is stored in config.
     */
    public function test_rules_apply(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        // Each table with the refusal reasons the rules may give for it.
        $cases = [
            'config_plugins' => ['system', 'reserved'],
            'user' => ['builtin', 'reserved'],
            'no_such_table_x' => ['missing'],
            'Bad-Name' => ['name'],
        ];
        foreach ($cases as $table => $reasons) {
            [$code, $body] = $this->dispatch('request_datatype', $this->req($table));
            $this->assertSame(200, $code, $table);
            $this->assertSame('refused', $body['detail'], $table);
            $this->assertContains($body['data']['reason'], $reasons, $table);
            $this->assertNotEmpty($body['data']['message'], $table);
        }
        $this->assertNull((new config_repository())->get('config_plugins'));
    }

    /**
     * Another datatype already exports the table: refused as a duplicate.
     */
    public function test_duplicate_refused(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        (new config_repository())->save('mycomments', (object)['enabled' => 0, 'custom_table' => self::TABLE]);
        // Not offered, since a request would only be refused.
        [, $list] = $this->dispatch('list_requestable_tables');
        $this->assertNotContains(self::TABLE, $list['data']['names']);
        [, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame('refused', $body['detail']);
        $this->assertSame('duplicate', $body['data']['reason']);
    }

    /**
     * A repeated delivery gets the stored answer; the same id for another table is refused.
     */
    public function test_replay(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $id = \core\uuid::generate();
        [, $first] = $this->dispatch('request_datatype', $this->req(self::TABLE, $id));
        [, $again] = $this->dispatch('request_datatype', $this->req(self::TABLE, $id));
        $this->assertSame('added', $first['detail']);
        $this->assertSame('added', $again['detail']);
        $this->assertSame(1, $DB->count_records(remote_table_requests::TABLE, ['requestid' => $id]));

        [, $other] = $this->dispatch('request_datatype', $this->req(self::TABLE2, $id));
        $this->assertSame('refused', $other['detail']);
        $this->assertSame('badrequest', $other['data']['reason']);
        $this->assertNull((new config_repository())->get(self::TABLE2));

        // Stored request rows record who asked.
        $rec = $DB->get_record(remote_table_requests::TABLE, ['requestid' => $id]);
        $this->assertSame('42', $rec->requesterid);
        $this->assertSame('Jane Doe', $rec->requestername);
        $this->assertSame('added', $rec->result);
    }

    /**
     * Malformed payloads are 400.
     */
    public function test_bad_payload(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $good = $this->req(self::TABLE);
        foreach (
            [
            'invalid_table' => array_merge($good, ['table' => '']),
            'invalid_request_id' => array_merge($good, ['request_id' => 'not-a-uuid']),
            'invalid_requester' => array_merge($good, ['requester_id' => '']),
            ] as $detail => $payload
        ) {
            [$code, $body] = $this->dispatch('request_datatype', $payload);
            $this->assertSame(400, $code, $detail);
            $this->assertSame($detail, $body['detail']);
        }
        $this->assertNull((new config_repository())->get(self::TABLE));
    }

    /**
     * A table switched off on the site stays off for IntelliBoard: not listed, refused,
     * and save_datatype_config cannot switch it on. Switching it on again on the site
     * clears the lock.
     */
    public function test_site_switch_off_wins(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $repo = new config_repository();
        $this->dispatch('request_datatype', $this->req(self::TABLE));

        // The site administrator switches it off (edit page = local writer).
        $repo->save(self::TABLE, (object)['enabled' => 0, 'custom_table' => self::TABLE], config_repository::ACTOR_LOCAL);
        $this->assertSame(1, (int)$repo->get(self::TABLE)->lockedoff);

        [, $list] = $this->dispatch('list_requestable_tables');
        $this->assertNotContains(self::TABLE, $list['data']['names']);
        [, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame('refused', $body['detail']);
        $this->assertSame('lockedoff', $body['data']['reason']);
        [$code, $body] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(422, $code);
        $this->assertSame('locally_managed', $body['detail']);
        $this->assertFalse($this->exported(self::TABLE));

        // A webhook save keeps the lock.
        $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'tabletype' => 1]);
        $this->assertSame(1, (int)$repo->get(self::TABLE)->lockedoff);

        // Added again on the Add table page: the site's latest decision clears the lock.
        custom_table_service::save($repo, self::TABLE, (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE, 'origin' => 'site', 'addedby' => null,
        ], config_repository::ACTOR_LOCAL);
        $row = $repo->get(self::TABLE);
        $this->assertSame(0, (int)$row->lockedoff);
        $this->assertSame('site', $row->origin);
        $this->assertNull($row->addedby);
    }

    /**
     * A table IntelliBoard switched off can be switched on again by IntelliBoard, by a
     * request or by the datatype form, while the setting is on.
     */
    public function test_ib_switch_off_can_be_undone_by_ib(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $repo = new config_repository();
        $this->dispatch('request_datatype', $this->req(self::TABLE));
        [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 0]);
        $this->assertSame(200, $code);
        $this->assertSame(0, (int)$repo->get(self::TABLE)->lockedoff);
        $this->assertFalse($this->exported(self::TABLE));

        [, $list] = $this->dispatch('list_requestable_tables');
        $this->assertContains(self::TABLE, $list['data']['names']);
        [, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame('added', $body['detail']);
        $this->assertTrue($this->exported(self::TABLE));
        $this->assertSame('ib', $repo->get(self::TABLE)->origin);

        $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 0]);
        [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(200, $code);
        $this->assertTrue($this->exported(self::TABLE));

        // With the setting off again, IntelliBoard cannot switch it on (0.9.36 rule).
        $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 0]);
        set_config('allowremotetables', 0, 'local_intellistream');
        [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(422, $code);
    }

    /**
     * Turning the setting off stops new requests; tables already added keep exporting.
     */
    public function test_setting_off_keeps_added_tables(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $this->dispatch('request_datatype', $this->req(self::TABLE));
        set_config('allowremotetables', 0, 'local_intellistream');
        $this->assertTrue($this->exported(self::TABLE));
        [, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE2));
        $this->assertSame('disabled', $body['data']['reason']);
    }

    /**
     * A discovered row is not taken over by a request, and its webhook behaviour is
     * the same with the setting on or off.
     */
    public function test_discovered_rows_unchanged(): void {
        $this->resetAfterTest();
        $repo = new config_repository();
        $repo->save(self::TABLE2, (object)['enabled' => 0, 'discovered' => 1, 'custom_table' => self::TABLE2]);
        foreach ([0, 1] as $setting) {
            set_config('allowremotetables', $setting, 'local_intellistream');
            [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE2, 'enableexport' => 1]);
            $this->assertSame(200, $code, "setting {$setting}");
            $this->assertSame(1, (int)$repo->get(self::TABLE2)->enabled);
            $this->dispatch('save_datatype_config', ['datatype' => self::TABLE2, 'enableexport' => 0]);
        }
        set_config('allowremotetables', 1, 'local_intellistream');
        [, $list] = $this->dispatch('list_requestable_tables');
        $this->assertNotContains(self::TABLE2, $list['data']['names']);
        [, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE2));
        $this->assertSame('refused', $body['detail']);
        $this->assertSame('notexportable', $body['data']['reason']);
        $this->assertSame(1, (int)$repo->get(self::TABLE2)->discovered);
    }

    /**
     * config_repository::save() stores origin and addedby, and takes lockedoff from the
     * writer only (never from the record).
     */
    public function test_repository_lock_and_origin(): void {
        $this->resetAfterTest();
        $repo = new config_repository();
        $repo->save(self::TABLE, (object)[
            'enabled' => 0, 'custom_table' => self::TABLE, 'origin' => 'ib', 'addedby' => 'X', 'lockedoff' => 1,
        ], config_repository::ACTOR_REMOTE);
        $row = $repo->get(self::TABLE);
        $this->assertSame('ib', $row->origin);
        $this->assertSame('X', $row->addedby);
        $this->assertSame(0, (int)$row->lockedoff, 'lockedoff is never taken from the record');

        $repo->save(self::TABLE, (object)['enabled' => 0], config_repository::ACTOR_LOCAL);
        $this->assertSame(1, (int)$repo->get(self::TABLE)->lockedoff);
        $repo->save(self::TABLE, (object)['enabled' => 0], config_repository::ACTOR_SYSTEM);
        $this->assertSame(1, (int)$repo->get(self::TABLE)->lockedoff);
        $repo->save(self::TABLE, (object)['tabletype' => 1], config_repository::ACTOR_LOCAL);
        $this->assertSame(1, (int)$repo->get(self::TABLE)->lockedoff, 'no enabled field, no change');
        $repo->save(self::TABLE, (object)['enabled' => 1], config_repository::ACTOR_LOCAL);
        $this->assertSame(0, (int)$repo->get(self::TABLE)->lockedoff);
    }

    /**
     * Fill the InForm catalog with older added tables until one more TABLE2 entry
     * does not fit. self::TABLE has more columns than TABLE2, so it does not fit either.
     *
     * Each filler is a datatype that exports TABLE2 (the custom-table rules allow
     * that; only the add paths refuse it), so the test needs no large table.
     *
     * @return void
     */
    private function fill_catalog(): void {
        global $DB;
        $entry = function (string $table): int {
            $catalog = exporter::inform_dyn_schema_catalog(['x' => ['table' => $table, 'columns' => '*']], true);
            return strlen(json_encode($catalog));
        };
        $filler = $entry(self::TABLE2);
        $this->assertGreaterThan($filler, $entry(self::TABLE), 'TABLE must need more room than TABLE2');

        $base = strlen(json_encode(exporter::inform_dyn_schema_catalog(exporter::registry_with_overrides(), true)));
        $n = max(0, intdiv(\local_intellistream\buffer::MAX_EVENT_BYTES - $base, $filler) - 3);
        $row = function (int $i): \stdClass {
            return (object)[
                'datatype' => 'zzfill_' . $i, 'enabled' => 1, 'discovered' => 0, 'custom_table' => self::TABLE2,
                'lockedoff' => 0, 'timecreated' => 1, 'timemodified' => 1,
            ];
        };
        $DB->insert_records(config_repository::TABLE, array_map($row, range(1, max(1, $n))));
        exporter::reset_registry_cache();
        // Add one filler at a time while one more still fits.
        while (custom_table_service::catalog_drops(self::TABLE2, 'zzfill_' . ($n + 1)) === []) {
            $n++;
            $DB->insert_record(config_repository::TABLE, $row($n));
            exporter::reset_registry_cache();
        }
    }

    /**
     * A request is refused when the table does not fit in the InForm catalog, and
     * nothing is added: an older table is never pushed out.
     */
    public function test_request_refused_when_catalog_full(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $this->fill_catalog();

        [$code, $body] = $this->dispatch('request_datatype', $this->req(self::TABLE));
        $this->assertSame(200, $code);
        $this->assertSame('refused', $body['detail']);
        $this->assertSame('catalogfull', $body['data']['reason']);
        $this->assertNull((new config_repository())->get(self::TABLE));
        $this->assertFalse($this->exported(self::TABLE));
    }

    /**
     * The datatype form cannot switch on an added table that does not fit in the
     * InForm catalog either; a save that leaves an on table on still works.
     */
    public function test_switch_on_refused_when_catalog_full(): void {
        $this->resetAfterTest();
        set_config('allowremotetables', 1, 'local_intellistream');
        $repo = new config_repository();
        $repo->save(self::TABLE, (object)['enabled' => 0, 'custom_table' => self::TABLE], config_repository::ACTOR_REMOTE);
        $this->fill_catalog();

        [$code, $body] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(422, $code);
        $this->assertSame('catalogfull', $body['detail']);
        $this->assertSame(0, (int)$repo->get(self::TABLE)->enabled);

        // Already on: no change, so no size check and no refusal.
        $repo->save(self::TABLE, (object)['enabled' => 1], config_repository::ACTOR_REMOTE);
        [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(200, $code);
    }

    /**
     * A switch-on by IntelliBoard (request or datatype form) is written to the site's
     * log; a switch-on by the site is not logged by the repository.
     */
    public function test_remote_switch_on_is_logged(): void {
        global $DB;
        $this->resetAfterTest();
        $repo = new config_repository();
        $logged = function (): int {
            global $DB;
            return $DB->count_records_select(
                'local_intellistream_logs',
                'type = :type AND datatype = :dt AND ' . $DB->sql_compare_text('details') . ' = ' . $DB->sql_compare_text(':d'),
                ['type' => 'config', 'dt' => self::TABLE, 'd' => 'enabled=1 by=remote']
            );
        };
        $repo->save(self::TABLE, (object)['enabled' => 0, 'custom_table' => self::TABLE], config_repository::ACTOR_REMOTE);
        $repo->save(self::TABLE, (object)['enabled' => 1], config_repository::ACTOR_LOCAL);
        $repo->save(self::TABLE, (object)['enabled' => 1], config_repository::ACTOR_REMOTE);
        $this->assertSame(0, $logged(), 'no change, or a change by the site, is not logged here');

        $repo->save(self::TABLE, (object)['enabled' => 0], config_repository::ACTOR_REMOTE);
        $repo->save(self::TABLE, (object)['enabled' => 1], config_repository::ACTOR_REMOTE);
        $this->assertSame(1, $logged());

        set_config('allowremotetables', 1, 'local_intellistream');
        $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 0]);
        [$code] = $this->dispatch('save_datatype_config', ['datatype' => self::TABLE, 'enableexport' => 1]);
        $this->assertSame(200, $code);
        $this->assertSame(2, $logged());
        $this->assertTrue($DB->record_exists('local_intellistream_config', ['datatype' => self::TABLE, 'enabled' => 1]));
    }

    /**
     * The privacy provider declares the request table.
     */
    public function test_privacy_declares_requests(): void {
        $collection = privacy\provider::get_metadata(new \core_privacy\local\metadata\collection('local_intellistream'));
        $found = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === remote_table_requests::TABLE) {
                $found = $item;
            }
        }
        $this->assertNotNull($found);
        $this->assertArrayHasKey('requestername', $found->get_privacy_fields());
        $config = null;
        foreach ($collection->get_collection() as $item) {
            if ($item->get_name() === config_repository::TABLE) {
                $config = $item;
            }
        }
        $this->assertNotNull($config);
        $this->assertArrayHasKey('addedby', $config->get_privacy_fields());
    }

    /**
     * The log cleanup also removes old table requests.
     */
    public function test_cleanup_removes_old_requests(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('loglifetime', 10, 'local_intellistream');
        $base = ['tablename' => 't', 'requesterid' => '1', 'requestername' => 'n', 'result' => 'refused'];
        $DB->insert_record(remote_table_requests::TABLE, (object)($base + [
            'requestid' => \core\uuid::generate(), 'timecreated' => time() - 20 * DAYSECS,
        ]));
        $DB->insert_record(remote_table_requests::TABLE, (object)($base + [
            'requestid' => \core\uuid::generate(), 'timecreated' => time(),
        ]));
        ob_start();
        (new task\cleanup_logs())->execute();
        ob_end_clean();
        $this->assertSame(1, $DB->count_records(remote_table_requests::TABLE));
    }
}
