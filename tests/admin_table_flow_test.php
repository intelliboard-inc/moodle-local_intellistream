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

#[CoversClass(\local_intellistream\webhook_commands::class)]
#[CoversClass(\local_intellistream\exporter::class)]
#[CoversClass(\local_intellistream\repositories\config_repository::class)]
/**
 * Tests the control webhook, catalog and config behaviour for admin-added tables.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\webhook_commands::save_datatype_config
 * @covers     \local_intellistream\exporter::fit_inform_catalog
 * @covers     \local_intellistream\repositories\config_repository::save
 */
final class admin_table_flow_test extends \advanced_testcase {
    /**
     * Call the webhook action directly (signature checks are covered elsewhere).
     *
     * @param array $payload
     * @return array [http status, body]
     */
    private function webhook(array $payload): array {
        $method = new \ReflectionMethod(webhook_commands::class, 'save_datatype_config');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $payload);
    }

    /**
     * The payload the IntelliBoard datatype form posts for a non-required row:
     * both fields, from the displayed checkbox state.
     *
     * @param string $datatype
     * @param int $shown Displayed exportenabled.
     * @return array
     */
    private function formpost(string $datatype, int $shown): array {
        return ['datatype' => $datatype, 'status' => $shown, 'enableexport' => $shown, 'tabletype' => 1];
    }

    /**
     * Enabled flag of a row.
     *
     * @param string $datatype
     * @return int
     */
    private function enabled(string $datatype): int {
        return (int)(new config_repository())->get($datatype)->enabled;
    }

    /**
     * An unchanged save of an enabled admin table succeeds and changes nothing.
     */
    public function test_unchanged_save_of_enabled_admin_table(): void {
        $this->resetAfterTest();
        (new config_repository())->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments']);
        [$code] = $this->webhook($this->formpost('comments', 1));
        $this->assertSame(200, $code);
        $this->assertSame(1, $this->enabled('comments'));
    }

    /**
     * The webhook can switch an admin table off, but not back on.
     */
    public function test_webhook_can_disable_but_not_enable_admin_table(): void {
        $this->resetAfterTest();
        (new config_repository())->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments']);
        [$code] = $this->webhook($this->formpost('comments', 0));
        $this->assertSame(200, $code);
        $this->assertSame(0, $this->enabled('comments'));

        [$code, $body] = $this->webhook($this->formpost('comments', 1));
        $this->assertSame(422, $code);
        $this->assertSame('locally_managed', $body['detail']);
        $this->assertNotEmpty($body['data']);
        $this->assertSame(0, $this->enabled('comments'));

        // An unchanged save of the disabled row is no change, not an error.
        [$code] = $this->webhook($this->formpost('comments', 0));
        $this->assertSame(200, $code);
    }

    /**
     * Switching off is always applied, also for a row that fails the custom-table
     * rules (it then stays off if the table later passes them).
     */
    public function test_switch_off_of_refused_admin_row_is_applied(): void {
        $this->resetAfterTest();
        (new config_repository())->save('ibv_cfg', (object)['enabled' => 1, 'custom_table' => 'config_plugins']);
        [$code] = $this->webhook($this->formpost('ibv_cfg', 0));
        $this->assertSame(200, $code);
        $this->assertSame(0, $this->enabled('ibv_cfg'));
    }

    /**
     * A value other than 0 or 1 counts as on, so it cannot switch on an admin table.
     */
    public function test_other_values_cannot_switch_on_admin_table(): void {
        $this->resetAfterTest();
        (new config_repository())->save('comments', (object)['enabled' => 0, 'custom_table' => 'comments']);
        foreach ([2, -1, '7'] as $value) {
            [$code, $body] = $this->webhook(['datatype' => 'comments', 'enableexport' => $value]);
            $this->assertSame(422, $code, (string)$value);
            $this->assertSame('locally_managed', $body['detail']);
            $this->assertSame(0, $this->enabled('comments'));
        }
    }

    /**
     * Discovered rows keep their existing webhook behaviour.
     */
    public function test_discovered_row_unchanged(): void {
        $this->resetAfterTest();
        (new config_repository())->save('forum_read', (object)[
            'enabled' => 0, 'discovered' => 1, 'custom_table' => 'forum_read',
        ]);
        [$code] = $this->webhook(['datatype' => 'forum_read', 'enableexport' => 1]);
        $this->assertSame(200, $code);
        $this->assertSame(1, $this->enabled('forum_read'));
    }

    /**
     * A tabletype-only save of an admin table still works.
     */
    public function test_tabletype_only_save(): void {
        $this->resetAfterTest();
        (new config_repository())->save('comments', (object)['enabled' => 0, 'custom_table' => 'comments']);
        [$code] = $this->webhook(['datatype' => 'comments', 'tabletype' => 1]);
        $this->assertSame(200, $code);
        $this->assertSame(1, (int)(new config_repository())->get('comments')->tabletype);
        $this->assertSame(0, $this->enabled('comments'));
    }

    /**
     * Over the cap, custom entries go newest first; built-ins and older custom
     * entries stay.
     */
    public function test_catalog_fit_drops_newest_custom_first(): void {
        $this->resetAfterTest();
        global $DB;
        $repo = new config_repository();
        $repo->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments']);
        $repo->save('forum_read', (object)['enabled' => 1, 'custom_table' => 'forum_read']);
        $DB->set_field(config_repository::TABLE, 'timecreated', 1000, ['datatype' => 'comments']);
        $DB->set_field(config_repository::TABLE, 'timecreated', 2000, ['datatype' => 'forum_read']);

        $big = str_repeat('x', 400000);
        $record = ['entity' => 'inform_dyn_schema', 'entity_data' => [
            'user'       => ['name' => 'user', 'pad' => $big],
            'comments'   => ['name' => 'comments', 'pad' => $big],
            'forum_read' => ['name' => 'forum_read', 'pad' => $big],
        ]];
        $dropped = exporter::fit_inform_catalog($record);
        $this->assertSame(['forum_read'], $dropped);
        $this->assertArrayHasKey('user', $record['entity_data']);
        $this->assertArrayHasKey('comments', $record['entity_data']);

        // A table being previewed counts as the newest of all.
        $record['entity_data']['forum_read'] = ['name' => 'forum_read', 'pad' => $big];
        $record['entity_data']['groupings_groups'] = ['name' => 'groupings_groups', 'pad' => $big];
        $dropped = exporter::fit_inform_catalog($record, ['groupings_groups']);
        $this->assertSame(['groupings_groups', 'forum_read'], $dropped);
    }

    /**
     * Under the cap nothing is dropped.
     */
    public function test_catalog_fit_noop_under_cap(): void {
        $this->resetAfterTest();
        $record = ['entity_data' => ['user' => ['name' => 'user'], 'comments' => ['name' => 'comments']]];
        $this->assertSame([], exporter::fit_inform_catalog($record));
        $this->assertCount(2, $record['entity_data']);
    }

    /**
     * The catalog timer is reset by a real change only.
     */
    public function test_catalog_timer_reset_on_real_change_only(): void {
        $this->resetAfterTest();
        $repo = new config_repository();
        set_config(sweep::INFORM_KEY, 12345, 'local_intellistream');
        $repo->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments']);
        $this->assertFalse(get_config('local_intellistream', sweep::INFORM_KEY), 'insert resets');

        set_config(sweep::INFORM_KEY, 12345, 'local_intellistream');
        $repo->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments', 'notes' => 'n']);
        $this->assertSame('12345', get_config('local_intellistream', sweep::INFORM_KEY), 'no catalog change');

        $repo->save('comments', (object)['enabled' => 0]);
        $this->assertFalse(get_config('local_intellistream', sweep::INFORM_KEY), 'disable resets');
    }

    /**
     * A chosen change-time column reaches the registry entry; a credential-named
     * one does not.
     */
    public function test_wmcol_passes_through(): void {
        $this->resetAfterTest();
        $repo = new config_repository();
        $repo->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments', 'wmcol' => 'timecreated']);
        $repo->save('forum_read', (object)['enabled' => 1, 'custom_table' => 'forum_read', 'wmcol' => 'reset_token']);
        $reg = exporter::registry_with_overrides();
        $this->assertSame('timecreated', $reg['comments']['wmcol']);
        $this->assertArrayNotHasKey('wmcol', $reg['forum_read']);
    }

    /**
     * The change-time and user columns must be in an explicit column list, on the add
     * page and later on the edit page.
     */
    public function test_chosen_columns_must_be_exported(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $numeric = ['userid' => 'userid', 'authorid' => 'authorid', 'modified' => 'modified'];
        $form = new \local_intellistream\form\add_table(null, ['table' => 'comments', 'numericcolumns' => $numeric]);
        $base = ['table' => 'comments', 'notes' => ''];

        $errors = $form->validation($base + ['custom_columns' => '', 'wmcol' => 'modified', 'usercols' => ['authorid']], []);
        $this->assertSame([], $errors, 'an empty list exports every column');

        $errors = $form->validation($base + ['custom_columns' => "id\nuserid, Modified", 'wmcol' => 'modified',
            'usercols' => ['userid']], []);
        $this->assertSame([], $errors, 'listed (case does not matter)');

        $errors = $form->validation($base + ['custom_columns' => 'id, content', 'wmcol' => 'modified',
            'usercols' => ['userid', 'authorid']], []);
        $this->assertArrayHasKey('wmcol', $errors);
        $this->assertArrayHasKey('usercols', $errors);
        $this->assertStringContainsString('userid, authorid', $errors['usercols']);

        $edit = new \local_intellistream\form\edit_config(null, ['datatype' => 'comments', 'table' => 'comments',
            'keepcolumns' => ['modified', 'authorid']]);
        $errors = $edit->validation(['datatype' => 'comments', 'custom_columns' => 'id, modified'], []);
        $this->assertArrayHasKey('custom_columns', $errors);
        $this->assertSame([], $edit->validation(['datatype' => 'comments', 'custom_columns' => ''], []));
        $this->assertSame([], $edit->validation(['datatype' => 'comments', 'custom_columns' => 'modified authorid'], []));
    }

    /**
     * A buffered row of an added table is matched to the users in the columns the
     * administrator chose, as well as userid.
     */
    public function test_privacy_user_columns(): void {
        $this->resetAfterTest();
        $method = new \ReflectionMethod(\local_intellistream\local\buffer_privacy::class, 'record_user_ids');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $rec = ['record_type' => 'entity_snapshot', 'entity' => 'comments',
            'entity_data' => ['id' => 1, 'userid' => 5, 'authorid' => 7, 'itemid' => 9]];

        (new config_repository())->save('comments', (object)['enabled' => 1, 'custom_table' => 'comments']);
        $ids = $method->invoke(null, $rec);
        sort($ids);
        $this->assertSame([5], $ids);

        (new config_repository())->save('comments', (object)['usercols' => 'authorid']);
        $ids = $method->invoke(null, $rec);
        sort($ids);
        $this->assertSame([5, 7], $ids);
    }
}
