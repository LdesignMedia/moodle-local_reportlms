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
 * The organisation, as somebody types it in.
 *
 * @package    local_reportlms
 * @copyright  2026 Luuk Verhoeven, ldesignmedia.nl <info@ldesignmedia.nl>
 * @author     Hamza Tamyachte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');

use local_reportlms\local\access;
use local_reportlms\local\branding;
use local_reportlms\local\capability_holders;
use local_reportlms\local\mapping;

require_login();

$context = context_system::instance();

// The authority to say who manages whom. It shows nobody's numbers: somebody
// who may state a fact about the organisation is not thereby entitled to read
// the consequences of it, which is what lets a training coordinator maintain
// the tree without being given sight of everybody's progress.
require_capability(access::MANAGE, $context);

$pageurl = new moodle_url('/local/reportlms/view/manage.php');

$PAGE->set_context($context);
$PAGE->set_url($pageurl);
/*
 * A standard page, not the settings layout.
 *
 * 'admin' drags in the site administration tab strip, General, Users, Learning,
 * Grades and the rest, across the top of a page that is none of those things.
 * This is where a training coordinator says who runs which department, and most
 * of the people who hold :manage cannot open a single one of those tabs. A row
 * of doors that refuse you is worse than no row at all.
 */
$PAGE->set_pagelayout('standard');
$PAGE->add_body_class('local-reportlms-branded');
$PAGE->set_title(get_string('manage:title', 'local_reportlms'));
$PAGE->set_heading('');

$action = optional_param('action', '', PARAM_ALPHA);

/*
 * Which unit's people are open, carried across an action.
 *
 * Releasing somebody is done from inside that list, and a redirect that dropped
 * this would close the panel after every single release. Somebody correcting
 * four placements should not have to click the number four times.
 */
$openunit = optional_param('people', 0, PARAM_INT);

/*
 * What the units table is filtered to, read up here so an action can hand it
 * back.
 *
 * Deleting a unit out of a filtered table used to drop you into the unfiltered
 * one, which on a tree of 284 is the same as losing your place. The filter is a
 * question somebody asked, and answering a different one because they clicked
 * Delete is not an answer.
 *
 * `manager` is a user id, with two values that are not: 0 for anybody, and -1
 * for the units nobody runs, which is the one people actually go looking for.
 */
$unitsearch = trim(optional_param('q', '', PARAM_TEXT));
$managerfilter = optional_param('manager', 0, PARAM_INT);

$filterparams = [];

if ($unitsearch !== '') {
    $filterparams['q'] = $unitsearch;
}

if ($managerfilter !== 0) {
    $filterparams['manager'] = $managerfilter;
}

$returnurl = new moodle_url($pageurl, $filterparams + ($openunit ? ['people' => $openunit] : []));

/**
 * What a multi-select holds, for a box that may have been left alone.
 *
 * An autocomplete with multiple => true posts a scalar empty string when
 * nothing is selected, rather than an empty array, and optional_param_array()
 * reports that as a notice for every such box on the page.
 *
 * The notices are harmless on their own. What they cost is the redirect: output
 * before redirect() makes Moodle abandon it and print "Error output, so
 * disabling automatic redirect" instead, so a save that worked ends on a page
 * of warnings that has to be clicked through. Reading the raw value only to ask
 * whether it is an array keeps the cleaning where it belongs.
 *
 * @param string $name
 * @param string $type A PARAM_* constant.
 *
 * @return array
 */
function local_reportlms_multiselect_param(string $name, string $type): array {
    $raw = $_POST[$name] ?? $_GET[$name] ?? null;

    if (!is_array($raw)) {
        return [];
    }

    return optional_param_array($name, [], $type);
}

if ($action !== '') {
    // Every action link and form on this page carries the session key; anything without it is refused.
    require_sesskey();

    switch ($action) {
        case 'addnode':
            $name = trim(required_param('name', PARAM_TEXT));
            $kind = required_param('kind', PARAM_ALPHA);
            $parentid = optional_param('parentid', 0, PARAM_INT) ?: null;

            if ($name !== '') {
                // save_node() refuses a taken name, a slash and a shared key, and the
                // person gets its sentence instead of an error page.
                try {
                    mapping::save_node($name, $kind, $parentid);
                } catch (\moodle_exception $e) {
                    redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
                }
            }
            break;

        case 'deletenode':
            try {
                mapping::delete_node(required_param('nodeid', PARAM_INT));
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }
            break;

        case 'place':
            $nodeid = optional_param('nodeid', 0, PARAM_INT);
            $chosen = local_reportlms_multiselect_param('userid', PARAM_INT);
            $sources = [
                'courses' => local_reportlms_multiselect_param('courseids', PARAM_INT),
                'categories' => local_reportlms_multiselect_param('categoryids', PARAM_INT),
                'cohorts' => local_reportlms_multiselect_param('cohortids', PARAM_INT),
                'groups' => local_reportlms_multiselect_param('groupids', PARAM_INT),
                'profilevalues' => local_reportlms_multiselect_param('profilevalues', PARAM_TEXT),
            ];

            /*
             * The Remove link beside a name, which is one person out of a unit.
             *
             * Kept separate from the form below because on a unit of four
             * hundred, deselecting one name from an autocomplete is not how
             * anybody wants to correct a single mistake.
             */
            $single = optional_param('release', 0, PARAM_INT);

            // Out of this unit only: a person can be in others as well.
            if ($single > 0 && $nodeid > 0) {
                mapping::release($single, $nodeid);
                redirect($returnurl);
            }

            if ($nodeid === 0) {
                break;
            }

            // Every list, the Person box included, is checked before any of them is saved.
            try {
                mapping::assert_list_limits($sources + ['userid' => $chosen]);
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }

            /*
             * Two different statements, saved as two different things.
             *
             * The sources are a sentence about the unit: "everybody enrolled on
             * the induction course". They are stored as they were said and
             * resolved every time somebody asks, so a person enrolled tomorrow
             * is in the unit tomorrow.
             *
             * The Person box is a list of names, and it stays a list of names.
             * It used to open holding everybody the unit contained, including
             * the hundreds a course had drawn, which made the two
             * indistinguishable: removing a name that a source had produced put
             * it straight back on the next read, and the box could not be used
             * to say anything the sources did not already say.
             */
            try {
                mapping::save_sources($nodeid, $sources);
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }

            /*
             * Compared against every row this unit holds, not only the typed
             * ones.
             *
             * A row the migration left behind is in the box, so it has to be in
             * the comparison too: measured against typed names alone, every one
             * of them looked like a name the person had just added, and saving
             * an untouched form would have rewritten them all.
             *
             * A row that survives is left exactly as it is, keeping whatever
             * rank it had. Only what somebody adds becomes a typed name.
             */
            $wanted = array_flip(array_filter($chosen));
            $current = array_flip(mapping::placed_members_of($nodeid));

            $added = array_diff_key($wanted, $current);
            $removed = array_diff_key($current, $wanted);

            foreach (array_keys($added) as $id) {
                mapping::place((int) $id, $nodeid);
            }

            foreach (array_keys($removed) as $id) {
                mapping::release((int) $id, $nodeid);
            }

            mapping::reset();

            redirect(
                $returnurl,
                get_string('manage:saved', 'local_reportlms', (object) [
                    'people' => count(mapping::members_of($nodeid)),
                    'sources' => count(mapping::sources_of($nodeid)),
                ]),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );

            break;

        case 'addmanager':
            /*
             * Always a person. The role option is gone; see name_manager.
             *
             * manageruserid, not userid: the person form on this same page owns
             * userid, and name_manager renames its field to keep the two
             * autocompletes from colliding on one element id.
             */
            try {
                mapping::add_manager(
                    required_param('nodeid', PARAM_INT),
                    optional_param('manageruserid', 0, PARAM_INT) ?: null,
                    null
                );
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }
            break;

        case 'namehere':
            // Promoting somebody the capability already found into somebody the
            // register states outright. Same act as the form below, reached from
            // the row that made it obvious.
            try {
                mapping::add_manager(
                    required_param('nodeid', PARAM_INT),
                    required_param('userid', PARAM_INT),
                    null
                );
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }
            break;

        case 'movemanager':
            try {
                mapping::move_manager(
                    required_param('id', PARAM_INT),
                    required_param('nodeid', PARAM_INT)
                );
            } catch (\moodle_exception $e) {
                redirect($returnurl, s($e->getMessage()), null, \core\output\notification::NOTIFY_ERROR);
            }
            break;

        case 'removemanager':
            mapping::remove_manager(required_param('id', PARAM_INT));
            break;

        /*
         * An action nobody handles is a bug, and it has to say so.
         *
         * Three cases were lost in a rewrite of the one above them, and the page
         * went on offering them: the form submitted, the switch matched nothing,
         * the redirect below ran, and the page came back looking exactly as it
         * does after a save. Adding a manager did nothing at all for as long as
         * it took somebody to notice, because a silent fall-through and a
         * success are the same picture.
         */
        default:
            throw new coding_exception('Unhandled action on the organisation editor: ' . $action);
    }

    redirect($returnurl);
}

