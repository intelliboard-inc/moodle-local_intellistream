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
 * Tests the credential-name rule for tables a site administrator added.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\exporter::is_admin_table_credential
 * @covers     \local_intellistream\exporter::strip_forbidden_columns
 */
final class admin_table_credential_test extends \advanced_testcase {
    /**
     * Run the protected registry filter.
     *
     * @param array $registry
     * @return array
     */
    private function strip(array $registry): array {
        $method = new \ReflectionMethod(exporter::class, 'strip_forbidden_columns');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        return $method->invoke(null, $registry);
    }

    /**
     * Credential names match by whole part or known whole name; ordinary data does not.
     */
    public function test_name_matching(): void {
        foreach (
            ['password', 'reset_token', 'api_secret', 'pass_hash', 'chat_sid', 'pushid', 'api_key', 'access_token',
            'consumerkey256', 'legacyconsumerkey', 'SESSION_ID', 'Secret', 'license_key', 'licensekey', 'pass',
            'user_pin', 'otp', 'join_url', 'credentials', 'hacpsession',
            'studentpassword', 'apisecret', 'usepassword', 'apitoken', 'tokentype', 'accesstokenurl',
            'authorization_code', 'submission_code', 'verificationcode', 'activation_code', 'couponcode'] as $name
        ) {
            $this->assertTrue(exporter::is_admin_table_credential($name), $name);
        }
        foreach (
            ['id', 'contenthash', 'pathnamehash', 'considered', 'outside', 'message', 'userid',
            'timemodified', 'modified', 'subject', 'keywords', 'passed', 'pinned', 'url', 'code', 'coursecode'] as $name
        ) {
            $this->assertFalse(exporter::is_admin_table_credential($name), $name);
        }
    }

    /**
     * Verification and coupon codes with a generic name are blocked on their own table.
     */
    public function test_generic_code_columns_blocked_per_table(): void {
        $this->assertSame(['code'], exporter::FORBIDDEN_TABLE_COLUMNS['tool_certificate_issues']);
        $this->assertSame(['submission_code'], exporter::FORBIDDEN_TABLE_COLUMNS['block_coupon']);
    }

    /**
     * The rule applies to admin-added entries only; other entries keep columns
     * that are not on the whole-name lists.
     */
    public function test_rule_applies_to_admin_tables_only(): void {
        $this->resetAfterTest();
        $columns = 'id, reset_token, tokentype, contenthash, considered, api_key, content';
        $out = $this->strip([
            'admin' => ['table' => 'comments', 'columns' => $columns, 'admintable' => true],
            'other' => ['table' => 'comments', 'columns' => $columns],
        ]);
        $this->assertSame('id, contenthash, considered, content', $out['admin']['columns']);
        $this->assertSame($columns, $out['other']['columns']);
    }

    /**
     * A whole-row admin entry loses a credential column found in the live schema.
     */
    public function test_whole_row_admin_entry(): void {
        $this->resetAfterTest();
        (new config_repository())->save('course_request', (object)[
            'enabled' => 1, 'discovered' => 0, 'custom_table' => 'course_request',
        ]);
        $reg = exporter::registry_with_overrides();
        $this->assertArrayHasKey('course_request', $reg);
        $cols = array_map('trim', explode(',', $reg['course_request']['columns']));
        $this->assertNotContains('password', $cols);
        $this->assertContains('id', $cols);
        $this->assertContains('fullname', $cols);
    }
}
