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
 * Privacy Subsystem implementation for local_coursegenerator.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursegenerator\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\approved_userlist;

class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {

    /**
     * Returns metadata about this plugin.
     *
     * @param collection $collection The initial collection to add metadata to.
     * @return collection The updated collection.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_coursegenerator_jobs',
            [
                'userid' => 'privacy:metadata:local_coursegenerator_jobs:userid',
                'coursename' => 'privacy:metadata:local_coursegenerator_jobs:coursename',
                'status' => 'privacy:metadata:local_coursegenerator_jobs:status',
                'timecreated' => 'privacy:metadata:local_coursegenerator_jobs:timecreated',
            ],
            'privacy:metadata:local_coursegenerator_jobs'
        );

        $collection->add_user_preference(
            'local_coursegenerator_draft',
            'privacy:metadata:preference:local_coursegenerator_draft'
        );

        $collection->link_external_location(
            'privacy:metadata:external:ai',
            [
                'text' => 'privacy:metadata:external:ai:text',
                'excerpts' => 'privacy:metadata:external:ai:excerpts',
            ],
            'privacy:metadata:external:ai:desc'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user ID.
     * @return contextlist The list of contexts.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $sql = "SELECT c.id FROM {context} c WHERE c.contextlevel = :contextlevel";
        $params = ['contextlevel' => CONTEXT_SYSTEM];
        $contextlist->add_from_sql($sql, $params);
        return $contextlist;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist.
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $sql = "SELECT userid FROM {local_coursegenerator_jobs}";
            $userlist->add_from_sql('userid', $sql, []);
        }
    }

    /**
     * Export all user data for the specified approved contextlist.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = $contextlist->get_user()->id;
        $systemcontext = \context_system::instance();

        if (!$contextlist->count() || !in_array($systemcontext->id, $contextlist->get_contexts(), true)) {
            return;
        }

        $jobs = $DB->get_records('local_coursegenerator_jobs', ['userid' => $userid]);
        if (!empty($jobs)) {
            $data = [];
            foreach ($jobs as $job) {
                $data[] = [
                    'coursename' => $job->coursename,
                    'status' => $job->status,
                    'timecreated' => \userdate($job->timecreated),
                ];
            }
            \core_privacy\local\request\writer::with_context($systemcontext)->export_data(
                [get_string('pluginname', 'local_coursegenerator'), 'jobs'],
                (object)['jobs' => $data]
            );
        }

        $draft = get_user_preferences('local_coursegenerator_draft', null, $userid);
        if ($draft !== null) {
            \core_privacy\local\request\writer::with_context($systemcontext)->export_user_preference(
                'local_coursegenerator',
                'local_coursegenerator_draft',
                $draft,
                get_string('privacy:metadata:preference:local_coursegenerator_draft', 'local_coursegenerator')
            );
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context The context.
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB, $CFG;
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records('local_coursegenerator_jobs', []);
            $draftdir = rtrim((string)$CFG->dataroot, '/') . '/local_coursegenerator/drafts';
            if (is_dir($draftdir)) {
                foreach (glob($draftdir . '/draft_u*.json') ?: [] as $f) {
                    @unlink($f);
                }
            }
        }
    }

    /**
     * Delete all user data for the specified approved_contextlist.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB, $CFG;
        $userid = $contextlist->get_user()->id;
        $systemcontext = \context_system::instance();

        if (!in_array($systemcontext->id, $contextlist->get_contexts(), true)) {
            return;
        }

        $DB->delete_records('local_coursegenerator_jobs', ['userid' => $userid]);
        unset_user_preference('local_coursegenerator_draft', $userid);
        $draftfile = rtrim((string)$CFG->dataroot, '/') . '/local_coursegenerator/drafts/draft_u' . (int)$userid . '.json';
        if (is_file($draftfile)) {
            @unlink($draftfile);
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved userlist.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB, $CFG;
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $userids = $userlist->get_userids();
            if (!empty($userids)) {
                list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_QM);
                $DB->delete_records_select('local_coursegenerator_jobs', "userid $insql", $inparams);
                $draftdir = rtrim((string)$CFG->dataroot, '/') . '/local_coursegenerator/drafts';
                foreach ($userids as $userid) {
                    unset_user_preference('local_coursegenerator_draft', $userid);
                    $draftfile = $draftdir . '/draft_u' . (int)$userid . '.json';
                    if (is_file($draftfile)) {
                        @unlink($draftfile);
                    }
                }
            }
        }
    }
}
