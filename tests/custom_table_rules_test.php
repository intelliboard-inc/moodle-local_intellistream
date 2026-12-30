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

#[CoversClass(\local_intellistream\services\config_service::class)]
#[CoversClass(\local_intellistream\exporter::class)]
/**
 * Tests that the custom-table rules hold wherever a custom row is used.
 *
 * A row can reach the config table by the add page, by discovery or by a direct
 * database write; the export registry and the datatype catalog must treat it the
 * same way in each case.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\services\config_service::apply_overrides_to_registry
 * @covers     \local_intellistream\exporter::datatype_config_catalog
 */
final class custom_table_rules_test extends \advanced_testcase {
    /**
     * Save a config row through the repository.
     *
     * @param string $datatype
     * @param array $fields
     */
    private function row(string $datatype, array $fields): void {
        (new config_repository())->save($datatype, (object)($fields + ['enabled' => 1, 'discovered' => 0]));
    }

    /**
     * Catalog entry for one datatype.
     *
     * @param string $datatype
     * @return array|null
     */
    private function catalog_entry(string $datatype): ?array {
        foreach (exporter::datatype_config_catalog() as $entry) {
            if ($entry['datatype'] === $datatype) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * A custom row on an ordinary table is exported and flagged as admin-added.
     */
    public function test_ordinary_custom_row_is_exported(): void {
        $this->resetAfterTest();
        $this->row('comments', ['custom_table' => 'comments']);
        $reg = exporter::registry_with_overrides();
        $this->assertArrayHasKey('comments', $reg);
        $this->assertSame('comments', $reg['comments']['table']);
        $this->assertTrue($reg['comments']['admintable']);
        $this->assertSame(1, $this->catalog_entry('comments')['exportenabled']);
    }

    /**
     * Rows aimed at a system table, a built-in's table or a missing table are
     * never exported and are listed as not exporting.
     */
    public function test_refused_custom_rows_are_not_exported(): void {
        $this->resetAfterTest();
        $refused = [
            'ibv_cfg'     => 'config_plugins',
            'ibv_devices' => 'user_devices',
            'ibv_user'    => 'user',
            'ibv_own'     => 'local_intellistream_config',
            'ibv_missing' => 'no_such_table_ibv',
        ];
        foreach ($refused as $datatype => $table) {
            $this->row($datatype, ['custom_table' => $table]);
        }
        $reg = exporter::registry_with_overrides();
        foreach ($refused as $datatype => $table) {
            $this->assertArrayNotHasKey($datatype, $reg, $table);
            $entry = $this->catalog_entry($datatype);
            if ($entry !== null) {
                $this->assertSame(0, $entry['exportenabled'], $table);
            }
        }
    }

    /**
     * A discovered custom row keeps its discovery gate, passes the same rules and
     * is not flagged as admin-added.
     */
    public function test_discovered_custom_row(): void {
        $this->resetAfterTest();
        $this->row('forum_read', ['custom_table' => 'forum_read', 'discovered' => 1]);
        set_config('dynamicdiscoveryexport', 0, 'local_intellistream');
        exporter::reset_registry_cache();
        $this->assertArrayNotHasKey('forum_read', exporter::registry_with_overrides());
        set_config('dynamicdiscoveryexport', 1, 'local_intellistream');
        exporter::reset_registry_cache();
        $reg = exporter::registry_with_overrides();
        $this->assertArrayHasKey('forum_read', $reg);
        $this->assertArrayNotHasKey('admintable', $reg['forum_read']);
    }

    /**
     * A disabled custom row is not exported.
     */
    public function test_disabled_custom_row(): void {
        $this->resetAfterTest();
        $this->row('comments', ['custom_table' => 'comments', 'enabled' => 0]);
        $this->assertArrayNotHasKey('comments', exporter::registry_with_overrides());
        $this->assertSame(0, $this->catalog_entry('comments')['exportenabled']);
    }

    /**
     * Built-in entities are unchanged by the custom-table rules.
     */
    public function test_builtins_unchanged(): void {
        $this->resetAfterTest();
        $before = exporter::registry_with_overrides();
        $this->row('ibv_cfg', ['custom_table' => 'config_plugins']);
        $this->row('comments', ['custom_table' => 'comments']);
        $after = exporter::registry_with_overrides();
        unset($after['comments']);
        $this->assertSame($before, $after);
    }
}
