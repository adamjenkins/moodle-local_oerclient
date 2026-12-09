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

namespace local_oerclient;

use PHPUnit\Framework\Attributes\CoversClass;
use local_oerclient\local\import_manager;

/**
 * Tests for import_manager::require_import_capability() — the capability
 * re-scoping fixed for MDL Shield audit finding 1c (2026-07-18): course-type
 * import now checks moodle/course:create (system context, correct for
 * "create a brand-new course"), while activity-type import checks our own
 * local/oerclient:import at the real target course context.
 *
 * @package    local_oerclient
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(import_manager::class)]
final class import_manager_test extends \advanced_testcase {
    public function test_activity_import_without_targetcourseid_throws_moodle_exception(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->expectException(\moodle_exception::class);
        import_manager::require_import_capability('activity', null);
    }

    public function test_activity_import_denies_user_without_capability_in_target_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        // Deliberately not enrolled/given any role in the course.
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        import_manager::require_import_capability('activity', (int) $course->id);
    }

    public function test_activity_import_allows_editingteacher_in_target_course(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        // Should not throw.
        import_manager::require_import_capability('activity', (int) $course->id);
        $this->assertTrue(true);
    }

    public function test_course_import_denies_user_without_course_create_capability(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        import_manager::require_import_capability('course', null);
    }

    public function test_course_import_allows_user_with_course_create_capability(): void {
        global $DB;
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'coursecreator']);
        role_assign($roleid, $user->id, \context_system::instance()->id);
        $this->setUser($user);

        // Should not throw — this is exactly the case audit finding 1c
        // flagged as broken (ordinary teachers with only a course-level role
        // used to fail the old system-context local/oerclient:import check).
        import_manager::require_import_capability('course', null);
        $this->assertTrue(true);
    }

    /**
     * A course-type import creates the target course *before* the restore
     * runs. If the restore then fails (bad backup, failed precheck, restore
     * exception), that fresh course must be rolled back rather than left
     * behind as an empty orphan.
     */
    public function test_restore_into_rolls_back_a_created_course_when_the_backup_is_invalid(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $user = $this->getDataGenerator()->create_user();
        // Stand in for the fresh course import() would have just created.
        $created = $this->getDataGenerator()->create_course();
        $this->assertTrue($DB->record_exists('course', ['id' => $created->id]));

        // A file that is not a valid .mbz — extraction/restore must fail.
        $tmpdir = make_temp_directory('oerclient/testinvalid_' . random_string(4));
        $tmppath = $tmpdir . '/import.mbz';
        file_put_contents($tmppath, 'this is not a real moodle backup');

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);

        $threw = false;
        try {
            // Args: tmppath, courseid, type, userid, createdcourseid.
            $method->invoke(null, $tmppath, (int) $created->id, 'course', $user->id, (int) $created->id);
        } catch (\Throwable $e) {
            $threw = true;
        }

        // The zip packer emits a debugging() call when handed a non-zip file.
        $this->resetDebugging();

        $this->assertTrue($threw, 'restore_into should rethrow on an invalid backup');
        $this->assertFalse(
            $DB->record_exists('course', ['id' => $created->id]),
            'the created course should have been rolled back'
        );
        $this->assertFileDoesNotExist($tmppath, 'the temp .mbz should have been cleaned up');
    }

    /**
     * Conversely, an *activity*-type import restores into an existing course
     * the user chose — a failed restore there must NOT delete that course
     * (only courses this import itself created are rolled back).
     */
    public function test_restore_into_does_not_delete_a_pre_existing_target_course_on_failure(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $user = $this->getDataGenerator()->create_user();
        $target = $this->getDataGenerator()->create_course();

        $tmpdir = make_temp_directory('oerclient/testinvalid_' . random_string(4));
        $tmppath = $tmpdir . '/import.mbz';
        file_put_contents($tmppath, 'this is not a real moodle backup');

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);

        $threw = false;
        try {
            // The final null createdcourseid means this import did not create the target.
            $method->invoke(null, $tmppath, (int) $target->id, 'activity', $user->id, null);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'restore_into should rethrow on an invalid backup');

        // The zip packer emits a debugging() call when handed a non-zip file.
        $this->resetDebugging();

        $this->assertTrue(
            $DB->record_exists('course', ['id' => $target->id]),
            'a pre-existing target course must survive a failed activity import'
        );
    }

    /**
     * Packages a real course as a .mbz the way share_upload_task does, and
     * returns the path to it.
     *
     * @param \stdClass $course course to back up
     * @param int $userid user the backup runs as
     * @return string path to the .mbz
     */
    protected function make_backup(\stdClass $course, int $userid): string {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $userid
        );
        $bc->get_plan()->get_setting('users')->set_value(false);
        $bc->execute_plan();
        $result = $bc->get_results();
        $file = $result['backup_destination'];

        $tmpdir = make_temp_directory('oerclient/testbackup_' . random_string(4));
        $tmppath = $tmpdir . '/import.mbz';
        $file->copy_content_to($tmppath);
        $bc->destroy();

        return $tmppath;
    }

    /**
     * The safety promise the post-import checklist makes to the teacher —
     * "the imported course is hidden by default, review it then make it
     * visible" — has to survive the restore.
     *
     * It did not: a course restore writes the backup's own course settings
     * over the new course's, so import()'s create_course(['visible' => 0])
     * was undone and every course-type import landed visible to students.
     * This asserts the end state, not the intermediate one, precisely
     * because the intermediate one was the thing that lied.
     */
    public function test_a_course_created_by_an_import_ends_up_hidden(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // The source course is visible — that is what gets baked into the
        // backup, and what used to leak through onto the imported copy.
        $source = $this->getDataGenerator()->create_course(['visible' => 1]);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id]);
        $tmppath = $this->make_backup($source, get_admin()->id);

        // Stand in for the course import() creates just before restoring.
        $created = $this->getDataGenerator()->create_course(['visible' => 0]);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        $method->invoke(null, $tmppath, (int) $created->id, 'course', get_admin()->id, (int) $created->id);

        $this->assertSame(
            '0',
            (string) $DB->get_field('course', 'visible', ['id' => $created->id]),
            'a course created by an import must not be visible to students until reviewed'
        );
    }

    /**
     * The counterpart: importing an activity into a course the teacher
     * already had must never hide that course behind their back.
     */
    public function test_an_activity_import_leaves_the_target_courses_visibility_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $source = $this->getDataGenerator()->create_course(['visible' => 1]);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id]);
        $tmppath = $this->make_backup($source, get_admin()->id);

        $target = $this->getDataGenerator()->create_course(['visible' => 1]);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        // A null createdcourseid means this import did not create the target.
        $method->invoke(null, $tmppath, (int) $target->id, 'activity', get_admin()->id, null);

        $this->assertSame(
            '1',
            (string) $DB->get_field('course', 'visible', ['id' => $target->id]),
            'importing into an existing course must not change its visibility'
        );
    }

    /**
     * Builds a source course holding a page and a label whose HTML carries
     * script, the way a hostile resource on the Exchange could, and backs it
     * up.
     *
     * The data generator saves intro and content as given (no editor form
     * runs), which is exactly the state a restored backup arrives in; the
     * assertions at the end check that the script really is in the source,
     * so a test built on it cannot pass because there was nothing to clean.
     *
     * @return string path to the .mbz
     */
    protected function make_hostile_backup(): string {
        global $DB;

        $source = $this->getDataGenerator()->create_course(['visible' => 1, 'summary' => '']);
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $source->id,
            'name' => 'Hostile page',
            'intro' => '<p>Page intro</p><script>alert("intro")</script>',
            'introformat' => FORMAT_HTML,
            'content' => '<p onclick="alert(\'content\')">Page body</p><script>alert("content")</script>',
            'contentformat' => FORMAT_HTML,
            'visible' => 1,
        ]);
        $label = $this->getDataGenerator()->create_module('label', [
            'course' => $source->id,
            'intro' => '<p>Label text</p><img src="x" onerror="alert(\'label\')">',
            'introformat' => FORMAT_HTML,
            'visible' => 1,
        ]);

        $this->assertStringContainsString('<script>', $DB->get_field('page', 'intro', ['id' => $page->id]));
        $this->assertStringContainsString('onclick=', $DB->get_field('page', 'content', ['id' => $page->id]));
        $this->assertStringContainsString('onerror=', $DB->get_field('label', 'intro', ['id' => $label->id]));

        return $this->make_backup($source, get_admin()->id);
    }

    /**
     * Asserts that the page and label restored into a course carry no
     * script, and that their ordinary text survived the cleaning.
     *
     * @param int $courseid course the backup was restored into
     */
    protected function assert_restored_html_is_clean(int $courseid): void {
        global $DB;

        $page = $DB->get_record('page', ['course' => $courseid, 'name' => 'Hostile page'], '*', MUST_EXIST);
        $this->assertStringNotContainsString('<script', $page->intro);
        $this->assertStringContainsString('Page intro', $page->intro);
        $this->assertStringNotContainsString('<script', $page->content);
        $this->assertStringNotContainsString('onclick', $page->content);
        $this->assertStringContainsString('Page body', $page->content);

        $labels = $DB->get_records('label', ['course' => $courseid]);
        $this->assertCount(1, $labels);
        $label = reset($labels);
        $this->assertStringNotContainsString('onerror', $label->intro);
        $this->assertStringContainsString('Label text', $label->intro);

        // The course page shows a label's text from the modinfo cache, so the
        // cleaned text has to have reached it as well.
        $modinfo = get_fast_modinfo($courseid);
        foreach ($modinfo->get_instances_of('label') as $cm) {
            $this->assertStringNotContainsString('onerror', $cm->get_formatted_content());
        }
    }

    /**
     * An activity imported into a course the teacher already runs must not
     * reach students before anyone has looked at it, and its HTML must not
     * bring script with it (security audit OERC-01, 2026-10-28). What was
     * already in the course is left exactly as it was.
     */
    public function test_an_activity_import_lands_hidden_with_its_html_cleaned(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $tmppath = $this->make_hostile_backup();

        $target = $this->getDataGenerator()->create_course(['visible' => 1, 'summary' => '']);
        $existing = $this->getDataGenerator()->create_module('page', [
            'course' => $target->id,
            'name' => 'Already here',
            'intro' => '<p>Mine</p>',
            'visible' => 1,
        ]);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        $newcmids = $method->invoke(null, $tmppath, (int) $target->id, 'activity', get_admin()->id, null);

        $this->assertCount(2, $newcmids, 'the page and the label are the modules the import created');
        $this->assertNotContains((int) $existing->cmid, $newcmids);
        foreach ($newcmids as $cmid) {
            $this->assertSame(
                '0',
                (string) $DB->get_field('course_modules', 'visible', ['id' => $cmid]),
                'an imported activity must start hidden from students'
            );
        }
        $this->assertSame(
            '1',
            (string) $DB->get_field('course_modules', 'visible', ['id' => $existing->cmid]),
            'an activity that was already in the course must keep its visibility'
        );
        $this->assertSame('<p>Mine</p>', $DB->get_field('page', 'intro', ['id' => $existing->id]));

        $this->assert_restored_html_is_clean((int) $target->id);
    }

    /**
     * A course-type import is hidden as a course; its activities keep their
     * own visibility inside it, but their HTML is cleaned all the same.
     */
    public function test_a_course_import_cleans_the_restored_html(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $tmppath = $this->make_hostile_backup();
        $created = $this->getDataGenerator()->create_course(['visible' => 0, 'summary' => '']);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        $newcmids = $method->invoke(null, $tmppath, (int) $created->id, 'course', get_admin()->id, (int) $created->id);

        $this->assertCount(2, $newcmids);
        $this->assertSame('0', (string) $DB->get_field('course', 'visible', ['id' => $created->id]));
        foreach ($newcmids as $cmid) {
            $this->assertSame('1', (string) $DB->get_field('course_modules', 'visible', ['id' => $cmid]));
        }

        $this->assert_restored_html_is_clean((int) $created->id);
    }

    /**
     * The checklist's visibility item matches what the import did: an
     * activity is hidden on its own, a course as a whole.
     */
    public function test_the_checklist_names_what_the_import_hid(): void {
        $activity = import_manager::localization_checklist(['type' => 'activity']);
        $this->assertContains(get_string('checklist_visibility_activity', 'local_oerclient'), $activity);
        $this->assertNotContains(get_string('checklist_visibility', 'local_oerclient'), $activity);

        $course = import_manager::localization_checklist(['type' => 'course']);
        $this->assertContains(get_string('checklist_visibility', 'local_oerclient'), $course);
        $this->assertNotContains(get_string('checklist_visibility_activity', 'local_oerclient'), $course);
    }

    /**
     * The post-import checklist is built by the result page itself, and has
     * every item.
     *
     * It used to travel to import_result.php as a base64 URL parameter read
     * with PARAM_BASE64, which only accepts PEM-style data in 64-character
     * lines. The single long line was cleaned to '' (asserted below), so the
     * checklist was never shown after any import.
     *
     * @return void
     */
    public function test_the_localization_checklist_is_built_in_full(): void {
        $checklist = \local_oerclient\local\import_manager::localization_checklist();

        $this->assertSame([
            get_string('checklist_dates', 'local_oerclient'),
            get_string('checklist_names', 'local_oerclient'),
            get_string('checklist_visibility', 'local_oerclient'),
            get_string('checklist_grading', 'local_oerclient'),
        ], $checklist);

        // Why it is no longer passed in the URL: PARAM_BASE64 drops it.
        $this->assertSame('', clean_param(base64_encode(json_encode($checklist)), PARAM_BASE64));
    }

    /**
     * Rewrites one top-level value in a .mbz's moodle_backup.xml and repacks
     * it with core's own packer, so a test can hand the restore a backup that
     * claims to come from another Moodle version.
     *
     * @param string $mbzpath the .mbz to rewrite in place
     * @param string $tag the moodle_backup.xml element to change, e.g. 'moodle_version'
     * @param string $value its new value
     */
    protected function rewrite_backup_info(string $mbzpath, string $tag, string $value): void {
        $packer = get_file_packer('application/vnd.moodle.backup');
        $workdir = make_request_directory();
        $packer->extract_to_pathname($mbzpath, $workdir);

        $xmlpath = $workdir . '/moodle_backup.xml';
        $xml = file_get_contents($xmlpath);
        $count = 0;
        $xml = preg_replace('~<' . $tag . '>[^<]*</' . $tag . '>~', '<' . $tag . '>' . $value . '</' . $tag . '>', $xml, 1, $count);
        $this->assertSame(1, $count, "moodle_backup.xml should carry one <$tag>");
        file_put_contents($xmlpath, $xml);

        $files = [];
        foreach (array_diff(scandir($workdir), ['.', '..']) as $name) {
            $files[$name] = $workdir . '/' . $name;
        }
        unlink($mbzpath);
        $this->assertTrue((bool) $packer->archive_to_pathname($files, $mbzpath));
    }

    /**
     * Issue #5: a backup from a newer Moodle than this site makes the restore
     * precheck return a warning and no error. Core's restore goes ahead in
     * that case and shows the warning; the import used to stop with
     * error_restoreprecheckfailed. It must restore the backup in full and
     * hand the warning to its caller.
     */
    public function test_a_precheck_that_only_warns_does_not_stop_the_import(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $source = $this->getDataGenerator()->create_course(['visible' => 1, 'summary' => '']);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id, 'name' => 'From a newer site']);
        $tmppath = $this->make_backup($source, get_admin()->id);
        // Newer than this site: core's 'noticenewerbackup' warning, not an error.
        $this->rewrite_backup_info($tmppath, 'moodle_version', (string) ((int) $CFG->version + 1000000));

        $created = $this->getDataGenerator()->create_course(['visible' => 0, 'summary' => '']);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        $warnings = [];
        $newcmids = $method->invokeArgs(
            null,
            [$tmppath, (int) $created->id, 'course', get_admin()->id, (int) $created->id, &$warnings]
        );

        // The plan ran end to end: the page is in the new course.
        $this->assertCount(1, $newcmids);
        $this->assertTrue($DB->record_exists('page', ['course' => $created->id, 'name' => 'From a newer site']));
        $this->assertTrue($DB->record_exists('course', ['id' => $created->id]));

        // The caller gets the warning, so the teacher can be shown it.
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString((string) $CFG->version, reset($warnings));
        $this->assertDebuggingCalled();
    }

    /**
     * The other side of issue #5: a precheck that finds a real error still
     * stops the import, says why in the exception's debug info (never in the
     * message the teacher reads), and rolls back the course the import made.
     */
    public function test_a_precheck_error_still_stops_the_import(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $source = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id]);
        $tmppath = $this->make_backup($source, get_admin()->id);
        // Older than the 2.0 backup format: core's 'errorminbackup20version' error.
        $this->rewrite_backup_info($tmppath, 'backup_version', '2009010100');

        $created = $this->getDataGenerator()->create_course(['visible' => 0, 'summary' => '']);

        $method = new \ReflectionMethod(import_manager::class, 'restore_into');
        $method->setAccessible(true);
        $warnings = [];
        $caught = null;
        try {
            $method->invokeArgs(
                null,
                [$tmppath, (int) $created->id, 'course', get_admin()->id, (int) $created->id, &$warnings]
            );
        } catch (\moodle_exception $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'a precheck error must stop the import');
        $this->assertSame('error_restoreprecheckfailed', $caught->errorcode);
        $this->assertStringContainsString('2009010100', (string) $caught->debuginfo);
        // The message itself is the plain lang string; Moodle appends the
        // debug info to getMessage() only for developers.
        $this->assertStringNotContainsString('2009010100', get_string('error_restoreprecheckfailed', 'local_oerclient'));
        $this->assertStringStartsWith(get_string('error_restoreprecheckfailed', 'local_oerclient'), $caught->getMessage());
        // Moodle 5.3's delete_course() silently refuses a course with a
        // backup or restore still pending on it (status from NEED_PRECHECK up
        // to, not including, FINISHED_ERR), so a failed restore that leaves
        // its controller pending can never be rolled back there.
        $this->assertFalse(
            $DB->record_exists_select(
                'backup_controllers',
                'itemid = :courseid AND operation = :operation AND status >= :pendingfrom AND status < :pendingto',
                [
                    'courseid' => $created->id,
                    'operation' => \backup::OPERATION_RESTORE,
                    'pendingfrom' => \backup::STATUS_NEED_PRECHECK,
                    'pendingto' => \backup::STATUS_FINISHED_ERR,
                ]
            ),
            'a failed restore must not leave its controller pending on the course'
        );
        $this->assertFalse(
            $DB->record_exists('course', ['id' => $created->id]),
            'the course the import created should have been rolled back'
        );
        $this->assertSame([], $warnings);
    }

    /**
     * A download that fails part-way (issue #6: 186 MB of 260 MB) must not
     * leave its temporary directory behind, nor show the signed download URL
     * in the error. Nothing is sent: core's curl guard blocks localhost.
     */
    public function test_a_failed_download_cleans_up_and_hides_the_signed_url(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('exchangeurl', 'https://localhost', 'local_oerclient');
        set_config('curlsecurityblockedhosts', 'localhost');

        $tempdirs = fn() => glob($CFG->tempdir . '/oerclient/import_*') ?: [];
        $dirsbefore = $tempdirs();
        $coursesbefore = $DB->count_records('course');

        $caught = null;
        try {
            import_manager::import([
                'id' => 1,
                'versionid' => 1,
                'type' => 'course',
                'title' => 'Large course',
                'downloadurl' => 'https://localhost/local/oerexchange/download.php?v=1&exp=2&sig=secretsignature',
            ], (int) get_admin()->id);
        } catch (\Throwable $e) {
            $caught = $e;
        }

        // Core's curl guard reports the blocked host through debugging().
        $this->resetDebugging();

        $this->assertNotNull($caught, 'a failed download must stop the import');
        $this->assertSame($dirsbefore, $tempdirs(), 'the failed download left its temporary directory behind');
        $this->assertInstanceOf(\moodle_exception::class, $caught);
        $this->assertSame('exchangeerror', $caught->errorcode);
        $this->assertStringNotContainsString('secretsignature', $caught->getMessage());
        $this->assertSame($coursesbefore, $DB->count_records('course'));
    }
}
