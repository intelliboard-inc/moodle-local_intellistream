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

use local_intellistream\local\system_tables;
use local_intellistream\services\custom_table_policy;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\services\custom_table_policy::class)]
#[CoversClass(\local_intellistream\local\system_tables::class)]
/**
 * Tests the rules that decide which Moodle tables may back a custom entity.
 *
 * Fixtures are core tables present on every supported Moodle version: `comments`
 * and `forum_read` may be added, `user` backs a built-in entity, `config_plugins`,
 * `user_devices` and `notifications` are on the system list.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\services\custom_table_policy
 * @covers     \local_intellistream\local\system_tables
 */
final class custom_table_policy_test extends \advanced_testcase {
    /**
     * An ordinary core table outside the registry may be added.
     */
    public function test_ordinary_table_may_be_added(): void {
        $this->resetAfterTest();
        $this->assertNull(custom_table_policy::check_add('comments'));
        $this->assertNull(custom_table_policy::check('comments', 'comments'));
    }

    /**
     * forum_read is allowed: the legacy plugin offered it in practice.
     */
    public function test_forum_read_is_allowed(): void {
        $this->resetAfterTest();
        $this->assertFalse(system_tables::is_excluded('forum_read'));
        $this->assertNull(custom_table_policy::check_add('forum_read'));
    }

    /**
     * Names that are not plain lower-case table names are refused on add.
     */
    public function test_bad_names_are_refused_on_add(): void {
        $this->resetAfterTest();
        foreach (['', 'Comments', 'mdl-comments', '1comments', 'comments;', 'a' . str_repeat('b', 49)] as $name) {
            $this->assertSame(custom_table_policy::REASON_NAME, custom_table_policy::check_add($name), $name);
        }
    }

    /**
     * The name rule applies on add only: a stored row whose datatype differs from
     * its table is still checked on the table.
     */
    public function test_stored_row_with_other_datatype_is_checked_on_table(): void {
        $this->resetAfterTest();
        $this->assertNull(custom_table_policy::check('My-Alias', 'comments'));
    }

    /**
     * A table that does not exist is refused.
     */
    public function test_missing_table_is_refused(): void {
        $this->resetAfterTest();
        $this->assertSame(custom_table_policy::REASON_MISSING, custom_table_policy::check_add('no_such_table_ibv'));
    }

    /**
     * A table that backs a built-in entity is refused, so a custom row cannot
     * export it whole and bypass its curated column list.
     */
    public function test_builtin_table_is_refused(): void {
        $this->resetAfterTest();
        $this->assertSame(custom_table_policy::REASON_BUILTIN, custom_table_policy::check_add('user'));
        $this->assertSame(custom_table_policy::REASON_BUILTIN, custom_table_policy::check('alias', 'forum_posts'));
    }

    /**
     * A `window_` datatype is reserved.
     */
    public function test_reserved_datatype_is_refused(): void {
        $this->resetAfterTest();
        $this->assertSame(custom_table_policy::REASON_RESERVED, custom_table_policy::check('window_x', 'comments'));
    }

    /**
     * System tables are refused, by exact name and by prefix.
     */
    public function test_system_tables_are_refused(): void {
        $this->resetAfterTest();
        foreach (['config_plugins', 'user_devices', 'notifications', 'external_tokens', 'sessions'] as $table) {
            $this->assertSame(custom_table_policy::REASON_SYSTEM, custom_table_policy::check_add($table), $table);
        }
        $this->assertTrue(system_tables::is_excluded('local_intellistream_config'));
        $this->assertTrue(system_tables::is_excluded('message_read'));
        $this->assertTrue(system_tables::is_excluded('ai_providers'));
        $this->assertTrue(system_tables::is_excluded('tool_mfa_secrets'));
        $this->assertTrue(system_tables::is_excluded('enrol_lti_users'));
        $this->assertTrue(system_tables::is_excluded('post'));
        $this->assertTrue(system_tables::is_excluded('tiny_autosave'));
        $this->assertTrue(system_tables::is_excluded('chat_messages_current'));
        $this->assertTrue(system_tables::is_excluded('scorm_aicc_session'));
        $this->assertFalse(system_tables::is_excluded('posts'));
        $this->assertFalse(system_tables::is_excluded('hsuforum_posts'));
        $this->assertFalse(system_tables::is_excluded('ouwiki_versions'));
    }

    /**
     * Third-party settings, token and mail stores are refused; the third-party tables
     * of the IntelliData parity case are not.
     */
    public function test_third_party_stores_are_refused(): void {
        $refused = [
            'plagiarism_turnitin_config', 'block_quickmail_config', 'local_o365_token', 'local_oauth_clients',
            'local_oauth_authorization_codes', 'local_mail_messages', 'workshopform_rubric_config',
            'some_plugin_settings', 'some_plugin_tokens', 'some_plugin_secrets',
        ];
        foreach ($refused as $table) {
            $this->assertTrue(system_tables::is_excluded($table), $table);
        }
        $allowed = [
            'hsuforum', 'hsuforum_digests', 'hsuforum_discussions', 'hsuforum_posts', 'hsuforum_queue',
            'hsuforum_read', 'hsuforum_subscriptions', 'hsuforum_subscriptions_disc', 'hsuforum_track_prefs',
            'local_o365_coursespsite', 'local_o365_spgroupassign', 'local_o365_spgroupdata',
            'tool_certificate_issues', 'block_coupon',
        ];
        foreach ($allowed as $table) {
            $this->assertFalse(system_tables::is_excluded($table), $table);
        }
    }

    /**
     * Every pattern is a plain table name or a prefix ending in one `*`, with no
     * stray whitespace (the legacy list had a tab that disabled one entry).
     */
    public function test_patterns_are_clean(): void {
        foreach (system_tables::PATTERNS as $pattern) {
            // PHPUnit 7.5 (Moodle 3.9) has no assertMatchesRegularExpression().
            $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]*\*?$/', $pattern), $pattern);
        }
        foreach (system_tables::SUFFIXES as $suffix) {
            $this->assertSame(1, preg_match('/^_[a-z]+$/', $suffix), $suffix);
        }
    }

    /**
     * A table without a numeric `id` primary key is refused.
     */
    public function test_table_without_id_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('ibv_noid_fixture');
        $table->add_field('code', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
        $table->add_field('name', XMLDB_TYPE_CHAR, '50', null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['code']);
        $dbman->create_table($table);
        try {
            $DB->reset_caches();
            $this->assertSame(custom_table_policy::REASON_NOID, custom_table_policy::check_add('ibv_noid_fixture'));
        } finally {
            $dbman->drop_table($table);
        }
    }

    /**
     * The choice list holds addable tables and none of the refused kinds.
     */
    public function test_choosable_tables(): void {
        $this->resetAfterTest();
        $tables = custom_table_policy::choosable_tables();
        $this->assertContains('comments', $tables);
        $this->assertContains('forum_read', $tables);
        $this->assertNotContains('user', $tables);
        $this->assertNotContains('config_plugins', $tables);
        $this->assertNotContains('local_intellistream_config', $tables);
        $this->assertNotContains('logstore_standard_log', $tables);
    }
}