$nodes = mapping::nodes();

$roles = role_fix_names(get_all_roles(), $context, ROLENAME_ORIGINAL, true);

echo $OUTPUT->header();

echo html_writer::div(
    html_writer::tag('h1', branding::lockup(40), ['class' => 'local-reportlms-heading']),
    'local-reportlms-header'
);

/*
 * A person's name, linking to their profile.
 *
 * Every name in this editor answers a question somebody is about to ask about
 * that person: which department are they really in, is this the Paul I meant,
 * did they ever log in. Printing the name and making them go and search for it
 * is the sort of small friction that turns a two-minute correction into a
 * five-minute one.
 *
 * Falls back to plain text for somebody the site no longer has, since a link to
 * a deleted profile is a dead end dressed as an answer.
 *
 * A closure rather than a function: this is a page script, and a named function
 * declared here would sit in the global namespace for the rest of the request.
 */
$personlink = static function ($user, string $fallback): string {
    if (!$user) {
        return $fallback;
    }

    return html_writer::link(
        new moodle_url('/user/profile.php', ['id' => $user->id]),
        fullname($user)
    );
};

/*
 * One unit's people, as a page rather than a panel.
 *
 * It was rendered underneath the units table, which put a second table and a
 * second heading on a page that already carries three sections. A list somebody
 * asked for by clicking a number deserves the screen, and the way back is a
 * button rather than scrolling past everything they did not ask about.
 *
 * Short-circuits here so nothing below is built: no forms, no register, no
 * course list to enumerate.
 */
