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
 * Scheduled task to purge old completed/failed background jobs and stale scan cache files.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursegenerator\task;

defined('MOODLE_INTERNAL') || die();

class cleanup_task extends \core\task\scheduled_task {

    public function get_name(): string {
        return get_string('taskcleanup', 'local_coursegenerator');
    }

    public function execute(): void {
        global $DB, $CFG;

        $days = get_config('local_coursegenerator', 'cleanupdays');
        if ($days === false || $days === null || $days === '') {
            $days = 14;
        } else {
            $days = (int)$days;
        }

        if ($days <= 0) {
            mtrace('local_coursegenerator cleanup skipped (cleanupdays <= 0).');
            return;
        }

        $cutoff = time() - ($days * DAYSECS);

        $deletedjobs = $DB->count_records_select(
            'local_coursegenerator_jobs',
            "status IN ('completed', 'failed') AND timemodified < ?",
            [$cutoff]
        );
        if ($deletedjobs > 0) {
            $DB->delete_records_select(
                'local_coursegenerator_jobs',
                "status IN ('completed', 'failed') AND timemodified < ?",
                [$cutoff]
            );
        }

        $cachedir = rtrim($CFG->dataroot, '/') . '/local_coursegenerator/cache';
        $deletedcache = 0;
        if (is_dir($cachedir)) {
            $files = @scandir($cachedir);
            if ($files !== false) {
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') {
                        continue;
                    }
                    $full = $cachedir . '/' . $f;
                    if (is_file($full) && (@filemtime($full) ?: 0) < $cutoff) {
                        if (@unlink($full)) {
                            $deletedcache++;
                        }
                    }
                }
            }
        }

        mtrace("local_coursegenerator cleanup: removed {$deletedjobs} jobs and {$deletedcache} stale cache files older than {$days} days.");
    }
}
