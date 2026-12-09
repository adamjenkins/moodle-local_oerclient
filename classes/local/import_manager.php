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

namespace local_oerclient\local;

/**
 * Download a resource's .mbz from the Exchange and restore it: a new course
 * for a course-type resource, or into the current course for an
 * activity-type resource. See DESIGN.md §1 flow 2 "Browse/import".
 *
 * Synchronous by design (v1 simplification vs. the "import task" wording in
 * DESIGN.md) — restore is already a synchronous web-request operation
 * elsewhere in core (e.g. course/restorefile.php), so this matches existing
 * Moodle UX rather than adding queueing complexity for comparable wait time.
 *
 * @package    local_oerclient
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_manager {
    /**
     * Authorize an import for the current user. Activity-type resources have
     * a real target course context to check our own capability against;
     * course-type resources create a brand-new course, for which the correct
     * gate is core's own moodle/course:create (local/oerclient:import is
     * declared course-scoped and would be checked against no real context —
     * see MDL Shield audit finding 1c, 2026-07-18).
     *
     * @param string $resourcetype 'course'|'activity'
     * @param int|null $targetcourseid required for 'activity'
     * @throws \required_capability_exception|\moodle_exception
     */
    public static function require_import_capability(string $resourcetype, ?int $targetcourseid): void {
        if ($resourcetype === 'activity') {
            if (!$targetcourseid) {
                throw new \moodle_exception('error_targetcourserequired', 'local_oerclient');
            }
            require_capability('local/oerclient:import', \context_course::instance($targetcourseid));
        } else {
            require_capability('moodle/course:create', \context_system::instance());
        }
    }

    /**
     * Downloads a resource's backup and restores it as a new course, or into an existing one for a single activity.
     *
     * @param array $resource decoded local_oerexchange_get_resource response
     * @param int $userid importing user
     * @param int|null $targetcourseid required when the resource is an activity — the
     *                                 course to import the activity into
     * @return array {courseid, type, cmids, checklist, warnings} — type is 'course'|'activity',
     *               cmids the course modules the import created (hidden when type is
     *               'activity'), checklist a list of localization hints, warnings the
     *               restore precheck's warnings (plain text; the import went ahead)
     */
    public static function import(array $resource, int $userid, ?int $targetcourseid = null): array {
        global $CFG, $DB;

        // Neither of these is loaded on every request, and both are reached on
        // ordinary paths through this method: create_course() below for a
        // course-type import, fulldelete() in the finally for every import.
        // Without them a course-type import died with "Call to undefined
        // function local_oerclient\local\create_course()" — and then the
        // finally's fulldelete() died the same way, replacing the real error
        // with a second, more confusing one before it could surface.
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');

        $tmppath = self::download($resource['downloadurl']);

        // The restore_into() helper cleans up on a *restore-stage* failure,
        // but the downloaded .mbz and its temp dir also have to be removed if we
        // never reach the restore at all — e.g. create_course() throwing on a
        // shortname collision when two users import the same resource
        // concurrently (unique_shortname() is a check-then-create with a race
        // window), or the activity-target guard below. A finally guarantees
        // cleanup on every exit path; restore_into() unlinking the same file
        // first is harmless (fulldelete of an already-emptied dir).
        try {
            // Track a course we create for this import (course-type only) so a
            // restore that fails *after* the course exists doesn't leave an empty
            // orphan course behind — see restore_into()'s cleanup.
            $createdcourseid = null;
            if ($resource['type'] === 'activity') {
                if (!$targetcourseid) {
                    throw new \moodle_exception('error_targetcourserequired', 'local_oerclient');
                }
                $courseid = $targetcourseid;
            } else {
                $category = \core_course_category::get_default();
                $newcourse = create_course((object) [
                    'fullname' => $resource['title'],
                    'shortname' => self::unique_shortname($resource['title']),
                    'category' => $category->id,
                    'visible' => 0, // Hidden until the teacher reviews the localization checklist.
                ]);
                $courseid = $newcourse->id;
                $createdcourseid = (int) $newcourse->id;
            }

            $warnings = [];
            $newcmids = self::restore_into(
                $tmppath,
                (int) $courseid,
                $resource['type'],
                $userid,
                $createdcourseid,
                $warnings
            );

            $DB->insert_record('local_oerclient_imports', (object) [
                'userid' => $userid,
                'exchangeresourceid' => $resource['id'],
                'exchangeversionid' => $resource['versionid'],
                'courseid' => $courseid,
                'timecreated' => time(),
            ]);

            return [
                'courseid' => $courseid,
                'type' => $resource['type'] === 'activity' ? 'activity' : 'course',
                'cmids' => $newcmids,
                'checklist' => self::localization_checklist($resource),
                'warnings' => $warnings,
            ];
        } finally {
            $tmpdir = dirname($tmppath);
            if (is_dir($tmpdir)) {
                fulldelete($tmpdir);
            }
        }
    }

    /**
     * Extracts a downloaded .mbz and restores it into $courseid. If the
     * restore fails at any stage and this import created a fresh course for
     * it ($createdcourseid), that now-empty course is deleted so a failed
     * import can't leave an orphan course behind. The temp .mbz is always
     * removed.
     *
     * The backup was authored on another site and nobody here has seen its
     * HTML (the preview shows titles and structure only), so after the
     * restore the activity HTML that core prints without cleaning is run
     * through the HTML purifier (see clean_restored_content()), and
     * activities added to an existing course start hidden, as a new course
     * already does (security audit OERC-01, 2026-10-28).
     *
     * @param string $tmppath local path to the downloaded .mbz
     * @param int $courseid course to restore into
     * @param string $type 'course'|'activity'
     * @param int $userid restoring user
     * @param int|null $createdcourseid course this import created (to roll back on failure), or null
     * @param array|null $warnings set to the restore precheck's warnings, if any (plain text)
     * @return int[] ids of the course modules the restore created
     * @throws \moodle_exception|\Throwable if the restore fails
     */
    protected static function restore_into(
        string $tmppath,
        int $courseid,
        string $type,
        int $userid,
        ?int $createdcourseid,
        ?array &$warnings = null
    ): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        // Both delete_course() on the failure path and course_change_visibility()
        // on the success path live here; see import()'s note on why this cannot
        // be left to whatever happens to be loaded already.
        require_once($CFG->dirroot . '/course/lib.php');

        $warnings = [];
        $restoreid = null;
        $rc = null;

        try {
            // The \restore_controller class takes the name of an already-extracted backup
            // temp directory (under $CFG->tempdir/backup/), not a file path — extract the
            // downloaded .mbz there first (same pattern core uses internally, e.g.
            // backup_general_helper::get_backup_information_from_mbz()).
            $backupid = 'oerclientimport_' . time() . '_' . random_string(4);
            $extractdir = make_backup_temp_directory($backupid);
            $fp = get_file_packer('application/vnd.moodle.backup');
            $fp->extract_to_pathname($tmppath, $extractdir);

            $rc = new \restore_controller(
                $backupid,
                $courseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $userid,
                $type === 'activity' ? \backup::TARGET_CURRENT_ADDING : \backup::TARGET_NEW_COURSE
            );
            // The controller's DB row is keyed on this generated id, not on the temp dir name.
            $restoreid = $rc->get_restoreid();

            // The execute_precheck() call returns false for warnings alone too (issue #5),
            // and a backup made on another site or Moodle version raises them
            // often. Core's own import goes ahead on warnings and shows them
            // (backup/import.php), and the controller is then ready to run
            // (STATUS_AWAITING). Only errors, or a controller left not ready,
            // stop the import; the catch below closes the controller.
            if (!$rc->execute_precheck()) {
                $precheck = $rc->get_precheck_results();
                $status = $rc->get_status();
                if (!empty($precheck['errors']) || $status != \backup::STATUS_AWAITING) {
                    // The error text can name users or roles from the backup:
                    // debug info only, never the message the teacher reads.
                    $debuginfo = !empty($precheck['errors'])
                        ? implode('; ', $precheck['errors'])
                        : 'restore controller status ' . $status;
                    throw new \moodle_exception('error_restoreprecheckfailed', 'local_oerclient', '', null, $debuginfo);
                }
                $warnings = array_values($precheck['warnings'] ?? []);
                if ($warnings) {
                    debugging('local_oerclient: restore precheck warnings: ' . implode('; ', $warnings), DEBUG_DEVELOPER);
                }
            }

            // What was in the course before, so the modules this restore adds
            // can be told apart afterwards. A diff of the course's own rows
            // rather than the restore's id mappings: those live in a temp
            // table that destroy() drops, and the diff cannot miss a module.
            $existingcmids = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$courseid]);

            $rc->execute_plan();
            $rc->destroy();
            $rc = null;

            $newcmids = array_values(array_diff(
                array_map('intval', $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$courseid])),
                array_map('intval', $existingcmids)
            ));

            self::clean_restored_content($newcmids);

            // A course this import created is hidden as a whole below. An
            // activity added to a course the teacher already runs would
            // otherwise keep the backup's own visible flag and reach students
            // the moment the restore finished, before anyone had looked at it.
            if (!$createdcourseid) {
                foreach ($newcmids as $cmid) {
                    set_coursemodule_visible($cmid, 0);
                }
            }
            // Label text (and any intro shown on the course page) is cached
            // in modinfo, so the cleaned text has to replace the cached copy.
            rebuild_course_cache($courseid, true);

            // A course restore writes the backup's own course settings over the
            // ones the new course was created with — visibility included. So
            // create_course()'s 'visible' => 0 in import() was silently undone
            // here, and every course-type import landed VISIBLE: content pulled
            // in from another site went live to students before anyone had
            // reviewed it, while the post-import checklist told the teacher the
            // opposite ("hidden by default — review it, then make it visible").
            // Re-asserted after the restore, where nothing else overwrites it,
            // and only for a course this import created — never for a
            // pre-existing course the user chose to import an activity into.
            if ($createdcourseid) {
                course_change_visibility($createdcourseid, false);
            }
        } catch (\Throwable $e) {
            if ($rc) {
                try {
                    $rc->destroy();
                } catch (\Throwable $ignored) {
                    // Only frees memory; the controller's DB row is dealt with below.
                    unset($ignored);
                }
            }
            // A restore that failed leaves its controller row at NEED_PRECHECK
            // (a precheck error) or EXECUTING (a plan that threw). From Moodle
            // 5.3, delete_course() silently refuses a course with such a
            // pending row (backup_helper::is_async_pending_for_course()), so
            // the rollback below did nothing there and the half-made course
            // stayed. Mark this restore as failed the way core marks an
            // orphaned one (backup/util/helper/copy_helper.class.php,
            // MDL-74711): the row of this import's own controller only.
            if ($restoreid !== null) {
                $DB->set_field_select(
                    'backup_controllers',
                    'status',
                    \backup::STATUS_FINISHED_ERR,
                    'backupid = ? AND status < ?',
                    [$restoreid, \backup::STATUS_FINISHED_ERR]
                );
            }
            if ($createdcourseid) {
                // Synchronously: 5.3 can otherwise queue the deletion for cron
                // ($asyncpreferred); older branches ignore the extra argument.
                if (!delete_course($createdcourseid, false, false)) {
                    debugging(
                        'local_oerclient: could not roll back course ' . $createdcourseid . ' after a failed import',
                        DEBUG_DEVELOPER
                    );
                }
            }
            @unlink($tmppath);
            throw $e;
        }

        @unlink($tmppath);

        return $newcmids;
    }

    /**
     * Runs the restored HTML of the given course modules through the HTML
     * purifier: every module's intro, and a page's content.
     *
     * Core prints module intros with 'noclean' => true (format_module_intro()
     * in lib/weblib.php), and mod_page prints its content the same way,
     * because the editing form already cleaned them when a local teacher
     * saved them. A restored backup never passes through that form. Cleaning
     * here gives imported text the treatment text typed on this site gets:
     * clean_text() with the field's own format.
     *
     * @param int[] $cmids course modules created by an import
     */
    protected static function clean_restored_content(array $cmids): void {
        global $DB;

        if (!$cmids) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($cmids);
        $cms = $DB->get_records_sql(
            "SELECT cm.id, cm.instance, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.id $insql",
            $params
        );

        // Extra text field => its format field, per module table, on top of
        // every module's intro/introformat.
        $extrafields = ['page' => ['content' => 'contentformat']];
        $columnscache = [];

        foreach ($cms as $cm) {
            $table = clean_param($cm->modname, PARAM_PLUGIN);
            if ($table === '' || !$DB->get_manager()->table_exists($table)) {
                continue;
            }
            if (!isset($columnscache[$table])) {
                $columnscache[$table] = $DB->get_columns($table);
            }
            $columns = $columnscache[$table];

            $fields = ['intro' => 'introformat'] + ($extrafields[$table] ?? []);
            $fields = array_filter($fields, fn($field) => isset($columns[$field]), ARRAY_FILTER_USE_KEY);
            if (!$fields) {
                continue;
            }

            $record = $DB->get_record($table, ['id' => $cm->instance]);
            if (!$record) {
                continue;
            }
            $update = ['id' => $record->id];
            foreach ($fields as $field => $formatfield) {
                // A table with no format column holds HTML.
                $format = isset($columns[$formatfield]) ? (int) $record->$formatfield : FORMAT_HTML;
                $cleaned = clean_text((string) $record->$field, $format);
                if ($cleaned !== (string) $record->$field) {
                    $update[$field] = $cleaned;
                }
            }
            if (count($update) > 1) {
                $DB->update_record($table, (object) $update);
            }
        }
    }

    /**
     * Downloads a signed resource URL to a local temp file.
     *
     * @param string $url signed download URL
     * @return string local temp path
     */
    protected static function download(string $url): string {
        // The download URL arrives inside the Exchange's own WS response,
        // so a compromised Exchange (or a MITM) could point it anywhere —
        // including internal-network hosts this server can reach but the
        // remote can't. Only fetch from the origin the admin actually
        // configured as the Exchange.
        $expected = parse_url((string) get_config('local_oerclient', 'exchangeurl'));
        $actual = parse_url($url);
        if (
            ($actual['scheme'] ?? '') !== ($expected['scheme'] ?? '')
                || ($actual['host'] ?? '') !== ($expected['host'] ?? '')
                || ($actual['port'] ?? null) !== ($expected['port'] ?? null)
        ) {
            throw new \moodle_exception(
                'exchangeerror',
                'local_oerclient',
                '',
                get_string('error_downloadorigin', 'local_oerclient')
            );
        }

        $tmpdir = make_temp_directory('oerclient/import_' . time() . '_' . random_string(4));
        $tmppath = $tmpdir . '/import.mbz';

        $client = new exchange_client((string) get_config('local_oerclient', 'exchangeurl'));
        try {
            $client->download_file($url, $tmppath);
        } catch (\Throwable $e) {
            // The finally in import() only starts once there is a whole file,
            // so a partial one, possibly hundreds of MB, is removed here.
            fulldelete($tmpdir);
            throw $e;
        }

        return $tmppath;
    }

    /**
     * Derives a course shortname from a title, disambiguating against existing courses if needed.
     *
     * @param string $title
     * @return string a shortname that doesn't collide with an existing course
     */
    protected static function unique_shortname(string $title): string {
        global $DB;

        $base = clean_param(str_replace(' ', '-', strtolower($title)), PARAM_ALPHANUMEXT) ?: 'oer-import';
        $base = substr($base, 0, 80);
        $candidate = $base;
        $suffix = 1;
        while ($DB->record_exists('course', ['shortname' => $candidate])) {
            $suffix++;
            $candidate = $base . '-' . $suffix;
        }
        return $candidate;
    }

    /**
     * A short, generic set of "you probably want to change these" hints —
     * the post-import localization checklist from DESIGN.md §1.
     *
     * Public because import_result.php builds it itself. It used to arrive
     * there as a base64 URL parameter read with PARAM_BASE64, which accepts
     * only PEM-style data in 64-character lines: the single long line this
     * produced was cleaned to '', so the checklist was never shown. It
     * depends only on the resource's type, which the result page is given:
     * the type decides the visibility item, because a course is hidden as a
     * whole and an activity added to an existing course is hidden on its own.
     *
     * @param array $resource the imported resource; only 'type' is read (default 'course')
     * @return string[]
     */
    public static function localization_checklist(array $resource = []): array {
        $isactivity = ($resource['type'] ?? 'course') === 'activity';
        return [
            get_string('checklist_dates', 'local_oerclient'),
            get_string('checklist_names', 'local_oerclient'),
            get_string($isactivity ? 'checklist_visibility_activity' : 'checklist_visibility', 'local_oerclient'),
            get_string('checklist_grading', 'local_oerclient'),
        ];
    }
}