if ($openunit && isset($nodes[$openunit])) {
    /*
     * Who manages what, as a lookup, built once for this page.
     *
     * Used twice: to say who runs the unit being looked at, and to mark anybody
     * in its list who runs a unit of their own. The second matters because a
     * manager of one unit is an ordinary learner in another, so finding the head
     * of Sales among Flexpool A's people is correct and looks like a mistake
     * unless the page says what they are.
     */
    $managerof = [];

    foreach (mapping::managers() as $row) {
        if ($row->userid && isset($nodes[$row->nodeid])) {
            $managerof[(int) $row->userid][] = format_string($nodes[$row->nodeid]->name);
        }
    }

    /*
     * The way back, above the list rather than under it.
     *
     * A unit of four hundred people put this button four hundred rows down, so
     * leaving meant scrolling past everything you had just finished reading, or
     * reaching for the browser's own back button, which loses the filter the
     * units table was under. It is the first control on the page because it is
     * the one somebody wants the moment they are done.
     */
    echo html_writer::div(
        html_writer::link(
            // The filter the table was under, minus the unit that was open.
            new moodle_url($pageurl, $filterparams),
            get_string('manage:backtounits', 'local_reportlms'),
            ['class' => 'btn btn-secondary']
        ),
        'mb-3'
    );

    echo html_writer::tag('h3', get_string(
        'manage:peoplein',
        'local_reportlms',
        format_string($nodes[$openunit]->name)
    ));

    // Who runs this one, named rather than left to the register three sections
    // down, since it is the first thing somebody looking at a unit asks.
    $runners = [];

    foreach (mapping::managers() as $row) {
        if ((int) $row->nodeid === $openunit && $row->userid) {
            $runners[] = $personlink(core_user::get_user($row->userid), (string) $row->userid);
        }
    }

    echo html_writer::tag(
        'p',
        $runners
            ? get_string('manage:managedby', 'local_reportlms', implode(', ', $runners))
            : get_string('manage:managedbynobody', 'local_reportlms'),
        ['class' => 'text-muted']
    );

    echo html_writer::tag(
        'p',
        get_string('manage:placed_help', 'local_reportlms'),
        ['class' => 'text-muted']
    );

    $inunit = mapping::members_of($openunit);

    if (!$inunit) {
        echo html_writer::tag('p', get_string('manage:nobodyhere', 'local_reportlms'), ['class' => 'text-muted']);
    } else {
        $peopletable = new html_table();
        $peopletable->head = [
            get_string('manage:person', 'local_reportlms'),
            get_string('manage:why', 'local_reportlms'),
            '',
        ];

        // Three ways to be here, and the row has to say which: a name somebody
        // typed, a placement the migration left behind, or a source drawing
        // them. Only the first two are rows, so only they can be removed.
        $named = array_flip(mapping::named_members_of($openunit));
        $adopted = mapping::adopted_membership();

        // Which of this unit's sources produced each drawn row, by name. What
        // somebody has to go and change is the source, so the row names it.
        $drawnby = mapping::drawn_by($openunit);

        foreach ($inunit as $userid) {
            $release = new moodle_url($pageurl, [
                'action' => 'place',
                'release' => $userid,
                'nodeid' => $openunit,
                'people' => $openunit,
                'sesskey' => sesskey(),
            ]);

            $name = $personlink(core_user::get_user($userid), (string) $userid);

            // A manager standing in somebody else's unit is not a mistake, and
            // saying which unit they run is what stops it looking like one.
            if (!empty($managerof[$userid])) {
                $name .= ' ' . html_writer::span(
                    get_string('manage:managerof', 'local_reportlms', implode(', ', $managerof[$userid])),
                    'badge badge-info bg-info'
                );
            }

            /*
             * Why they are here, and whether it can be undone from this row.
             *
             * Somebody a course drew cannot be removed one at a time: the next
             * read would put them straight back, because the unit still says
             * "everybody on that course". The honest answer is to say where
             * they came from and point at the source that would change it.
             */
            $isnamed = isset($named[$userid]);
            $isadopted = !$isnamed && isset($adopted[$userid][$openunit]);
            $bysource = !$isnamed && !$isadopted;

            if ($isnamed) {
                $why = get_string('manage:why:named', 'local_reportlms');
            } else if ($isadopted) {
                $why = html_writer::span(get_string('manage:why:adopted', 'local_reportlms'), 'text-muted');
            } else {
                /*
                 * Named sources where they can be worked out, the general
                 * sentence where they cannot.
                 *
                 * They cannot when the thing behind the source has been deleted
                 * since it drew somebody, which is a state the next read clears
                 * up by itself, so the fallback is a sentence rather than a
                 * warning about it.
                 */
                $reasons = [];

                foreach ($drawnby[$userid] ?? [] as $source) {
                    $reasons[] = get_string(
                        'manage:source:' . $source['kind'],
                        'local_reportlms',
                        s($source['name'])
                    );
                }

                $why = html_writer::span(
                    $reasons
                        ? get_string('manage:why:drawnby', 'local_reportlms', implode(', ', $reasons))
                        : get_string('manage:why:source', 'local_reportlms'),
                    'text-muted'
                );
            }

            $peopletable->data[] = [
                $name,
                $why,
                $bysource
                    ? ''
                    : html_writer::link($release, get_string('manage:release', 'local_reportlms')),
            ];
        }

        echo html_writer::table($peopletable);
    }

    /*
     * Adding people happens here, on the unit, rather than in a section at the
     * bottom of the page with a unit dropdown on it.
     *
     * That dropdown was the whole problem: choosing people and choosing which
     * unit they go into were two answers to two questions on one form, and the
     * page they belonged to was three sections away from the unit itself. Here
     * the unit is already known, so the form asks one thing.
     */
    /*
     * The course list for the picker, built once here.
     *
     * get_courses() rather than a hand-rolled query: it applies the visibility
     * rules and returns the site course, which is dropped because "everyone on
     * the site" is not a department.
     */
    $courseoptions = [];

    /*
     * The headcount beside each course, because choosing one is a decision
     * about how many people move.
     *
     * A course on a real site drew 1,200 people into a department in one press,
     * and the picker had said nothing about that beforehand. The number is the
     * warning.
     */
    $participantcounts = mapping::participant_counts();

    foreach (get_courses('all', 'c.shortname ASC', 'c.id, c.shortname, c.fullname') as $course) {
        if ((int) $course->id === SITEID) {
            continue;
        }

        $courseoptions[$course->id] = format_string($course->fullname)
            . ' (' . ($participantcounts[(int) $course->id] ?? 0) . ')';
    }

    /*
     * The other two ways to name a set of people.
     *
     * Categories come from Moodle's own list, which is already indented to show
     * the tree. Cohorts are offered only when the site has any.
     *
     * Groups are deliberately absent. They are the obvious third way and one
     * connected site has 32,024 of them, so a preloaded picker is not an
     * option; that one needs a search endpoint of its own.
     */
    $categoryoptions = \core_course_category::make_categories_list();

    $cohortoptions = [];

    foreach ($DB->get_records('cohort', ['visible' => 1], 'name ASC', 'id, name') as $cohort) {
        $cohortoptions[$cohort->id] = format_string($cohort->name);
    }

    /*
     * Groups, when there are few enough to list.
     *
     * Measured: 2 on one connected site and 32,024 on another. The second is why
     * this is guarded rather than simply built: an autocomplete holding 32,024
     * options is megabytes of markup and a browser that stops responding.
     *
     * Above the limit the form says so and points at courses, which is honest
     * and actionable. Replacing this with a search endpoint is the proper fix
     * and wants an AMD module.
     */
    $groupcount = $DB->count_records('groups');
    $groupoptions = [];
    $toomanygroups = 0;

    if ($groupcount > 0 && $groupcount <= 500) {
        $sql = 'SELECT g.id, g.name, c.fullname
                  FROM {groups} g
                  JOIN {course} c ON c.id = g.courseid
              ORDER BY c.fullname ASC, g.name ASC';

        foreach ($DB->get_records_sql($sql) as $group) {
            // The course name is half the answer: two courses commonly hold a
            // group of the same name, and a picker of bare group names would
            // make somebody guess which.
            $groupoptions[$group->id] = format_string($group->fullname) . ': ' . format_string($group->name);
        }
    } else if ($groupcount > 500) {
        $toomanygroups = $groupcount;
    }

    /*
     * The values in use across every text profile field on the site.
     *
     * Any field, not one nominated in the settings. There used to be a
     * site-wide "department field" because the tree was derived from it and
     * there could only be one answer. A unit draws from whatever describes it,
     * and on a real site that is sometimes the department field and sometimes
     * the office, the contract type or the region.
     *
     * Each option is `fieldid:value`, because the same value in two fields is
     * two different sets of people.
     *
     * Empty on a site whose profile fields say nothing about its organisation,
     * which is exactly the site this picker would be no use to anyway.
     */
    $profilevalues = [];
    $toomanyvalues = false;

    // Same order of magnitude as the group cap above, and for the same reason:
    // past it the markup is the problem, not the query.
    $maxprofilevalues = 500;

    $datacolumn = $DB->sql_compare_text('d.data', 255);

    // Free text and menu-of-choices. The other datatypes are checkboxes, dates
    // and textareas, none of which names a set of people.
    [$typesql, $typeparams] = $DB->get_in_or_equal(['text', 'menu'], SQL_PARAMS_NAMED, 'type');

    /*
     * Never a field the organisation is published into.
     *
     * Drawing a unit from a field write-back writes is a loop: Sales publishes
     * "Sales", Support draws everybody whose value is "Sales", the person moves
     * to Support, Support publishes "Support", and they move back. The
     * function field stays offered, because it is read and never written and
     * "everybody whose function is Driver" is a sentence somebody may mean.
     */
    $published = array_values(array_filter(\local_reportlms\local\writeback::targets()));
    $excludesql = '';

    if ($published) {
        [$excludein, $excludeparams] = $DB->get_in_or_equal($published, SQL_PARAMS_NAMED, 'pub', false);
        $excludesql = " AND f.shortname {$excludein}";
        $typeparams += $excludeparams;
    }

    // Nor a field this person may not see on somebody's profile.
    $hiddenfields = \local_reportlms\local\profile_fields::hidden_ids();

    if ($hiddenfields) {
        [$hiddenin, $hiddenparams] = $DB->get_in_or_equal($hiddenfields, SQL_PARAMS_NAMED, 'hid', false);
        $excludesql .= " AND f.id {$hiddenin}";
        $typeparams += $hiddenparams;
    }

    $sql = "SELECT DISTINCT f.id AS fieldid, f.name AS fieldname, {$datacolumn} AS value
              FROM {user_info_data} d
              JOIN {user_info_field} f ON f.id = d.fieldid
             WHERE f.datatype {$typesql}{$excludesql} AND {$datacolumn} <> :empty
          ORDER BY f.name ASC, value ASC";

    $recordset = $DB->get_recordset_sql($sql, $typeparams + ['empty' => '']);

    foreach ($recordset as $row) {
        if (count($profilevalues) >= $maxprofilevalues) {
            // A select with ten thousand options is not a picker. Said out
            // loud below rather than silently truncated, because a list that
            // quietly stops is how somebody concludes a value does not exist.
            $toomanyvalues = true;

            break;
        }

        $profilevalues[$row->fieldid . ':' . $row->value] =
            format_string($row->fieldname) . ': ' . format_string($row->value);
    }

    $recordset->close();

    /*
     * What this unit already draws from, so the pickers open holding it.
     *
     * Without this the sources were write-only: chosen once, applied, and then
     * invisible, so the only way to see what a unit drew from was to notice
     * people in it nobody had named.
     */
    $selectedsources = [
        'courseids' => [],
        'categoryids' => [],
        'cohortids' => [],
        'groupids' => [],
        'profilevalues' => [],
    ];
    $hashiddensource = false;

    foreach (mapping::sources_of($openunit) as $source) {
        switch ($source->itemtype) {
            case 'course':
                $selectedsources['courseids'][] = (int) $source->itemid;
                break;
            case 'category':
                $selectedsources['categoryids'][] = (int) $source->itemid;
                break;
            case 'cohort':
                $selectedsources['cohortids'][] = (int) $source->itemid;
                break;
            case 'group':
                $selectedsources['groupids'][] = (int) $source->itemid;
                break;
            case 'profilefield':
                if (isset($hiddenfields[(int) $source->itemid])) {
                    $hashiddensource = true;
                    break;
                }

                $selectedsources['profilevalues'][] = $source->itemid . ':' . $source->itemvalue;
                break;
        }
    }

    /*
     * What the pickers below decide, said before somebody uses them.
     *
     * Choosing two courses reads as "report on these two courses" and it is
     * not: it is "everybody on either course belongs to this unit", and their
     * report then covers every course they are on. Somebody who picks a course
     * expecting the first meaning gets numbers they cannot explain, so the
     * sentence goes above the pickers rather than in a help icon beside one.
     */
    echo html_writer::tag('h4', get_string('manage:sources', 'local_reportlms'), ['class' => 'mt-4']);
    echo html_writer::div(
        get_string('manage:sources_help', 'local_reportlms'),
        'alert alert-info'
    );

    if ($hashiddensource) {
        echo html_writer::div(get_string('manage:hiddensource', 'local_reportlms'), 'alert alert-secondary');
    }

    (new \local_reportlms\form\place_person($pageurl->out(false), [
        'nodeid' => $openunit,
        'members' => mapping::placed_members_of($openunit),
        'courses' => $courseoptions,
        'categories' => $categoryoptions,
        'cohorts' => $cohortoptions,
        'groups' => $groupoptions,
        'toomanygroups' => $toomanygroups,
        'profilevalues' => $profilevalues,
        'toomanyvalues' => $toomanyvalues,
        'selected' => $selectedsources,
    ]))->display();

    echo $OUTPUT->footer();

    exit;
}

