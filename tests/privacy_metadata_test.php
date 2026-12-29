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
 * Tests that the Privacy API declares everything the push sends.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_reportlms;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\external_location;
use local_reportlms\local\batch_builder;
use local_reportlms\local\mapping;
use local_reportlms\privacy\provider;

/**
 * Every field a push carries is declared in provider::get_metadata().
 *
 * The declaration is a promise to the site administrator about what leaves the
 * site. It drifted once: fields were added to the push and not to the list. This
 * builds a real push from a site with a course, a main test, an attempt, a grade,
 * an organisation unit, a member and a manager, walks every field in it, and
 * fails on any field the declaration does not name.
 *
 * @covers \local_reportlms\privacy\provider::get_metadata
 * @covers \local_reportlms\local\batch_builder
 */
final class privacy_metadata_test extends \advanced_testcase {
    /**
     * Fields that describe the push or the site, not a person.
     *
     * Kept short and named one by one, so adding a personal field here instead
     * of to the declaration is a visible choice in review.
     */
    private const NOT_PERSONAL = [
        'contract_version',
        'platform',
        'platform_version',
        'plugin_version',
        'environment_id',
        'snapshot_at',
        'deadline_source',
        'deadline_days',
        'org_state_hash',
    ];

    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();

        require_once($CFG->dirroot . '/completion/criteria/completion_criteria.php');
        require_once($CFG->libdir . '/gradelib.php');

        set_config('salt', 'salt-for-unit-tests', 'local_reportlms');
        set_config('environmentid', 'env_test', 'local_reportlms');
        set_config('contactemail', 'training@example.org', 'local_reportlms');
        mapping::reset();
    }

    /**
     * No field leaves the site without being declared.
     */
    public function test_every_pushed_field_is_declared(): void {
        $userids = $this->a_site_with_everything();

        $sent = [];
        foreach (batch_builder::build($userids, time()) as $chunk) {
            $this->fields(json_decode(json_encode($chunk->payload), true), $sent);
        }
        $this->fields(json_decode(json_encode(batch_builder::org_section_if_changed()), true), $sent);
        $dimensions = batch_builder::dimensions_section_if_changed();
        $this->fields(json_decode(json_encode($dimensions['section'] ?? []), true), $sent);
        $this->fields(batch_builder::erasure_payload($userids, time()), $sent);

        // The site has to have produced the fields this test exists for, or it
        // proves nothing.
        foreach (['learner_pid', 'enrolled_at', 'due_at', 'attempts', 'grade', 'title', 'node_id', 'manager_pid'] as $field) {
            $this->assertArrayHasKey($field, $sent, "The test site sent no '$field'.");
        }

        $undeclared = array_diff(array_keys($sent), $this->declared(), self::NOT_PERSONAL);

        $this->assertSame([], array_values($undeclared), 'Sent to Report LMS but not declared in the Privacy API.');
    }

    /**
     * Every declared field has a string that says what it is.
     */
    public function test_every_declared_field_has_a_description(): void {
        foreach ($this->declared() as $field) {
            $this->assertTrue(
                get_string_manager()->string_exists('privacy:metadata:reportlms:' . $field, 'local_reportlms'),
                "No description for '$field'."
            );
        }
    }

    /**
     * The field names of the Report LMS external location.
     *
     * @return string[]
     */
    private function declared(): array {
        foreach (provider::get_metadata(new collection('local_reportlms'))->get_collection() as $item) {
            if ($item instanceof external_location && $item->get_name() === 'reportlms') {
                return array_keys($item->get_privacy_fields());
            }
        }

        $this->fail('No Report LMS external location declared.');
    }

    /**
     * Collect every field name in a payload, at any depth.
     *
     * A key holding a value or a list of values is a field. A key holding rows
     * or a section (named keys) is a container, and its contents are walked
     * instead. An empty one carries nothing and says nothing either way.
     *
     * @param mixed $value
     * @param array $found Field name to true.
     *
     * @return void
     */
    private function fields($value, array &$found): void {
        if (!is_array($value)) {
            return;
        }

        foreach ($value as $key => $item) {
            $container = is_array($item)
                && (!array_is_list($item) || array_filter($item, 'is_array') !== []);

            if (is_string($key) && !$container && $item !== []) {
                $found[$key] = true;
            }

            $this->fields($item, $found);
        }
    }

    /**
     * A site where every kind of fact the push carries exists at least once.
     *
     * @return int[] The learners' user ids.
     */
    private function a_site_with_everything(): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $quiz = $generator->create_module('quiz', [
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'grade' => 10,
        ]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);

        // The criterion is what makes the quiz the course's main test.
        $DB->insert_record('course_completion_criteria', (object) [
            'course' => $course->id,
            'criteriatype' => COMPLETION_CRITERIA_TYPE_ACTIVITY,
            'module' => 'quiz',
            'moduleinstance' => $cm->id,
        ]);

        $learner = $generator->create_user();
        $manager = $generator->create_user();
        // An end date gives the enrolment a deadline.
        $generator->enrol_user($learner->id, $course->id, 'student', 'manual', time() - DAYSECS, time() + WEEKSECS);

        $DB->insert_record('quiz_attempts', (object) [
            'quiz' => $quiz->id,
            'userid' => $learner->id,
            'attempt' => 1,
            'uniqueid' => 5000,
            'layout' => '1,0',
            'currentpage' => 0,
            'preview' => 0,
            'state' => 'finished',
            'timestart' => 1735732200,
            'timefinish' => 1735732800,
            'timemodified' => 1735732800,
            'sumgrades' => 8,
        ]);

        $item = \grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'quiz',
            'iteminstance' => $quiz->id,
            'courseid' => $course->id,
        ]);
        $item->update_final_grade($learner->id, 8, 'test');

        $sector = mapping::save_node('Care', 'sector');
        $department = mapping::save_node('Night shift', 'department', $sector);
        mapping::place((int) $learner->id, $department);
        mapping::add_manager($department, (int) $manager->id, null);
        mapping::reset();

        return [(int) $learner->id];
    }
}
