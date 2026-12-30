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
 * Moodle tables that may never become an admin-added export entity.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream\local;

/**
 * Tables a site administrator cannot add as a custom export entity.
 *
 * The list covers Moodle core tables that hold credentials, keys, tokens, sessions,
 * site or plugin configuration, message bodies, private drafts and notes, caches,
 * logs and this plugin's own state, a few known third-party credential and mail
 * stores, and any table whose name ends like a settings or token store
 * ({@see SUFFIXES}). Other third-party tables are not known to it.
 * It applies only to custom entities (a `custom_table` row that is not a built-in
 * registry entry); the curated registry entities are not affected by it.
 *
 * A pattern that ends in `*` matches every table whose name starts with the text
 * before it; any other pattern matches one table name exactly. Table names are
 * unprefixed Moodle names (no `$CFG->prefix`).
 */
class system_tables {
    /** @var string[] Exclusion patterns. */
    const PATTERNS = [
        'adminpresets*',
        'ai_*',
        'analytics_*',
        'assign_overrides',
        'assign_plugin_config',
        'assign_user_mapping',
        'assignfeedback*',
        'assignment*',
        'assignsubmission*',
        'auth_*',
        'backup_*',
        'badge_backpack',
        'badge_backpack_oauth2',
        'badge_criteria',
        'badge_criteria_met',
        'badge_criteria_param',
        'badge_endorsement',
        'badge_external',
        'badge_external_backpack',
        'badge_external_identifier',
        'block_instances',
        'blog*',
        'cache_*',
        'capabilities',
        'chat_messages_current',
        'config*',
        'contentbank_content',
        'context_temp',
        'editor_*',
        'enrol_lti_*',
        'event_subscriptions',
        'events_*',
        'external_*',
        'favourite',
        'file_conversion',
        'files*',
        'filter_*',
        'forum_digests',
        'forum_discussion_subs',
        'forum_grades',
        'forum_queue',
        'forum_subscriptions',
        'forum_track_prefs',
        'grade_categories*',
        'grade_grades_history',
        'grade_import*',
        'grade_items_history',
        'grade_outcomes*',
        'grade_settings',
        'h5p_contents_libraries',
        'h5p_libraries*',
        'h5p_library*',
        'infected_files',
        'license',
        'local_intellidata*',
        'local_intellistream*',
        'local_mail_*',
        'local_oauth_*',
        'lock_db',
        'log',
        'log_display',
        'log_queries',
        'logstore_*',
        'lti_access_tokens',
        'lti_tool*',
        'lti_types_config',
        'ltiservice*',
        'message*',
        'messageinbound*',
        'mnet_*',
        'mnetservice_*',
        'notifications',
        'oauth2_*',
        'oauth_*',
        'paygw*',
        'payment_*',
        'payments',
        'portfolio_*',
        'post',
        'profiling',
        'qtype*',
        'question_calculated*',
        'question_dataset*',
        'question_ddwtos',
        'question_gapselect',
        'question_hints',
        'question_multianswer',
        'question_numerical*',
        'question_response*',
        'question_statistics',
        'question_truefalse',
        'question_usages',
        'quiz_feedback',
        'quiz_grades',
        'quiz_overrides',
        'quiz_overview_regrades',
        'quiz_reports',
        'quiz_sections',
        'quiz_slot_tags',
        'quiz_statistics',
        'quizaccess*',
        'rating',
        'registration_hubs',
        'reportbuilder_*',
        'repository*',
        'role_allow_*',
        'role_capabilities',
        'role_context_levels',
        'role_names',
        'scorm_aicc_session',
        'scorm_seq_*',
        'search_*',
        'search_index_requests',
        'search_simpledb_index',
        'sessions',
        'sms_*',
        'stats*',
        'task*',
        'tiny_autosave',
        'tool_brickfield_*',
        'tool_customlang*',
        'tool_dataprivacy*',
        'tool_mfa*',
        'tool_monitor_*',
        'tool_recyclebin_*',
        'tool_usertours_*',
        'upgrade_log',
        'user_devices',
        'user_password_*',
        'user_preferences',
        'user_private_key',
    ];

    /**
     * Name endings of settings and credential stores, for tables of any plugin.
     *
     * The patterns above are a list of core tables. A third-party name/value
     * store can hold a secret in a `value` column, which no column-name rule can
     * see, so a table whose name ends like this is excluded too.
     *
     * @var string[]
     */
    const SUFFIXES = ['_config', '_settings', '_token', '_tokens', '_secrets'];

    /**
     * Whether a table is excluded.
     *
     * @param string $table Unprefixed Moodle table name.
     * @return bool
     */
    public static function is_excluded(string $table): bool {
        foreach (self::PATTERNS as $pattern) {
            $last = strlen($pattern) - 1;
            if ($pattern[$last] === '*') {
                if (strpos($table, substr($pattern, 0, $last)) === 0) {
                    return true;
                }
            } else if ($table === $pattern) {
                return true;
            }
        }
        foreach (self::SUFFIXES as $suffix) {
            if (substr($table, -strlen($suffix)) === $suffix) {
                return true;
            }
        }
        return false;
    }
}