echo html_writer::tag('p', get_string('manage:intro', 'local_reportlms'), ['class' => 'text-muted']);


// ------------------------------------------------------ unmeasurable ----

/*
 * The courses the report cannot say anything about, named, with the way to fix
 * each one.
 *
 * A course with no completion criteria never completes anybody, so it is left
 * out of the report entirely. The dashboard can only say how many were left
 * out: course identifiers reach it as one-way pseudonyms, so it cannot name a
 * course or link to it. Here both are possible, which is why the list lives on
 * this page and not on the dashboard.
 *
 * Absent entirely when there are none, rather than an empty panel announcing a
 * problem nobody has.
 */
$unmeasurable = \local_reportlms\local\collector\dimensions::unmeasurable_courses();

if ($unmeasurable) {
    echo html_writer::start_tag('div', ['class' => 'card mb-4 border-warning']);
    echo html_writer::div(
        html_writer::tag('strong', get_string(
            'manage:unmeasurable',
            'local_reportlms',
            count($unmeasurable)
        )),
        'card-header py-2'
    );
    echo html_writer::start_tag('div', ['class' => 'card-body py-3']);

    echo html_writer::tag(
        'p',
        get_string('manage:unmeasurable_help', 'local_reportlms'),
        ['class' => 'text-muted']
    );

    echo html_writer::start_tag('ul', ['class' => 'mb-0']);

    foreach ($unmeasurable as $courseid => $coursename) {
        echo html_writer::tag(
            'li',
            s($coursename) . ' ' . html_writer::link(
                new moodle_url('/course/completion.php', ['id' => $courseid]),
                get_string('manage:setcompletion', 'local_reportlms'),
                ['class' => 'ml-2 ms-2']
            )
        );
    }

    echo html_writer::end_tag('ul');
    echo html_writer::end_tag('div');
    echo html_writer::end_tag('div');
}


