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
 * Form to add a Moodle table as an exported entity.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_intellistream\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/formslib.php');

/**
 * Two steps on one page: first choose a table, then its columns and change-time
 * column. Persistence happens in config/addtable.php.
 */
class add_table extends \moodleform {
    /**
     * Form definition.
     *
     * Custom data: `tables` (choosable table names) on the first step; `table`,
     * `numericcolumns` (column => column, for the change-time and user columns) and
     * `data` (defaults) on the second.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $table = (string)($this->_customdata['table'] ?? '');

        if ($table === '') {
            $tables = (array)($this->_customdata['tables'] ?? []);
            // Not named `table`: the page reads `table` to pick step 2, and a step-1
            // POST must not reach step 2 in the same request.
            $mform->addElement(
                'autocomplete',
                'choosetable',
                get_string('addtable_table', 'local_intellistream'),
                // An empty first option, so no table is chosen until the administrator picks one.
                ['' => ''] + (array_combine($tables, $tables) ?: []),
                ['multiple' => false, 'noselectionstring' => get_string('addtable_choose', 'local_intellistream')]
            );
            $mform->setType('choosetable', PARAM_ALPHANUMEXT);
            $mform->addRule('choosetable', null, 'required', null, 'client');
            $mform->addHelpButton('choosetable', 'addtable_table', 'local_intellistream');
            $this->add_action_buttons(true, get_string('next'));
            return;
        }

        $mform->addElement('hidden', 'table', $table);
        $mform->setType('table', PARAM_ALPHANUMEXT);

        $mform->addElement(
            'textarea',
            'custom_columns',
            get_string('custom_columns', 'local_intellistream'),
            ['rows' => 6, 'cols' => 60]
        );
        $mform->setType('custom_columns', PARAM_RAW);
        $mform->addHelpButton('custom_columns', 'addtable_columns', 'local_intellistream');

        $options = ['' => get_string('addtable_wmcol_none', 'local_intellistream')]
            + (array)($this->_customdata['numericcolumns'] ?? []);
        $mform->addElement('select', 'wmcol', get_string('addtable_wmcol', 'local_intellistream'), $options);
        $mform->setType('wmcol', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('wmcol', 'addtable_wmcol', 'local_intellistream');

        $numeric = (array)($this->_customdata['numericcolumns'] ?? []);
        $mform->addElement(
            'autocomplete',
            'usercols',
            get_string('addtable_usercols', 'local_intellistream'),
            $numeric,
            ['multiple' => true, 'noselectionstring' => get_string('addtable_usercols_none', 'local_intellistream')]
        );
        $mform->setType('usercols', PARAM_ALPHANUMEXT);
        $mform->addHelpButton('usercols', 'addtable_usercols', 'local_intellistream');

        $mform->addElement('textarea', 'notes', get_string('notes', 'local_intellistream'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('notes', PARAM_RAW);

        $this->add_action_buttons(true, get_string('addtable', 'local_intellistream'));

        if (!empty($this->_customdata['data'])) {
            $this->set_data((object)$this->_customdata['data']);
        }
    }

    /**
     * The chosen user columns are stored as one list of at most 255 characters.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Errors by field.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $customcolumns = (string)($data['custom_columns'] ?? '');
        $wmcol = trim((string)($data['wmcol'] ?? ''));
        if ($wmcol !== '' && self::not_exported($customcolumns, [$wmcol])) {
            $errors['wmcol'] = get_string('addtable_notexported', 'local_intellistream', s($wmcol));
        }
        $usercols = (array)($data['usercols'] ?? []);
        if ($missing = self::not_exported($customcolumns, $usercols)) {
            $errors['usercols'] = get_string('addtable_notexported', 'local_intellistream', s(implode(', ', $missing)));
        } else if (strlen(implode(',', $usercols)) > 255) {
            $errors['usercols'] = get_string('addtable_usercols_toolong', 'local_intellistream');
        }
        return $errors;
    }

    /**
     * The columns that an explicit column list leaves out.
     *
     * The change-time column is used only when it is exported, and the user columns
     * are read from the exported row, so both must be in the list.
     *
     * @param string $customcolumns The column list as typed (empty means every column).
     * @param string[] $columns Columns that must be exported.
     * @return string[] Those of $columns that are not in the list.
     */
    public static function not_exported(string $customcolumns, array $columns): array {
        $list = \local_intellistream\services\config_service::normalise_columns($customcolumns);
        if ($list === null || $list === '*') {
            return [];
        }
        $listed = array_map('strtolower', explode(', ', $list));
        $missing = [];
        foreach ($columns as $column) {
            $column = trim((string)$column);
            if ($column !== '' && !in_array(strtolower($column), $listed, true)) {
                $missing[] = $column;
            }
        }
        return $missing;
    }
}
