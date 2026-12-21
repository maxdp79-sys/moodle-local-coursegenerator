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
 * CLI script for forced manual cleanup of Course Generator cache, drafts, and finished job logs.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/../classes/manager.php');

list($options, $unrecognized) = cli_get_params(
    [
        'cache' => false,
        'drafts' => false,
        'jobs' => false,
        'all' => false,
        'help' => false,
    ],
    [
        'h' => 'help',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    $help = "Forced manual cleanup for local_coursegenerator storage in \$CFG->dataroot and job logs.

Options:
  --cache     Purge all folder scan cache files (default if no scope flag is passed)
  --drafts    Purge all saved user partial draft JSON files
  --jobs      Purge all completed and failed background job logs (pending/running are kept)
  --all       Purge cache, drafts, and finished job logs
  -h, --help  Print out this help

Example:
  php local/coursegenerator/cli/cleanup.php --all
";
    cli_writeln($help);
    exit(0);
}

$purgecache = !empty($options['all']) || !empty($options['cache']);
$purgedrafts = !empty($options['all']) || !empty($options['drafts']);
$purgejobs = !empty($options['all']) || !empty($options['jobs']);

if (!$purgecache && !$purgedrafts && !$purgejobs) {
    $purgecache = true;
}

$res = local_coursegenerator_manager::purge_storage_and_jobs($purgecache, $purgedrafts, $purgejobs);
cli_writeln("Cleanup completed: {$res['cache_files']} cache files, {$res['draft_files']} drafts, {$res['jobs']} finished job logs removed.");