// ---------------------------------------------------------------- units ----

echo html_writer::tag('h3', get_string('manage:units', 'local_reportlms'));

/*
 * Who runs each unit, worked out once for the table and the filter both.
 *
 * Roles are skipped. A role names a set that changes on its own, so "filter by
 * manager" cannot mean a role without meaning something different tomorrow;
 * the register below still lists them, because there it is a fact about access
 * rather than a person to filter by.
 */
$managerof = [];
$managernames = [];

foreach (mapping::managers() as $managerrow) {
    if ($managerrow->roleid) {
        continue;
    }

    $manageruser = core_user::get_user((int) $managerrow->userid);
    $managername = $manageruser
        ? fullname($manageruser)
        : get_string('manage:goneuser', 'local_reportlms');

    $managerof[(int) $managerrow->nodeid][(int) $managerrow->userid] = $managername;
    $managernames[(int) $managerrow->userid] = $managername;
}

\core_collator::asort($managernames);

/*
 * What a new unit can sit under: any department, at any depth.
 *
 * This offered only sectors, because the tree was two fixed levels, sectors
 * holding departments. It is not any more: a department nests inside a
 * department, as deep as somebody needs, so every unit is a candidate parent
 * and the level picker has nothing left to ask.
 */
$parents = [0 => get_string('manage:noparent', 'local_reportlms')];

foreach ($nodes as $node) {
    $parents[$node->id] = $node->name;
}

/*
 * The form sits above the list, and that is the whole point of the panel.
 *
 * It used to sit underneath, which meant the thing you came to the page to do
 * moved further down the screen the more you had used the page: five units is a
 * scroll, forty is off the bottom entirely. A list is a record of what you have
 * made, so it belongs after the making.
 */
echo html_writer::start_tag('div', ['class' => 'card mb-4']);
echo html_writer::div(
    html_writer::tag('strong', get_string('manage:addunit', 'local_reportlms')),
    'card-header py-2'
);
echo html_writer::start_tag('div', ['class' => 'card-body py-3']);
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $pageurl->out(false),
    // gap-2 is Bootstrap 5 and the themes here are Bootstrap 4, so it did
    // nothing and the three controls sat flush against each other. The margins
    // below are on the controls themselves, which works in both.
    'class' => 'd-flex flex-wrap align-items-center mb-0',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'addnode']);
echo html_writer::empty_tag('input', [
    'type' => 'text',
    'name' => 'name',
    'required' => 'required',
    'placeholder' => get_string('manage:unitname', 'local_reportlms'),
    'class' => 'form-control d-inline-block w-auto mr-2 me-2 mb-2',
]);
// Every unit is a department. The kind still travels, because the tree stores
// it and the roll-up rules read it; it is just no longer a question.
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'kind', 'value' => 'department']);
echo html_writer::select($parents, 'parentid', 0, false, [
    'class' => 'form-select custom-select d-inline-block w-auto mr-2 me-2 mb-2',
]);
echo html_writer::tag('button', get_string('manage:addunit', 'local_reportlms'), [
    'type' => 'submit',
    'class' => 'btn btn-primary mb-2',
]);
echo html_writer::end_tag('form');
echo html_writer::end_tag('div');
echo html_writer::end_tag('div');


