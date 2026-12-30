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
 * Core course generation, discovery, caching, and course update manager.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

class local_coursegenerator_manager {

    /**
     * Get the plugin's writable storage base directory inside $CFG->dataroot.
     */
    private static function get_storage_dir(string $subdir): string {
        global $CFG;
        $dir = rtrim($CFG->dataroot, '/') . '/local_coursegenerator/' . trim($subdir, '/');
        if (!is_dir($dir)) {
            @mkdir($dir, $CFG->directorypermissions ?? 02777, true);
        }
        return $dir;
    }

    /**
     * Normalize and validate a relative path inside the repository root.
     */
    public static function resolve_safe_path(string $repopath, string $relpath): ?string {
        $realroot = realpath($repopath);
        if ($realroot === false || !is_dir($realroot)) {
            return null;
        }
        $relpath = trim(str_replace('\\', '/', $relpath), '/');
        if ($relpath === '') {
            return $realroot;
        }
        if (strpos($relpath, '..') !== false) {
            return null;
        }
        $full = $realroot . '/' . $relpath;
        $realfull = realpath($full);
        if ($realfull === false) {
            return null;
        }
        if ($realfull !== $realroot && strpos($realfull, $realroot . '/') !== 0) {
            return null;
        }
        return $realfull;
    }

    /**
     * Check if a directory name should be ignored during scanning/browsing (hidden or asset folders).
     */
    private static function is_ignored_dir_name(string $name): bool {
        if ($name === '' || $name === '.' || $name === '..' || $name[0] === '.') {
            return true;
        }
        $lower = strtolower($name);
        if (in_array($lower, ['slides', 'images', 'img', 'assets', 'preview_png'], true)) {
            return true;
        }
        if (preg_match('/^m\d+_(slides|images|img|assets)$/i', $name)) {
            return true;
        }
        return false;
    }

