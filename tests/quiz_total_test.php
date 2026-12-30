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

namespace local_intellistream;

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\observer::class)]
/**
 * Tests that a quiz whose questions changed is sent with its new total (quiz.sumgrades).
 *
 * Moodle 3.9 changes the total without moving quiz.timemodified and without an event, and
 * writes it as the last step of the page.
 *
 * @package    local_intellistream
 * @category   test
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\observer
 */
final class quiz_total_test extends \advanced_testcase {
    /** @var \stdClass The quiz under test: two questions of 5 marks, last modified a day ago. */
    private $quiz;

    /** @var \stdClass Question category of the quiz. */
    private $category;

    /** @var int Shutdown callbacks registered before the edit under test. */
    private $registered = 0;

    /** @var string|null The script of the test run. */
    private $script;

    /**
     * A paired site whose incremental has already sent the quiz.
     */
    protected function setUp(): void {
        global $CFG, $DB, $PAGE, $SCRIPT;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        // The callback skips an open transaction, and the test framework opens one by default.
        $this->preventResetByRollback();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 100]);
        $PAGE = new \moodle_page();
        $PAGE->set_cm(get_coursemodule_from_instance('quiz', $this->quiz->id));
        $this->category = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => \context_module::instance($this->quiz->cmid)->id]);
        $this->add_question(5);
        $this->add_question(5);
        $this->recompute_total();
        $DB->set_field('quiz', 'timemodified', time() - DAYSECS, ['id' => $this->quiz->id]);

        set_config('enabled', 1, 'local_intellistream');
        set_config('siteid', 'phpunit-quiz-site', 'local_intellistream');
        set_config('backfillgate', 0, 'local_intellistream');
        exporter::reset_registry_cache();
        $this->end_request();
        $this->sent_totals();
        $this->run_incremental();
        $this->assertSame([10.0], $this->sent_totals(), 'the incremental sends this quiz when its timestamp moves');
        $this->script = $SCRIPT;
        $this->registered = count($this->shutdown_callbacks()->getValue());
    }

    /**
     * Release this process's buffer handle.
     */
    protected function tearDown(): void {
        global $SCRIPT;
        $SCRIPT = $this->script;
        buffer::flush();
        exporter::reset_registry_cache();
        parent::tearDown();
    }

    /**
     * Add a question, as mod/quiz/edit.php does before it recomputes the total.
     *
     * @param float $mark
     * @return void
     */
    private function add_question(float $mark): void {
        $question = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question('shortanswer', null, ['category' => $this->category->id]);
        quiz_add_quiz_question($question->id, $this->quiz, 0, $mark);
    }

    /**
     * The quiz's structure.
     *
     * @return \mod_quiz\structure
     */
    private function structure(): \mod_quiz\structure {
        return \mod_quiz\structure::create_for_quiz(\quiz::create($this->quiz->id));
    }

    /**
     * Start a request: run the after_config callbacks of the plugins, as setup.php does.
     *
     * @param string $script
     * @param bool $sesskey Whether the request carries a sesskey (an edit, not a view).
     * @return void
     */
    private function start_request(string $script, bool $sesskey = true): void {
        global $SCRIPT;
        $SCRIPT = $script;
        unset($_POST['sesskey']);
        if ($sesskey) {
            $_POST['sesskey'] = sesskey();
        }
        foreach (get_plugins_with_function('after_config', 'lib.php') as $plugins) {
            foreach ($plugins as $function) {
                $function();
            }
        }
    }

    /**
     * The last step of every core page that edits a quiz: write the new total.
     *
     * @return void
     */
    private function recompute_total(): void {
        quiz_update_sumgrades($this->quiz);
    }

    /**
     * Core's list of shutdown callbacks.
     *
     * @return \ReflectionProperty
     */
    private function shutdown_callbacks(): \ReflectionProperty {
        $prop = new \ReflectionProperty(\core_shutdown_manager::class, 'callbacks');
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        return $prop;
    }

    /**
     * Run the callbacks registered since the last call, as core does when a request ends.
     *
     * @return int How many of them are this plugin's quiz callback.
     */
    private function end_request(): int {
        $prop = $this->shutdown_callbacks();
        $all = $prop->getValue();
        $new = array_slice($all, $this->registered);
        $prop->setValue(null, array_slice($all, 0, $this->registered));
        $ours = 0;
        foreach ($new as [$callback, $params]) {
            call_user_func_array($callback, $params);
            $ours += is_array($callback) && $callback[0] === observer::class ? 1 : 0;
        }
        return $ours;
    }

    /**
     * The 15-minute incremental, its output captured.
     *
     * @return void
     */
    private function run_incremental(): void {
        ob_start();
        try {
            exporter::export_incremental();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * The totals of the quiz rows buffered since the last call, oldest first.
     *
     * @return float[]
     */
    private function sent_totals(): array {
        buffer::flush();
        $totals = [];
        foreach (glob(config::buffer_dir() . '/events-*.jsonl*') as $file) {
            foreach (file($file) as $line) {
                $record = json_decode($line, true);
                if (($record['entity'] ?? '') === 'quiz' && (int)$record['entity_data']['id'] === (int)$this->quiz->id) {
                    $totals[] = (float)$record['entity_data']['sumgrades'];
                }
            }
            unlink($file);
        }
        return $totals;
    }

    /**
     * A new question mark (edit_rest.php): the total written last is the one sent.
     */
    public function test_mark_change_sends_the_new_total(): void {
        $this->start_request('/mod/quiz/edit_rest.php');
        $structure = $this->structure();
        $structure->update_slot_maxmark($structure->get_slot_by_number(1), 15);
        $this->assertSame([], $this->sent_totals());
        $this->recompute_total();
        $this->end_request();
        $this->run_incremental();

        $this->assertSame([20.0], $this->sent_totals());
    }

    /**
     * Questions added in bulk (edit.php, addrandom.php), then deleted in bulk: one row per request.
     */
    public function test_bulk_edits_send_one_row_each(): void {
        foreach (['/mod/quiz/edit.php' => 20.0, '/mod/quiz/addrandom.php' => 30.0] as $script => $total) {
            $this->start_request($script);
            for ($i = 0; $i < 5; $i++) {
                $this->add_question(2);
            }
            $this->recompute_total();
            $this->end_request();
            $this->assertSame([$total], $this->sent_totals(), $script);
        }

        $this->start_request('/mod/quiz/edit_rest.php');
        $this->structure()->remove_slot(12);
        $this->structure()->remove_slot(11);
        $this->recompute_total();
        $this->end_request();
        $this->assertSame([26.0], $this->sent_totals());
    }

    /**
     * Viewing the edit page, or any other script: nothing is registered and nothing is sent.
     */
    public function test_no_edit_sends_nothing(): void {
        $this->start_request('/mod/quiz/edit.php', false);
        $this->start_request('/mod/quiz/attempt.php');
        $this->assertSame(0, $this->end_request());
        $this->run_incremental();
        $this->assertSame([], $this->sent_totals());
    }

    /**
     * A request with a wrong sesskey: nothing is registered and nothing is sent.
     */
    public function test_wrong_sesskey_sends_nothing(): void {
        $this->start_request('/mod/quiz/edit.php', false);
        $_POST['sesskey'] = 'wrong';
        local_intellistream_after_config();
        $this->assertSame(0, $this->end_request());
        $this->assertSame([], $this->sent_totals());
    }

    /**
     * A student who opens an edit script with an own valid sesskey: nothing is sent.
     */
    public function test_user_without_edit_capability_sends_nothing(): void {
        $student = $this->getDataGenerator()->create_and_enrol(get_course($this->quiz->course), 'student');
        $this->setUser($student);
        $this->start_request('/mod/quiz/edit.php');
        $this->assertSame(1, $this->end_request());
        $this->assertSame([], $this->sent_totals());
    }

    /**
     * An edit that dies inside its transaction: the total that is rolled back is not sent.
     */
    public function test_open_transaction_sends_nothing(): void {
        global $DB;
        $this->start_request('/mod/quiz/edit_rest.php');
        $transaction = $DB->start_delegated_transaction();
        $this->add_question(10);
        $this->recompute_total();
        $this->end_request();
        $this->assertSame([], $this->sent_totals());
        $transaction->allow_commit();
    }

    /**
     * Capture switched off: an edit sends nothing.
     */
    public function test_disabled_sends_nothing(): void {
        set_config('enabled', 0, 'local_intellistream');
        $this->start_request('/mod/quiz/edit.php');
        $this->add_question(10);
        $this->recompute_total();
        $this->end_request();
        $this->assertSame([], $this->sent_totals());
    }
}
