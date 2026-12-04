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

namespace mod_adele;

use advanced_testcase;
use context_module;
use core\check\access\defaultuserrole;
use core\check\result;
use mod_adele\local\context_contract;
use mod_adele\local\view_mode;

/**
 * The risk of mod/adele:readinstance and what it grants (local_adele #21).
 *
 * The capability is the participant's view of an ADELE activity and is allowed to the default
 * user role. It carried RISK_XSS, so Moodle's security check core_defaultuserrole reported the
 * default user role as CRITICAL. It writes nothing and lets nobody publish content to others: the
 * risk is RISK_PERSONAL (the view can show the names and progress of one's group). These tests
 * hold the classification, the security check, the authorisation it stands for, and the way an
 * upgrade carries the new metadata into an existing site without touching role overrides.
 *
 * @package     mod_adele
 * @category    test
 * @copyright   2026 Wunderbyte GmbH
 * @copyright   2026 Ralf Erlebach
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers      \mod_adele\local\view_mode
 * @covers      \mod_adele\local\context_contract
 */
final class readinstance_risk_test extends advanced_testcase {
    /** @var int The risks core_defaultuserrole treats as critical for the default user role. */
    private const CRITICAL = RISK_XSS | RISK_CONFIG | RISK_DATALOSS;

    /**
     * The installed metadata: a view capability with RISK_PERSONAL only, allowed to the user
     * archetype - none of the risks the security check counts.
     */
    public function test_metadata(): void {
        global $DB;
        $this->resetAfterTest();
        $cap = $DB->get_record('capabilities', ['name' => 'mod/adele:readinstance'], '*', MUST_EXIST);
        $this->assertSame(RISK_PERSONAL, (int) $cap->riskbitmask);
        $this->assertSame(0, (int) $cap->riskbitmask & self::CRITICAL);
        $this->assertSame('view', $cap->captype);
        $userrole = $DB->get_record('role', ['shortname' => 'user'], '*', MUST_EXIST);
        $this->assertSame(CAP_ALLOW, (int) $DB->get_field('role_capabilities', 'permission', [
            'roleid' => $userrole->id,
            'capability' => 'mod/adele:readinstance',
            'contextid' => \context_system::instance()->id,
        ]), 'Learners keep the participant view.');
    }

    /**
     * No ADELE capability allowed to the default user role carries a risk the security check
     * counts (the whole family, so a later capability cannot bring the finding back).
     */
    public function test_no_adele_capability_of_the_default_user_role_is_critical(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $sql = "SELECT rc.capability, cap.riskbitmask
                  FROM {role_capabilities} rc
                  JOIN {capabilities} cap ON cap.name = rc.capability
                 WHERE rc.roleid = :roleid AND rc.permission = :allow
                   AND (cap.component IN ('mod_adele', 'local_adele', 'enrol_adele'))";
        $rows = $DB->get_records_sql($sql, ['roleid' => $CFG->defaultuserroleid, 'allow' => CAP_ALLOW]);
        $this->assertNotEmpty($rows, 'The default user role has ADELE capabilities (readinstance, local view).');
        foreach ($rows as $row) {
            $this->assertSame(0, (int) $row->riskbitmask & self::CRITICAL, $row->capability);
        }
    }

    /**
     * Moodle's own check on a site with an otherwise secure default user role: OK. A risky
     * capability that has nothing to do with ADELE still makes it CRITICAL - other findings stay
     * visible, the check is not switched off.
     */
    public function test_core_defaultuserrole_check(): void {
        global $CFG;
        $this->resetAfterTest();
        $check = new defaultuserrole();
        $this->assertSame(result::OK, $check->get_result()->get_status(), 'ADELE installed: OK.');

        // An unrelated risky right for the default user role: the finding is still reported.
        assign_capability('moodle/course:update', CAP_ALLOW, $CFG->defaultuserroleid, \context_system::instance()->id);
        $this->assertGreaterThan(
            0,
            (int) get_capability_info('moodle/course:update')->riskbitmask & self::CRITICAL,
            'The probe capability is one the check counts.'
        );
        $this->assertSame(result::CRITICAL, (new defaultuserrole())->get_result()->get_status());

        // The old classification of readinstance alone makes it CRITICAL again (the finding of #21).
        unassign_capability('moodle/course:update', $CFG->defaultuserroleid, \context_system::instance()->id);
        $this->assertSame(result::OK, (new defaultuserrole())->get_result()->get_status());
        $this->set_risk(RISK_XSS);
        $this->assertSame(result::CRITICAL, (new defaultuserrole())->get_result()->get_status());
    }