if (!$nodes) {
    echo html_writer::tag('p', get_string('manage:nounits', 'local_reportlms'), ['class' => 'text-muted']);
} else {
    $membercounts = mapping::member_counts();

    /*
     * The tree, as a tree.
     *
     * The table used to say the shape in two columns, a Level that read
     * "Department" on every row once sectors were removed, and a "Sector above
     * it" naming a parent that is now itself a department. Indentation says the
     * same thing in no columns at all, and it is the shape somebody is actually
     * building.
     */
    $childrenof = [];

    foreach ($nodes as $node) {
        $childrenof[(int) ($node->parentid ?? 0)][] = $node;
    }

    /*
     * What the dashboard would say about this unit.
     *
     * The count was direct members only, so Operations read 0 on this page
     * while its report read 22, the people are in the departments underneath
     * it. Two screens, one tree, two answers, and no way to tell which was
     * lying. Counted distinct, as the report counts it: somebody in two
     * departments of one sector is one person in that sector.
     */
    $rolledup = mapping::rolled_up_counts();

    // Depth per unit, for the indent. Walked from the roots so a unit whose
    // parent has been filtered away still gets a number rather than a warning.
    $depthof = [];

    $walk = function (int $parentid, int $depth) use (&$walk, &$depthof, $childrenof): void {
        foreach ($childrenof[$parentid] ?? [] as $node) {
            $depthof[(int) $node->id] = $depth;
            $walk((int) $node->id, $depth + 1);
        }
    };

    $walk(0, 0);

    /*
     * Rows in tree order, so the indent above lands under the right parent.
     * mapping::nodes() sorts by name, which reads as a flat alphabetical list
     * and puts a child three rows from its parent.
     */
    $treeorder = [];

    $order = function (int $parentid) use (&$order, &$treeorder, $childrenof): void {
        foreach ($childrenof[$parentid] ?? [] as $node) {
            $treeorder[(int) $node->id] = $node;
            $order((int) $node->id);
        }
    };

    $order(0);

    // Anything the walk could not reach, a unit whose parent row has gone,
    // still belongs on the page rather than disappearing from it.
    $treeorder += $nodes;

    /*
     * The filter, and it runs here rather than in the browser.
     *
     * The table pages at fifty. A filter that hid rows on the page you happen
     * to be on would answer "no units match" while the match sat on page four,
     * which is a wrong answer delivered instantly. So the whole tree is
     * narrowed first and the pager runs over what is left.
     */
    $filterform = html_writer::start_tag('form', [
        'method' => 'get',
        'action' => $pageurl->out_omit_querystring(),
        'class' => 'd-flex flex-wrap align-items-center mb-3',
    ]);

    $filterform .= html_writer::empty_tag('input', [
        'type' => 'text',
        'name' => 'q',
        'value' => $unitsearch,
        'placeholder' => get_string('manage:search', 'local_reportlms'),
        'aria-label' => get_string('manage:search', 'local_reportlms'),
        'class' => 'form-control d-inline-block w-auto mr-2 me-2 mb-2',
    ]);

    $managerchoices = [
        0 => get_string('manage:anymanager', 'local_reportlms'),
        -1 => get_string('manage:nomanager', 'local_reportlms'),
    ] + $managernames;

    $filterform .= html_writer::select(
        $managerchoices,
        'manager',
        $managerfilter,
        false,
        [
            'class' => 'form-select custom-select d-inline-block w-auto mr-2 me-2 mb-2',
            'aria-label' => get_string('manage:manager', 'local_reportlms'),
        ]
    );

    $filterform .= html_writer::tag('button', get_string('search'), [
        'type' => 'submit',
        'class' => 'btn btn-secondary mb-2',
    ]);

    if ($filterparams) {
        $filterform .= html_writer::link(
            $pageurl,
            get_string('manage:showall', 'local_reportlms'),
            ['class' => 'btn btn-link mb-2']
        );
    }

    $filterform .= html_writer::end_tag('form');

    /*
     * Search, once there is something to search.
     *
     * Above five rows it is a row of screen that answers a question nobody has:
     * the whole list is already visible. It appears past a screenful, and
     * whenever a filter is already on, or there would be no way to clear one.
     */
    if (count($nodes) > 10 || $filterparams) {
        echo $filterform;
    }

    // Tree order, so a child sits under its parent rather than wherever the
    // alphabet put it. Filtering keeps that order; it just shows fewer rows.
    $shownodes = $treeorder;

    if ($filterparams) {
        $needle = \core_text::strtolower($unitsearch);

        $shownodes = array_filter($treeorder, static function ($node) use ($nodes, $needle, $managerfilter, $managerof) {
            if ($needle !== '') {
                /*
                 * The parent counts as part of the name.
                 *
                 * Two units may legally be called HR, one under Transport and
                 * one under Office, and the only thing that tells them apart is
                 * the sector above them. Searching "transport" should find the
                 * one that lives there.
                 */
                $parent = $node->parentid && isset($nodes[$node->parentid])
                    ? $nodes[$node->parentid]->name
                    : '';

                if (!str_contains(\core_text::strtolower($node->name . ' ' . $parent), $needle)) {
                    return false;
                }
            }

            if ($managerfilter === -1) {
                return empty($managerof[(int) $node->id]);
            }

            if ($managerfilter > 0) {
                return isset($managerof[(int) $node->id][$managerfilter]);
            }

            return true;
        });
    }
    /*
     * A page at a time, because a real tree is not a short list.
     *
     * Measured on a connected site: 284 units, each row counting its own
     * members, which is 284 membership lookups and a table nobody scrolls to
     * the end of. Fifty is about a screen and a half.
     *
     * Only the rows are paged. Everything below this table, the sector picker
     * and the manager register, still reads the whole tree: a unit you cannot
     * see on page one is still a unit you may put somebody in.
     */
    $unitsperpage = 50;
    $unitpage = optional_param('page', 0, PARAM_INT);
    $totalunits = count($shownodes);

    if ($unitpage * $unitsperpage >= $totalunits) {
        // A stale page number, after deleting the last unit on the last page or
        // after a filter that leaves fewer pages than you were on. Landing on an
        // empty table reads as the tree having vanished.
        $unitpage = 0;
    }

    $shownnodes = array_slice($shownodes, $unitpage * $unitsperpage, $unitsperpage, true);

    $table = new html_table();
    $table->head = [
        get_string('manage:unit', 'local_reportlms'),
        get_string('manage:manager', 'local_reportlms'),
        get_string('manage:people', 'local_reportlms'),
        '',
    ];

    foreach ($shownnodes as $node) {
        $delete = new moodle_url($returnurl, [
            'action' => 'deletenode',
            'nodeid' => $node->id,
            'sesskey' => sesskey(),
            'page' => $unitpage,
        ]);

        /*
         * The count is a number, and only that.
         *
         * It used to be a link on the rows that had people and plain text on the
         * rows that did not, so the same column meant two different things down
         * one table, and the row with nobody in it, the one most in need of the
         * way in, was the row that did not offer it. The people button on the
         * right is that way in, on every row.
         */
        $placed = $membercounts[(int) $node->id] ?? 0;
        $peopleurl = new moodle_url($returnurl, ['people' => $node->id]);

        /*
         * An icon on every row, not only on the rows that already have people.
         *
         * The count was the only way in, so a unit with nobody in it offered no
         * way to put anybody in it: the one row that most needed the link was
         * the one row that did not have it.
         */
        $peoplelink = html_writer::link(
            $peopleurl,
            $OUTPUT->pix_icon('i/users', get_string('manage:peoplein', 'local_reportlms', $node->name)),
            [
                'class' => 'btn local-reportlms-btn local-reportlms-btn-icon',
                'title' => get_string('manage:peoplein', 'local_reportlms', $node->name),
            ]
        );

        /*
         * Delete as an icon, matching the people button it sits beside.
         *
         * The word set the column's width against a control nobody uses often,
         * and two different shapes in one cell read as two different kinds of
         * thing. The unit's name is in the label rather than in the cell, so
         * the icon still announces which row it would delete.
         */
        /*
         * Asked first, because the icon does not warn the way the word did.
         *
         * The link deleted on the press, which the word Delete at least
         * announced. A glyph beside the glyph that opens a unit does not, and
         * there is nothing to undo it with, so the question is the warning now.
         */
        $deletelink = $OUTPUT->action_link(
            $delete,
            $OUTPUT->pix_icon('t/delete', get_string('manage:deleteunit', 'local_reportlms', $node->name)),
            new confirm_action(get_string('manage:deleteunitconfirm', 'local_reportlms', $node->name)),
            [
                'class' => 'btn local-reportlms-btn local-reportlms-btn-icon '
                    . 'local-reportlms-btn-danger text-danger',
                'title' => get_string('manage:deleteunit', 'local_reportlms', $node->name),
            ]
        );

        $kindicon = $OUTPUT->pix_icon('i/folder', '', 'moodle', ['class' => 'me-2 text-muted']);

        /*
         * The indent, and the one case it cannot be trusted.
         *
         * A filtered table shows a unit whose parent may not be on screen, so
         * an indent would place it under whatever happens to be above it. There
         * the parent is named beside it instead, the only place that column
         * still earns its width.
         */
        $depth = $depthof[(int) $node->id] ?? 0;
        $parentname = $node->parentid && isset($nodes[$node->parentid])
            ? $nodes[$node->parentid]->name
            : null;

        if ($filterparams) {
            $unitcell = $kindicon . s($node->name);

            if ($parentname !== null) {
                $unitcell .= ' ' . html_writer::tag(
                    'span',
                    get_string('manage:insideof', 'local_reportlms', s($parentname)),
                    ['class' => 'text-muted small']
                );
            }
        } else {
            $unitcell = html_writer::tag(
                'span',
                $kindicon . s($node->name),
                // Bootstrap's own spacing scale, which Boost already ships, so
                // this needs no stylesheet of its own. Capped at four so a deep
                // tree does not walk the name off the side of the table.
                ['class' => 'd-inline-block ps-' . min(4, $depth * 2)]
            );
        }

        $managers = $managerof[(int) $node->id] ?? [];

        /*
         * The rolled-up number first, because it is the one the report shows.
         *
         * The direct count follows only where the two differ, which is exactly
         * the case that used to read as a bug: a unit holding no one itself but
         * three departments' worth of people underneath it.
         */
        $total = $rolledup[(int) $node->id] ?? $placed;
        $peoplecell = (string) $total;

        if ($total !== $placed) {
            $peoplecell .= ' ' . html_writer::tag(
                'span',
                get_string('manage:peopledirect', 'local_reportlms', $placed),
                ['class' => 'text-muted small']
            );
        }

        $table->data[] = [
            $unitcell,
            $managers
                ? s(implode(', ', $managers))
                : html_writer::tag(
                    'span',
                    get_string('manage:nomanager', 'local_reportlms'),
                    ['class' => 'text-muted']
                ),
            $peoplecell,
            $peoplelink . ' ' . $deletelink,
        ];
    }

    if ($table->data) {
        echo html_writer::table($table);
        echo $OUTPUT->paging_bar($totalunits, $unitpage, $unitsperpage, $returnurl);
    } else {
        /*
         * An empty filtered table says why it is empty.
         *
         * A table with a heading and no rows is the same picture as a tree that
         * has been deleted, and the filter that caused it is two controls up
         * the page where somebody who has scrolled cannot see it.
         */
        echo html_writer::div(
            get_string('manage:nomatch', 'local_reportlms')
            . ' ' . html_writer::link($pageurl, get_string('manage:showall', 'local_reportlms')),
            'alert alert-info'
        );
    }

    /*
     * Names that appear twice, said once above the table.
     *
     * Legal and confusing, which is exactly the combination worth a sentence:
     * `HR` under Transport and `HR` under Office are two different groups of
     * people, and two identical-looking rows. The Parent column tells them
     * apart once somebody knows to look at it, and this is what makes them
     * know.
     */
    $repeated = mapping::repeated_names();

    if ($repeated) {
        echo html_writer::div(
            get_string('manage:repeatednames', 'local_reportlms', s(implode(', ', $repeated))),
            'text-muted small mt-2'
        );
    }
}