    /**
     * Check if a filename is metadata/system/non-usable in Moodle and should be skipped from scans.
     */
    private static function is_ignored_file_name(string $filename): bool {
        if ($filename === '' || $filename === '.' || $filename === '..' || $filename[0] === '.') {
            return true;
        }
        $lower = strtolower($filename);
        if (in_array($lower, ['thumbs.db', 'desktop.ini'], true)) {
            return true;
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            // Keep SVG only if filename contains "mappa" or "map".
            if (strpos($lower, 'mappa') !== false || strpos($lower, 'map') !== false) {
                return false;
            }
            return true;
        }
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            return true;
        }
        $ignoredexts = [
            'json', 'lock', 'log', 'tmp', 'bak', 'swp', 'ini', 'cfg',
            'yml', 'yaml', 'toml', 'py', 'pyc', 'sh', 'bat', 'cmd', 'ps1',
            'exe', 'dll', 'so', 'md5', 'sha1', 'sha256', 'map', 'part', 'crdownload',
        ];
        return $ext !== '' && in_array($ext, $ignoredexts, true);
    }

    /**
     * Check if a directory name represents a pure numeric year folder (e.g. "01", "02").
     */
    private static function is_year_dirname(string $name): bool {
        return (bool)preg_match('/^\d{1,2}$/', trim($name));
    }

    /**
     * Check if a directory name looks like a module/unit/part folder rather than a subject folder.
     */
    private static function is_module_like_dirname(string $name): bool {
        $name = trim($name);
        if (preg_match('/^(modulo|module|ud|unit|unita|unità|tema|topic|lezione|lesson)(?:\s*\d+|\b)/i', $name)) {
            return true;
        }
        if (preg_match('/^m\d+[_\s-]/i', $name)) {
            return true;
        }
        if (preg_match('/^\d{1,2}\s+\D+/u', $name)) {
            return true;
        }
        if (preg_match('/storia\s+aggiuntive/i', $name)) {
            return true;
        }
        return self::extract_part_number($name) !== '';
    }

    /**
     * Compute a lightweight fingerprint of all directories inside a folder (mtimes + dir count).
     */
    public static function compute_tree_fingerprint(string $dir): string {
        $hashctx = hash_init('sha256');
        $dircount = 0;
        $maxmtime = (int)@filemtime($dir);
        hash_update($hashctx, $dir . ':' . $maxmtime . "\n");

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $item) {
                if ($item->isDir()) {
                    $name = $item->getFilename();
                    if (self::is_ignored_dir_name($name)) {
                        continue;
                    }
                    $dircount++;
                    $mt = (int)$item->getMTime();
                    if ($mt > $maxmtime) {
                        $maxmtime = $mt;
                    }
                    hash_update($hashctx, $item->getPathname() . ':' . $mt . "\n");
                }
            }
        } catch (Throwable $e) {
            hash_update($hashctx, 'err:' . microtime(true));
        }

        return $dircount . ':' . $maxmtime . ':' . hash_final($hashctx);
    }

    /**
     * Read cached scan result from moodledata if fingerprint matches.
     */
    private static function get_scan_cache(string $cachekey, string $dir, bool $forcerescan): ?array {
        if ($forcerescan) {
            return null;
        }
        $cachedir = self::get_storage_dir('cache');
        $file = $cachedir . '/' . sha1($cachekey) . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['fingerprint']) || !isset($decoded['payload'])) {
            return null;
        }
        $currentfp = self::compute_tree_fingerprint($dir);
        if ($decoded['fingerprint'] !== $currentfp) {
            return null;
        }
        $payload = $decoded['payload'];
        $payload['from_cache'] = true;
        $payload['checked_at'] = time();
        return $payload;
    }

    /**
     * Save scan result to moodledata cache.
     */
    private static function set_scan_cache(string $cachekey, string $dir, array $payload): array {
        $cachedir = self::get_storage_dir('cache');
        $file = $cachedir . '/' . sha1($cachekey) . '.json';
        $fp = self::compute_tree_fingerprint($dir);
        $payload['from_cache'] = false;
        $payload['checked_at'] = time();
        $wrapper = [
            'fingerprint' => $fp,
            'saved_at' => time(),
            'payload' => $payload,
        ];
        @file_put_contents($file, json_encode($wrapper, JSON_UNESCAPED_UNICODE));
        return $payload;
    }

    /**
     * Save a user's partial UI state (draft) in moodledata.
     */
    public static function save_user_draft(int $userid, array $draft): bool {
        $draftdir = self::get_storage_dir('drafts');
        $file = $draftdir . '/draft_u' . $userid . '.json';
        $draft['saved_at'] = time();
        return @file_put_contents($file, json_encode($draft, JSON_UNESCAPED_UNICODE)) !== false;
    }

    /**
     * Load a user's partial UI state (draft) from moodledata and verify repository freshness.
     */
    public static function load_user_draft(int $userid, string $repopath): ?array {
        $draftdir = self::get_storage_dir('drafts');
        $file = $draftdir . '/draft_u' . $userid . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $draft = json_decode($raw, true);
        if (!is_array($draft)) {
            return null;
        }

        // Check folder freshness for items in selectedPlan.
        $stale = [];
        if (!empty($draft['selectedPlan']) && is_array($draft['selectedPlan'])) {
            foreach ($draft['selectedPlan'] as $subj) {
                $rel = (string)($subj['relpath'] ?? '');
                if ($rel === '') {
                    continue;
                }
                $dir = self::resolve_safe_path($repopath, $rel);
                if ($dir === null) {
                    $stale[] = $rel . ' (rimossa)';
                    continue;
                }
                $cachedfp = $subj['fingerprint'] ?? '';
                if ($cachedfp !== '') {
                    $nowfp = self::compute_tree_fingerprint($dir);
                    if ($nowfp !== $cachedfp) {
                        $stale[] = $rel . ' (aggiornata su disco)';
                    }
                }
            }
        }
        $draft['stale_paths'] = $stale;
        $draft['saved_at_formatted'] = !empty($draft['saved_at']) ? userdate((int)$draft['saved_at'], '%d/%m/%Y %H:%M') : '';
        return $draft;
    }

    /**
     * Delete a user's saved draft from moodledata.
     */
    public static function delete_user_draft(int $userid): bool {
        $draftdir = self::get_storage_dir('drafts');
        $file = $draftdir . '/draft_u' . $userid . '.json';
        if (is_file($file)) {
            return @unlink($file);
        }
        return true;
    }

    /**
     * Immediately purge scan cache files, saved user drafts, and/or finished job logs.
     * When $cutoff > 0, only items older than that Unix timestamp are removed.
     */
    public static function purge_storage_and_jobs(
        bool $purgecache = true,
        bool $purgedrafts = false,
        bool $purgejobs = false,
        int $cutoff = 0
    ): array {
        global $DB;

        $counts = ['cache_files' => 0, 'draft_files' => 0, 'jobs' => 0];

        $purgefiles = function(string $dir) use ($cutoff): int {
            $removed = 0;
            if (!is_dir($dir)) {
                return 0;
            }
            $entries = @scandir($dir);
            if ($entries === false) {
                return 0;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $dir . '/' . $entry;
                if (is_file($full) && ($cutoff <= 0 || (@filemtime($full) ?: 0) < $cutoff) && @unlink($full)) {
                    $removed++;
                }
            }
            return $removed;
        };

        if ($purgecache) {
            $counts['cache_files'] = $purgefiles(self::get_storage_dir('cache'));
        }
        if ($purgedrafts) {
            $counts['draft_files'] = $purgefiles(self::get_storage_dir('drafts'));
        }
        if ($purgejobs) {
            $select = "status IN ('completed', 'failed')";
            $params = [];
            if ($cutoff > 0) {
                $select .= ' AND timemodified < ?';
                $params[] = $cutoff;
            }
            $counts['jobs'] = (int)$DB->count_records_select('local_coursegenerator_jobs', $select, $params);
            if ($counts['jobs'] > 0) {
                $DB->delete_records_select('local_coursegenerator_jobs', $select, $params);
            }
        }

        return $counts;
    }

    /**
     * Return active/visible Moodle activity modules supported by Course Generator.
     */
    public static function get_available_activity_types(): array {
        global $DB;

        $candidates = [
            'label' => 'Area di testo e media (HTML5 inline)',
            'resource' => 'File / Risorsa',
            'page' => 'Pagina Moodle',
            'url' => 'URL / Mappa Interattiva',
            'folder' => 'Cartella',
            'h5pactivity' => 'Attività H5P',
            'pdfannotator' => 'PDF Annotator',
            'scorm' => 'Pacchetto SCORM',
            'imscp' => 'Pacchetto IMS Content',
        ];

        $records = $DB->get_records_list('modules', 'name', array_keys($candidates), '', 'name, id, visible');
        $available = [];
        foreach ($candidates as $modname => $defaultlabel) {
            if (!isset($records[$modname]) || empty($records[$modname]->visible)) {
                continue;
            }
            $label = $defaultlabel;
            if (get_string_manager()->string_exists('pluginname', 'mod_' . $modname)) {
                $label = get_string('pluginname', 'mod_' . $modname) . ' (' . $modname . ')';
            }
            $available[$modname] = $label;
        }
        return $available;
    }

    /**
     * Return available course formats on this Moodle platform.
     */
    public static function get_available_course_formats(): array {
        $installed = core_component::get_plugin_list('format');
        $result = [];
        $tested = ['topics', 'focusjourney'];
        foreach (array_keys($installed) as $fmt) {
            $plugin = core_plugin_manager::instance()->get_plugin_info('format_' . $fmt);
            if ($plugin && $plugin->is_enabled() === false) {
                continue;
            }
            $label = get_string_manager()->string_exists('pluginname', 'format_' . $fmt)
                ? get_string('pluginname', 'format_' . $fmt)
                : $fmt;
            $istested = in_array($fmt, $tested, true);
            $result[] = [
                'name' => $fmt,
                'label' => $label . ($istested ? ' [testato]' : ''),
                'tested' => $istested,
            ];
        }
        // Sort tested formats first, topics first among tested.
        usort($result, function($a, $b) {
            if ($a['name'] === 'topics') {
                return -1;
            }
            if ($b['name'] === 'topics') {
                return 1;
            }
            if ($a['tested'] !== $b['tested']) {
                return $a['tested'] ? -1 : 1;
            }
            return strnatcasecmp($a['label'], $b['label']);
        });
        return $result;
    }

    /**
     * List immediate subdirectories of a repository folder for lazy tree browsing.
     */
    public static function list_directory(string $repopath, string $relpath = ''): array {
        $dir = self::resolve_safe_path($repopath, $relpath);
        if ($dir === null || !is_dir($dir)) {
            return [];
        }

        $relclean = trim(str_replace('\\', '/', $relpath), '/');
        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }

        $dirs = [];
        foreach ($entries as $entry) {
            if (self::is_ignored_dir_name($entry)) {
                continue;
            }
            $childfull = $dir . '/' . $entry;
            if (!is_dir($childfull)) {
                continue;
            }

            $childrel = ($relclean === '') ? $entry : $relclean . '/' . $entry;
            $haschildren = self::dir_has_subdirectories($childfull);

            $dirs[] = [
                'name' => $entry,
                'relpath' => $childrel,
                'has_children' => $haschildren,
            ];
        }

        usort($dirs, function($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });

        return $dirs;
    }

    /**
     * Check if a directory contains subdirectories (ignoring hidden and asset dirs).
     */
    private static function dir_has_subdirectories(string $dir): bool {
        $entries = @scandir($dir);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if (self::is_ignored_dir_name($entry)) {
                continue;
            }
            if (is_dir($dir . '/' . $entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Map folder slugs to readable subject names, ignoring year folders.
     */
    public static function guess_subject_name(string $relpath): string {
        $map = [
            'mat' => 'Matematica',
            'ita' => 'Italiano',
            'sto' => 'Storia',
            'ing' => 'Inglese',
            'spa' => 'Spagnolo',
            'diritto_economia' => 'Diritto ed Economia',
            'eco_azi' => 'Economia Aziendale',
            'inf' => 'Informatica',
            'sci_terra' => 'Scienze della Terra',
            'chi' => 'Chimica',
            'prog_inf' => 'Informatica',
            'sis_ret' => 'Sistemi e Reti',
            'tel' => 'Telecomunicazioni',
            'tps_inf' => 'TPSIT',
            'sci_umane' => 'Scienze Umane',
            'dise' => 'Disegno e Progettazione',
            'sist' => 'Sistemi e Automazione',
            'tecn' => 'Tecnologie Meccaniche',
            'itti informatica' => 'Informatica',
            'afm' => 'AFM',
            'les' => 'LES',
            'meccatronica' => 'Meccatronica',
        ];

        $segments = array_values(array_filter(explode('/', trim($relpath, '/')), function($s) {
            return $s !== '';
        }));

        $best = '';
        foreach ($segments as $seg) {
            $lower = strtolower($seg);
            if (preg_match('/^\d{1,2}$/', $seg)) {
                continue;
            }
            if (preg_match('/^(modulo|ud|unit|module|tema|topic|lezione|lesson)\s*\d+/i', $seg)
                || preg_match('/^M\d+_/i', $seg)
                || preg_match('/^\d{2}\s+funzioni/i', $seg)) {
                continue;
            }
            if (preg_match('/^\d{1,2}_(.+)$/', $lower, $m)) {
                $best = ucwords(str_replace('_', ' ', $m[1]));
                continue;
            }
            if (isset($map[$lower])) {
                $best = $map[$lower];
            } else {
                $best = ucwords(str_replace('_', ' ', $seg));
            }
        }

        return $best !== '' ? $best : 'Materia';
    }

    /**
     * Format a clean module title from a folder name.
     */
    private static function format_module_title(string $foldername): string {
        if (preg_match('/^0*(\d+)$/', $foldername)) {
            return 'Modulo ' . (int)$foldername;
        }
        if (preg_match('/^modulo\s*0*(\d+)(.*)$/i', $foldername, $m)) {
            $rest = trim(str_replace('_', ' ', $m[2]));
            return 'Modulo ' . (int)$m[1] . ($rest !== '' ? ' ' . $rest : '');
        }
        if (preg_match('/^M0*(\d+)[_\s-]*(.*)$/i', $foldername, $m)) {
            $rest = trim(str_replace('_', ' ', $m[2]));
            $rest = preg_replace('/\s+p\d+$/i', '', $rest);
            return 'Modulo ' . (int)$m[1] . ($rest !== '' ? ' ' . ucfirst($rest) : '');
        }
        if (preg_match('/^0*(\d+)\s+(.+)$/', $foldername, $m)) {
            return 'Modulo ' . (int)$m[1] . ' ' . ucfirst(trim($m[2]));
        }
        return ucfirst(str_replace('_', ' ', $foldername));
    }

    /**
     * Extract module number if present.
     */
    private static function extract_module_number(string $name): string {
        if (preg_match('/\bmodulo\s*0*(\d+)/i', $name, $m)) {
            return (string)(int)$m[1];
        }
        if (preg_match('/\bm0*(\d+)\b/i', $name, $m)) {
            return (string)(int)$m[1];
        }
        if (preg_match('/^M0*(\d+)/i', $name, $m)) {
            return (string)(int)$m[1];
        }
        if (preg_match('/^0*(\d+)\b/', $name, $m)) {
            return (string)(int)$m[1];
        }
        return '';
    }

    /**
     * Extract part number from a folder or file name.
     */
    private static function extract_part_number(string $foldername): string {
        if (preg_match('/[_-]p0*(\d+)$/i', $foldername, $m)) {
            return (string)(int)$m[1];
        }
        if (preg_match('/\bparte\s*0*(\d+)\b/i', $foldername, $m)) {
            return (string)(int)$m[1];
        }
        if (preg_match('/\bpart\s*0*(\d+)\b/i', $foldername, $m)) {
            return (string)(int)$m[1];
        }
        return '';
    }

    /**
     * Classify whether a filename matches the standard naming conventions (including multilingual synonyms).
     * Returns ['role' => 'video'|'dispensa'|'slides'|'h5p'|'extra', 'category' => ...].
     */
        private static function classify_standard_file(string $filename): array {
        $lower = strtolower($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $base = strtolower(pathinfo($filename, PATHINFO_FILENAME));

        $videonames = ['video', 'lesson', 'lezione', 'lecture', 'clase', 'cours', 'clip', 'multimedia'];
        $dispensanames = [
            'dispensa', 'dispense', 'appunti', 'riassunto', 'riassunti', 'sintesi',
            'scheda', 'schede', 'scheda_didattica', 'schede_didattiche',
            'spiegazione', 'spiegazioni', 'manuale', 'manuali', 'guida',
            'compendio', 'teoria', 'approfondimento', 'approfondimenti',
            'fascicolo', 'materiale', 'materiale_didattico', 'lettura', 'letture',
            'note', 'testo', 'lezione_scritta', 'testo_lezione',
            'handout', 'handouts', 'notes', 'workbook', 'manual', 'dossier',
            'brochure', 'booklet', 'guia', 'ficha', 'fichas', 'polycopie',
            'support', 'summary', 'resumen', 'resume', 'reading', 'readings',
            'study_guide', 'studyguide', 'outline', 'syllabus', 'lesson_notes',
        ];
        $slidesnames = [
            'slides', 'slide', 'presentation', 'presentazione', 'presentacion',
            'diapositivas', 'diapositive', 'diapos', 'diapositiva', 'deck',
        ];
        $testnames = [
            'test', 'quiz', 'exam', 'esame', 'examen', 'evaluacion', 'evaluation',
            'verifica', 'assessment', 'prova',
        ];

        $matches_any = function(string $b, array $names): bool {
            foreach ($names as $n) {
                if ($b === $n || preg_match('/(^|[_-])' . preg_quote($n, '/') . '([_-]|$)/i', $b)) {
                    return true;
                }
            }
            return false;
        };

        if (in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], true)) {
            if ($matches_any($base, $videonames)) {
                return ['standard' => true, 'role' => 'video'];
            }
            return ['standard' => false, 'role' => 'extra_video'];
        }

        if ($ext === 'pdf') {
            if ($lower === 'lezione.pdf') {
                return ['standard' => false, 'role' => 'extra_pdf_lezione'];
            }
            if ($matches_any($base, $dispensanames)) {
                return ['standard' => true, 'role' => 'dispensa'];
            }
            if ($matches_any($base, $slidesnames)) {
                return ['standard' => true, 'role' => 'slides'];
            }
            return ['standard' => false, 'role' => 'extra_pdf'];
        }

        if ($ext === 'h5p') {
            if ($matches_any($base, $testnames)) {
                return ['standard' => true, 'role' => 'h5p'];
            }
            return ['standard' => false, 'role' => 'extra_h5p'];
        }

        if ($ext === 'svg') {
            if (strpos($lower, 'mappa') !== false || strpos($lower, 'map') !== false) {
                return ['standard' => true, 'role' => 'mappa'];
            }
        }

        return ['standard' => false, 'role' => 'extra_other'];
    }

    /**
     * Suggest the best Moodle activity type and storage mode for a file extension/group.
     */
    public static function suggest_for_extension(string $ext, string $basename, array $availablemods): array {
        $ext = strtolower($ext);
        $base = strtolower($basename);

        $suggest = [
            'category' => 'other',
            'default_action' => 'ignore',
            'suggested_modtype' => isset($availablemods['resource']) ? 'resource' : 'label',
            'suggested_storage' => 'linked',
            'allowed_modtypes' => array_keys($availablemods),
            'reason' => '',
        ];

        if (in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], true)) {
            $mod = isset($availablemods['label']) ? 'label' : (isset($availablemods['resource']) ? 'resource' : 'page');
            $allowed = array_values(array_intersect(['label', 'resource', 'page'], array_keys($availablemods)));
            return [
                'category' => 'video',
                'default_action' => 'use',
                'suggested_modtype' => $mod,
                'suggested_storage' => 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => 'Video HTML5 inline (Area di testo e media, linkato al repository)',
            ];
        }

        if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) {
            $mod = isset($availablemods['label']) ? 'label' : 'resource';
            $allowed = array_values(array_intersect(['label', 'resource', 'page'], array_keys($availablemods)));
            return [
                'category' => 'audio',
                'default_action' => 'use',
                'suggested_modtype' => $mod,
                'suggested_storage' => 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => 'Player audio HTML5 inline o file linkato',
            ];
        }

        if ($ext === 'pdf') {
            $allowed = array_values(array_intersect(['resource', 'pdfannotator', 'folder', 'page'], array_keys($availablemods)));
            $isexercise = (strpos($base, 'eserciz') !== false || strpos($base, 'exerc') !== false);
            $mod = ($isexercise && isset($availablemods['pdfannotator'])) ? 'pdfannotator' : 'resource';
            return [
                'category' => 'pdf',
                'default_action' => ($base === 'lezione') ? 'ignore' : 'use',
                'suggested_modtype' => $mod,
                'suggested_storage' => ($mod === 'pdfannotator') ? 'embedded' : 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => ($mod === 'pdfannotator')
                    ? 'PDF Annotator suggerito per esercizi/annotazioni (o Risorsa File)'
                    : 'Risorsa File PDF linkata al repository',
            ];
        }

        if ($ext === 'h5p') {
            $mod = isset($availablemods['h5pactivity']) ? 'h5pactivity' : 'resource';
            $allowed = array_values(array_intersect(['h5pactivity', 'resource'], array_keys($availablemods)));
            return [
                'category' => 'h5p',
                'default_action' => 'use',
                'suggested_modtype' => $mod,
                'suggested_storage' => 'embedded',
                'allowed_modtypes' => $allowed,
                'reason' => 'Attività H5P incorporata (valutazione 70%)',
            ];
        }

        if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
            $isapmap = (strpos($base, 'mappa') !== false);
            $allowed = array_values(array_intersect(['resource', 'page', 'label', 'folder'], array_keys($availablemods)));
            return [
                'category' => $isapmap ? 'mappa' : 'image',
                'default_action' => $isapmap ? 'use' : 'ignore',
                'suggested_modtype' => isset($availablemods['resource']) ? 'resource' : 'label',
                'suggested_storage' => 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => $isapmap ? 'Mappa concettuale / mentale SVG o immagine' : 'Immagine: Etichetta inline, Risorsa File o Ignora',
            ];
        }

        if ($ext === 'zip') {
            $allowed = array_values(array_intersect(['scorm', 'imscp', 'resource', 'folder'], array_keys($availablemods)));
            $mod = isset($availablemods['resource']) ? 'resource' : (isset($availablemods['scorm']) ? 'scorm' : 'folder');
            return [
                'category' => 'archive',
                'default_action' => 'ignore',
                'suggested_modtype' => $mod,
                'suggested_storage' => in_array($mod, ['scorm', 'imscp'], true) ? 'embedded' : 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => 'Archivio ZIP: Risorsa File, SCORM o IMS CP (SCORM/IMS richiedono incorporamento)',
            ];
        }

        if (in_array($ext, ['html', 'htm', 'txt', 'md'], true)) {
            $allowed = array_values(array_intersect(['page', 'resource'], array_keys($availablemods)));
            return [
                'category' => 'text',
                'default_action' => 'ignore',
                'suggested_modtype' => isset($availablemods['page']) ? 'page' : 'resource',
                'suggested_storage' => 'embedded',
                'allowed_modtypes' => $allowed,
                'reason' => 'Contenuto testuale/HTML: Pagina Moodle o File',
            ];
        }

        if (in_array($ext, ['vtt', 'srt'], true)) {
            $allowed = array_values(array_intersect(['resource'], array_keys($availablemods)));
            return [
                'category' => 'subtitle',
                'default_action' => 'ignore',
                'suggested_modtype' => 'resource',
                'suggested_storage' => 'linked',
                'allowed_modtypes' => $allowed,
                'reason' => 'Sottotitoli (ignorati di default per stabilità/velocità)',
            ];
        }

        return $suggest;
    }

    /**
     * Build a normalized group key and human label for grouping homogeneous files across folders.
     */
    private static function compute_file_group_signature(string $filename): array {
        $lower = strtolower($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $baselower = strtolower($base);

        // Normalize common patterns: e.g. spagnolo_a1_m1 -> spagnolo_a1_m*; EA2_Modulo1_Quiz -> EA2_Quiz / *.h5p.
        $cls = self::classify_standard_file($filename);
        if ($cls['standard']) {
            return [
                'key' => 'std:' . $cls['role'] . ':' . $ext,
                'pattern' => $cls['role'] . ' (*.' . $ext . ')',
                'ext' => $ext,
                'sample_base' => $baselower,
            ];
        }

        if ($lower === 'lezione.pdf') {
            return [
                'key' => 'extra:lezione:pdf',
                'pattern' => 'lezione.pdf',
                'ext' => 'pdf',
                'sample_base' => 'lezione',
            ];
        }

        // Collapse numbers inside filenames so e.g. spagnolo_a1_m1.mp4 & spagnolo_a1_m2.mp4 group together!
        $norm = preg_replace('/\d+/', '#', $baselower);
        $norm = preg_replace('/#+/', '#', $norm);

        // If normalized name still has high uniqueness (e.g. topic-specific PDF inside each folder), group by extension + prefix/role when appropriate.
        if ($ext === 'pdf' && preg_match('/eserciz|exerc/i', $baselower)) {
            return [
                'key' => 'extra:esercizi:pdf',
                'pattern' => 'Esercizi (*.pdf)',
                'ext' => 'pdf',
                'sample_base' => $baselower,
            ];
        }
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
            if (strpos($baselower, 'mappa') !== false) {
                return [
                    'key' => 'extra:mappe:' . $ext,
                    'pattern' => 'Mappe / Immagini (*.' . $ext . ')',
                    'ext' => $ext,
                    'sample_base' => $baselower,
                ];
            }
            return [
                'key' => 'extra:img:' . $ext,
                'pattern' => 'Immagini (*.' . $ext . ')',
                'ext' => $ext,
                'sample_base' => $baselower,
            ];
        }
        if (in_array($ext, ['vtt', 'srt'], true)) {
            return [
                'key' => 'extra:subtitles:' . $ext,
                'pattern' => 'Sottotitoli (*.' . $ext . ')',
                'ext' => $ext,
                'sample_base' => $baselower,
            ];
        }
        if ($ext === 'gift') {
            return [
                'key' => 'extra:gift:gift',
                'pattern' => 'Domande GIFT (*.gift)',
                'ext' => 'gift',
                'sample_base' => $baselower,
            ];
        }

        // If filename has prefix with numbers like spagnolo_a1_m1.mp4 -> norm "spagnolo_a#_m#".
        // For topic-named descriptive PDFs (even starting with a number like "4 I Fattori...") or non-standard H5P, group homogeneously by type.
        if ($ext === 'pdf') {
            return [
                'key' => 'extra:descriptive:pdf',
                'pattern' => 'PDF descrittivi / Dispense personalizzate (*.pdf)',
                'ext' => 'pdf',
                'sample_base' => $baselower,
            ];
        }
        if ($ext === 'h5p') {
            return [
                'key' => 'extra:h5p:h5p',
                'pattern' => 'Attività H5P personalizzate (*.h5p)',
                'ext' => 'h5p',
                'sample_base' => $baselower,
            ];
        }
        if ($norm !== $baselower && strlen($norm) >= 4) {
            return [
                'key' => 'pattern:' . $norm . ':' . $ext,
                'pattern' => str_replace('#', '*', $norm) . '.' . $ext,
                'ext' => $ext,
                'sample_base' => $baselower,
            ];
        }

        // General files grouped by extension.
        return [
            'key' => 'ext:' . $ext . ':' . $cls['role'],
            'pattern' => 'File *.' . $ext,
            'ext' => $ext,
            'sample_base' => $baselower,
        ];
    }

    /**
     * STANDARD MODE: Inspect a selected repository folder (single subject, year folder, or multi-subject container)
     * and return one or more Subject -> Modules -> Activities entries PLUS grouped extra files.
     */
    public static function inspect_folder(string $repopath, string $relpath, bool $forcerescan = false): array {
        $dir = self::resolve_safe_path($repopath, $relpath);
        if ($dir === null || !is_dir($dir)) {
            return ['error' => 'Cartella non trovata'];
        }

        $relclean = trim(str_replace('\\', '/', $relpath), '/');
        $cachekey = 'standard_v3:' . realpath($repopath) . ':' . $relclean;
        if ($cached = self::get_scan_cache($cachekey, $dir, $forcerescan)) {
            return $cached;
        }

        $availablemods = self::get_available_activity_types();
        $subjectdirs = self::expand_subject_targets($dir, $relclean);

        $subjects = [];
        foreach ($subjectdirs as $target) {
            $subjdata = self::inspect_single_subject(
                $target['dir'],
                $target['relpath'],
                $target['subject_name'],
                $availablemods
            );
            if (!empty($subjdata['modules']) || !empty($subjdata['extra_groups'])) {
                $subjects[] = $subjdata;
            }
        }

        if (empty($subjects)) {
            $subjects[] = self::inspect_single_subject($dir, $relclean, self::guess_subject_name($relclean), $availablemods);
        }

        $first = $subjects[0];
        $payload = [
            'mode' => 'standard',
            'relpath' => $relclean,
            'fingerprint' => self::compute_tree_fingerprint($dir),
            'subjects' => $subjects,
            // Compatibility fields for single-subject callers.
            'subject_name' => $first['subject_name'],
            'modules' => $first['modules'],
            'extra_groups' => $first['extra_groups'],
        ];

        return self::set_scan_cache($cachekey, $dir, $payload);
    }

    /**
     * Expand a selected folder into leaf subject/year directories when the user selects a multi-subject
     * track/year container (e.g. "afm", "serv_socsan", or a subject containing year folders "01", "02").
     */
    private static function expand_subject_targets(string $dir, string $relclean, int $depth = 0): array {
        if ($depth >= 3) {
            return [['dir' => $dir, 'relpath' => $relclean, 'subject_name' => self::guess_subject_name($relclean)]];
        }
        $subfolders = self::list_immediate_dirs($dir);
        if (empty($subfolders)) {
            return [['dir' => $dir, 'relpath' => $relclean, 'subject_name' => self::guess_subject_name($relclean)]];
        }

        foreach ($subfolders as $sf) {
            if (self::is_module_like_dirname($sf)) {
                return [['dir' => $dir, 'relpath' => $relclean, 'subject_name' => self::guess_subject_name($relclean)]];
            }
        }

        // Check if children are pure numeric year folders ("01", "02") OR child subject folders that have subdirs.
        $allnumeric = true;
        $childhassubdirs = false;
        foreach ($subfolders as $sf) {
            if (!self::is_year_dirname($sf)) {
                $allnumeric = false;
            }
            if (self::dir_has_subdirectories($dir . '/' . $sf)) {
                $childhassubdirs = true;
            }
        }

        if ($allnumeric || $childhassubdirs) {
            $targets = [];
            foreach ($subfolders as $sf) {
                $subfull = $dir . '/' . $sf;
                $subrel = ($relclean === '') ? $sf : $relclean . '/' . $sf;
                $expanded = self::expand_subject_targets($subfull, $subrel, $depth + 1);
                foreach ($expanded as $ex) {
                    if ($allnumeric && count($subfolders) > 1 && self::is_year_dirname($sf)) {
                        $ex['subject_name'] = self::guess_subject_name($subrel) . ' (' . (int)$sf . '° anno)';
                    }
                    $targets[] = $ex;
                }
            }
            if (!empty($targets)) {
                return $targets;
            }
        }

        return [['dir' => $dir, 'relpath' => $relclean, 'subject_name' => self::guess_subject_name($relclean)]];
    }

    /**
     * Inspect a single subject (or year) directory and return its modules, extra groups, and missing-standard flags.
     */
    private static function inspect_single_subject(
        string $dir,
        string $relclean,
        string $subjectname,
        array $availablemods
    ): array {
        $subfolders = self::list_immediate_dirs($dir);
        $directfiles = self::list_all_non_hidden_files($dir);

        $modules = [];
        $extragroups = [];

        $haspartchildren = false;
        foreach ($subfolders as $sf) {
            if (self::extract_part_number($sf) !== '') {
                $haspartchildren = true;
                break;
            }
        }

        if (empty($subfolders) && !empty($directfiles)) {
            $foldername = basename($dir);
            $modnum = self::extract_module_number($foldername);
            $partnum = self::extract_part_number($foldername);
            $modtitle = self::format_module_title($foldername);
            $activities = self::map_standard_folder_files(
                $dir, $relclean, $subjectname, $modnum, $partnum, $modtitle, $relclean, $extragroups, $availablemods, false
            );
            if (!empty($activities)) {
                $modules[] = [
                    'title' => $modtitle,
                    'relpath' => $relclean,
                    'modnum' => $modnum,
                    'activities' => $activities,
                ];
            }
        } else if ($haspartchildren) {
            $foldername = basename($dir);
            $modnum = self::extract_module_number($foldername);
            $modtitle = self::format_module_title($foldername);
            $activities = self::collect_standard_module_activities(
                $dir, $relclean, $subjectname, $modnum, $modtitle, $relclean, $extragroups, $availablemods
            );
            if (!empty($activities) || !empty($extragroups)) {
                $modules[] = [
                    'title' => $modtitle,
                    'relpath' => $relclean,
                    'modnum' => $modnum,
                    'activities' => $activities,
                ];
            }
        } else {
            foreach ($subfolders as $sub) {
                $subfull = $dir . '/' . $sub;
                $subrel = ($relclean === '') ? $sub : $relclean . '/' . $sub;
                $modnum = self::extract_module_number($sub);
                $modtitle = self::format_module_title($sub);
                $activities = self::collect_standard_module_activities(
                    $subfull, $subrel, $subjectname, $modnum, $modtitle, $subrel, $extragroups, $availablemods
                );
                if (!empty($activities) || self::dir_has_any_files_matching_mod($extragroups, $subrel)) {
                    $modules[] = [
                        'title' => $modtitle,
                        'relpath' => $subrel,
                        'modnum' => $modnum,
                        'activities' => $activities,
                    ];
                }
            }

            if (!empty($directfiles)) {
                if (empty($modules)) {
                    $foldername = basename($dir);
                    $modnum = self::extract_module_number($foldername);
                    $modtitle = self::format_module_title($foldername);
                    $activities = self::map_standard_folder_files(
                        $dir, $relclean, $subjectname, $modnum, '', $modtitle, $relclean, $extragroups, $availablemods, false
                    );
                    if (!empty($activities) || !empty($extragroups)) {
                        $modules[] = [
                            'title' => $modtitle,
                            'relpath' => $relclean,
                            'modnum' => $modnum,
                            'activities' => $activities,
                        ];
                    }
                } else {
                    // Files directly in the subject root alongside module folders belong to the subject root.
                    self::map_standard_folder_files(
                        $dir, $relclean, $subjectname, '', '', $subjectname, $relclean, $extragroups, $availablemods, true
                    );
                }
            }
        }

        // Detect missing standard PDF (dispensa) or H5P (test) and actionable extra files requiring approval.
        $missingdispensa = false;
        $missingh5p = false;
        foreach ($modules as $m) {
            if (empty($m['activities'])) {
                $missingdispensa = true;
                $missingh5p = true;
                continue;
            }
            $hasdisp = false;
            $hash5p = false;
            foreach ($m['activities'] as $a) {
                if (($a['type'] ?? '') === 'dispensa') {
                    $hasdisp = true;
                }
                if (($a['type'] ?? '') === 'h5p') {
                    $hash5p = true;
                }
            }
            if (!$hasdisp) {
                $missingdispensa = true;
            }
            if (!$hash5p) {
                $missingh5p = true;
            }
        }

        $hasactionableextra = false;
        foreach ($extragroups as &$eg) {
            if (!empty($eg['requires_review'])) {
                $hasactionableextra = true;
                if (($missingdispensa && $eg['category'] === 'pdf')
                    || ($missingh5p && $eg['category'] === 'h5p')
                    || in_array($eg['category'], ['video', 'audio'], true)) {
                    $eg['action'] = 'use';
                }
            }
        }
        unset($eg);

        return [
            'subject_name' => $subjectname,
            'relpath' => $relclean,
            'fingerprint' => self::compute_tree_fingerprint($dir),
            'modules' => $modules,
            'extra_groups' => array_values($extragroups),
            'missing_dispensa' => $missingdispensa,
            'missing_h5p' => $missingh5p,
            'requires_extra_review' => $hasactionableextra && ($missingdispensa || $missingh5p || empty($modules)),
        ];
    }

    /**
     * Check if any extra group entry belongs to a module relpath.
     */
    private static function dir_has_any_files_matching_mod(array $extragroups, string $modrel): bool {
        foreach ($extragroups as $g) {
            foreach ($g['files'] as $f) {
                if (($f['module_relpath'] ?? '') === $modrel) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Recursively collect activities for a standard module directory.
     */
    private static function collect_standard_module_activities(
        string $dir,
        string $relpath,
        string $subjectname,
        string $modnum,
        string $modtitle,
        string $modrel,
        array &$extragroups,
        array $availablemods
    ): array {
        $activities = [];
        $subfolders = self::list_immediate_dirs($dir);

        if (empty($subfolders)) {
            $partnum = self::extract_part_number(basename($dir));
            return self::map_standard_folder_files(
                $dir, $relpath, $subjectname, $modnum, $partnum, $modtitle, $modrel, $extragroups, $availablemods
            );
        }

        $subfolders = self::sort_part_dirs($subfolders);
        $seqpart = 1;
        foreach ($subfolders as $sub) {
            $subfull = $dir . '/' . $sub;
            $subrel = $relpath . '/' . $sub;
            $nested = self::list_immediate_dirs($subfull);
            if (empty($nested)) {
                $partnum = self::extract_part_number($sub);
                if ($partnum === '' && preg_match('/^M0*(\d+)[_-]/i', $sub, $pm)) {
                    $partnum = (string)(int)$pm[1];
                }
                if ($partnum === '' && count($subfolders) > 1) {
                    $partnum = (string)$seqpart;
                }
                $seqpart++;
                $acts = self::map_standard_folder_files(
                    $subfull, $subrel, $subjectname, $modnum, $partnum, $modtitle, $modrel, $extragroups, $availablemods
                );
                $activities = array_merge($activities, $acts);
            } else {
                $acts = self::collect_standard_module_activities(
                    $subfull, $subrel, $subjectname, $modnum, $modtitle, $modrel, $extragroups, $availablemods
                );
                $activities = array_merge($activities, $acts);
            }
        }

        // Also include module-level files.
        $directacts = self::map_standard_folder_files(
            $dir, $relpath, $subjectname, $modnum, '', $modtitle, $modrel, $extragroups, $availablemods
        );
        if (!empty($directacts)) {
            $activities = array_merge($activities, $directacts);
        }

        return $activities;
    }

    /**
     * List all non-hidden files in a directory.
     */
    private static function list_all_non_hidden_files(string $dir): array {
        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }
        $files = [];
        foreach ($entries as $entry) {
            if (self::is_ignored_file_name($entry)) {
                continue;
            }
            if (!is_file($dir . '/' . $entry)) {
                continue;
            }
            $files[] = $entry;
        }
        usort($files, 'strnatcasecmp');
        return $files;
    }

    /**
     * Map files in a single folder using standard rules, recording unexpected/non-standard files in $extragroups.
     */
    private static function map_standard_folder_files(
        string $dir,
        string $relpath,
        string $subjectname,
        string $modnum,
        string $partnum,
        string $modtitle,
        string $modrel,
        array &$extragroups,
        array $availablemods,
        bool $issubjectroot = false
    ): array {
        $files = self::list_all_non_hidden_files($dir);
        if (empty($files)) {
            return [];
        }

        $buckets = [
            'video' => [],
            'dispensa' => [],
            'slides' => [],
            'other' => [],
            'h5p' => [],
            'mappa' => [],
        ];

        foreach ($files as $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $filerel = $relpath . '/' . $file;
            $fullfile = $dir . '/' . $file;
            $fhash = (@filesize($fullfile) <= 5242880) ? (string)@sha1_file($fullfile) : '';
            $cls = self::classify_standard_file($file);

            if ($cls['standard'] && !$issubjectroot) {
                if ($cls['role'] === 'video') {
                    $name = ($partnum !== '') ? 'parte ' . $partnum : pathinfo($file, PATHINFO_FILENAME);
                    $buckets['video'][] = [
                        'type' => 'video',
                        'modtype' => 'label',
                        'storage' => 'linked',
                        'name' => $name,
                        'filename' => $file,
                        'relpath' => $filerel,
                        'dir_relpath' => $relpath,
                        'partnum' => $partnum,
                        'hash' => $fhash,
                    ];
                } else if ($cls['role'] === 'dispensa') {
                    $buckets['dispensa'][] = [
                        'type' => 'dispensa',
                        'modtype' => 'resource',
                        'storage' => 'linked',
                        'name' => 'dispensa',
                        'filename' => $file,
                        'relpath' => $filerel,
                        'dir_relpath' => $relpath,
                        'partnum' => $partnum,
                        'hash' => $fhash,
                    ];
                } else if ($cls['role'] === 'slides') {
                    $buckets['slides'][] = [
                        'type' => 'slides',
                        'modtype' => 'resource',
                        'storage' => 'linked',
                        'name' => 'slides',
                        'filename' => $file,
                        'relpath' => $filerel,
                        'dir_relpath' => $relpath,
                        'partnum' => $partnum,
                        'hash' => $fhash,
                    ];
                } else if ($cls['role'] === 'mappa') {
                    $lowerfn = strtolower($file);
                    $mapname = (strpos($lowerfn, 'mentale') !== false) ? 'Mappa Mentale' : ((strpos($lowerfn, 'concettuale') !== false) ? 'Mappa Concettuale' : ucwords(str_replace('_', ' ', pathinfo($file, PATHINFO_FILENAME))));
                    $buckets['mappa'][] = [
                        'type' => 'mappa',
                        'modtype' => isset($availablemods['url']) ? 'url' : 'resource',
                        'storage' => 'linked',
                        'name' => $mapname,
                        'filename' => $file,
                        'relpath' => $filerel,
                        'dir_relpath' => $relpath,
                        'partnum' => $partnum,
                        'hash' => $fhash,
                    ];
                } else if ($cls['role'] === 'h5p') {
                    $parts = ['test', strtolower($subjectname)];
                    if ($modnum !== '') {
                        $parts[] = 'modulo ' . $modnum;
                    }
                    if ($partnum !== '') {
                        $parts[] = 'parte ' . $partnum;
                    }
                    $buckets['h5p'][] = [
                        'type' => 'h5p',
                        'modtype' => isset($availablemods['h5pactivity']) ? 'h5pactivity' : 'resource',
                        'storage' => 'embedded',
                        'name' => implode(' ', $parts),
                        'filename' => $file,
                        'relpath' => $filerel,
                        'dir_relpath' => $relpath,
                        'partnum' => $partnum,
                        'hash' => $fhash,
                    ];
                }
                continue;
            }

            // Extra / non-standard files grouped homogeneously (keeping exact dir_relpath & subject-root flag).
            $sig = self::compute_file_group_signature($file);
            $gkey = $sig['key'];
            $isignorednoise = ($cls['role'] === 'extra_pdf_lezione')
                || in_array($ext, ['vtt', 'srt', 'json', 'txt'], true);

            if (!isset($extragroups[$gkey])) {
                $sug = self::suggest_for_extension($sig['ext'], $sig['sample_base'], $availablemods);
                $extragroups[$gkey] = [
                    'key' => $gkey,
                    'pattern' => $sig['pattern'],
                    'ext' => $sig['ext'],
                    'category' => $sug['category'],
                    'action' => 'ignore',
                    'requires_review' => !$isignorednoise && in_array($sug['category'], ['pdf', 'h5p', 'video', 'audio', 'image', 'archive', 'text'], true),
                    'suggested_modtype' => $sug['suggested_modtype'],
                    'modtype' => $sug['suggested_modtype'],
                    'storage' => $sug['suggested_storage'],
                    'allowed_modtypes' => $sug['allowed_modtypes'],
                    'reason' => $sug['reason'],
                    'title_rule' => 'filename_clean',
                    'custom_title' => '',
                    'placement' => 'in_folder',
                    'count' => 0,
                    'files' => [],
                ];
            }

            $extragroups[$gkey]['count']++;
            $extragroups[$gkey]['files'][] = [
                'filename' => $file,
                'relpath' => $filerel,
                'dir_relpath' => $relpath,
                'module_relpath' => $modrel,
                'module_title' => $modtitle,
                'modnum' => $modnum,
                'partnum' => $partnum,
                'foldername' => basename($dir),
                'is_subject_root' => $issubjectroot,
                'hash' => $fhash,
                'selected' => true,
            ];
        }

        // Order inside folder: video -> dispensa -> slides -> other -> h5p (test) -> mappa (always last).
        return array_merge(
            $buckets['video'],
            $buckets['dispensa'],
            $buckets['slides'],
            $buckets['other'],
            $buckets['h5p'],
            $buckets['mappa']
        );
    }

    /**
     * DISCOVERY MODE: Recursively scan any folder structure, detect depth/role, group homogeneous files,
     * and suggest Moodle activity types & storage modes.
     */
    public static function discover_folder(
        string $repopath,
        string $relpath,
        string $roleoverride = 'auto',
        bool $forcerescan = false
    ): array {
        $dir = self::resolve_safe_path($repopath, $relpath);
        if ($dir === null || !is_dir($dir)) {
            return ['error' => 'Cartella non trovata'];
        }

        $relclean = trim(str_replace('\\', '/', $relpath), '/');
        $cachekey = 'discover_v2:' . realpath($repopath) . ':' . $relclean . ':' . $roleoverride;
        if ($cached = self::get_scan_cache($cachekey, $dir, $forcerescan)) {
            return $cached;
        }

        $availablemods = self::get_available_activity_types();
        $allfiles = [];
        $dircount = 0;
        $maxdepth = 0;
        $partdircount = 0;

        $walk = function(string $curdir, string $currel, int $depth) use (&$walk, &$allfiles, &$dircount, &$maxdepth, &$partdircount): void {
            if ($depth > $maxdepth) {
                $maxdepth = $depth;
            }
            $entries = @scandir($curdir);
            if ($entries === false) {
                return;
            }
            $dirs = [];
            $files = [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                    continue;
                }
                $full = $curdir . '/' . $entry;
                if (is_dir($full)) {
                    if (self::is_ignored_dir_name($entry)) {
                        continue;
                    }
                    $dirs[] = $entry;
                } else if (is_file($full) && !self::is_ignored_file_name($entry)) {
                    $files[] = $entry;
                }
            }
            usort($dirs, 'strnatcasecmp');
            usort($files, 'strnatcasecmp');

            foreach ($files as $f) {
                $frel = ($currel === '') ? $f : $currel . '/' . $f;
                $allfiles[] = [
                    'filename' => $f,
                    'relpath' => $frel,
                    'dir_relpath' => $currel,
                    'depth' => $depth,
                    'foldername' => basename($curdir),
                ];
            }

            foreach ($dirs as $d) {
                $dircount++;
                if (self::extract_part_number($d) !== '') {
                    $partdircount++;
                }
                $drel = ($currel === '') ? $d : $currel . '/' . $d;
                $walk($curdir . '/' . $d, $drel, $depth + 1);
            }
        };

        $walk($dir, $relclean, 0);

        // Heuristic role detection based on directory depth and part folders.
        $detectedrole = 'subject';
        if ($maxdepth === 0) {
            $detectedrole = 'flat';
        } else if ($maxdepth === 1) {
            $detectedrole = ($partdircount > 0) ? 'module' : 'subject';
        } else if ($maxdepth === 2) {
            $detectedrole = ($partdircount > 0) ? 'subject' : 'subject';
        } else if ($maxdepth >= 3) {
            // Check if top-level subfolders look like subjects vs modules.
            $topdirs = self::list_immediate_dirs($dir);
            $looks_like_modules = false;
            foreach ($topdirs as $td) {
                if (preg_match('/^(modulo|module|m\d+|ud\s*\d+)/i', $td)) {
                    $looks_like_modules = true;
                    break;
                }
            }
            $detectedrole = $looks_like_modules ? 'subject' : 'course';
        }

        $activerole = ($roleoverride === 'auto' || $roleoverride === '') ? $detectedrole : $roleoverride;

        // Group files homogeneously across the scanned subtree.
        $groups = [];
        foreach ($allfiles as $finfo) {
            $sig = self::compute_file_group_signature($finfo['filename']);
            $gkey = $sig['key'];
            if (!isset($groups[$gkey])) {
                $sug = self::suggest_for_extension($sig['ext'], $sig['sample_base'], $availablemods);
                $groups[$gkey] = [
                    'key' => $gkey,
                    'pattern' => $sig['pattern'],
                    'ext' => $sig['ext'],
                    'category' => $sug['category'],
                    'action' => $sug['default_action'],
                    'suggested_modtype' => $sug['suggested_modtype'],
                    'modtype' => $sug['suggested_modtype'],
                    'storage' => $sug['suggested_storage'],
                    'allowed_modtypes' => $sug['allowed_modtypes'],
                    'reason' => $sug['reason'],
                    'title_rule' => ($sug['category'] === 'video' && $partdircount > 0) ? 'part' : 'filename_clean',
                    'custom_title' => '',
                    'count' => 0,
                    'samples' => [],
                    'files' => [],
                ];
            }
            $groups[$gkey]['count']++;
            if (count($groups[$gkey]['samples']) < 3) {
                $groups[$gkey]['samples'][] = $finfo['filename'];
            }
            $groups[$gkey]['files'][] = $finfo;
        }

        $payload = [
            'mode' => 'discovery',
            'relpath' => $relclean,
            'subject_name' => self::guess_subject_name($relclean),
            'fingerprint' => self::compute_tree_fingerprint($dir),
            'detected_role' => $detectedrole,
            'active_role' => $activerole,
            'stats' => [
                'dirs' => $dircount,
                'files' => count($allfiles),
                'maxdepth' => $maxdepth,
                'groups' => count($groups),
            ],
            'groups' => array_values($groups),
            'available_modtypes' => $availablemods,
        ];

        return self::set_scan_cache($cachekey, $dir, $payload);
    }

    /**
     * Build an editable Subject[] -> Module[] -> Activity[] plan from a Discovery scan + user group rules.
     */
    public static function build_plan_from_discovery(
        string $repopath,
        string $relpath,
        string $role,
        array $grouprules
    ): array {
        $scan = self::discover_folder($repopath, $relpath, $role, false);
        if (isset($scan['error'])) {
            return $scan;
        }

        // Index rules by group key.
        $rulesbykey = [];
        foreach ($grouprules as $gr) {
            if (!empty($gr['key'])) {
                $rulesbykey[$gr['key']] = $gr;
            }
        }

        $relclean = trim(str_replace('\\', '/', $relpath), '/');
        $baserelprefix = ($relclean === '') ? '' : $relclean . '/';

        // Build structure: subjectsMap[subjKey] -> modules[modKey] -> activities[].
        $subjects = [];

        foreach ($scan['groups'] as $grp) {
            $gkey = $grp['key'];
            $rule = $rulesbykey[$gkey] ?? $grp;
            if (($rule['action'] ?? 'ignore') !== 'use') {
                continue;
            }

            $modtype = (string)($rule['modtype'] ?? $grp['suggested_modtype']);
            $storage = (string)($rule['storage'] ?? $grp['suggested_storage']);
            $titlerule = (string)($rule['title_rule'] ?? 'filename_clean');
            $customtpl = trim((string)($rule['custom_title'] ?? ''));

            foreach ($grp['files'] as $f) {
                $frel = $f['relpath'];
                $subrel = $baserelprefix !== '' && strpos($frel, $baserelprefix) === 0
                    ? substr($frel, strlen($baserelprefix))
                    : $frel;
                $parts = array_values(array_filter(explode('/', $subrel), fn($x) => $x !== ''));
                // Last element is filename.
                $filename = array_pop($parts);

                // Determine subject and module bucket from relative depth + chosen role.
                $subjtitle = $scan['subject_name'];
                $modtitle = self::format_module_title(basename($relclean !== '' ? $relclean : $repopath));
                $modrel = $relclean;
                $partnum = self::extract_part_number($f['foldername']);

                if ($role === 'course') {
                    // parts[0] = Subject, parts[1] = Module (or fallback).
                    $subjseg = $parts[0] ?? $scan['subject_name'];
                    $subjtitle = self::guess_subject_name($subjseg);
                    if (count($parts) >= 2) {
                        // Skip pure year folders like '01' if there's a deeper module segment.
                        $modidx = (preg_match('/^\d{1,2}$/', $parts[1]) && count($parts) >= 3) ? 2 : 1;
                        $modtitle = self::format_module_title($parts[$modidx]);
                        $modrel = $relclean . '/' . implode('/', array_slice($parts, 0, $modidx + 1));
                    } else {
                        $modtitle = $subjtitle;
                        $modrel = $relclean . '/' . $subjseg;
                    }
                } else if ($role === 'subject') {
                    // parts[0] = Module (or skip year folder if present).
                    if (count($parts) >= 1) {
                        $modidx = (preg_match('/^\d{1,2}$/', $parts[0]) && count($parts) >= 2) ? 1 : 0;
                        $modtitle = self::format_module_title($parts[$modidx]);
                        $modrel = $relclean . '/' . implode('/', array_slice($parts, 0, $modidx + 1));
                    }
                } else if ($role === 'module' || $role === 'flat') {
                    $modtitle = self::format_module_title(basename($relclean !== '' ? $relclean : $repopath));
                    $modrel = $relclean;
                }

                $modnum = self::extract_module_number($modtitle);
                if ($partnum === '' && preg_match('/^M0*(\d+)[_-]/i', $f['foldername'], $pm)) {
                    $partnum = (string)(int)$pm[1];
                }

                $actname = self::apply_title_rule($titlerule, $customtpl, $filename, $f['foldername'], $subjtitle, $modnum, $partnum);

                if (!isset($subjects[$subjtitle])) {
                    $subjects[$subjtitle] = [
                        'title' => $subjtitle,
                        'relpath' => $relclean,
                        'modules' => [],
                    ];
                }
                if (!isset($subjects[$subjtitle]['modules'][$modrel])) {
                    $subjects[$subjtitle]['modules'][$modrel] = [
                        'title' => $modtitle,
                        'relpath' => $modrel,
                        'modnum' => $modnum,
                        'activities' => [],
                    ];
                }

                $fullf = self::resolve_safe_path($repopath, $frel);
                $fhash = ($fullf !== null && @filesize($fullf) <= 5242880) ? (string)@sha1_file($fullf) : '';
                $subjects[$subjtitle]['modules'][$modrel]['activities'][] = [
                    'type' => $grp['category'],
                    'modtype' => $modtype,
                    'storage' => $storage,
                    'name' => $actname,
                    'filename' => $filename,
                    'relpath' => $frel,
                    'dir_relpath' => $f['dir_relpath'] ?? dirname($frel),
                    'hash' => $fhash,
                    'enabled' => true,
                ];
            }
        }

        // Sort modules and activities cleanly (keeping folders grouped and H5P tests last, maps after H5P).
        $typeprio = ['video' => 1, 'audio' => 1, 'dispensa' => 2, 'pdf' => 2, 'slides' => 3, 'other' => 5, 'h5p' => 8, 'mappa' => 9];
        $out = [];
        foreach ($subjects as $s) {
            $mods = array_values($s['modules']);
            usort($mods, fn($a, $b) => strnatcasecmp($a['title'], $b['title']));
            foreach ($mods as &$m) {
                $modrelclean = rtrim(str_replace('\\', '/', (string)($m['relpath'] ?? '')), '/');
                usort($m['activities'], function($a, $b) use ($typeprio, $modrelclean) {
                    $da = rtrim(str_replace('\\', '/', (string)($a['dir_relpath'] ?? '')), '/');
                    $db = rtrim(str_replace('\\', '/', (string)($b['dir_relpath'] ?? '')), '/');
                    // Keep module-root files (e.g. "Esercizi fine modulo.pdf") after part subfolders.
                    $aroot = ($da === '' || $da === $modrelclean);
                    $broot = ($db === '' || $db === $modrelclean);
                    if ($aroot !== $broot) {
                        return $aroot ? 1 : -1;
                    }
                    if ($da !== $db) {
                        if ($da !== '' && $db !== '' && strpos($db, $da . '/') === 0) {
                            return 1;
                        }
                        if ($da !== '' && $db !== '' && strpos($da, $db . '/') === 0) {
                            return -1;
                        }
                        return strnatcasecmp($da, $db);
                    }
                    $pa = $typeprio[$a['type'] ?? ''] ?? 5;
                    $pb = $typeprio[$b['type'] ?? ''] ?? 5;
                    if ($pa !== $pb) {
                        return $pa <=> $pb;
                    }
                    return strnatcasecmp($a['filename'] ?? '', $b['filename'] ?? '');
                });
            }
            unset($m);
            $s['modules'] = $mods;
            $out[] = $s;
        }

        return [
            'mode' => 'discovery',
            'relpath' => $relclean,
            'fingerprint' => $scan['fingerprint'],
            'subjects' => $out,
        ];
    }

    /**
     * Format an activity title according to the chosen rule.
     */
    public static function apply_title_rule(
        string $rule,
        string $customtpl,
        string $filename,
        string $foldername,
        string $subjectname,
        string $modnum,
        string $partnum
    ): string {
        $cleanfile = trim(str_replace('_', ' ', pathinfo($filename, PATHINFO_FILENAME)));
        $cleanfolder = trim(str_replace('_', ' ', $foldername));

        switch ($rule) {
            case 'part':
                return $partnum !== '' ? 'parte ' . $partnum : $cleanfile;
            case 'folder':
                return $cleanfolder !== '' ? $cleanfolder : $cleanfile;
            case 'test_pattern':
                $parts = ['test', strtolower($subjectname)];
                if ($modnum !== '') {
                    $parts[] = 'modulo ' . $modnum;
                }
                if ($partnum !== '') {
                    $parts[] = 'parte ' . $partnum;
                }
                return implode(' ', $parts);
            case 'custom_pattern':
                if ($customtpl !== '') {
                    $out = str_replace(
                        ['{materia}', '{modulo}', '{parte}', '{file}', '{cartella}'],
                        [$subjectname, $modnum !== '' ? $modnum : '1', $partnum !== '' ? $partnum : '1', $cleanfile, $cleanfolder],
                        $customtpl
                    );
                    return trim($out) !== '' ? trim($out) : $cleanfile;
                }
                return $cleanfile;
            case 'filename_clean':
            default:
                return $cleanfile !== '' ? $cleanfile : $filename;
        }
    }

    /**
     * List immediate valid subdirectories sorted naturally.
     */
    private static function list_immediate_dirs(string $dir): array {
        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }
        $dirs = [];
        foreach ($entries as $entry) {
            if (self::is_ignored_dir_name($entry)) {
                continue;
            }
            if (is_dir($dir . '/' . $entry)) {
                $dirs[] = $entry;
            }
        }
        usort($dirs, 'strnatcasecmp');
        return $dirs;
    }

    /**
     * Sort part directories numerically by _pX suffix when present, falling back to natural order.
     */
    private static function sort_part_dirs(array $dirs): array {
        usort($dirs, function($a, $b) {
            $pa = self::extract_part_number($a);
            $pb = self::extract_part_number($b);
            if ($pa !== '' && $pb !== '') {
                $cmp = ((int)$pa) <=> ((int)$pb);
                if ($cmp !== 0) {
                    return $cmp;
                }
            } else if ($pa !== '' && $pb === '') {
                return -1;
            } else if ($pa === '' && $pb !== '') {
                return 1;
            }
            return strnatcasecmp($a, $b);
        });
        return $dirs;
    }

    /**
     * Find Moodle filesystem repository instance ID matching the given path.
     */
    public static function find_repository_id(string $repopath): ?int {
        global $DB, $CFG;

        $realrepopath = realpath($repopath);
        if ($realrepopath === false) {
            return null;
        }

        $sql = "SELECT ri.id, ric.value AS fs_path
                  FROM {repository_instances} ri
                  JOIN {repository} r ON r.id = ri.typeid
                  JOIN {repository_instance_config} ric ON ric.instanceid = ri.id
                 WHERE r.type = 'filesystem' AND ric.name = 'fs_path'";
        $instances = $DB->get_records_sql($sql);

        foreach ($instances as $inst) {
            $candidate = realpath($CFG->dataroot . '/repository/' . $inst->fs_path);
            if ($candidate !== false && $candidate === $realrepopath) {
                return (int)$inst->id;
            }
        }

        return null;
    }

    /**
     * Return existing courses (excluding site course 1) for "Update existing course" mode.
     */
    public static function get_existing_courses(): array {
        global $DB;
        return $DB->get_records_select('course', 'id > 1', null, 'fullname ASC', 'id, fullname, shortname, format');
    }

    /**
     * Return sections, delegated subsections (mod_subsection), and existing activities of a course.
     */
    public static function get_course_structure(int $courseid): array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname, shortname, format');
        if (!$course) {
            return ['error' => 'Corso non trovato'];
        }

        $modinfo = get_fast_modinfo($courseid);
        $allsections = $DB->get_records('course_sections', ['course' => $courseid], 'section ASC',
            'id, section, name, visible, component, itemid, sequence');

        $delegatedbyitemid = [];
        $topsections = [];
        foreach ($allsections as $sec) {
            if ($sec->component === 'mod_subsection' && !empty($sec->itemid)) {
                $delegatedbyitemid[(int)$sec->itemid] = $sec;
            } else if (empty($sec->component)) {
                $topsections[] = $sec;
            }
        }

        // Fetch linked repository paths, filenames, and content hashes for all activities in this course in one fast query.
        $filerecords = $DB->get_records_sql(
            "SELECT f.id, ctx.instanceid AS cmid, f.filename, f.contenthash, fr.reference
               FROM {course_modules} cm
               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = 70
               JOIN {files} f ON f.contextid = ctx.id AND f.filename != '.'
               LEFT JOIN {files_reference} fr ON fr.id = f.referencefileid
              WHERE cm.course = ? AND cm.deletioninprogress = 0",
            [$courseid]
        );
        $cmfiles = [];
        $emptysha1 = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';
        foreach ($filerecords as $fr) {
            $cmid = (int)$fr->cmid;
            if (!isset($cmfiles[$cmid])) {
                $cmfiles[$cmid] = ['refs' => [], 'filenames' => [], 'hashes' => []];
            }
            if (!empty($fr->reference)) {
                $ref = ltrim(str_replace('\\', '/', (string)$fr->reference), '/');
                $cmfiles[$cmid]['refs'][] = $ref;
            }
            if (!empty($fr->contenthash) && $fr->contenthash !== $emptysha1) {
                $cmfiles[$cmid]['hashes'][] = (string)$fr->contenthash;
            }
            $cmfiles[$cmid]['filenames'][] = (string)$fr->filename;
        }

        // Also index interactive SVG map mod_url activities pointing to /local/coursegenerator/mapview.php.
        $mapurls = $DB->get_records_sql(
            "SELECT cm.id AS cmid, u.externalurl
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'url'
               JOIN {url} u ON u.id = cm.instance
              WHERE cm.course = ? AND cm.deletioninprogress = 0
                AND u.externalurl LIKE '%/local/coursegenerator/mapview.php%'",
            [$courseid]
        );
        foreach ($mapurls as $mu) {
            $query = parse_url((string)$mu->externalurl, PHP_URL_QUERY);
            if (!is_string($query) || $query === '') {
                continue;
            }
            parse_str($query, $qparams);
            $mref = ltrim(str_replace('\\', '/', trim((string)($qparams['ref'] ?? ''))), '/');
            if ($mref !== '') {
                $cmid = (int)$mu->cmid;
                if (!isset($cmfiles[$cmid])) {
                    $cmfiles[$cmid] = ['refs' => [], 'filenames' => [], 'hashes' => []];
                }
                $cmfiles[$cmid]['refs'][] = $mref;
                $cmfiles[$cmid]['filenames'][] = basename($mref);
            }
        }

        // Collect all non-subsection activities grouped by course_sections.id in section sequence order.
        $actsbysectionid = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress) {
                continue;
            }
            if ($cm->modname === 'subsection') {
                continue;
            }
            $secid = (int)$cm->section;
            $cmid = (int)$cm->id;
            $actsbysectionid[$secid][] = [
                'cmid' => $cmid,
                'modname' => $cm->modname,
                'modlabel' => $cm->modfullname,
                'name' => $cm->get_formatted_name(),
                'visible' => (int)$cm->visible,
                'refs' => $cmfiles[$cmid]['refs'] ?? [],
                'hashes' => $cmfiles[$cmid]['hashes'] ?? [],
                'filenames' => $cmfiles[$cmid]['filenames'] ?? [],
            ];
        }

        // Map subsection CMs in sequence order under their parent top section.
        $subcms = $DB->get_records_sql(
            "SELECT cm.id AS cmid, cm.instance, cm.section AS parentsectionid, cm.visible
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = ? AND m.name = 'subsection' AND cm.deletioninprogress = 0",
            [$courseid]
        );
        $subbycmid = [];
        foreach ($subcms as $scm) {
            $subbycmid[(int)$scm->cmid] = $scm;
        }

        $subsbysectionid = [];
        foreach ($topsections as $ts) {
            $seqids = array_filter(array_map('intval', explode(',', (string)$ts->sequence)));
            $seen = [];
            foreach ($seqids as $cmid) {
                if (isset($subbycmid[$cmid])) {
                    $scm = $subbycmid[$cmid];
                    $seen[$cmid] = true;
                    $del = $delegatedbyitemid[(int)$scm->instance] ?? null;
                    if ($del) {
                        $delacts = $actsbysectionid[(int)$del->id] ?? [];
                        $subsbysectionid[(int)$ts->id][] = [
                            'cmid' => (int)$scm->cmid,
                            'sectionid' => (int)$del->id,
                            'sectionnum' => (int)$del->section,
                            'name' => ($del->name !== null && $del->name !== '') ? $del->name : ('Sottosezione ' . $del->section),
                            'visible' => (int)$del->visible,
                            'activities' => $delacts,
                        ];
                    }
                }
            }
            // Fallback for any subsection not found in sequence string.
            foreach ($subbycmid as $cmid => $scm) {
                if (isset($seen[$cmid]) || (int)$scm->parentsectionid !== (int)$ts->id) {
                    continue;
                }
                $del = $delegatedbyitemid[(int)$scm->instance] ?? null;
                if ($del) {
                    $delacts = $actsbysectionid[(int)$del->id] ?? [];
                    $subsbysectionid[(int)$ts->id][] = [
                        'cmid' => (int)$scm->cmid,
                        'sectionid' => (int)$del->id,
                        'sectionnum' => (int)$del->section,
                        'name' => ($del->name !== null && $del->name !== '') ? $del->name : ('Sottosezione ' . $del->section),
                        'visible' => (int)$del->visible,
                        'activities' => $delacts,
                    ];
                }
            }
        }

        $sectionsout = [];
        foreach ($topsections as $ts) {
            $label = ($ts->name !== null && $ts->name !== '')
                ? $ts->name
                : ($ts->section == 0 ? 'Sezione iniziale (0)' : 'Sezione ' . $ts->section);
            $directacts = $actsbysectionid[(int)$ts->id] ?? [];
            $subs = $subsbysectionid[(int)$ts->id] ?? [];
            $totalacts = count($directacts);
            foreach ($subs as $sub) {
                $totalacts += count($sub['activities']);
            }
            $sectionsout[] = [
                'sectionid' => (int)$ts->id,
                'sectionnum' => (int)$ts->section,
                'name' => $label,
                'visible' => (int)$ts->visible,
                'activities' => $directacts,
                'subsections' => $subs,
                'total_activities' => $totalacts,
            ];
        }

        $existingrefs = [];
        $existinghashes = [];
        foreach ($sectionsout as $sec) {
            foreach ($sec['activities'] as $a) {
                foreach ($a['refs'] as $ref) {
                    $existingrefs[$ref][] = $sec['name'] . ' → ' . $a['name'];
                }
                foreach ($a['hashes'] as $h) {
                    $existinghashes[$h][] = $sec['name'] . ' → ' . $a['name'];
                }
            }
            foreach ($sec['subsections'] as $sub) {
                foreach ($sub['activities'] as $a) {
                    foreach ($a['refs'] as $ref) {
                        $existingrefs[$ref][] = $sec['name'] . ' → ' . $sub['name'] . ' → ' . $a['name'];
                    }
                    foreach ($a['hashes'] as $h) {
                        $existinghashes[$h][] = $sec['name'] . ' → ' . $sub['name'] . ' → ' . $a['name'];
                    }
                }
            }
        }

        return [
            'course' => [
                'id' => (int)$course->id,
                'fullname' => format_string($course->fullname),
                'shortname' => $course->shortname,
                'format' => $course->format,
                'courseurl' => (new moodle_url('/course/view.php', ['id' => (int)$course->id]))->out(false),
                'backupurl' => (new moodle_url('/backup/backup.php', ['id' => (int)$course->id]))->out(false),
            ],
            'sections' => $sectionsout,
            'existing_refs' => $existingrefs,
            'existing_hashes' => $existinghashes,
        ];
    }

    /**
     * Queue a background deletion job for a single section (Subject) or delegated subsection (Module).
     */
    public static function queue_delete_job(int $courseid, string $targettype, int $targetid, string $targetname = ''): array {
        return self::queue_bulk_delete_job($courseid, [[
            'type' => $targettype,
            'id' => $targetid,
            'name' => $targetname,
        ]]);
    }

    /**
     * Queue a single background deletion job for one or more sections/subsections in a course.
     */
    public static function queue_bulk_delete_job(int $courseid, array $targets): array {
        global $DB, $USER;

        $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname');
        if (!$course) {
            return ['ok' => false, 'error' => 'Corso non trovato.'];
        }

        $active = $DB->get_records_select(
            'local_coursegenerator_jobs',
            "courseid = ? AND actionmode = 'delete' AND status IN ('pending', 'running')",
            [$courseid],
            'id DESC',
            'id',
            0,
            1
        );
        if (!empty($active)) {
            $ajob = reset($active);
            return [
                'ok' => false,
                'error' => "È già presente una rimozione in corso su questo corso (Job #{$ajob->id}). Attendi il completamento e ricarica il corso prima di procedere.",
            ];
        }

        $clean = [];
        $seen = [];
        $totalitems = 0;
        $names = [];
        foreach ($targets as $t) {
            $ttype = (string)($t['type'] ?? '');
            $tid = (int)($t['id'] ?? 0);
            $tname = trim((string)($t['name'] ?? ''));
            if (!in_array($ttype, ['section', 'subsection'], true) || $tid <= 0) {
                continue;
            }
            $key = $ttype . ':' . $tid;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($ttype === 'section') {
                $sec = $DB->get_record('course_sections', ['id' => $tid, 'course' => $courseid]);
                if (!$sec || !empty($sec->component) || (int)$sec->section === 0) {
                    continue;
                }
                if ($tname === '') {
                    $tname = ($sec->name !== null && $sec->name !== '') ? $sec->name : ('Sezione ' . $sec->section);
                }
                $seqids = array_filter(array_map('intval', explode(',', (string)$sec->sequence)));
                $totalitems += max(1, count($seqids));
            } else {
                $cm = $DB->get_record('course_modules', ['id' => $tid, 'course' => $courseid]);
                if (!$cm) {
                    continue;
                }
                $delsec = $DB->get_record('course_sections', ['course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $cm->instance]);
                if ($delsec) {
                    if ($tname === '' && $delsec->name !== null && $delsec->name !== '') {
                        $tname = $delsec->name;
                    }
                    $seqids = array_filter(array_map('intval', explode(',', (string)$delsec->sequence)));
                    $totalitems += max(1, count($seqids));
                } else {
                    $totalitems += 1;
                }
            }
            $clean[] = ['type' => $ttype, 'id' => $tid, 'name' => $tname];
            if ($tname !== '') {
                $names[] = $tname;
            }
        }

        if (empty($clean)) {
            return ['ok' => false, 'error' => 'Nessun elemento valido selezionato per l\'eliminazione.'];
        }

        // Delete subsections before top-level sections so overlapping parent+child selections never clash.
        usort($clean, function($a, $b) {
            if ($a['type'] === $b['type']) {
                return 0;
            }
            return ($a['type'] === 'subsection') ? -1 : 1;
        });

        $now = time();
        $summary = count($clean) === 1
            ? ($names[0] ?? $clean[0]['type'])
            : (count($clean) . ' elementi (' . implode(', ', array_slice($names, 0, 2)) . (count($names) > 2 ? '…' : '') . ')');
        $label = "{$course->fullname} — Elimina: {$summary}";
        $job = (object)[
            'userid' => (int)$USER->id,
            'actionmode' => 'delete',
            'coursename' => \core_text::substr($label, 0, 255),
            'courseid' => $courseid,
            'status' => 'pending',
            'total_items' => max(1, $totalitems),
            'processed_items' => 0,
            'progress_message' => 'In coda per eliminazione in background...',
            'error_message' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $jobid = (int)$DB->insert_record('local_coursegenerator_jobs', $job);

        $task = new \local_coursegenerator\task\generate_course_task();
        $task->set_userid((int)$USER->id);
        $task->set_custom_data([
            'jobid' => $jobid,
            'userid' => (int)$USER->id,
            'actionmode' => 'delete',
            'targetcourseid' => $courseid,
            'targetsjson' => json_encode($clean),
            'targetname' => $summary,
        ]);
        \core\task\manager::queue_adhoc_task($task);

        return ['ok' => true, 'queued' => true, 'jobid' => $jobid, 'courseid' => $courseid, 'targets_count' => count($clean)];
    }

    /**
     * Delete multiple sections/subsections in sequence inside a background task, reporting aggregate progress.
     */
    public static function delete_course_targets_batch(int $courseid, array $targets, ?callable $progresscb = null): array {
        $totaldeleted = 0;
        $errors = [];

        foreach ($targets as $idx => $t) {
            $ttype = (string)($t['type'] ?? '');
            $tid = (int)($t['id'] ?? 0);
            $tname = (string)($t['name'] ?? '');
            if ($tid <= 0) {
                continue;
            }
            $base = $totaldeleted;
            $subcb = function(int $done, string $msg) use ($progresscb, $base, $idx, $targets, $tname): void {
                if ($progresscb !== null) {
                    $prefix = count($targets) > 1 ? ('[' . ($idx + 1) . '/' . count($targets) . ($tname !== '' ? " {$tname}" : '') . '] ') : '';
                    $progresscb($base + $done, $prefix . $msg);
                }
            };
            $res = self::delete_course_target($courseid, $ttype, $tid, $subcb, count($targets) > 1);
            if (!empty($res['ok'])) {
                $totaldeleted += (int)($res['deleted_count'] ?? 0);
            } else if (!empty($res['error'])) {
                $errors[] = $res['error'];
            }
        }

        if ($totaldeleted === 0 && !empty($errors)) {
            return ['ok' => false, 'error' => implode(' | ', $errors)];
        }
        return [
            'ok' => true,
            'deleted_count' => max(1, $totaldeleted),
            'messages' => $errors,
        ];
    }

    /**
     * Delete a top-level section (Subject) or a delegated subsection (Module) from an existing course.
     */
    public static function delete_course_target(
        int $courseid,
        string $targettype,
        int $targetid,
        ?callable $progresscb = null,
        bool $ignoremissing = false
    ): array {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        \core_php_time_limit::raise(0);

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $deletedcount = 0;

        try {
            if ($targettype === 'section') {
                $sec = $DB->get_record('course_sections', ['id' => $targetid, 'course' => $courseid]);
                if (!$sec) {
                    return $ignoremissing
                        ? ['ok' => true, 'deleted_count' => 0]
                        : ['ok' => false, 'error' => 'Sezione non trovata nel corso.'];
                }
                if (!empty($sec->component) || (int)$sec->section === 0) {
                    return ['ok' => false, 'error' => 'Sezione non valida o non eliminabile (la sezione 0 non può essere eliminata).'];
                }
                $seqids = array_values(array_filter(array_map('intval', explode(',', (string)$sec->sequence))));
                if ($progresscb !== null) {
                    $progresscb(0, 'Eliminazione attività nella sezione...');
                }
                foreach ($seqids as $cmid) {
                    \core_courseformat\formatactions::cm($courseid)->delete($cmid);
                    $deletedcount++;
                    if ($progresscb !== null) {
                        $progresscb($deletedcount, "Rimosso elemento {$deletedcount}/" . count($seqids));
                    }
                }
                rebuild_course_cache($courseid, true);
                $modinfo = get_fast_modinfo($course);
                $secinfo = $modinfo->get_section_info_by_id((int)$sec->id);
                if ($secinfo) {
                    $deleted = course_delete_section($course, $secinfo, true, false);
                    if (!$deleted) {
                        return ['ok' => false, 'error' => 'Impossibile eliminare la sezione dal formato del corso.'];
                    }
                }
                rebuild_course_cache($courseid, true);
                $deletedcount = max(1, $deletedcount);
            } else if ($targettype === 'subsection') {
                $cm = $DB->get_record('course_modules', ['id' => $targetid, 'course' => $courseid]);
                if (!$cm) {
                    return $ignoremissing
                        ? ['ok' => true, 'deleted_count' => 0]
                        : ['ok' => false, 'error' => 'Modulo (sottosezione) non trovato nel corso.'];
                }
                $delsec = $DB->get_record('course_sections', ['course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $cm->instance]);
                if ($delsec && !empty($delsec->sequence)) {
                    $seqids = array_values(array_filter(array_map('intval', explode(',', (string)$delsec->sequence))));
                    if ($progresscb !== null) {
                        $progresscb(0, 'Eliminazione attività nel modulo...');
                    }
                    foreach ($seqids as $childcmid) {
                        \core_courseformat\formatactions::cm($courseid)->delete($childcmid);
                        $deletedcount++;
                        if ($progresscb !== null) {
                            $progresscb($deletedcount, "Rimosso elemento {$deletedcount}/" . count($seqids));
                        }
                    }
                }
                \core_courseformat\formatactions::cm($courseid)->delete((int)$cm->id);
                rebuild_course_cache($courseid, true);
                $deletedcount = max(1, $deletedcount);
            } else {
                return ['ok' => false, 'error' => 'Tipo di destinazione non valido.'];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return [
            'ok' => true,
            'deleted_count' => $deletedcount,
        ];
    }

    /**
     * Move a section, delegated subsection, or activity within an existing course using Moodle 5.x formatactions.
     */
    public static function move_course_item(
        int $courseid,
        string $itemtype,
        int $itemid,
        string $targettype,
        int $targetid,
        string $position = 'before'
    ): array {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/course/lib.php');

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $position = ($position === 'after' || $position === 'end') ? $position : 'before';

        try {
            $modinfo = get_fast_modinfo($course);

            if ($itemtype === 'section') {
                if ($targettype !== 'section') {
                    return ['ok' => false, 'error' => 'Una sezione può essere spostata solo tra sezioni.'];
                }
                $src = $modinfo->get_section_info_by_id($itemid);
                $dst = $modinfo->get_section_info_by_id($targetid);
                if (!$src || !$dst || !empty($src->component) || !empty($dst->component) || $src->sectionnum == 0 || $dst->sectionnum == 0) {
                    return ['ok' => false, 'error' => 'Sezioni non valide per lo spostamento.'];
                }
                if ($src->id === $dst->id) {
                    return ['ok' => true, 'structure' => self::get_course_structure($courseid)];
                }
                $targetpos = (int)$dst->sectionnum;
                if ($position === 'after' && $src->sectionnum > $dst->sectionnum) {
                    $targetpos++;
                } else if ($position === 'before' && $src->sectionnum < $dst->sectionnum) {
                    $targetpos--;
                }
                if ($targetpos >= 1 && $targetpos !== (int)$src->sectionnum) {
                    \core_courseformat\formatactions::section($course)->move_at($src, $targetpos);
                    rebuild_course_cache($courseid, true);
                }
                return ['ok' => true, 'structure' => self::get_course_structure($courseid)];
            }

            if ($itemtype === 'subsection' || $itemtype === 'activity') {
                $src = $DB->get_record('course_modules', ['id' => $itemid, 'course' => $courseid]);
                if (!$src) {
                    return ['ok' => false, 'error' => 'Elemento da spostare non trovato.'];
                }
                $srcmodname = $DB->get_field('modules', 'name', ['id' => $src->module]);
                $isissub = ($srcmodname === 'subsection');
                $cmactions = \core_courseformat\formatactions::cm($course);

                if ($targettype === 'section') {
                    $dstsec = $DB->get_record('course_sections', ['id' => $targetid, 'course' => $courseid]);
                    if (!$dstsec) {
                        return ['ok' => false, 'error' => 'Sezione di destinazione non trovata.'];
                    }
                    if ($isissub && !empty($dstsec->component)) {
                        return ['ok' => false, 'error' => 'Non è possibile annidare un modulo dentro un altro modulo.'];
                    }
                    $cmactions->move_end_section((int)$src->id, (int)$dstsec->id);
                    rebuild_course_cache($courseid, true);
                    return ['ok' => true, 'structure' => self::get_course_structure($courseid)];
                }

                $dst = $DB->get_record('course_modules', ['id' => $targetid, 'course' => $courseid]);
                if (!$dst) {
                    return ['ok' => false, 'error' => 'Destinazione non trovata.'];
                }
                if ((int)$src->id === (int)$dst->id) {
                    return ['ok' => true, 'structure' => self::get_course_structure($courseid)];
                }
                $dstsec = $DB->get_record('course_sections', ['id' => $dst->section, 'course' => $courseid]);
                if ($isissub && $dstsec && !empty($dstsec->component)) {
                    return ['ok' => false, 'error' => 'Non è possibile annidare un modulo dentro un altro modulo.'];
                }

                if ($position === 'after' && $dstsec) {
                    $seqids = array_values(array_filter(array_map('intval', explode(',', (string)$dstsec->sequence))));
                    $idx = array_search((int)$dst->id, $seqids, true);
                    if ($idx !== false && isset($seqids[$idx + 1])) {
                        $nextcmid = $seqids[$idx + 1];
                        if ($nextcmid !== (int)$src->id) {
                            $cmactions->move_before((int)$src->id, $nextcmid);
                        }
                    } else {
                        $cmactions->move_end_section((int)$src->id, (int)$dstsec->id);
                    }
                } else {
                    $cmactions->move_before((int)$src->id, (int)$dst->id);
                }
                rebuild_course_cache($courseid, true);
                return ['ok' => true, 'structure' => self::get_course_structure($courseid)];
            }

            return ['ok' => false, 'error' => 'Tipo di elemento non valido.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Quick differential scan: compare an existing course against repository folders (inferred from existing links
     * or explicitly passed) and return only missing/new subjects, modules, and activities pre-mapped to the course.
     */
    public static function diff_course_against_repo(int $courseid, string $repopath, array $explicitpaths = []): array {
        $struct = self::get_course_structure($courseid);
        if (isset($struct['error'])) {
            return $struct;
        }

        $refs = array_keys($struct['existing_refs'] ?? []);
        $hashes = $struct['existing_hashes'] ?? [];
        $sections = $struct['sections'] ?? [];

        // Infer unique subject/year root paths from linked repository references when explicit paths are not supplied.
        $candidatepaths = [];
        foreach ($explicitpaths as $ep) {
            $ep = trim(str_replace('\\', '/', (string)$ep), '/');
            if ($ep !== '') {
                $candidatepaths[$ep] = true;
            }
        }
        if (empty($candidatepaths)) {
            foreach ($refs as $ref) {
                $segs = array_values(array_filter(explode('/', trim($ref, '/')), fn($s) => $s !== ''));
                if (count($segs) < 2) {
                    continue;
                }
                // Walk up until we hit the folder just above a module-like directory (or year directory).
                $chosen = '';
                for ($i = 0; $i < count($segs) - 1; $i++) {
                    if (self::is_module_like_dirname($segs[$i + 1])) {
                        $chosen = implode('/', array_slice($segs, 0, $i + 1));
                        break;
                    }
                    if (self::is_year_dirname($segs[$i])) {
                        $chosen = implode('/', array_slice($segs, 0, $i + 1));
                        break;
                    }
                }
                if ($chosen === '') {
                    $chosen = $segs[0];
                }
                if (self::resolve_safe_path($repopath, $chosen) !== null) {
                    $candidatepaths[$chosen] = true;
                }
            }
        }

        if (empty($candidatepaths)) {
            return [
                'error' => 'Nessun percorso repository collegato trovato nel corso. Seleziona manualmente una o più cartelle dall\'albero qui sotto e poi usa "Deseleziona risorse già presenti".',
            ];
        }

        // Collapse overlapping paths (e.g. if both "afm/eco_azi" and "afm/eco_azi/01" exist, keep parent or unique children).
        $paths = array_keys($candidatepaths);
        sort($paths);
        $deduppaths = [];
        foreach ($paths as $p) {
            $covered = false;
            foreach ($deduppaths as $kept) {
                if (strpos($p, $kept . '/') === 0) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $deduppaths[] = $p;
            }
        }

        $refsmap = $struct['existing_refs'] ?? [];
        $normstr = function(string $s): string {
            $s = mb_strtolower(trim($s), 'UTF-8');
            $s = preg_replace('/\s+/u', ' ', $s);
            return $s;
        };

        $diffsubjects = [];
        $skippedexisting = 0;
        $newactscount = 0;
        $newextracount = 0;

        foreach ($deduppaths as $cpath) {
            $scan = self::inspect_folder($repopath, $cpath, true);
            if (!empty($scan['error'])) {
                continue;
            }
            $scannedsubjects = !empty($scan['subjects']) ? $scan['subjects'] : [[
                'subject_name' => $scan['subject_name'] ?? self::guess_subject_name($cpath),
                'relpath' => $scan['relpath'] ?? $cpath,
                'fingerprint' => $scan['fingerprint'] ?? '',
                'modules' => $scan['modules'] ?? [],
                'extra_groups' => $scan['extra_groups'] ?? [],
                'missing_dispensa' => false,
                'missing_h5p' => false,
                'requires_extra_review' => false,
            ]];

            foreach ($scannedsubjects as $subj) {
                // Match existing top section by normalized title or existing activity ref prefix.
                $subjnorm = $normstr($subj['subject_name']);
                $matchedsec = null;
                foreach ($sections as $sec) {
                    if ((int)$sec['sectionnum'] === 0) {
                        continue;
                    }
                    if ($normstr($sec['name']) === $subjnorm) {
                        $matchedsec = $sec;
                        break;
                    }
                }
                if ($matchedsec === null && !empty($subj['relpath'])) {
                    $pref = trim($subj['relpath'], '/') . '/';
                    foreach ($sections as $sec) {
                        if ((int)$sec['sectionnum'] === 0) {
                            continue;
                        }
                        $foundref = false;
                        foreach ($sec['activities'] as $a) {
                            foreach ($a['refs'] as $r) {
                                if (strpos($r, $pref) === 0) {
                                    $foundref = true;
                                    break 2;
                                }
                            }
                        }
                        if (!$foundref) {
                            foreach ($sec['subsections'] as $sub) {
                                foreach ($sub['activities'] as $a) {
                                    foreach ($a['refs'] as $r) {
                                        if (strpos($r, $pref) === 0) {
                                            $foundref = true;
                                            break 3;
                                        }
                                    }
                                }
                            }
                        }
                        if ($foundref) {
                            $matchedsec = $sec;
                            break;
                        }
                    }
                }

                $newmodules = [];
                foreach (($subj['modules'] ?? []) as $mod) {
                    $modnorm = $normstr($mod['title']);
                    $modnum = (string)($mod['modnum'] ?? '');
                    $modpref = trim(str_replace('\\', '/', (string)($mod['relpath'] ?? '')), '/');
                    if ($modpref !== '') {
                        $modpref .= '/';
                    }
                    $matchedsub = null;
                    if ($matchedsec !== null) {
                        // Prefer exact repository ref prefix match so renamed subsections still match reliably.
                        if ($modpref !== '') {
                            foreach (($matchedsec['subsections'] ?? []) as $sub) {
                                foreach (($sub['activities'] ?? []) as $sa) {
                                    foreach (($sa['refs'] ?? []) as $sr) {
                                        if (strpos($sr, $modpref) === 0) {
                                            $matchedsub = $sub;
                                            break 3;
                                        }
                                    }
                                }
                            }
                        }
                        if ($matchedsub === null) {
                            foreach (($matchedsec['subsections'] ?? []) as $sub) {
                                $subnorm = $normstr($sub['name']);
                                if ($subnorm === $modnorm || ($modnum !== '' && preg_match('/^modulo\s*0*' . preg_quote($modnum, '/') . '\b/i', $subnorm))) {
                                    $matchedsub = $sub;
                                    break;
                                }
                            }
                        }
                    }

                    // Collect content hashes and position indexes scoped to the matched subsection.
                    $scopedhashes = [];
                    $scopeacts = $matchedsub !== null
                        ? ($matchedsub['activities'] ?? [])
                        : ($matchedsec !== null ? ($matchedsec['activities'] ?? []) : []);
                    $subactbyref = [];
                    $sublastidxbydir = [];
                    $subactsordered = $matchedsub !== null ? array_values($matchedsub['activities'] ?? []) : [];
                    foreach ($subactsordered as $sidx => $ea) {
                        foreach (($ea['refs'] ?? []) as $er) {
                            $ernorm = ltrim(str_replace('\\', '/', (string)$er), '/');
                            if ($ernorm !== '') {
                                $subactbyref[$ernorm] = $sidx;
                                $erdir = trim(str_replace('\\', '/', dirname($ernorm)), '/');
                                if ($erdir !== '' && $erdir !== '.') {
                                    $sublastidxbydir[$erdir] = $sidx;
                                }
                            }
                        }
                    }
                    foreach ($scopeacts as $ea) {
                        foreach (($ea['hashes'] ?? []) as $eh) {
                            $scopedhashes[$eh] = true;
                        }
                    }

                    $modactslist = array_values($mod['activities'] ?? []);
                    $actexistsflags = [];
                    $actmatchedidx = [];
                    foreach ($modactslist as $k => $act) {
                        $r = ltrim(str_replace('\\', '/', (string)($act['relpath'] ?? '')), '/');
                        $h = (string)($act['hash'] ?? '');
                        $islinkable = ($act['storage'] ?? '') === 'linked' || in_array($act['type'] ?? '', ['video', 'dispensa', 'slides', 'mappa', 'pdf', 'audio'], true);

                        $exists = false;
                        $matchedidx = -1;
                        if ($islinkable) {
                            // Linked resources: check if the exact repository reference is already linked in the course.
                            $exists = ($r !== '' && isset($refsmap[$r]));
                            if ($exists && isset($subactbyref[$r])) {
                                $matchedidx = $subactbyref[$r];
                            }
                        } else {
                            // Embedded resources (e.g. H5P tests): check if content hash matches existing course items.
                            $exists = ($h !== '' && (isset($scopedhashes[$h]) || isset($hashes[$h])));
                            if ($exists && $matchedsub !== null && $h !== '') {
                                foreach ($subactsordered as $sidx => $ea) {
                                    if (in_array($h, $ea['hashes'] ?? [], true)) {
                                        $matchedidx = $sidx;
                                        break;
                                    }
                                }
                            }
                        }

                        if (!$exists && $matchedsub !== null) {
                            $actnamelow = $normstr($act['name'] ?? '');
                            $actfilelow = $normstr($act['filename'] ?? '');
                            foreach ($subactsordered as $sidx => $ea) {
                                if (!empty($ea['refs'])) {
                                    continue;
                                }
                                if ($actnamelow !== '' && $normstr($ea['name']) === $actnamelow) {
                                    $exists = true;
                                    $matchedidx = $sidx;
                                    break;
                                }
                                foreach ($ea['filenames'] ?? [] as $fn) {
                                    if ($actfilelow !== '' && $normstr($fn) === $actfilelow) {
                                        $exists = true;
                                        $matchedidx = $sidx;
                                        break 2;
                                    }
                                }
                            }
                        }

                        $actexistsflags[$k] = $exists;
                        $actmatchedidx[$k] = $matchedidx;
                    }

                    $missingacts = [];
                    foreach ($modactslist as $k => $act) {
                        if ($actexistsflags[$k]) {
                            $skippedexisting++;
                        } else {
                            $act['enabled'] = true;
                            // Preserve exact per-folder ordering when inserting into an existing subsection.
                            if ($matchedsub !== null && !empty($subactsordered)) {
                                $beforecmid = 0;
                                $adir = trim(str_replace('\\', '/', (string)($act['dir_relpath'] ?? '')), '/');
                                if ($adir === '' && !empty($act['relpath'])) {
                                    $adir = trim(str_replace('\\', '/', dirname((string)$act['relpath'])), '/');
                                }
                                // 1) Prefer inserting immediately after the last existing item (and its trailing embedded H5P test) in the same part folder.
                                if ($adir !== '' && isset($sublastidxbydir[$adir])) {
                                    $afteridx = $sublastidxbydir[$adir] + 1;
                                    while (isset($subactsordered[$afteridx]) && empty($subactsordered[$afteridx]['refs'])) {
                                        $afteridx++;
                                    }
                                    if (isset($subactsordered[$afteridx])) {
                                        $beforecmid = (int)$subactsordered[$afteridx]['cmid'];
                                    }
                                } else {
                                    // 2) Otherwise scan forward for the next repo item that already exists in this subsection.
                                    for ($j = $k + 1; $j < count($modactslist); $j++) {
                                        if ($actmatchedidx[$j] >= 0 && isset($subactsordered[$actmatchedidx[$j]])) {
                                            $beforecmid = (int)$subactsordered[$actmatchedidx[$j]]['cmid'];
                                            break;
                                        }
                                    }
                                }
                                if ($beforecmid > 0) {
                                    $act['position'] = 'before';
                                    $act['before_cmid'] = $beforecmid;
                                } else {
                                    $act['position'] = 'end';
                                    $act['before_cmid'] = 0;
                                }
                            }
                            $missingacts[] = $act;
                            $newactscount++;
                        }
                    }

                    if (!empty($missingacts)) {
                        $modtitle = $matchedsub !== null ? $matchedsub['name'] : $mod['title'];
                        $newmodules[] = [
                            'title' => $modtitle,
                            'relpath' => $mod['relpath'],
                            'modnum' => $mod['modnum'] ?? '',
                            'target_sectionnum' => $matchedsub ? (int)$matchedsub['sectionnum'] : -1,
                            'enabled' => true,
                            'expanded' => true,
                            'activities' => $missingacts,
                        ];
                    }
                }

                // Filter extra_groups to only files not already in the course.
                $sechashes = [];
                if ($matchedsec !== null) {
                    foreach (($matchedsec['activities'] ?? []) as $sa) {
                        foreach (($sa['hashes'] ?? []) as $eh) {
                            $sechashes[$eh] = true;
                        }
                    }
                    foreach (($matchedsec['subsections'] ?? []) as $sub) {
                        foreach (($sub['activities'] ?? []) as $sa) {
                            foreach (($sa['hashes'] ?? []) as $eh) {
                                $sechashes[$eh] = true;
                            }
                        }
                    }
                }
                $newextras = [];
                foreach (($subj['extra_groups'] ?? []) as $eg) {
                    $missingfiles = [];
                    foreach (($eg['files'] ?? []) as $ef) {
                        $r = ltrim(str_replace('\\', '/', (string)($ef['relpath'] ?? '')), '/');
                        $h = (string)($ef['hash'] ?? '');
                        $efexists = ($r !== '' && isset($refsmap[$r])) || ($h !== '' && isset($sechashes[$h]));
                        if ($efexists) {
                            $skippedexisting++;
                        } else {
                            $missingfiles[] = $ef;
                            $newextracount++;
                        }
                    }
                    if (!empty($missingfiles)) {
                        $eg['files'] = $missingfiles;
                        $eg['count'] = count($missingfiles);
                        $newextras[] = $eg;
                    }
                }

                if (!empty($newmodules) || !empty($newextras)) {
                    $subjtitle = $matchedsec !== null ? $matchedsec['name'] : $subj['subject_name'];
                    $diffsubjects[] = [
                        'subject_name' => $subjtitle,
                        'relpath' => $subj['relpath'],
                        'fingerprint' => $subj['fingerprint'] ?? '',
                        'target_sectionnum' => $matchedsec ? (int)$matchedsec['sectionnum'] : -1,
                        'modules' => $newmodules,
                        'extra_groups' => $newextras,
                        'missing_dispensa' => $subj['missing_dispensa'] ?? false,
                        'missing_h5p' => $subj['missing_h5p'] ?? false,
                        'requires_extra_review' => !empty($newextras) && ($subj['requires_extra_review'] ?? false),
                    ];
                }
            }
        }

        $missinginrepo = [];
        $missinginrepototal = 0;
        $seenmissingref = [];
        $isunderdedup = function(string $ref) use ($deduppaths): bool {
            foreach ($deduppaths as $dp) {
                $dpclean = trim($dp, '/');
                if ($dpclean !== '' && strpos($ref, $dpclean . '/') === 0) {
                    return true;
                }
            }
            return false;
        };
        $checkcourseact = function(array $ea, string $secname, string $subname) use (
            $repopath, $isunderdedup, &$missinginrepo, &$missinginrepototal, &$seenmissingref
        ): void {
            foreach (($ea['refs'] ?? []) as $ref) {
                $refclean = ltrim(str_replace('\\', '/', (string)$ref), '/');
                if ($refclean === '' || !$isunderdedup($refclean)) {
                    continue;
                }
                $key = ((int)($ea['cmid'] ?? 0)) . ':' . $refclean;
                if (isset($seenmissingref[$key])) {
                    continue;
                }
                $full = self::resolve_safe_path($repopath, $refclean);
                if ($full === null || !is_file($full)) {
                    $seenmissingref[$key] = true;
                    $missinginrepototal++;
                    if (count($missinginrepo) < 200) {
                        $missinginrepo[] = [
                            'cmid' => (int)($ea['cmid'] ?? 0),
                            'name' => (string)($ea['name'] ?? ''),
                            'modname' => (string)($ea['modname'] ?? ''),
                            'section_name' => $secname,
                            'subsection_name' => $subname,
                            'ref' => $refclean,
                        ];
                    }
                }
            }
        };
        foreach ($sections as $sec) {
            $secname = (string)($sec['name'] ?? '');
            foreach (($sec['activities'] ?? []) as $ea) {
                $checkcourseact($ea, $secname, '');
            }
            foreach (($sec['subsections'] ?? []) as $sub) {
                $subname = (string)($sub['name'] ?? '');
                foreach (($sub['activities'] ?? []) as $ea) {
                    $checkcourseact($ea, $secname, $subname);
                }
            }
        }

        return [
            'ok' => true,
            'scanned_paths' => $deduppaths,
            'subjects' => $diffsubjects,
            'new_activities_count' => $newactscount,
            'new_extra_files_count' => $newextracount,
            'skipped_existing_count' => $skippedexisting,
            'missing_in_repo_count' => $missinginrepototal,
            'missing_in_repo' => $missinginrepo,
        ];
    }

    /**
     * Queue a background course creation or update job using Moodle adhoc_task.
     */
    public static function queue_generation_job(
        string $actionmode,
        string $coursename,
        string $shortname,
        int $categoryid,
        string $courseformat,
        array $subjectsplan,
        string $repopath,
        int $targetcourseid = 0
    ): int {
        global $DB, $USER;

        $totalitems = 0;
        foreach ($subjectsplan as $subj) {
            foreach (($subj['root_activities'] ?? []) as $ract) {
                if (!empty($ract['enabled'])) {
                    $totalitems++;
                }
            }
            foreach (($subj['modules'] ?? []) as $mod) {
                if (empty($mod['enabled'])) {
                    continue;
                }
                foreach (($mod['activities'] ?? []) as $act) {
                    if (!empty($act['enabled'])) {
                        $totalitems++;
                    }
                }
            }
        }

        $now = time();
        $job = (object)[
            'userid' => (int)$USER->id,
            'actionmode' => $actionmode === 'update' ? 'update' : 'create',
            'coursename' => \core_text::substr($coursename, 0, 255),
            'courseid' => $actionmode === 'update' && $targetcourseid > 0 ? $targetcourseid : null,
            'status' => 'pending',
            'total_items' => $totalitems,
            'processed_items' => 0,
            'progress_message' => 'In coda per esecuzione in background...',
            'error_message' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $jobid = (int)$DB->insert_record('local_coursegenerator_jobs', $job);

        $task = new \local_coursegenerator\task\generate_course_task();
        $task->set_userid((int)$USER->id);
        $task->set_custom_data([
            'jobid' => $jobid,
            'userid' => (int)$USER->id,
            'actionmode' => $job->actionmode,
            'targetcourseid' => $targetcourseid,
            'coursename' => $coursename,
            'shortname' => $shortname,
            'categoryid' => $categoryid,
            'courseformat' => $courseformat,
            'planjson' => json_encode($subjectsplan),
            'repopath' => $repopath,
        ]);
        \core\task\manager::queue_adhoc_task($task);

        return $jobid;
    }

    /**
     * Get a single generation job record.
     */
    public static function get_job(int $jobid): ?stdClass {
        global $DB;
        $rec = $DB->get_record('local_coursegenerator_jobs', ['id' => $jobid]);
        return $rec ?: null;
    }

    /**
     * Get recent generation jobs.
     */
    public static function get_recent_jobs(int $limit = 10): array {
        global $DB;
        return $DB->get_records('local_coursegenerator_jobs', null, 'id DESC', '*', 0, $limit);
    }

    /**
     * Create a complete Moodle course from the edited plan.
     */
    public static function create_course_from_plan(
        string $coursename,
        string $shortname,
        int $categoryid,
        string $courseformat,
        array $subjectsplan,
        string $repopath,
        ?callable $progresscb = null
    ): array {
        global $DB, $CFG, $PAGE;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $result = [
            'success' => false,
            'courseid' => null,
            'files_processed' => 0,
            'modules_created' => 0,
            'messages' => [],
        ];

        try {
            if (empty($categoryid) || !$DB->record_exists('course_categories', ['id' => $categoryid])) {
                $cat = $DB->get_record('course_categories', ['parent' => 0], '*', IGNORE_MULTIPLE);
                $categoryid = $cat ? (int)$cat->id : 1;
            }

            if ($shortname === '') {
                $base = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(str_replace(' ', '_', $coursename)));
                $shortname = substr(($base !== '' ? $base : 'corso') . '_' . date('Ymd_His'), 0, 100);
            } else {
                $orig = $shortname;
                $i = 1;
                while ($DB->record_exists('course', ['shortname' => $shortname])) {
                    $shortname = substr($orig, 0, 90) . '_' . $i;
                    $i++;
                }
            }

            $formats = core_component::get_plugin_list('format');
            if (!isset($formats[$courseformat])) {
                $courseformat = isset($formats['topics']) ? 'topics' : array_key_first($formats);
            }

            if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
                $PAGE->set_context(context_system::instance());
            }

            $coursedisplay = defined('COURSE_DISPLAY_MULTIPAGE') ? COURSE_DISPLAY_MULTIPAGE : 1;
            $courseconfig = get_config('moodlecourse');
            $course = new stdClass();
            $course->fullname = $coursename;
            $course->shortname = $shortname;
            $course->category = $categoryid;
            $course->visible = 1;
            $course->format = $courseformat;
            $course->numsections = 0;
            $course->coursedisplay = $coursedisplay;
            $course->hiddensections = 1;
            if ($courseformat === 'focusjourney') {
                $course->heroenabled = 1;
                $course->showinstructor = 1;
                $course->showactivitypanel = 1;
                $course->defaultview = 'journey';
                $course->collapsecompleted = 0;
            }
            $course->newsitems = $courseconfig->newsitems ?? 5;
            $course->showgrades = 1;
            $course->enablecompletion = 1;
            $course->showcompletionconditions = 1;
            $course->showactivitydates = 1;
            $course->startdate = time();
            $course->enddate = time() + YEARSECS;

            $course = create_course($course);
            $courseid = (int)$course->id;
            $result['courseid'] = $courseid;

            // Force 1 section per page for formats supporting coursedisplay (topics, weeks, focusjourney, etc.).
            $formatobj = course_get_format($courseid);
            $supportedopts = $formatobj->course_format_options();
            $formatoptions = [];
            if (isset($supportedopts['coursedisplay'])) {
                $formatoptions['coursedisplay'] = $coursedisplay;
            }
            if (isset($supportedopts['hiddensections'])) {
                $formatoptions['hiddensections'] = 1;
            }
            if ($courseformat === 'focusjourney') {
                $formatoptions['heroenabled'] = 1;
                $formatoptions['showinstructor'] = 1;
                $formatoptions['showactivitypanel'] = 1;
                $formatoptions['defaultview'] = 'journey';
                $formatoptions['collapsecompleted'] = 0;
            }
            if (!empty($formatoptions)) {
                $formatobj->update_course_format_options($formatoptions);
            }

            if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
                $PAGE->set_context(context_course::instance($courseid));
            }

            $courserecord = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
            self::append_subjects_to_course($courserecord, $subjectsplan, $repopath, $result, $progresscb, true);

            rebuild_course_cache($courseid, true);
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['success'] = false;
            $result['messages'][] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Update an existing Moodle course by adding new subjects (sections), modules (subsections), or activities.
     * Existing sections and activities are never deleted or overwritten.
     */
    public static function update_course_from_plan(
        int $courseid,
        array $subjectsplan,
        string $repopath,
        ?callable $progresscb = null
    ): array {
        global $DB, $CFG, $PAGE;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $result = [
            'success' => false,
            'courseid' => $courseid,
            'files_processed' => 0,
            'modules_created' => 0,
            'messages' => [],
        ];

        try {
            $courserecord = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

            if (defined('CLI_SCRIPT') && CLI_SCRIPT) {
                $PAGE->set_context(context_course::instance($courseid));
            }

            self::append_subjects_to_course($courserecord, $subjectsplan, $repopath, $result, $progresscb, false);

            rebuild_course_cache($courseid, true);
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['success'] = false;
            $result['messages'][] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Resolve $beforemod cmid for placing an item at 'start', 'before' a given cmid, or 'end' (null).
     */
    private static function resolve_beforemod(
        int $courseid,
        int $sectionnum,
        string $position,
        int $beforecmid,
        array &$startanchors
    ): ?int {
        global $DB;

        if ($position === 'before' && $beforecmid > 0) {
            $sec = $DB->get_record('course_sections', ['course' => $courseid, 'section' => $sectionnum], 'id, sequence');
            if ($sec && !empty($sec->sequence)) {
                $seqids = array_map('intval', explode(',', trim($sec->sequence)));
                if (in_array($beforecmid, $seqids, true)) {
                    return $beforecmid;
                }
            }
            return null;
        }

        if ($position === 'start') {
            if (!array_key_exists($sectionnum, $startanchors)) {
                $sec = $DB->get_record('course_sections', ['course' => $courseid, 'section' => $sectionnum], 'id, sequence');
                $first = null;
                if ($sec && !empty($sec->sequence)) {
                    $seqids = array_values(array_filter(array_map('intval', explode(',', trim($sec->sequence)))));
                    if (!empty($seqids)) {
                        $first = $seqids[0];
                    }
                }
                $startanchors[$sectionnum] = $first;
            }
            return $startanchors[$sectionnum];
        }

        return null;
    }

    /**
     * Shared helper to append subjects/modules/activities to a new or existing course.
     */
    private static function append_subjects_to_course(
        stdClass $courserecord,
        array $subjectsplan,
        string $repopath,
        array &$result,
        ?callable $progresscb,
        bool $isnewcourse
    ): void {
        global $DB;

        $courseid = (int)$courserecord->id;
        $repoid = self::find_repository_id($repopath);

        $modrecords = $DB->get_records('modules', ['visible' => 1], '', 'name, id');
        $modids = [];
        foreach ($modrecords as $mr) {
            $modids[$mr->name] = (int)$mr->id;
        }
        $subsectioninstalled = !empty($modids['subsection']);
        $startanchors = [];

        $nextsecnum = 1;
        if (!$isnewcourse) {
            $maxtop = (int)$DB->get_field_sql(
                'SELECT COALESCE(MAX(section), 0) FROM {course_sections} WHERE course = ? AND component IS NULL',
                [$courseid]
            );
            $nextsecnum = $maxtop + 1;
        }

        foreach ($subjectsplan as $subj) {
            $subjtitle = trim((string)($subj['title'] ?? ''));
            $modules = $subj['modules'] ?? [];
            $rootacts = array_values(array_filter(($subj['root_activities'] ?? []), fn($a) => !empty($a['enabled'])));
            if ($subjtitle === '' || (empty($modules) && empty($rootacts))) {
                continue;
            }

            $enabledmodules = array_filter($modules, function($m) {
                if (empty($m['enabled'])) {
                    return false;
                }
                foreach (($m['activities'] ?? []) as $act) {
                    if (!empty($act['enabled'])) {
                        return true;
                    }
                }
                return false;
            });
            if (empty($enabledmodules) && empty($rootacts)) {
                continue;
            }

            // Target top-level section: existing sectionnum, or lazy-created new section when actually needed.
            $targettopsecnum = -1;
            $existingsecnum = isset($subj['target_sectionnum']) ? (int)$subj['target_sectionnum'] : -1;
            $targetposition = isset($subj['target_position']) ? (int)$subj['target_position'] : 0;
            if (!$isnewcourse && $existingsecnum >= 0) {
                $existingsec = $DB->get_record('course_sections', [
                    'course' => $courseid,
                    'section' => $existingsecnum,
                ]);
                if ($existingsec && empty($existingsec->component)) {
                    $targettopsecnum = (int)$existingsec->section;
                }
            }

            $ensuretopsection = function() use ($DB, $courseid, $subjtitle, $targetposition, &$targettopsecnum, &$nextsecnum): int {
                if ($targettopsecnum >= 0) {
                    return $targettopsecnum;
                }
                $createpos = ($targetposition > 0) ? $targetposition : $nextsecnum;
                $subjsection = course_create_section($courseid, $createpos);
                $DB->set_field('course_sections', 'name', $subjtitle, ['id' => $subjsection->id]);
                $targettopsecnum = (int)$subjsection->section;
                $nextsecnum = max($nextsecnum + 1, $targettopsecnum + 1);
                return $targettopsecnum;
            };

            if ($isnewcourse) {
                $ensuretopsection();
            }

            // Insert root-level subject activities directly inside the subject section (outside module subsections).
            foreach ($rootacts as $ract) {
                $rsec = $ensuretopsection();
                $rname = trim((string)($ract['name'] ?? 'Risorsa'));
                $rtype = (string)($ract['type'] ?? 'pdf');
                $rmodtype = (string)($ract['modtype'] ?? '');
                $rstorage = (string)($ract['storage'] ?? '');
                $rrelpath = (string)($ract['relpath'] ?? '');
                $rfilename = (string)($ract['filename'] ?? basename($rrelpath));
                $rfullpath = self::resolve_safe_path($repopath, $rrelpath);
                if ($rfullpath === null || !is_file($rfullpath)) {
                    $result['messages'][] = "File non trovato: {$rrelpath}";
                    continue;
                }
                if ($rmodtype === '') {
                    $rmodtype = ($rtype === 'video' || $rtype === 'audio' || $rtype === 'image')
                        ? 'label'
                        : ($rtype === 'h5p' && !empty($modids['h5pactivity']) ? 'h5pactivity' : 'resource');
                }
                if ($rstorage === '') {
                    $rstorage = in_array($rmodtype, ['h5pactivity', 'scorm', 'imscp', 'page'], true) ? 'embedded' : 'linked';
                }
                if (empty($modids[$rmodtype])) {
                    $rmodtype = !empty($modids['resource']) ? 'resource' : 'label';
                }
                self::create_activity_by_type(
                    $courserecord,
                    $rsec,
                    $modids[$rmodtype],
                    $rmodtype,
                    $rname,
                    $rfilename,
                    $rrelpath,
                    $rfullpath,
                    $repoid,
                    ($rstorage === 'linked'),
                    $result,
                    null
                );
                $result['files_processed']++;
                if ($progresscb !== null) {
                    $progresscb($result['files_processed'], "{$subjtitle} → {$rname}");
                }
            }

            foreach ($enabledmodules as $mod) {
                $modtitle = trim((string)($mod['title'] ?? 'Modulo'));
                $modposition = (string)($mod['position'] ?? 'end');
                $modbeforecmid = isset($mod['before_cmid']) ? (int)$mod['before_cmid'] : 0;
                $existingmodsecnum = isset($mod['target_sectionnum']) ? (int)$mod['target_sectionnum'] : -1;

                // Determine if all activities in this module have explicit per-activity overrides.
                $enabledacts = array_values(array_filter(($mod['activities'] ?? []), fn($a) => !empty($a['enabled'])));
                $allactsoverridden = !$isnewcourse && !empty($enabledacts);
                foreach ($enabledacts as $ea) {
                    if (!isset($ea['target_sectionnum']) || (int)$ea['target_sectionnum'] < 0) {
                        $allactsoverridden = false;
                        break;
                    }
                }

                $targetmodsecnum = $targettopsecnum;
                if (!$isnewcourse && $existingmodsecnum >= 0) {
                    $existingmodsec = $DB->get_record('course_sections', [
                        'course' => $courseid,
                        'section' => $existingmodsecnum,
                    ]);
                    if ($existingmodsec) {
                        $targetmodsecnum = (int)$existingmodsec->section;
                    }
                } else if ($existingmodsecnum === -2) {
                    $targetmodsecnum = $ensuretopsection();
                } else if (!$allactsoverridden && $subsectioninstalled && !empty($modids['subsection'])) {
                    $parentsecnum = $ensuretopsection();
                    $subinfo = new stdClass();
                    $subinfo->modulename = 'subsection';
                    $subinfo->module = $modids['subsection'];
                    $subinfo->section = $parentsecnum;
                    $subinfo->visible = 1;
                    $subinfo->name = $modtitle;
                    $subinfo->beforemod = self::resolve_beforemod($courseid, $parentsecnum, $modposition, $modbeforecmid, $startanchors);

                    $createdsub = add_moduleinfo($subinfo, $courserecord);
                    $delegatedsec = $DB->get_record('course_sections', [
                        'component' => 'mod_subsection',
                        'itemid' => $createdsub->instance,
                    ]);
                    if ($delegatedsec) {
                        $targetmodsecnum = (int)$delegatedsec->section;
                    }
                    $result['modules_created']++;
                } else if (!$allactsoverridden) {
                    $targetmodsecnum = $ensuretopsection();
                }

                if ($progresscb !== null) {
                    $progresscb($result['files_processed'], "{$subjtitle} → {$modtitle}");
                }

                foreach ($enabledacts as $act) {
                    $actname = trim((string)($act['name'] ?? 'Attività'));
                    $acttype = (string)($act['type'] ?? 'pdf');
                    $modtype = (string)($act['modtype'] ?? '');
                    $storage = (string)($act['storage'] ?? '');
                    $relpath = (string)($act['relpath'] ?? '');
                    $filename = (string)($act['filename'] ?? basename($relpath));

                    $acttargetsec = $targetmodsecnum;
                    $actoverride = isset($act['target_sectionnum']) ? (int)$act['target_sectionnum'] : -3;
                    if (!$isnewcourse && $actoverride >= 0) {
                        $oversec = $DB->get_record('course_sections', [
                            'course' => $courseid,
                            'section' => $actoverride,
                        ]);
                        if ($oversec) {
                            $acttargetsec = (int)$oversec->section;
                        }
                    }

                    $actpos = (string)($act['position'] ?? '');
                    $actbeforecmid = isset($act['before_cmid']) ? (int)$act['before_cmid'] : 0;
                    if ($actpos === '' && $actoverride < 0 && $existingmodsecnum >= 0) {
                        $actpos = $modposition;
                        $actbeforecmid = $modbeforecmid;
                    }
                    $beforemod = self::resolve_beforemod($courseid, $acttargetsec, $actpos, $actbeforecmid, $startanchors);

                    $fullpath = self::resolve_safe_path($repopath, $relpath);
                    if ($fullpath === null || !is_file($fullpath)) {
                        $result['messages'][] = "File non trovato: {$relpath}";
                        continue;
                    }

                    if ($modtype === '') {
                        if ($acttype === 'video' || $acttype === 'audio' || $acttype === 'image') {
                            $modtype = 'label';
                        } else if ($acttype === 'h5p') {
                            $modtype = !empty($modids['h5pactivity']) ? 'h5pactivity' : 'resource';
                        } else {
                            $modtype = 'resource';
                        }
                    }
                    if ($storage === '') {
                        $storage = in_array($modtype, ['h5pactivity', 'scorm', 'imscp', 'page'], true) ? 'embedded' : 'linked';
                    }

                    if (empty($modids[$modtype])) {
                        $modtype = !empty($modids['resource']) ? 'resource' : 'label';
                    }

                    $preferlink = ($storage === 'linked');

                    self::create_activity_by_type(
                        $courserecord,
                        $acttargetsec,
                        $modids[$modtype],
                        $modtype,
                        $actname,
                        $filename,
                        $relpath,
                        $fullpath,
                        $repoid,
                        $preferlink,
                        $result,
                        $beforemod
                    );
                    $result['files_processed']++;

                    if ($progresscb !== null) {
                        $progresscb($result['files_processed'], "{$subjtitle} → {$modtitle} → {$actname}");
                    }
                }
            }
        }
    }

    /**
     * Dispatch creation of a Moodle course module by type (`label`, `resource`, `page`, `folder`, `h5pactivity`, `pdfannotator`, `scorm`, `imscp`).
     */
    private static function create_activity_by_type(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $modtype,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink,
        array &$result,
        ?int $beforemod = null
    ): void {
        switch ($modtype) {
            case 'label':
                self::create_media_label($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;

            case 'h5pactivity':
                self::create_h5p_activity($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;

            case 'page':
                self::create_page_activity($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;

            case 'url':
                self::create_map_url_activity($course, $sectionnum, $moduleid, $name, $relpath, $beforemod);
                break;

            case 'folder':
                self::create_folder_activity($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;

            case 'pdfannotator':
                self::create_pdfannotator_activity($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;

            case 'scorm':
                self::create_scorm_activity($course, $sectionnum, $moduleid, $name, $filename, $fullpath, $beforemod);
                break;

            case 'imscp':
                self::create_imscp_activity($course, $sectionnum, $moduleid, $name, $filename, $fullpath, $beforemod);
                break;

            case 'resource':
            default:
                self::create_pdf_resource($course, $sectionnum, $moduleid, $name, $filename, $relpath, $fullpath, $repoid, $preferlink, $beforemod);
                break;
        }
    }

    /**
     * Prepare a draft file either by repository reference (linked) or by copying from disk.
     */
    private static function prepare_draft_file(string $filename, string $relpath, string $fullpath, ?int $repoid, bool $preferlink): int {
        global $USER;

        $draftitemid = file_get_unused_draft_itemid();
        $usercontext = context_user::instance($USER->id);
        $fs = get_file_storage();

        $filerecord = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => '/',
            'filename'  => $filename,
        ];

        if ($preferlink && $repoid !== null) {
            $fs->create_file_from_reference($filerecord, $repoid, ltrim($relpath, '/'));
        } else {
            $fs->create_file_from_pathname($filerecord, $fullpath);
        }

        return $draftitemid;
    }

    /**
     * Create a mod_label containing HTML5 video, audio, image, or text link.
     */
    private static function create_media_label(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = true,
        ?int $beforemod = null
    ): void {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);
        $encoded = rawurlencode($filename);

        if (in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], true)) {
            $html = '<p><video title="' . s($name) . '" controls="controls" width="1280" height="720">'
                  . '<source src="@@PLUGINFILE@@/' . $encoded . '"></video></p>';
        } else if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) {
            $html = '<p><strong>' . s($name) . '</strong></p><p><audio controls="controls">'
                  . '<source src="@@PLUGINFILE@@/' . $encoded . '"></audio></p>';
        } else if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
            $html = '<p><img src="@@PLUGINFILE@@/' . $encoded . '" alt="' . s($name) . '" class="img-fluid"></p>';
        } else {
            $html = '<p><a href="@@PLUGINFILE@@/' . $encoded . '">' . s($name) . '</a></p>';
        }

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'label';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->introeditor = [
            'text' => $html,
            'format' => FORMAT_HTML,
            'itemid' => $draftitemid,
        ];

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_resource (PDF/file) linked or embedded.
     */
    private static function create_pdf_resource(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = true,
        ?int $beforemod = null
    ): void {
        $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'resource';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->display = RESOURCELIB_DISPLAY_EMBED;
        $moduleinfo->printintro = 1;
        $moduleinfo->showtype = 1;
        $moduleinfo->files = $draftitemid;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_url pointing to the interactive SVG map viewer (preserves data-anchor, dispensa link & RAG lookup).
     */
    private static function create_map_url_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $relpath,
        ?int $beforemod = null
    ): void {
        $viewerurl = new moodle_url('/local/coursegenerator/mapview.php', [
            'courseid' => (int)$course->id,
            'ref' => ltrim(str_replace('\\', '/', $relpath), '/'),
        ]);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'url';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->externalurl = $viewerurl->out(false);
        $moduleinfo->display = RESOURCELIB_DISPLAY_OPEN;
        $moduleinfo->printintro = 0;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_page containing embedded media/text or file embed.
     */
    private static function create_page_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = true,
        ?int $beforemod = null
    ): void {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $draftitemid = 0;

        if (in_array($ext, ['html', 'htm'], true)) {
            $content = (string)@file_get_contents($fullpath);
        } else if (in_array($ext, ['txt', 'md'], true)) {
            $raw = (string)@file_get_contents($fullpath);
            $content = '<pre>' . s($raw) . '</pre>';
        } else {
            $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);
            $encoded = rawurlencode($filename);
            if (in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], true)) {
                $content = '<p><video controls="controls" width="1280" height="720"><source src="@@PLUGINFILE@@/' . $encoded . '"></video></p>';
            } else if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true)) {
                $content = '<p><audio controls="controls"><source src="@@PLUGINFILE@@/' . $encoded . '"></audio></p>';
            } else if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) {
                $content = '<p><img src="@@PLUGINFILE@@/' . $encoded . '" alt="' . s($name) . '" class="img-fluid"></p>';
            } else {
                $content = '<p><a href="@@PLUGINFILE@@/' . $encoded . '" target="_blank">' . s($name) . '</a></p>';
            }
        }

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'page';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->content = $content;
        $moduleinfo->contentformat = FORMAT_HTML;
        $moduleinfo->display = RESOURCELIB_DISPLAY_OPEN;
        $moduleinfo->printintro = 0;
        $moduleinfo->printlastmodified = 0;

        $created = add_moduleinfo($moduleinfo, $course);
        if ($draftitemid > 0 && !empty($created->coursemodule)) {
            $cmcontext = context_module::instance($created->coursemodule);
            file_save_draft_area_files($draftitemid, $cmcontext->id, 'mod_page', 'content', 0);
        }
    }

    /**
     * Create a mod_folder activity containing the selected file.
     */
    private static function create_folder_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = true,
        ?int $beforemod = null
    ): void {
        $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'folder';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->display = 0;
        $moduleinfo->showexpanded = 1;
        $moduleinfo->showdownloadfolder = 1;
        $moduleinfo->forcedownload = 1;
        $moduleinfo->files = $draftitemid;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_pdfannotator activity.
     */
    private static function create_pdfannotator_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = false,
        ?int $beforemod = null
    ): void {
        $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'pdfannotator';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->usevotes = 1;
        $moduleinfo->useprint = 0;
        $moduleinfo->useprintcomments = 0;
        $moduleinfo->printintro = 1;
        $moduleinfo->files = $draftitemid;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_scorm activity from an embedded ZIP package.
     */
    private static function create_scorm_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $fullpath,
        ?int $beforemod = null
    ): void {
        $draftitemid = self::prepare_draft_file($filename, '', $fullpath, null, false);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'scorm';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->scormtype = 'local';
        $moduleinfo->packagefile = $draftitemid;
        $moduleinfo->reference = '';
        $moduleinfo->version = 'SCORM_1.2';
        $moduleinfo->md5hash = '';
        $moduleinfo->options = '';
        $moduleinfo->width = 100;
        $moduleinfo->height = 600;
        $moduleinfo->maxgrade = 100;
        $moduleinfo->grademethod = 1;
        $moduleinfo->whatgrade = 0;
        $moduleinfo->maxattempt = 0;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_imscp activity from an embedded ZIP package.
     */
    private static function create_imscp_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $fullpath,
        ?int $beforemod = null
    ): void {
        $draftitemid = self::prepare_draft_file($filename, '', $fullpath, null, false);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'imscp';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->keepold = -1;
        $moduleinfo->package = $draftitemid;

        add_moduleinfo($moduleinfo, $course);
    }

    /**
     * Create a mod_h5pactivity with 70% passing grade (embedded by default, linkable if requested).
     */
    private static function create_h5p_activity(
        stdClass $course,
        int $sectionnum,
        int $moduleid,
        string $name,
        string $filename,
        string $relpath,
        string $fullpath,
        ?int $repoid,
        bool $preferlink = false,
        ?int $beforemod = null
    ): void {
        global $DB;

        $draftitemid = self::prepare_draft_file($filename, $relpath, $fullpath, $repoid, $preferlink);

        $moduleinfo = new stdClass();
        $moduleinfo->modulename = 'h5pactivity';
        $moduleinfo->module = $moduleid;
        $moduleinfo->section = $sectionnum;
        $moduleinfo->beforemod = $beforemod;
        $moduleinfo->visible = 1;
        $moduleinfo->name = $name;
        $moduleinfo->intro = '';
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->packagefile = $draftitemid;
        $moduleinfo->displayoptions = 15;
        $moduleinfo->enabletracking = 1;
        $moduleinfo->grademethod = 1;
        $moduleinfo->reviewmode = 1;
        $moduleinfo->grade = 100;
        $moduleinfo->gradepass = 70;
        $moduleinfo->completion = COMPLETION_TRACKING_AUTOMATIC;
        $moduleinfo->completionusegrade = 1;
        $moduleinfo->completionpassgrade = 1;

        $created = add_moduleinfo($moduleinfo, $course);

        if (!empty($created->instance)) {
            $DB->set_field('grade_items', 'gradepass', 70, [
                'courseid' => $course->id,
                'itemmodule' => 'h5pactivity',
                'iteminstance' => $created->instance,
            ]);
        }
    }

    /**
     * Check whether Moodle core_ai has an enabled, configured generate_text provider.
     */
    public static function has_core_ai_text_provider(): bool {
        try {
            if (!class_exists('\\core_ai\\manager') || !class_exists('\\core_ai\\aiactions\\generate_text')) {
                return false;
            }
            $aimanager = \core\di::get(\core_ai\manager::class);
            $providers = $aimanager->get_providers_for_actions([\core_ai\aiactions\generate_text::class], true);
            return !empty($providers[\core_ai\aiactions\generate_text::class]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Return true if an LLM provider is explicitly enabled in plugin settings (not empty or 'none').
     */
    public static function is_llm_enabled(): bool {
        $provider = trim((string)get_config('local_coursegenerator', 'llm_provider'));
        return $provider !== '' && $provider !== 'none';
    }

    /**
     * Return true if LLM title generation is enabled and has at least one configured backend.
     */
    public static function is_llm_configured(): bool {
        if (!self::is_llm_enabled()) {
            return false;
        }
        $provider = trim((string)get_config('local_coursegenerator', 'llm_provider'));
        $apikey = trim((string)get_config('local_coursegenerator', 'llm_apikey'));
        $endpoint = trim((string)get_config('local_coursegenerator', 'llm_endpoint'));
        if ($provider === 'core_ai') {
            return self::has_core_ai_text_provider();
        }
        if ($apikey !== '' || ($endpoint !== '' && in_array($provider, ['openai', 'openai_compat'], true))) {
            return true;
        }
        if ($provider === 'auto') {
            return self::has_core_ai_text_provider();
        }
        return false;
    }

    /**
     * Decode an ASCII85-encoded PDF stream.
     */
    private static function decode_ascii85(string $in): string {
        $in = preg_replace('/\s+/', '', $in);
        if (substr($in, -2) === '~>') {
            $in = substr($in, 0, -2);
        }
        $out = '';
        $len = strlen($in);
        $i = 0;
        while ($i < $len) {
            if ($in[$i] === 'z') {
                $out .= "\0\0\0\0";
                $i++;
                continue;
            }
            $chunk = substr($in, $i, 5);
            $clen = strlen($chunk);
            if ($clen === 0) {
                break;
            }
            $pad = 5 - $clen;
            $chunk .= str_repeat('u', $pad);
            $val = 0;
            for ($j = 0; $j < 5; $j++) {
                $val = $val * 85 + (ord($chunk[$j]) - 33);
            }
            $bytes = pack('N', $val);
            $out .= ($pad > 0) ? substr($bytes, 0, 4 - $pad) : $bytes;
            $i += $clen;
        }
        return $out;
    }

    /**
     * Parse a ToUnicode CMap stream into glyph-hex => UTF-8 map.
     */
    private static function parse_pdf_cmap(string $d): array {
        $cmap = [];
        if (preg_match_all('~beginbfchar\s*(.*?)\s*endbfchar~s', $d, $secs)) {
            foreach ($secs[1] as $sec) {
                if (preg_match_all('~<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>~', $sec, $ps, PREG_SET_ORDER)) {
                    foreach ($ps as $q) {
                        $bin = @hex2bin($q[2]);
                        if ($bin !== false) {
                            $cmap[strtolower($q[1])] = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                        }
                    }
                }
            }
        }
        if (preg_match_all('~beginbfrange\s*(.*?)\s*endbfrange~s', $d, $secs)) {
            foreach ($secs[1] as $sec) {
                if (preg_match_all('~<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*(?:<([0-9a-fA-F]+)>|\[(.*?)\])~s', $sec, $ps, PREG_SET_ORDER)) {
                    foreach ($ps as $q) {
                        $s = hexdec($q[1]);
                        $e = hexdec($q[2]);
                        $w = strlen($q[1]);
                        if (!empty($q[3])) {
                            $u = hexdec($q[3]);
                            for ($c = $s; $c <= $e && ($c - $s) < 512; $c++) {
                                $k = str_pad(dechex($c), $w, '0', STR_PAD_LEFT);
                                $cmap[$k] = mb_chr($u + ($c - $s), 'UTF-8');
                            }
                        } else if (!empty($q[4])) {
                            if (preg_match_all('~<([0-9a-fA-F]+)>~', $q[4], $arr)) {
                                foreach ($arr[1] as $idx => $uh) {
                                    $c = $s + $idx;
                                    if ($c > $e) {
                                        break;
                                    }
                                    $bin = @hex2bin($uh);
                                    if ($bin !== false) {
                                        $k = str_pad(dechex($c), $w, '0', STR_PAD_LEFT);
                                        $cmap[$k] = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        return $cmap;
    }

    /**
     * Decode a PDF literal string (handles octal escapes and Windows-1252 fallback).
     */
    private static function decode_pdf_literal(string $str): string {
        $out = '';
        $len = strlen($str);
        $bs = chr(92);
        for ($i = 0; $i < $len; $i++) {
            $ch = $str[$i];
            if ($ch === $bs && $i + 1 < $len) {
                $next = $str[$i + 1];
                if ($next >= '0' && $next <= '7') {
                    $oct = $next;
                    if ($i + 2 < $len && $str[$i + 2] >= '0' && $str[$i + 2] <= '7') {
                        $oct .= $str[$i + 2];
                        if ($i + 3 < $len && $str[$i + 3] >= '0' && $str[$i + 3] <= '7') {
                            $oct .= $str[$i + 3];
                            $i += 3;
                        } else {
                            $i += 2;
                        }
                    } else {
                        $i += 1;
                    }
                    $out .= chr(octdec($oct));
                    continue;
                }
                $map = [
                    'n' => "\n", 'r' => "\r", 't' => "\t",
                    'b' => "\x08", 'f' => "\x0c",
                    '(' => '(', ')' => ')', $bs => $bs,
                ];
                if (isset($map[$next])) {
                    $out .= $map[$next];
                    $i++;
                    continue;
                }
                if ($next === "\r" || $next === "\n") {
                    $i++;
                    continue;
                }
            }
            $out .= $ch;
        }
        if (!mb_check_encoding($out, 'UTF-8')) {
            $out = @mb_convert_encoding($out, 'UTF-8', 'Windows-1252');
        }
        return $out;
    }

    /**
     * Decode a PDF hex string using the font's ToUnicode CMap.
     */
    private static function decode_pdf_hex(string $h, array $cmap): string {
        $out = '';
        $len = strlen($h);
        if ($len >= 4 && $len % 4 === 0 && !empty($cmap)) {
            for ($k = 0; $k < $len; $k += 4) {
                $c = strtolower(substr($h, $k, 4));
                if (isset($cmap[$c])) {
                    $out .= $cmap[$c];
                }
            }
        } else if ($len % 2 === 0) {
            for ($k = 0; $k < $len; $k += 2) {
                $c = strtolower(substr($h, $k, 2));
                if (isset($cmap[$c])) {
                    $out .= $cmap[$c];
                } else {
                    $v = hexdec($c);
                    if ($v >= 32 && $v < 127) {
                        $out .= chr($v);
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Extract the first ~maxchars of text from a PDF file in pure PHP (FlateDecode, ASCII85Decode, ToUnicode CMap).
     */
    public static function extract_pdf_preview(string $fullpath, int $maxchars = 420): string {
        if (!is_file($fullpath) || !is_readable($fullpath)) {
            return '';
        }
        $raw = @file_get_contents($fullpath, false, null, 0, 2000000);
        if ($raw === false || $raw === '') {
            return '';
        }

        $objs = [];
        if (preg_match_all('~(\d+)\s+0\s+obj\b(.*?)\bendobj\b~s', $raw, $m, PREG_SET_ORDER)) {
            foreach ($m as $item) {
                $objs[(int)$item[1]] = $item[2];
            }
        }

        $cmapsbyobj = [];
        $fontcmapbyobj = [];
        $fontnametoobj = [];
        $contentstreams = [];

        foreach ($objs as $oid => $body) {
            if (preg_match('/\/ToUnicode\s+(\d+)\s+0\s+R/', $body, $tm)) {
                $fontcmapbyobj[$oid] = (int)$tm[1];
            }
            if (preg_match('/\/Font\s*<<(.*?)>>/s', $body, $fm)) {
                if (preg_match_all('/\/([A-Za-z0-9_+.-]+)\s+(\d+)\s+0\s+R/', $fm[1], $fnm, PREG_SET_ORDER)) {
                    foreach ($fnm as $pair) {
                        $fontnametoobj[$pair[1]] = (int)$pair[2];
                    }
                }
            }
            if (preg_match('~<<(.*?)>>\s*stream(\r\n|\n|\r)(.*?)endstream~s', $body, $sm)) {
                $dict = $sm[1];
                if (preg_match('/\/Subtype\s*\/Image\b/', $dict)) {
                    continue;
                }
                $streamdata = $sm[3];
                if (preg_match('/\/Length\s+(\d+)\b/', $dict, $lm)) {
                    $slen = (int)$lm[1];
                    if ($slen > 0 && $slen <= strlen($streamdata)) {
                        $streamdata = substr($streamdata, 0, $slen);
                    }
                } else {
                    $streamdata = preg_replace('/(\r\n|\r|\n)$/', '', $streamdata);
                }
                $d = $streamdata;
                if (strpos($dict, 'ASCII85Decode') !== false) {
                    $d = self::decode_ascii85($d);
                }
                if (strpos($dict, 'FlateDecode') !== false || strpos($dict, 'Filter') === false) {
                    $z = @gzuncompress($d);
                    if ($z === false) {
                        $z = @gzinflate($d);
                    }
                    if ($z !== false) {
                        $d = $z;
                    }
                }
                if (strpos($d, 'begincmap') !== false) {
                    $cmapsbyobj[$oid] = self::parse_pdf_cmap($d);
                } else if (strpos($d, 'BT') !== false) {
                    $contentstreams[] = $d;
                }
            }
        }

        $fontcmaps = [];
        $mergedcmap = [];
        foreach ($fontnametoobj as $fname => $fobj) {
            if (isset($fontcmapbyobj[$fobj]) && isset($cmapsbyobj[$fontcmapbyobj[$fobj]])) {
                $fontcmaps[$fname] = $cmapsbyobj[$fontcmapbyobj[$fobj]];
            }
        }
        foreach ($cmapsbyobj as $cm) {
            $mergedcmap += $cm;
        }

        $out = '';
        foreach (array_slice($contentstreams, 0, 2) as $b) {
            if (preg_match_all('~\bBT\b(.*?)\bET\b~s', $b, $bl)) {
                foreach (array_slice($bl[1], 0, 45) as $t) {
                    if (preg_match_all('~\((?:[^()\x5c]|\x5c.)*\)|<[0-9a-fA-F]+>|\/[A-Za-z0-9_+.-]+|-?\d+(?:\.\d+)?|\b(?:Td|TD|T\*|Tm|Tj|TJ|Tf)\b~s', $t, $toks)) {
                        $nums = [];
                        $lastname = '';
                        $pending = '';
                        $fontsize = 11.0;
                        $lasttmy = null;
                        $curfont = '';
                        foreach ($toks[0] as $tok) {
                            $first = $tok[0];
                            if ($first === '(') {
                                $pending .= self::decode_pdf_literal(substr($tok, 1, -1));
                            } else if ($first === '<') {
                                $cmap = $fontcmaps[$curfont] ?? $mergedcmap;
                                $pending .= self::decode_pdf_hex(substr($tok, 1, -1), $cmap);
                            } else if ($first === '/') {
                                $lastname = substr($tok, 1);
                            } else if ($tok === 'Tj' || $tok === 'TJ') {
                                $out .= $pending;
                                $pending = '';
                                $nums = [];
                            } else if ($tok === 'Tf') {
                                if ($lastname !== '') {
                                    $curfont = $lastname;
                                }
                                if (!empty($nums)) {
                                    $fontsize = max(4.0, (float)end($nums));
                                }
                                $nums = [];
                            } else if ($tok === 'T*') {
                                if ($pending !== '') {
                                    $out .= $pending;
                                    $pending = '';
                                }
                                if ($out !== '' && substr($out, -1) !== "\n") {
                                    $out .= "\n";
                                }
                                $nums = [];
                            } else if ($tok === 'Tm') {
                                if ($pending !== '') {
                                    $out .= $pending;
                                    $pending = '';
                                }
                                $cury = count($nums) >= 1 ? (float)end($nums) : null;
                                if ($lasttmy !== null && $cury !== null && abs($cury - $lasttmy) > 4.0) {
                                    if ($out !== '' && !in_array(substr($out, -1), ["\n", ' '], true)) {
                                        $out .= "\n";
                                    }
                                } else if ($out !== '' && !in_array(substr($out, -1), ["\n", ' '], true)) {
                                    $out .= ' ';
                                }
                                $lasttmy = $cury;
                                $nums = [];
                            } else if ($tok === 'Td' || $tok === 'TD') {
                                if ($pending !== '') {
                                    $out .= $pending;
                                    $pending = '';
                                }
                                $dx = count($nums) >= 2 ? (float)$nums[count($nums) - 2] : 0.0;
                                $dy = count($nums) >= 1 ? (float)$nums[count($nums) - 1] : 0.0;
                                if ($lasttmy === null && abs($dy) > 0.5) {
                                    if ($out !== '' && !in_array(substr($out, -1), ["\n", ' '], true)) {
                                        $out .= "\n";
                                    }
                                } else if ($dx > $fontsize * 1.15) {
                                    if ($out !== '' && !in_array(substr($out, -1), ["\n", ' '], true)) {
                                        $out .= ' ';
                                    }
                                }
                                $nums = [];
                            } else if (is_numeric($tok)) {
                                $nums[] = (float)$tok;
                                if ((float)$tok < -120 && $pending !== '' && substr($pending, -1) !== ' ') {
                                    $pending .= ' ';
                                }
                            }
                        }
                        if ($pending !== '') {
                            $out .= $pending;
                        }
                    }
                    if ($out !== '' && !in_array(substr($out, -1), ["\n", ' '], true)) {
                        $out .= ' ';
                    }
                    if (mb_strlen($out) > $maxchars * 2) {
                        break;
                    }
                }
            }
        }

        $out = preg_replace('/[ \t]+/u', ' ', $out);
        $out = preg_replace('/ *\n+ */u', "\n", trim($out));
        return mb_substr($out, 0, $maxchars);
    }

    /**
     * Extract first spoken lines from a WebVTT/SRT subtitle file as fallback context.
     */
    public static function extract_vtt_preview(string $fullpath, int $maxchars = 300): string {
        if (!is_file($fullpath) || !is_readable($fullpath)) {
            return '';
        }
        $raw = @file_get_contents($fullpath, false, null, 0, 8192);
        if ($raw === false || $raw === '') {
            return '';
        }
        $lines = preg_split('/\r?\n/', $raw);
        $kept = [];
        foreach ($lines as $line) {
            $l = trim($line);
            if ($l === '' || $l === 'WEBVTT' || preg_match('/^\d+$/', $l) || strpos($l, '-->') !== false) {
                continue;
            }
            $l = strip_tags($l);
            if ($l !== '') {
                $kept[] = $l;
            }
            if (strlen(implode(' ', $kept)) >= $maxchars) {
                break;
            }
        }
        return mb_substr(preg_replace('/\s+/u', ' ', implode(' ', $kept)), 0, $maxchars);
    }

    /**
     * Clean a repository part/module slug into a readable topic phrase.
     */
    private static function clean_topic_slug(string $slug, string $subject = ''): string {
        $s = str_replace('_', ' ', $slug);
        $s = preg_replace('/^M0*\d+\s*[-–_]*\s*/i', '', $s);
        $s = preg_replace('/\s+p0*\d+$/i', '', $s);
        $s = preg_replace('/^[-–\s]+/', '', $s);
        if ($subject !== '') {
            $subjwords = preg_split('/\s+/', strtolower(trim($subject)));
            $firstword = $subjwords[0] ?? '';
            if (strlen($firstword) >= 4) {
                $s = preg_replace('/^' . preg_quote($firstword, '/') . '\b\s*/i', '', $s);
            }
        }
        $s = preg_replace('/^(modulo|ud|unit|unita|unità)\s*\d*\s*[-–:]*\s*/i', '', $s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        // Drop truncated 1-char trailing tokens common in 35-char folder slugs (e.g. "s", "l", "r").
        $s = preg_replace('/\s+[a-z]$/i', '', $s);
        return trim($s);
    }

    /**
     * Convert an ALL-CAPS phrase to sentence case while preserving common acronyms.
     */
    private static function to_sentence_case_heading(string $text): string {
        $uppercount = preg_match_all('/\p{Lu}/u', $text);
        $lowercount = preg_match_all('/\p{Ll}/u', $text);
        if ($uppercount > 4 && ($lowercount === 0 || $uppercount > $lowercount * 2)) {
            $text = mb_strtolower($text, 'UTF-8');
            $text = preg_replace_callback('/\b(mcd|mcm|iva|pil|dna|rna|ue|usa|urss|onu|h5p|html|css|sql|pdf|xix|xx)\b/u', function($m) {
                return strtoupper($m[1]);
            }, $text);
        }
        return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
    }

    /**
     * Strip trailing dangling prepositions/articles/conjunctions left by truncation.
     */
    private static function strip_trailing_stopwords(string $text): string {
        $text = trim($text, " \t\n\r\0\x0B,;:-–|");
        while (preg_match('/\s+(?:e|ed|o|od|a|ad|da|di|del|dello|della|dei|degli|delle|il|lo|la|i|gli|le|un|uno|una|nel|nello|nella|nei|negli|nelle|con|per|tra|fra|y|de|el|los|las)$/iu', $text)) {
            $text = preg_replace('/\s+(?:e|ed|o|od|a|ad|da|di|del|dello|della|dei|degli|delle|il|lo|la|i|gli|le|un|uno|una|nel|nello|nella|nei|negli|nelle|con|per|tra|fra|y|de|el|los|las)$/iu', '', $text);
            $text = trim($text, " \t\n\r\0\x0B,;:-–|");
        }
        return $text;
    }

    /**
     * Extract clean heading/topic lines from a dispensa PDF preview.
     */
    private static function extract_pdf_heading_candidates(string $preview): array {
        $rawlines = preg_split('/\r?\n/', $preview);
        $lines = [];
        foreach ($rawlines as $rl) {
            $rl = trim($rl);
            if ($rl === '') {
                continue;
            }
            if (!empty($lines)) {
                $previdx = count($lines) - 1;
                $prev = $lines[$previdx];
                if (mb_strlen($prev) < 75
                    && preg_match('/\s+(?:e|ed|o|a|di|del|della|dei|degli|delle|il|lo|la|un|uno|una|nel|con|per|al|dal|sul|su|comune|superiore)$/iu', $prev)
                    && !preg_match('/^(?:INTRODUZIONE|PREMESSA|INDICE|OBIETTIVI)\b/iu', $rl)
                ) {
                    $lines[$previdx] = $prev . ' ' . $rl;
                    continue;
                }
            }
            $lines[] = $rl;
        }

        $candidates = [];
        foreach ($lines as $line) {
            $l = trim($line);
            if ($l === '') {
                continue;
            }
            $l = preg_replace('/,([^\s\d])/u', ', $1', $l);
            // Strip pipe-separated course/unit prefix like "Modulo 1 – ... | Unità 1 – ...".
            if (strpos($l, '|') !== false) {
                $parts = array_map('trim', explode('|', $l));
                $l = end($parts);
            }
            $l = preg_replace('/^(?:Pagina\s+\d+\s*)?(?:Dispensa|Appunti|Scheda|Riassunto|Spiegazione)\s+(?:di|su|sul|sulla|del|della)\s+[^:]{3,35}:\s*/iu', '', $l);
            $l = preg_replace('/^(?:Pagina\s+\d+\s*)?(?:Dispensa|Appunti|Scheda|Riassunto|Spiegazione)\s*[:\-–]?\s*/iu', '', $l);
            $l = preg_replace('/^(?:UNIT[ÀA]|MODULO|CAPITOLO)\s+\d+\s*[:\-–]\s*/iu', '', $l);
            $l = preg_replace('/^[A-Z]{2,4}\d*\s*-\s*[\d\s]+\s*[–-]\s*/', '', $l);
            // Cut trailing lesson codes like "EA2 - 01 – L'interesse ..." when preceded by a real heading.
            if (preg_match('/^(.{6,}?)\s+[A-Z]{2,4}\d+\s*[-–]\s*\d+\b/u', $l, $cm)) {
                $l = trim($cm[1]);
            }
            // If an ALL-CAPS heading is followed immediately by a mixed-case paragraph on the same line, split it.
            if (preg_match('/^([\p{Lu}0-9\'’"\s,.:;\-–\/()]{10,}?)\s+((?:L[\'’](?:\p{Lu}\p{Ll}+|\p{Ll}{2,})|(?:Il|Lo|La|Le|Gli|Un|Una|In|Da|Di|Con|Per|Tra)\s+\p{L}{2,}|I\s+\p{Ll}{2,}|[\p{Lu}][\p{Ll}]{2,}).*)$/u', $l, $capm)) {
                $caphead = trim($capm[1], " :-–");
                if (mb_strlen($caphead) >= 8) {
                    $l = $caphead;
                }
            }
            // Stop at sentence body if heading is followed by introductory prose.
            if (preg_match('/^(.*?)\s+(?:In quest[oa] (?:dispensa|lezione|unità|capitolo|percorso|modulo|approfondimento)|Iniziamo il nostro|Benvenut[ioa]|Introduzione\b|Premessa\b)/iu', $l, $hm)) {
                $cand = trim($hm[1], " :-–");
                if (mb_strlen($cand) >= 4) {
                    $l = $cand;
                }
            }
            $l = preg_replace('/^(?:PREMESSA|INTRODUZIONE|INDICE|OBIETTIVI)(?:\s+E\s+DEFINIZIONE)?\s*[:\-–]?\s*/iu', '', $l);
            $l = preg_replace('/^[A-Z]{2,4}\d*\s*-\s*[\d\s]+\s*[–-]\s*/', '', $l);
            $l = self::strip_trailing_stopwords($l);
            if ($l === '' || mb_strlen($l) < 4) {
                continue;
            }
            if (preg_match('/^(?:INTRODUZIONE|PREMESSA|INDICE|OBIETTIVI)\b/i', $l) && mb_strlen($l) < 35) {
                continue;
            }
            $l = self::to_sentence_case_heading($l);
            if (mb_strlen($l) > 95) {
                $cut = mb_substr($l, 0, 92);
                $sp = mb_strrpos($cut, ' ');
                $l = ($sp !== false && $sp > 40) ? mb_substr($cut, 0, $sp) : $cut;
                $l = self::strip_trailing_stopwords($l);
            }
            if ($l !== '') {
                $candidates[] = $l;
            }
            if (count($candidates) >= 2) {
                break;
            }
        }
        return $candidates;
    }

    /**
     * Gather topic slugs and dispensa PDF / subtitle excerpts for a module.
     */
    private static function collect_module_title_evidence(
        string $repopath,
        string $subject,
        string $modtitle,
        string $modnum,
        string $modrelpath,
        array $activities
    ): array {
        $pdfpaths = [];
        $vttpaths = [];
        $slugs = [];
        $seendirs = [];

        foreach ($activities as $act) {
            $rel = trim((string)($act['relpath'] ?? ''), '/');
            if ($rel === '') {
                continue;
            }
            $parentdir = basename(dirname($rel));
            if ($parentdir !== '' && $parentdir !== '.' && !isset($seendirs[$parentdir])) {
                $seendirs[$parentdir] = true;
                $cleaned = self::clean_topic_slug($parentdir, $subject);
                if ($cleaned !== '' && !preg_match('/^modulo\s*\d*$/i', $cleaned)) {
                    $slugs[] = $cleaned;
                }
            }

            $full = self::resolve_safe_path($repopath, $rel);
            if ($full === null || !is_file($full)) {
                continue;
            }
            $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
            $base = strtolower(pathinfo($full, PATHINFO_FILENAME));
            $type = (string)($act['type'] ?? '');

            if ($ext === 'pdf' && $base !== 'lezione' && $base !== 'slides' && $base !== 'slide') {
                $prio = ($type === 'dispensa' || $base === 'dispensa') ? 0 : 1;
                $pdfpaths[$full] = ['path' => $full, 'prio' => $prio, 'part' => $parentdir];
            }

            // Check sibling dispensa.pdf / sottotitoli.vtt in the same part directory (e.g. if user scanned only videos).
            $dir = dirname($full);
            if (is_dir($dir)) {
                foreach (['dispensa.pdf', 'handout.pdf', 'riassunto.pdf', 'spiegazione.pdf', 'scheda.pdf'] as $candname) {
                    $cand = $dir . '/' . $candname;
                    if (is_file($cand) && !isset($pdfpaths[$cand])) {
                        $pdfpaths[$cand] = ['path' => $cand, 'prio' => 0, 'part' => $parentdir];
                    }
                }
                foreach (['sottotitoli.vtt', 'subtitles.vtt', 'sottotitoli.srt'] as $vttname) {
                    $vcand = $dir . '/' . $vttname;
                    if (is_file($vcand) && !isset($vttpaths[$vcand])) {
                        $vttpaths[$vcand] = ['path' => $vcand, 'part' => $parentdir];
                    }
                }
            }
        }

        // Also inspect modrelpath subdirectories directly if activities list was sparse.
        if ($modrelpath !== '') {
            $modfull = self::resolve_safe_path($repopath, $modrelpath);
            if ($modfull !== null && is_dir($modfull)) {
                foreach (self::sort_part_dirs(self::list_immediate_dirs($modfull)) as $sub) {
                    $cleaned = self::clean_topic_slug($sub, $subject);
                    if ($cleaned !== '' && !isset($seendirs[$sub]) && !preg_match('/^modulo\s*\d*$/i', $cleaned)) {
                        $seendirs[$sub] = true;
                        $slugs[] = $cleaned;
                    }
                    $subfull = $modfull . '/' . $sub;
                    foreach (['dispensa.pdf', 'handout.pdf', 'riassunto.pdf', 'spiegazione.pdf', 'scheda.pdf'] as $candname) {
                        $cand = $subfull . '/' . $candname;
                        if (is_file($cand) && !isset($pdfpaths[$cand])) {
                            $pdfpaths[$cand] = ['path' => $cand, 'prio' => 0, 'part' => $sub];
                        }
                    }
                    $vcand = $subfull . '/sottotitoli.vtt';
                    if (is_file($vcand) && !isset($vttpaths[$vcand])) {
                        $vttpaths[$vcand] = ['path' => $vcand, 'part' => $sub];
                    }
                }
            }
        }

        $pdfs = array_values($pdfpaths);
        usort($pdfs, fn($a, $b) => $a['prio'] <=> $b['prio']);

        $excerpts = [];
        foreach (array_slice($pdfs, 0, 6) as $pinfo) {
            $txt = self::extract_pdf_preview($pinfo['path'], 380);
            if ($txt !== '') {
                $excerpts[] = [
                    'source' => basename($pinfo['path']) . ' (' . $pinfo['part'] . ')',
                    'text' => $txt,
                ];
            }
        }

        if (empty($excerpts) && !empty($vttpaths)) {
            foreach (array_slice(array_values($vttpaths), 0, 4) as $vinfo) {
                $txt = self::extract_vtt_preview($vinfo['path'], 280);
                if ($txt !== '') {
                    $excerpts[] = [
                        'source' => basename($vinfo['path']) . ' (' . $vinfo['part'] . ')',
                        'text' => $txt,
                    ];
                }
            }
        }

        return [
            'subject' => $subject,
            'modtitle' => $modtitle,
            'modnum' => $modnum,
            'slugs' => array_values(array_unique($slugs)),
            'excerpts' => $excerpts,
        ];
    }

    /**
     * Normalize a generated title and preserve the "Modulo N - " prefix when appropriate.
     */
    private static function normalize_generated_module_title(string $topic, string $modnum, string $fallbacktitle): string {
        $topic = trim(preg_replace('/\s+/u', ' ', $topic));
        $topic = preg_replace('/,([^\s\d])/u', ', $1', $topic);
        $topic = trim($topic, " \t\n\r\0\x0B\"'«»*`.");
        $topic = preg_replace('/^(?:Modulo|Module|Unità|Unit)\s*\d+\s*[:\-–|]*\s*/iu', '', $topic);
        $topic = self::strip_trailing_stopwords($topic);
        if ($topic === '') {
            return $fallbacktitle;
        }
        $topic = self::to_sentence_case_heading($topic);
        if (mb_strlen($topic) > 95) {
            $cut = mb_substr($topic, 0, 92);
            $sp = mb_strrpos($cut, ' ');
            if ($sp !== false && $sp > 40) {
                $cut = mb_substr($cut, 0, $sp);
            }
            $topic = self::strip_trailing_stopwords($cut);
        }
        $topic = self::strip_trailing_stopwords($topic);
        if ($topic === '') {
            return $fallbacktitle;
        }
        if ($modnum !== '') {
            return 'Modulo ' . (int)$modnum . ' - ' . $topic;
        }
        return $topic;
    }

    /**
     * Generate a module title locally without external API calls (from dispensa PDF headings + subfolder names).
     */
    public static function generate_module_title_local(
        string $repopath,
        string $subject,
        string $modtitle,
        string $modnum,
        string $modrelpath,
        array $activities
    ): array {
        if ($modnum === '') {
            $modnum = self::extract_module_number($modtitle);
        }
        $ev = self::collect_module_title_evidence($repopath, $subject, $modtitle, $modnum, $modrelpath, $activities);

        $headings = [];
        foreach ($ev['excerpts'] as $ex) {
            $cands = self::extract_pdf_heading_candidates($ex['text']);
            if (!empty($cands)) {
                $h = $cands[0];
                // Prefer concise topic fragment when a long heading contains a colon.
                if (mb_strlen($h) > 48 && strpos($h, ':') !== false) {
                    $parts = array_map('trim', explode(':', $h, 2));
                    if (mb_strlen($parts[0]) >= 6 && mb_strlen($parts[0]) <= 36) {
                        $h = $parts[0];
                    } else if (mb_strlen($parts[1]) >= 8) {
                        $h = $parts[1];
                    }
                }
                $headings[] = $h;
            }
        }

        // Normalize heading case and deduplicate (including prefix-duplicates).
        $cleanitems = [];
        $sourcepool = !empty($headings) ? $headings : $ev['slugs'];
        foreach ($sourcepool as $item) {
            $it = trim(preg_replace('/\s+/u', ' ', $item));
            $it = preg_replace('/^(?:Le|La|Il|Lo|I|Gli)\s+/iu', '', $it);
            $it = self::strip_trailing_stopwords($it);
            $itlow = mb_strtolower($it, 'UTF-8');
            if ($itlow === '') {
                continue;
            }
            $isdup = false;
            foreach ($cleanitems as $existinglow => $existingval) {
                if ($existinglow === $itlow || mb_substr($existinglow, 0, 28) === mb_substr($itlow, 0, 28)) {
                    $isdup = true;
                    break;
                }
            }
            if (!$isdup) {
                $cleanitems[$itlow] = $it;
            }
        }
        $topics = array_values($cleanitems);

        if (empty($topics)) {
            return [
                'ok' => true,
                'title' => $modtitle,
                'method' => 'local',
                'sources_used' => 0,
            ];
        }

        // Check if topics share a common leading theme word (e.g. "Equazioni ...").
        $topicstr = '';
        if (count($topics) === 1) {
            $topicstr = $topics[0];
        } else {
            $firstwords = array_map(function($t) {
                $w = preg_split('/\s+/u', mb_strtolower($t, 'UTF-8'));
                return $w[0] ?? '';
            }, $topics);
            $counts = array_count_values(array_filter($firstwords));
            arsort($counts);
            $topword = array_key_first($counts);
            if ($topword !== null && strlen($topword) >= 4 && $counts[$topword] >= 2 && count($topics) >= 3) {
                $subitems = [];
                foreach ($topics as $t) {
                    $stripped = trim(preg_replace('/^' . preg_quote($topword, '/') . '\s*(?:di|del|della|delle|nel|nella|con|risolvibili|mediante)?\s*/iu', '', $t));
                    $stripped = self::strip_trailing_stopwords($stripped);
                    if ($stripped !== '' && mb_strlen($stripped) > 36) {
                        $cut = mb_substr($stripped, 0, 34);
                        $sp = mb_strrpos($cut, ' ');
                        $stripped = self::strip_trailing_stopwords(trim($sp ? mb_substr($cut, 0, $sp) : $cut));
                    }
                    if ($stripped !== '') {
                        $subitems[] = mb_strtolower($stripped, 'UTF-8');
                    }
                }
                $subitems = array_values(array_unique(array_filter($subitems)));
                if (count($subitems) >= 2) {
                    $shortsubs = array_slice($subitems, 0, 3);
                    $topicstr = ucfirst($topword) . ': ' . implode(', ', $shortsubs);
                }
            }
            if ($topicstr === '') {
                $picked = [];
                foreach ($topics as $t) {
                    if (mb_strlen($t) > 54) {
                        $cut = mb_substr($t, 0, 52);
                        $sp = mb_strrpos($cut, ' ');
                        $t = self::strip_trailing_stopwords($sp ? mb_substr($cut, 0, $sp) : $cut);
                    }
                    if ($t === '') {
                        continue;
                    }
                    $picked[] = (count($picked) === 0) ? $t : mb_strtolower($t, 'UTF-8');
                    if (count($picked) >= 3 || mb_strlen(implode(', ', $picked)) > 78) {
                        break;
                    }
                }
                $topicstr = implode(', ', $picked);
            }
        }

        return [
            'ok' => true,
            'title' => self::normalize_generated_module_title($topicstr, $modnum, $modtitle),
            'method' => 'local',
            'sources_used' => count($ev['excerpts']) > 0 ? count($ev['excerpts']) : count($ev['slugs']),
        ];
    }

    /**
     * Generate a concise module title using the configured LLM (plugin config or Moodle core_ai).
     */
    public static function generate_module_title_llm(
        string $repopath,
        string $subject,
        string $modtitle,
        string $modnum,
        string $modrelpath,
        array $activities
    ): array {
        if ($modnum === '') {
            $modnum = self::extract_module_number($modtitle);
        }
        if (!self::is_llm_enabled()) {
            return [
                'ok' => false,
                'disabled' => true,
                'not_configured' => true,
                'error' => 'Generazione titoli tramite LLM disabilitata nelle impostazioni (Nessuno). Seleziona un provider in Impostazioni → Plugin locali → Course Generator, oppure usa "⚡ Auto" locale.',
            ];
        }
        if (!self::is_llm_configured()) {
            return [
                'ok' => false,
                'not_configured' => true,
                'error' => 'Nessun provider LLM configurato. Configura una API key in Impostazioni → Plugin locali → Course Generator (oppure attiva un provider in Amministrazione → AI), oppure usa "⚡ Titolo auto" locale.',
            ];
        }

        $ev = self::collect_module_title_evidence($repopath, $subject, $modtitle, $modnum, $modrelpath, $activities);
        if (empty($ev['excerpts']) && empty($ev['slugs'])) {
            return [
                'ok' => false,
                'error' => 'Nessuna dispensa PDF, sottotitolo o nome argomento trovato per questo modulo.',
            ];
        }

        $systemprompt = 'Sei un assistente didattico esperto. Devi generare un titolo sintetico, chiaro e professionale in italiano per un modulo di un corso scolastico. '
            . 'Rispondi SOLO con il titolo dell\'argomento (massimo 7-9 parole, senza virgolette, senza prefissi come "Modulo 1 -", senza punti finali o spiegazioni).';

        $lines = [];
        $lines[] = 'Materia: ' . ($subject !== '' ? $subject : 'Generale');
        if ($modnum !== '') {
            $lines[] = 'Numero modulo: ' . $modnum;
        }
        if (!empty($ev['slugs'])) {
            $lines[] = 'Sotto-argomenti / cartelle del modulo: ' . implode('; ', array_slice($ev['slugs'], 0, 12));
        }
        if (!empty($ev['excerpts'])) {
            $lines[] = 'Estratti dalle prime righe delle dispense del modulo:';
            foreach ($ev['excerpts'] as $idx => $ex) {
                $cleanex = preg_replace('/\s+/u', ' ', $ex['text']);
                $lines[] = ($idx + 1) . '. [' . $ex['source'] . '] ' . mb_substr($cleanex, 0, 320);
            }
        }
        $userprompt = implode("\n", $lines);

        $call = self::call_llm_prompt($systemprompt, $userprompt);
        if (empty($call['ok'])) {
            return $call;
        }

        $title = self::normalize_generated_module_title((string)$call['text'], $modnum, $modtitle);
        return [
            'ok' => true,
            'title' => $title,
            'method' => 'llm',
            'provider' => $call['provider'] ?? '',
            'sources_used' => count($ev['excerpts']),
        ];
    }

    /**
     * Execute a single text-generation prompt via Moodle core_ai or configured external LLM API.
     */
    private static function call_llm_prompt(string $systemprompt, string $userprompt): array {
        global $CFG, $USER;

        $provider = trim((string)get_config('local_coursegenerator', 'llm_provider'));
        if ($provider === '' || $provider === 'none') {
            return ['ok' => false, 'disabled' => true, 'error' => 'Generazione titoli tramite LLM disabilitata nelle impostazioni (Nessuno).'];
        }
        $apikey = trim((string)get_config('local_coursegenerator', 'llm_apikey'));
        $endpoint = trim((string)get_config('local_coursegenerator', 'llm_endpoint'));
        $model = trim((string)get_config('local_coursegenerator', 'llm_model'));

        if ($provider === 'core_ai' || ($provider === 'auto' && $apikey === '' && $endpoint === '' && self::has_core_ai_text_provider())) {
            try {
                $aimanager = \core\di::get(\core_ai\manager::class);
                $action = new \core_ai\aiactions\generate_text(
                    \context_system::instance()->id,
                    (int)$USER->id,
                    $systemprompt . "\n\n" . $userprompt
                );
                $response = $aimanager->process_action($action);
                if ($response->get_success()) {
                    $rdata = $response->get_response_data();
                    $content = trim((string)($rdata['generatedcontent'] ?? ''));
                    if ($content !== '') {
                        return ['ok' => true, 'text' => $content, 'provider' => 'core_ai'];
                    }
                }
                return ['ok' => false, 'error' => 'Moodle AI error: ' . ($response->get_errormessage() ?: 'risposta vuota')];
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => 'Errore Moodle core_ai: ' . $e->getMessage()];
            }
        }

        if ($provider === 'auto') {
            if (stripos($endpoint, 'anthropic.com') !== false || strpos($apikey, 'sk-ant-') === 0) {
                $provider = 'anthropic';
            } else if (stripos($endpoint, 'generativelanguage.googleapis.com') !== false || strpos($apikey, 'AIza') === 0) {
                $provider = 'gemini';
            } else if (stripos($endpoint, 'openrouter.ai') !== false || strpos($apikey, 'sk-or-') === 0) {
                $provider = 'openrouter';
            } else if (stripos($endpoint, 'z.ai') !== false || stripos($endpoint, 'bigmodel.cn') !== false) {
                $provider = 'zai';
            } else {
                $provider = $endpoint !== '' ? 'openai_compat' : 'openai';
            }
        }

        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $headers = ['Content-Type: application/json'];
        $url = '';
        $payload = [];

        $normalizechaturl = function(string $rawurl): string {
            $u = rtrim(trim($rawurl), '/');
            if ($u !== '' && !preg_match('~/(chat/completions|messages|generateContent)$~i', $u)) {
                if (preg_match('~/(v\d+|api/v\d+|api/paas/v\d+)$~i', $u)) {
                    $u .= '/chat/completions';
                }
            }
            return $u;
        };

        if ($provider === 'gemini') {
            if ($model === '') {
                $model = 'gemini-2.5-flash';
            }
            $url = $endpoint !== ''
                ? str_replace('{model}', rawurlencode($model), $endpoint)
                : 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
            if ($apikey !== '') {
                $headers[] = 'x-goog-api-key: ' . $apikey;
            }
            $payload = [
                'systemInstruction' => ['parts' => [['text' => $systemprompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $userprompt]]]],
                'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => 150],
            ];
        } else if ($provider === 'anthropic') {
            if ($model === '') {
                $model = 'claude-haiku-4-5';
            }
            $url = $endpoint !== '' ? $endpoint : 'https://api.anthropic.com/v1/messages';
            if ($apikey !== '') {
                $headers[] = 'x-api-key: ' . $apikey;
            }
            $headers[] = 'anthropic-version: 2023-06-01';
            $payload = [
                'model' => $model,
                'max_tokens' => 150,
                'temperature' => 0.2,
                'system' => $systemprompt,
                'messages' => [['role' => 'user', 'content' => $userprompt]],
            ];
        } else {
            if ($provider === 'openrouter') {
                if ($model === '') {
                    $model = 'openrouter/free';
                }
                $url = $endpoint !== '' ? $normalizechaturl($endpoint) : 'https://openrouter.ai/api/v1/chat/completions';
                $headers[] = 'HTTP-Referer: ' . $CFG->wwwroot;
                $headers[] = 'X-Title: Moodle Course Generator';
            } else if ($provider === 'zai') {
                if ($model === '') {
                    $model = 'glm-4.5-light';
                }
                $url = $endpoint !== '' ? $normalizechaturl($endpoint) : 'https://api.z.ai/api/paas/v4/chat/completions';
            } else if ($provider === 'openai_compat') {
                if ($model === '') {
                    $model = 'llama3.1';
                }
                if ($endpoint === '') {
                    return ['ok' => false, 'not_configured' => true, 'error' => 'Inserisci l\'URL dell\'endpoint OpenAI-compatibile nelle impostazioni del plugin.'];
                }
                $url = $normalizechaturl($endpoint);
            } else {
                if ($model === '') {
                    $model = 'gpt-4o-mini';
                }
                $url = $endpoint !== '' ? $normalizechaturl($endpoint) : 'https://api.openai.com/v1/chat/completions';
            }
            if ($apikey !== '') {
                $headers[] = 'Authorization: Bearer ' . $apikey;
            }
            $payload = [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemprompt],
                    ['role' => 'user', 'content' => $userprompt],
                ],
                'temperature' => 0.2,
                'max_tokens' => 150,
            ];
        }

        $curl->setHeader($headers);
        $rawresp = $curl->post($url, json_encode($payload, JSON_UNESCAPED_UNICODE), [
            'CURLOPT_TIMEOUT' => 25,
            'CURLOPT_CONNECTTIMEOUT' => 8,
        ]);

        if ($curl->get_errno()) {
            return ['ok' => false, 'error' => 'Errore connessione LLM (' . $url . '): ' . $curl->error];
        }
        $info = $curl->get_info();
        $httpcode = (int)($info['http_code'] ?? 0);
        $decoded = json_decode((string)$rawresp, true);

        if ($httpcode >= 400 || !is_array($decoded)) {
            $errmsg = $decoded['error']['message'] ?? ($decoded['error'] ?? null);
            if ($errmsg === null) {
                $snippet = trim(strip_tags((string)$rawresp));
                $errmsg = 'HTTP ' . $httpcode . ($snippet !== '' ? ' (' . mb_substr($snippet, 0, 120) . ')' : '');
            }
            if (is_array($errmsg)) {
                $errmsg = json_encode($errmsg);
            }
            return ['ok' => false, 'error' => 'Risposta API LLM non valida [' . $provider . ']: ' . $errmsg];
        }

        $text = '';
        if ($provider === 'gemini') {
            $text = (string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
        } else if ($provider === 'anthropic') {
            $text = (string)($decoded['content'][0]['text'] ?? '');
        } else {
            $text = (string)($decoded['choices'][0]['message']['content'] ?? '');
        }

        $text = trim($text);
        if ($text === '') {
            return ['ok' => false, 'error' => 'Il modello LLM ha restituito un testo vuoto.'];
        }

        return ['ok' => true, 'text' => $text, 'provider' => $provider];
    }
}
