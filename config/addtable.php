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
 * Admin page: add a Moodle table as an exported entity (an InForm dynamic table).
 *
 * Step 1 chooses a table from the ones the custom-table rules allow. Step 2 shows
 * which of its columns are never exported and which tables the InForm catalog
 * would leave out, takes an optional column list and change-time column, and
 * saves the row. A table removed later is switched off on the edit page.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . "/adminlib.php");

use local_intellistream\form\add_table;
use local_intellistream\helpers\settings_helper;
use local_intellistream\repositories\config_repository;
use local_intellistream\services\custom_table_policy;
use local_intellistream\services\custom_table_service;

// From the URL (step 2) or step 2's own hidden field; step 1 posts `choosetable`.
$table = optional_param('table', '', PARAM_ALPHANUMEXT);

require_login();

$context = \context_system::instance();
require_capability(settings_helper::CAP_MANAGE, $context);

admin_externalpage_setup('local_intellistream_datatypes');

$returnurl = new \moodle_url('/local/intellistream/config/index.php');
$pageurl = new \moodle_url('/local/intellistream/config/addtable.php', $table !== '' ? ['table' => $table] : []);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$title = get_string('addtable_heading', 'local_intellistream');
$PAGE->set_title($title);
$PAGE->set_heading($title);

$repo = new config_repository();

// Step 1: choose a table.
if ($table === '') {
    // Tables another datatype already exports are left out: adding one is refused.
    $exported = [];
    foreach ($repo->get_all() as $name => $row) {
        if (!empty($row->custom_table) && $row->custom_table !== $name) {
            $exported[(string)$row->custom_table] = true;
        }
    }
    $tables = array_values(array_filter(custom_table_policy::choosable_tables(), function ($t) use ($exported) {
        return !isset($exported[$t]);
    }));
    $form = new add_table($pageurl->out(false), ['tables' => $tables]);
    if ($form->is_cancelled()) {
        redirect($returnurl);
    }
    if ($data = $form->get_data()) {
        redirect(new \moodle_url('/local/intellistream/config/addtable.php', ['table' => (string)$data->choosetable]));
    }
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('addtable_intro', 'local_intellistream'), \core\output\notification::NOTIFY_INFO);
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// Step 2: the table is re-checked on every request, not only when it was chosen.
$refusal = custom_table_policy::check_add($table);
$existing = $refusal === null ? $repo->get($table) : null;
if ($refusal === null) {
    $refusal = custom_table_service::check_conflicts($repo, $table);
}
if ($refusal !== null) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(
        get_string('customtable_reason_' . $refusal, 'local_intellistream', s($table)),
        \core\output\notification::NOTIFY_ERROR
    );
    echo $OUTPUT->continue_button($returnurl);
    echo $OUTPUT->footer();
    exit;
}

// Columns: which are never exported, and which can be a change-time column.
$columns = custom_table_service::classify_columns($table);
$stripped = $columns['stripped'];
$numeric = $columns['numeric'];

// What the InForm catalog would leave out once this table is in it.
$wouldbedropped = custom_table_service::catalog_drops($table);

$form = new add_table($pageurl->out(false), [
    'table' => $table,
    'numericcolumns' => $numeric,
    'data' => [
        'custom_columns' => $existing->custom_columns ?? '',
        'wmcol' => $existing->wmcol ?? '',
        // The stored choice, or every numeric column named like a user id.
        'usercols' => !empty($existing->usercols)
            ? array_values(array_filter(array_map('trim', explode(',', (string)$existing->usercols))))
            : custom_table_service::default_usercols($numeric),
        'notes' => $existing->notes ?? '',
    ],
]);
if ($form->is_cancelled()) {
    redirect($returnurl);
}
if ($data = $form->get_data()) {
    $wmcol = trim((string)($data->wmcol ?? ''));
    $usercols = [];
    foreach ((array)($data->usercols ?? []) as $col) {
        if (isset($numeric[(string)$col])) {
            $usercols[] = (string)$col;
        }
    }
    $tosave = (object)[
        'enabled'        => 1,
        'discovered'     => 0,
        'custom_table'   => $table,
        'custom_columns' => (string)($data->custom_columns ?? ''),
        'wmcol'          => isset($numeric[$wmcol]) ? $wmcol : null,
        'usercols'       => $usercols ? implode(',', $usercols) : null,
        'notes'          => (string)($data->notes ?? ''),
        // Added (or added again) by a site administrator: theirs from now on.
        'origin'         => 'site',
        'addedby'        => null,
    ];
    custom_table_service::save($repo, $table, $tosave, config_repository::ACTOR_LOCAL);
    redirect($returnurl, get_string('addtable_saved', 'local_intellistream', s($table)));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('datatypeheadingtable', 'local_intellistream', (object)[
    'datatype' => s($table),
    'table' => s($CFG->prefix . $table),
]));
if ($stripped) {
    echo $OUTPUT->notification(
        get_string('addtable_stripped', 'local_intellistream', s(implode(', ', $stripped))),
        \core\output\notification::NOTIFY_INFO
    );
}
if ($wouldbedropped) {
    echo $OUTPUT->notification(
        get_string('addtable_catalogfull', 'local_intellistream', s(implode(', ', $wouldbedropped))),
        \core\output\notification::NOTIFY_WARNING
    );
}
$form->display();
echo $OUTPUT->footer();