// ------------------------------------------------------------- managers ----

/*
 * The units, as a picker's options. Built once here because three things below
 * need them: the manager form, the person form, and the in-place unit editor on
 * a register row.
 */
$unitoptions = [];

foreach ($nodes as $node) {
    $unitoptions[$node->id] = $node->name;
}

echo html_writer::tag('h3', get_string('manage:managers', 'local_reportlms'));
echo html_writer::tag('p', get_string('manage:managers_help', 'local_reportlms'), ['class' => 'text-muted']);

/*
 * Naming somebody comes before the register of who is already named, for the
 * same reason it does in the units section above: the register grows, the form
 * does not, and the thing you came here to do should not move.
 */
if ($nodes) {
    echo html_writer::start_tag('div', ['class' => 'card mb-4']);
    echo html_writer::div(
        html_writer::tag('strong', get_string('manage:addmanager', 'local_reportlms')),
        'card-header py-2'
    );
    echo html_writer::start_tag('div', ['class' => 'card-body py-3']);

    (new \local_reportlms\form\name_manager($pageurl->out(false), [
        'units' => $unitoptions,
    ]))->display();

    echo html_writer::end_tag('div');
    echo html_writer::end_tag('div');
} else {
    /*
     * Say why there is no form here.
     *
     * There used to be nothing: a heading, a line saying nobody manages
     * anything, and then blank page where the controls belong. A control that
     * is absent for a good reason looks exactly like one that is broken, and
     * the reader has no way to tell which. This is the same fault the report
     * page had when it showed zeros with no explanation.
     */
    echo html_writer::tag(
        'p',
        get_string('manage:needunitformanager', 'local_reportlms'),
        ['class' => 'alert alert-info']
    );
}

/*
 * The register, and it has to be one.
 *
 * Being a manager is data here rather than a role assignment, so an
 * administrator asking "who can see staff training data" would otherwise have
 * two places to look. This lists both routes in one table: the people named
 * below, and the people who arrived by holding the capability.
 */
$table = new html_table();
$table->head = [
    get_string('manage:manager', 'local_reportlms'),
    get_string('manage:unit', 'local_reportlms'),
    get_string('manage:route', 'local_reportlms'),
    '',
];

/*
 * One row per person per unit, whichever way they got there.
 *
 * Somebody named here who also holds the capability used to appear twice, once
 * per route, which reads as two managers and invites somebody to remove "the
 * duplicate". One person, one row, and one route: being named is a statement
 * somebody made here, and it is the answer whenever it exists.
 *
 * Roles stay on their own rows. A role names a set of people that changes on its
 * own, so it cannot be merged with any individual without saying something
 * untrue about who is in it.
 */

$register = [];
$editid = optional_param('edit', 0, PARAM_INT);

