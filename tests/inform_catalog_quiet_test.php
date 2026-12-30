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

use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(\local_intellistream\exporter::class)]
/**
 * Tests that the InForm catalog builder can run without printing.
 *
 * @package    local_intellistream
 * @copyright  2026 IntelliBoard, Inc
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_intellistream\exporter::inform_dyn_schema_catalog
 */
final class inform_catalog_quiet_test extends \advanced_testcase {
    /**
     * A registry with one entity whose table does not exist.
     *
     * @return array
     */
    private function registry(): array {
        return ['lis_phpunit_absent' => ['table' => 'lis_phpunit_absent', 'columns' => '*', 'admintable' => true]];
    }

    /**
     * By default an absent table is reported in the task output.
     */
    public function test_absent_table_is_reported_by_default(): void {
        $this->resetAfterTest();
        $this->expectOutputRegex("/table 'lis_phpunit_absent' absent; skipped/");
        $this->assertSame([], exporter::inform_dyn_schema_catalog($this->registry()));
    }

    /**
     * Quiet, it prints nothing and builds the same catalog.
     */
    public function test_quiet_prints_nothing(): void {
        $this->resetAfterTest();
        $this->expectOutputString('');
        $this->assertSame([], exporter::inform_dyn_schema_catalog($this->registry(), true));
    }
}