    /**
     * What the capability grants: the participant's view of the activity, nothing more.
     * Positive: an enrolled learner. Negative: the right prohibited in the activity, a person not
     * in the course, the guest, and the participant's view never opens the teacher's.
     */
    public function test_authorisation(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $activity = $gen->create_module('adele', [
            'course' => $course->id,
            'learningpathid' => 0,
            'participantslist' => '0',
            'userlist' => 1,
            'view' => 1,
        ]);
        $context = context_module::instance($activity->cmid);
        $learner = $gen->create_and_enrol($course, 'student');
        $other = $gen->create_user();

        $this->setUser($learner);
        $this->assertSame(['view' => 'student', 'readonly' => false], view_mode::for_context($context));
        $this->assertSame('student', context_contract::for_cm((int) $activity->cmid, (int) $learner->id)['view']);
        $this->assertFalse(has_capability('local/adele:viewparticipants', $context));
        $this->assertFalse(has_capability('local/adele:teacheredit', $context));
        $this->assertFalse(has_capability('mod/adele:addinstance', $context));

        // Prohibited in this activity: no view at all, also not through the contract the web
        // services of local_adele use.
        $student = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $userrole = $DB->get_record('role', ['shortname' => 'user'], '*', MUST_EXIST);
        assign_capability('mod/adele:readinstance', CAP_PROHIBIT, $student->id, $context->id);
        assign_capability('mod/adele:readinstance', CAP_PROHIBIT, $userrole->id, $context->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertSame(['view' => null, 'readonly' => false], view_mode::for_context($context));
        $this->assertNull(context_contract::for_cm((int) $activity->cmid, (int) $learner->id)['view']);
        unassign_capability('mod/adele:readinstance', $student->id, $context->id);
        unassign_capability('mod/adele:readinstance', $userrole->id, $context->id);
        accesslib_clear_all_caches_for_unit_testing();

        // A person outside the course holds the right through the default user role, but the
        // activity's page and the web services ask for the course first (require_login,
        // validate_context) - the capability alone opens nothing.
        $this->setUser($other);
        $this->assertFalse(is_enrolled(\context_course::instance($course->id), $other));
        $this->assertFalse(can_access_course($course, $other));

        // The guest has no participant view.
        $this->setGuestUser();
        $this->assertFalse(has_capability('mod/adele:readinstance', $context));
    }

    /**
     * The way the upgrade to this version carries the metadata into a site installed with the old
     * one: Moodle's update_capabilities() (run for every plugin upgrade) rewrites the risk; role
     * overrides of the site stay as they are; repeated runs change nothing (idempotent).
     */
    public function test_upgrade_updates_risk_and_keeps_overrides(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $coursecontext = \context_course::instance($course->id);
        $custom = $gen->create_role(['shortname' => 'adeleviewer']);
        $student = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);

        // The site as 2026120200 left it, with local decisions about the capability.
        $this->set_risk(RISK_XSS);
        assign_capability('mod/adele:readinstance', CAP_ALLOW, $custom, \context_system::instance()->id);
        assign_capability('mod/adele:readinstance', CAP_PROHIBIT, $student->id, $coursecontext->id);
        $before = $this->overrides();

        update_capabilities('mod_adele');
        $this->assertSame(RISK_PERSONAL, (int) $DB->get_field('capabilities', 'riskbitmask', ['name' => 'mod/adele:readinstance']));
        $this->assertSame($before, $this->overrides(), 'Role overrides are untouched.');

        update_capabilities('mod_adele');
        $this->assertSame(RISK_PERSONAL, (int) $DB->get_field('capabilities', 'riskbitmask', ['name' => 'mod/adele:readinstance']));
        $this->assertSame($before, $this->overrides(), 'A second run changes nothing.');
    }

    /**
     * Sets the stored risk of the capability (the state of an older version).
     *
     * @param int $risk
     * @return void
     */
    private function set_risk(int $risk): void {
        global $DB;
        $DB->set_field('capabilities', 'riskbitmask', $risk, ['name' => 'mod/adele:readinstance']);
        accesslib_clear_all_caches_for_unit_testing();
        \cache::make('core', 'capabilities')->purge();
    }

    /**
     * All role capability rows of the capability.
     *
     * @return array
     */
    private function overrides(): array {
        global $DB;
        return array_values(array_map(
            fn($r) => [(int) $r->roleid, (int) $r->contextid, (int) $r->permission],
            $DB->get_records('role_capabilities', ['capability' => 'mod/adele:readinstance'], 'roleid, contextid')
        ));
    }
}