foreach (mapping::managers() as $row) {
    if ($row->roleid) {
        $register['role:' . $row->id] = (object) [
            'who' => get_string('manage:everyoneholding', 'local_reportlms', $roles[$row->roleid] ?? $row->roleid),
            // The same name without the markup, for the confirmation, which is
            // a dialog and cannot carry a link.
            'whoplain' => get_string('manage:everyoneholding', 'local_reportlms', $roles[$row->roleid] ?? $row->roleid),
            'unit' => isset($nodes[$row->nodeid]) ? $nodes[$row->nodeid]->name : '-',
            'nodeid' => (int) $row->nodeid,
            'userid' => 0,
            'mappingid' => (int) $row->id,
            'capability' => false,
        ];

        continue;
    }

    $user = core_user::get_user($row->userid);

    $register['u:' . $row->userid . ':' . $row->nodeid] = (object) [
        'who' => $personlink($user, get_string('manage:goneuser', 'local_reportlms')),
        'whoplain' => $user ? fullname($user) : get_string('manage:goneuser', 'local_reportlms'),
        'unit' => isset($nodes[$row->nodeid]) ? $nodes[$row->nodeid]->name : '-',
        'nodeid' => (int) $row->nodeid,
        'userid' => (int) $row->userid,
        'mappingid' => (int) $row->id,
        'capability' => false,
    ];
}

/*
 * Everybody who can reach a report without anybody having named them.
 *
 * They belong on this register because it answers "who can see staff training
 * data", and a role grant is one of the ways somebody can. They get no unit:
 * holding local/reportlms:view says nothing about which department is theirs,
 * and the page used to guess one from their profile field and show it as
 * though it were a fact. The Fix in their row is how that becomes one.
 */
foreach (capability_holders::holders() as $userid) {
    $user = core_user::get_user($userid);
    $key = 'u:' . $userid . ':none';

    $register[$key] = $register[$key] ?? (object) [
        'who' => $personlink($user, (string) $userid),
        'whoplain' => $user ? fullname($user) : (string) $userid,
        'unit' => '-',
        'nodeid' => 0,
        'userid' => (int) $userid,
        'mappingid' => 0,
        'capability' => false,
    ];
    $register[$key]->capability = true;
}

/*
 * How many people are named here and also reach this through a role.
 *
 * Counted rather than shown per row. Two routes in one cell described a state
 * to be resolved as though it were a fact about somebody, and invited whoever
 * read it to remove "the duplicate".
 */
$alsogranted = 0;

foreach ($register as $entry) {
    /*
     * One route per row, and being named is the one that wins.
     *
     * A naming is a statement somebody made on this page. A capability is how
     * they happened to get in before anybody stated it. Where both are true the
     * naming is the answer, and the grant underneath is a tidy-up rather than a
     * second kind of manager.
     */
    if ($entry->mappingid) {
        $route = get_string('manage:route:named', 'local_reportlms');

        if ($entry->capability) {
            $alsogranted++;
        }
    } else {
        $route = get_string('manage:route:capability', 'local_reportlms');
    }

    $actions = [];

    if ($entry->mappingid) {
        $actions[] = html_writer::link(
            new moodle_url($pageurl, ['edit' => $entry->mappingid]),
            get_string('edit')
        );
        /*
         * Remove takes away the naming and nothing else.
         *
         * A capability is a role assignment in Moodle, and this editor does not
         * edit roles: being a manager is data here precisely so that it can be
         * stated and withdrawn without touching them. So a person who also holds
         * the capability stays in this table afterwards, with one route left,
         * and the button says which one it is taking so that looks deliberate
         * rather than broken.
         */
        /*
         * Asked first, and the question differs by what is left afterwards.
         *
         * Removing a naming from somebody who also holds the capability leaves
         * them on this list with one route; removing the only route takes the
         * unit's report away from them. Those are two different answers to
         * "what happens if I press this", so they are two different questions.
         */
        $removeargs = (object) [
            'who' => $entry->whoplain,
            'unit' => $entry->unit,
        ];

        $actions[] = $OUTPUT->action_link(
            new moodle_url($pageurl, [
                'action' => 'removemanager',
                'id' => $entry->mappingid,
                'sesskey' => sesskey(),
            ]),
            $entry->capability
                ? get_string('manage:removenaming', 'local_reportlms')
                : get_string('remove'),
            new confirm_action(get_string(
                $entry->capability ? 'manage:removenamingconfirm' : 'manage:removemanagerconfirm',
                'local_reportlms',
                $removeargs
            )),
            ['class' => 'text-danger']
        );
    } else if ($entry->userid && $entry->nodeid) {
        // Detected, and the unit it points at exists, so it can be written down.
        $actions[] = html_writer::link(
            new moodle_url($pageurl, [
                'action' => 'namehere',
                'userid' => $entry->userid,
                'nodeid' => $entry->nodeid,
                'sesskey' => sesskey(),
            ]),
            get_string('manage:fix', 'local_reportlms'),
            ['title' => get_string('manage:fix_help', 'local_reportlms')]
        );
    }

    if ($editid && $editid === $entry->mappingid && $unitoptions) {
        // The unit cell becomes the editor, in place. A correction is a small
        // act and does not deserve a second screen to get lost on.
        $cell = html_writer::start_tag('form', ['method' => 'get', 'action' => $pageurl->out_omit_querystring(), 'class' => 'd-flex gap-2'])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'movemanager'])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $entry->mappingid])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::select($unitoptions, 'nodeid', $entry->nodeid, false, ['class' => 'custom-select'])
            . html_writer::empty_tag('input', [
                'type' => 'submit',
                'class' => 'btn btn-primary',
                'value' => get_string('savechanges'),
            ])
            . html_writer::end_tag('form');
    } else {
        $cell = s($entry->unit);
    }

    $table->data[] = [
        $entry->who,
        $cell,
        $route,
        implode(' &nbsp; ', $actions),
    ];
}

if (!$table->data) {
    echo html_writer::tag('p', get_string('manage:nomanagers', 'local_reportlms'), ['class' => 'text-muted']);
} else {
    echo html_writer::table($table);
}

/*
 * The overlap, said once rather than per row.
 *
 * These people are named here and would also get in through a role, so the
 * naming is not yet the only thing holding their access up and removing it
 * would not remove them. Nothing on this page can fix that: a capability lives
 * in a role definition, and taking it off one person would mean stripping a
 * role that carries hundreds of other things. So this points at the place that
 * can, rather than offering a button that would quietly do the wrong amount.
 */
if ($alsogranted) {
    $roleurl = new moodle_url('/admin/roles/manage.php');

    echo html_writer::div(
        get_string('manage:alsogranted', 'local_reportlms', $alsogranted)
        . ' ' . html_writer::link($roleurl, get_string('manage:alsogranted_link', 'local_reportlms')),
        'text-muted small mt-2'
    );
}


echo $OUTPUT->footer();
