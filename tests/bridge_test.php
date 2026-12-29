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
 * Tests for the page's side of the conversation with the embedded dashboard.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_reportlms;

/**
 * The bridge ships with the plugin, loads nothing, and calls only our own services.
 *
 * @coversNothing
 */
final class bridge_test extends \advanced_testcase {
    /**
     * No JavaScript of this plugin, as written or as built, puts a script on the page.
     */
    public function test_no_script_is_loaded_from_elsewhere(): void {
        global $CFG;

        $files = array_merge(
            glob($CFG->dirroot . '/local/reportlms/amd/src/*.js'),
            glob($CFG->dirroot . '/local/reportlms/amd/build/*.js')
        );
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '~createElement\(\s*["\']script|/bridge/|\bimport\(|\beval\(|new Function~',
                file_get_contents($file),
                basename($file)
            );
        }
    }

    /**
     * Every service the bridge calls is one this plugin declares for the page.
     */
    public function test_it_calls_only_services_this_plugin_declares(): void {
        global $CFG;

        $functions = [];
        require($CFG->dirroot . '/local/reportlms/db/services.php');

        preg_match_all(
            "~'((?:local|core|mod|tool)_\w+)'~",
            file_get_contents($CFG->dirroot . '/local/reportlms/amd/src/bridge.js'),
            $matches
        );
        $called = array_unique($matches[1]);
        sort($called);

        $this->assertSame([
            'local_reportlms_connect',
            'local_reportlms_resolve_labels',
            'local_reportlms_resolve_learner_contacts',
            'local_reportlms_resolve_learners',
        ], $called);

        foreach ($called as $name) {
            $this->assertTrue($functions[$name]['ajax']);
        }
    }

    /**
     * Only the setup steps get the call that can connect the site.
     */
    public function test_only_the_setup_steps_may_connect(): void {
        global $CFG;

        $page = file_get_contents($CFG->dirroot . '/local/reportlms/view.php');

        $this->assertSame(1, substr_count($page, "'local_reportlms/bridge', 'initSetup'"));
        $this->assertSame(1, substr_count($page, "'local_reportlms/bridge', 'init'"));
    }
}
