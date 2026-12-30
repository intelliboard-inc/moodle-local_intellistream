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
 * Core changes the total without moving quiz.timemodified, and triggers the slot event
 * before it writes the total.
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

    /**
     * A paired site whose incremental has already sent the quiz.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        // Core holds back events for other plugins while a transaction is open.
        $this->preventResetByRollback();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 100]);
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
        $this->registered = count($this->shutdown_callbacks()->getValue());
    }

    /**
     * Release this process's buffer handle.
     */
    protected function tearDown(): void {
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
     * The quiz's structure, on every supported release.
     *
     * @return \mod_quiz\structure
     */
    private function structure(): \mod_quiz\structure {
        if (class_exists('\mod_quiz\quiz_settings')) {
            return \mod_quiz\quiz_settings::create($this->quiz->id)->get_structure();
        }
        return \mod_quiz\structure::create_for_quiz(\quiz::create($this->quiz->id));
    }

    /**
     * The last step of every core page that edits a quiz: write the new total.
     *
     * @return void
     */
    private function recompute_total(): void {
        if (class_exists('\mod_quiz\grade_calculator')) {
            \mod_quiz\quiz_settings::create($this->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        } else {
            quiz_update_sumgrades($this->quiz);
        }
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
     * A new question mark: the total core writes after the event is the one sent.
     */
    public function test_mark_change_sends_the_new_total(): void {
        $structure = $this->structure();
        $structure->update_slot_maxmark($structure->get_slot_by_number(1), 15);
        $this->recompute_total();
        $this->end_request();
        $this->run_incremental();

        $this->assertSame([20.0], $this->sent_totals());
    }

    /**
     * An added question: at the event the total is still the old one, so nothing is read then.
     */
    public function test_added_question_is_not_sent_with_the_old_total(): void {
        global $DB;
        $this->add_question(10);
        $this->assertSame(10.0, (float)$DB->get_field('quiz', 'sumgrades', ['id' => $this->quiz->id]));
        $this->assertSame([], $this->sent_totals());

        $this->recompute_total();
        $this->end_request();
        $this->run_incremental();
        $this->assertSame([20.0], $this->sent_totals());
    }

    /**
     * A bulk edit (add several, then delete several) reads and sends the row once.
     */
    public function test_bulk_edit_sends_one_row(): void {
        for ($i = 0; $i < 5; $i++) {
            $this->add_question(2);
        }
        $this->structure()->remove_slot(7);
        $this->structure()->remove_slot(6);
        $this->recompute_total();

        $this->assertSame(1, $this->end_request());
        $this->assertSame([16.0], $this->sent_totals());
    }

    /**
     * No quiz edit: nothing is registered and nothing is sent.
     */
    public function test_no_edit_sends_nothing(): void {
        \mod_quiz\event\edit_page_viewed::create([
            'context' => \context_module::instance($this->quiz->cmid),
            'courseid' => $this->quiz->course,
            'other' => ['quizid' => $this->quiz->id],
        ])->trigger();

        $this->assertSame(0, $this->end_request());
        $this->run_incremental();
        $this->assertSame([], $this->sent_totals());
    }

    /**
     * Capture switched off: an edit sends nothing.
     */
    public function test_disabled_sends_nothing(): void {
        set_config('enabled', 0, 'local_intellistream');
        $this->add_question(10);
        $this->recompute_total();
        $this->end_request();
        $this->assertSame([], $this->sent_totals());
    }
}
