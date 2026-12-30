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
 * Interactive SVG Mind/Concept Map viewer with handout links and optional RAG lookup.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/classes/manager.php');

$courseid = required_param('courseid', PARAM_INT);
$ref = optional_param('ref', '', PARAM_RAW);
$action = optional_param('action', '', PARAM_ALPHA);

$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
require_login($course);
$coursecontext = context_course::instance($courseid);

$repopath = get_config('local_coursegenerator', 'repopath');
if (empty($repopath)) {
    $repopath = rtrim((string)$CFG->dataroot, '/') . '/repository';
}

$ragendpoint = trim((string)get_config('local_coursegenerator', 'rag_endpoint'));
$ragendpoint = rtrim($ragendpoint, '/');

// AJAX proxy endpoint for RAG lookups (avoids CORS / exposes no internal VPN endpoint to browser).
if ($action === 'rag') {
    header('Content-Type: application/json; charset=utf-8');
    require_sesskey();

    $query = trim(optional_param('q', '', PARAM_TEXT));
    if ($ragendpoint === '' || $query === '') {
        echo json_encode(['ok' => false, 'configured' => ($ragendpoint !== ''), 'results' => []]);
        exit;
    }

    $target = preg_match('~/query$~i', $ragendpoint) ? $ragendpoint : ($ragendpoint . '/query');
    $payload = json_encode([
        'query' => $query,
        'top_k' => 4,
        'include_web' => false,
    ]);

    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $payload,
            'timeout' => 4,
            'ignore_errors' => true,
        ],
    ]);

    $raw = @file_get_contents($target, false, $ctx);
    if ($raw === false || $raw === '') {
        echo json_encode(['ok' => false, 'configured' => true, 'results' => []]);
        exit;
    }

    $decoded = json_decode($raw, true);
    $items = [];
    foreach (($decoded['results'] ?? []) as $row) {
        $text = trim((string)($row['text'] ?? ''));
        if ($text === '') {
            continue;
        }
        $items[] = [
            'source' => (string)($row['source'] ?? ''),
            'score' => isset($row['score']) ? round((float)$row['score'], 2) : null,
            'text' => mb_substr($text, 0, 700, 'UTF-8'),
        ];
    }

    echo json_encode(['ok' => true, 'configured' => true, 'results' => $items]);
    exit;
}

// Validate requested SVG map path.
$refclean = ltrim(str_replace('\\', '/', trim($ref)), '/');
$lowerfn = strtolower(basename($refclean));
$ext = strtolower(pathinfo($refclean, PATHINFO_EXTENSION));
$fullpath = ($ext === 'svg' && (strpos($lowerfn, 'mappa') !== false || strpos($lowerfn, 'map') !== false))
    ? local_coursegenerator_manager::resolve_safe_path($repopath, $refclean)
    : null;

if ($fullpath === null || !is_file($fullpath)) {
    throw new moodle_exception('filenotfound', 'error');
}

$rawsvg = (string)@file_get_contents($fullpath);
if ($rawsvg === '' || stripos($rawsvg, '<svg') === false) {
    throw new moodle_exception('filenotfound', 'error');
}

// Sanitize SVG while keeping map-node groups, data-node-id, data-anchor, data-summary, and <title>.
$safesvg = preg_replace('/<\s*script\b[^>]*>.*?<\s*\/\s*script\s*>/is', '', $rawsvg);
$safesvg = preg_replace('/<\s*foreignObject\b[^>]*>.*?<\s*\/\s*foreignObject\s*>/is', '', (string)$safesvg);
$safesvg = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string)$safesvg);
$safesvg = preg_replace('/<\?xml[^>]*\?>/i', '', (string)$safesvg);
$safesvg = preg_replace('/<!DOCTYPE[^>]*>/i', '', (string)$safesvg);
$safesvg = trim((string)$safesvg);

// Determine human-friendly title.
$maptitle = (strpos($lowerfn, 'mentale') !== false)
    ? 'Mappa Mentale'
    : ((strpos($lowerfn, 'concettuale') !== false) ? 'Mappa Concettuale' : ucwords(str_replace('_', ' ', pathinfo($refclean, PATHINFO_FILENAME))));
if (preg_match('/<text[^>]*>([^<]*Mappa[^<]*)<\/text>/i', $safesvg, $tm)) {
    $extracted = trim(html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($extracted !== '') {
        $maptitle = $extracted;
    }
}

/**
 * Parse a ToUnicode CMap stream into hex-code => UTF-8 string map.
 */
function cg_parse_pdf_cmap(string $d): array {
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
                            $cmap[str_pad(dechex($c), $w, '0', STR_PAD_LEFT)] = mb_chr($u + ($c - $s), 'UTF-8');
                        }
                    } else if (!empty($q[4]) && preg_match_all('~<([0-9a-fA-F]+)>~', $q[4], $arr)) {
                        foreach ($arr[1] as $idx => $uh) {
                            $c = $s + $idx;
                            if ($c > $e) {
                                break;
                            }
                            $bin = @hex2bin($uh);
                            if ($bin !== false) {
                                $cmap[str_pad(dechex($c), $w, '0', STR_PAD_LEFT)] = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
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
 * Resolve SVG data-anchor strings to 1-based PDF page numbers using pure PHP.
 */
function cg_resolve_pdf_anchor_pages(string $pdfpath, array $anchors): array {
    if (empty($anchors) || !is_file($pdfpath) || !is_readable($pdfpath)) {
        return [];
    }
    $size = @filesize($pdfpath);
    if ($size === false || $size === 0 || $size > 15728640) {
        return [];
    }
    $data = @file_get_contents($pdfpath);
    if ($data === false || $data === '') {
        return [];
    }

    $objs = [];
    $streams = [];
    if (!preg_match_all('/(\d+)\s+\d+\s+obj\b(.*?)(?:stream\r?\n(.*?)\r?\nendstream|endobj)/s', $data, $m, PREG_SET_ORDER)) {
        return [];
    }
    foreach ($m as $mm) {
        $num = (int)$mm[1];
        $dict = $mm[2];
        if (isset($mm[3]) && $mm[3] !== '') {
            $raw = $mm[3];
            if (strpos($dict, '/FlateDecode') !== false) {
                $z = @gzuncompress($raw);
                if ($z !== false) {
                    $streams[$num] = ['dict' => $dict, 'data' => $z];
                }
            } else {
                $streams[$num] = ['dict' => $dict, 'data' => $raw];
            }
        } else {
            $objs[$num] = $dict;
        }
    }

    // Unpack compressed object streams (/ObjStm) used by WeasyPrint/modern PDFs.
    foreach ($streams as $s) {
        if (strpos($s['dict'], '/ObjStm') === false) {
            continue;
        }
        if (!preg_match('/\/First\s+(\d+)/', $s['dict'], $fm) || !preg_match('/\/N\s+(\d+)/', $s['dict'], $nm)) {
            continue;
        }
        $first = (int)$fm[1];
        $n = (int)$nm[1];
        $nums = preg_split('/\s+/', trim(substr($s['data'], 0, $first)));
        $body = substr($s['data'], $first);
        for ($i = 0; $i < $n && isset($nums[$i * 2 + 1]); $i++) {
            $onum = (int)$nums[$i * 2];
            $off = (int)$nums[$i * 2 + 1];
            $nextoff = ($i + 1 < $n && isset($nums[($i + 1) * 2 + 1])) ? (int)$nums[($i + 1) * 2 + 1] : strlen($body);
            $objs[$onum] = substr($body, $off, $nextoff - $off);
        }
    }

    $cmaps = [];
    foreach ($streams as $num => $s) {
        if (strpos($s['data'], 'beginbfchar') !== false || strpos($s['data'], 'beginbfrange') !== false) {
            $cmaps[$num] = cg_parse_pdf_cmap($s['data']);
        }
    }
    $fontcmap = [];
    foreach ($objs as $num => $body) {
        if (preg_match('/\/ToUnicode\s+(\d+)\s+\d+\s+R/', $body, $tm)) {
            $fontcmap[$num] = $cmaps[(int)$tm[1]] ?? [];
        }
    }

    $pages = [];
    $walkpages = function(int $pobj) use (&$walkpages, &$objs, &$pages): void {
        $b = $objs[$pobj] ?? '';
        if (preg_match('/\/Type\s*\/Pages\b/', $b) && preg_match('/\/Kids\s*\[([^\]]+)\]/', $b, $km)) {
            preg_match_all('/(\d+)\s+\d+\s+R/', $km[1], $rm);
            foreach ($rm[1] as $kid) {
                $walkpages((int)$kid);
            }
        } else if (preg_match('/\/Type\s*\/Page\b/', $b)) {
            $pages[] = $pobj;
        }
    };
    foreach ($objs as $b) {
        if (preg_match('/\/Type\s*\/Catalog\b/', $b) && preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $b, $pm)) {
            $walkpages((int)$pm[1]);
            break;
        }
    }
    if (empty($pages)) {
        return [];
    }

    $norm = fn(string $s): string => preg_replace('/\s+/u', ' ', trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s, 'UTF-8'))));
    $stopwords = array_flip([
        'il', 'lo', 'la', 'i', 'gli', 'le', 'un', 'uno', 'una', 'di', 'del', 'dello', 'della', 'dei', 'degli', 'delle',
        'a', 'al', 'allo', 'alla', 'ai', 'agli', 'alle', 'da', 'dal', 'dallo', 'dalla', 'dai', 'dagli', 'dalle',
        'in', 'nel', 'nello', 'nella', 'nei', 'negli', 'nelle', 'su', 'sul', 'sullo', 'sulla', 'sui', 'sugli', 'sulle',
        'per', 'con', 'tra', 'fra', 'e', 'ed', 'o', 'od', 'non', 'che', 'come', 'si', 'ci', 'ne',
    ]);

    $pageraw = [];
    $pagenorm = [];
    foreach ($pages as $pi => $pobj) {
        $pb = $objs[$pobj];
        $resbody = preg_match('/\/Resources\s+(\d+)\s+\d+\s+R/', $pb, $rm) ? ($objs[(int)$rm[1]] ?? $pb) : $pb;
        $fontdict = preg_match('/\/Font\s+(\d+)\s+\d+\s+R/', $resbody, $fm) ? ($objs[(int)$fm[1]] ?? $resbody) : $resbody;
        $nametocmap = [];
        if (preg_match_all('/\/([A-Za-z0-9_+.-]+)\s+(\d+)\s+\d+\s+R/', $fontdict, $fms, PREG_SET_ORDER)) {
            foreach ($fms as $fx) {
                if (isset($fontcmap[(int)$fx[2]])) {
                    $nametocmap[$fx[1]] = $fontcmap[(int)$fx[2]];
                }
            }
        }
        $cnums = [];
        if (preg_match('/\/Contents\s+(\d+)\s+\d+\s+R/', $pb, $cm)) {
            $cnums[] = (int)$cm[1];
        } else if (preg_match('/\/Contents\s*\[([^\]]+)\]/', $pb, $cm)) {
            preg_match_all('/(\d+)\s+\d+\s+R/', $cm[1], $crm);
            $cnums = array_map('intval', $crm[1]);
        }
        $txt = '';
        foreach ($cnums as $cn) {
            $cd = $streams[$cn]['data'] ?? '';
            $curfont = '';
            if (preg_match_all('/\/([A-Za-z0-9_+.-]+)\s+[0-9.]+\s+Tf|<([0-9a-fA-F]+)>/s', $cd, $toks, PREG_SET_ORDER)) {
                foreach ($toks as $tk) {
                    if ($tk[1] !== '') {
                        $curfont = $tk[1];
                        continue;
                    }
                    $hx = strtolower($tk[2]);
                    $cm = $nametocmap[$curfont] ?? [];
                    $hlen = strlen($hx);
                    for ($i = 0; $i + 4 <= $hlen; $i += 4) {
                        $txt .= $cm[substr($hx, $i, 4)] ?? '';
                    }
                }
            }
        }
        $pageraw[$pi + 1] = $txt;
        $pagenorm[$pi + 1] = $norm($txt);
    }

    $result = [];
    foreach (array_unique($anchors) as $anchor) {
        $aclean = trim((string)$anchor);
        if ($aclean === '') {
            continue;
        }
        $anorm = $norm($aclean);
        if ($anorm === '') {
            continue;
        }
        $matched = 0;
        // Pass 1a: exact case-sensitive match (hits uppercase headings before lowercase prose mentions).
        $acase = preg_replace('/[^\p{L}\p{N}]+/u', '', $aclean);
        if ($acase !== '') {
            foreach ($pageraw as $pn => $pt) {
                $pcase = preg_replace('/[^\p{L}\p{N}]+/u', '', $pt);
                if (strpos($pcase, $acase) !== false) {
                    $matched = $pn;
                    break;
                }
            }
        }
        // Pass 1b: exact normalized phrase match.
        if ($matched === 0) {
            foreach ($pagenorm as $pn => $pnstr) {
                if (strpos($pnstr, $anorm) !== false) {
                    $matched = $pn;
                    break;
                }
            }
        }
        // Pass 2: significant content-word match (ignoring Italian articles & prepositions).
        if ($matched === 0) {
            $tokens = array_values(array_unique(array_filter(
                explode(' ', $anorm),
                fn($w) => mb_strlen($w, 'UTF-8') >= 3 && !isset($stopwords[$w])
            )));
            if (!empty($tokens)) {
                $bestscore = 0;
                $minreq = count($tokens) <= 2 ? count($tokens) : max(2, (int)ceil(count($tokens) * 0.6));
                foreach ($pagenorm as $pn => $pnstr) {
                    $hits = 0;
                    foreach ($tokens as $tok) {
                        if (strpos($pnstr, $tok) !== false) {
                            $hits++;
                        }
                    }
                    if ($hits >= $minreq && $hits > $bestscore) {
                        $bestscore = $hits;
                        $matched = $pn;
                    }
                }
            }
        }
        if ($matched > 0) {
            $result[$aclean] = $matched;
        }
    }
    return $result;
}

// Locate sibling handout PDF (dispensa) in the same course and folder.
$dirrel = trim(str_replace('\\', '/', dirname($refclean)), '/');
if ($dirrel === '.') {
    $dirrel = '';
}
$dispensaurl = '';
$dispensaname = '';
$dispensafullpath = null;
if ($dirrel !== '') {
    $likesql = $DB->sql_like('fr.reference', ':reflike', false, false);
    $siblings = $DB->get_records_sql(
        "SELECT cm.id AS cmid, ctx.id AS ctxid, r.name, r.revision, fr.reference, f.filename
           FROM {course_modules} cm
           JOIN {modules} m ON m.id = cm.module AND m.name = 'resource'
           JOIN {resource} r ON r.id = cm.instance
           JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = 70
           JOIN {files} f ON f.contextid = ctx.id AND f.filename != '.'
           JOIN {files_reference} fr ON fr.id = f.referencefileid
          WHERE cm.course = :courseid AND cm.deletioninprogress = 0
            AND {$likesql}
          ORDER BY cm.id ASC",
        ['courseid' => $courseid, 'reflike' => $DB->sql_like_escape($dirrel . '/') . '%']
    );
    foreach ($siblings as $sib) {
        $fnlow = strtolower((string)$sib->filename);
        $rlow = strtolower((string)$sib->name);
        if (strtolower(pathinfo($fnlow, PATHINFO_EXTENSION)) !== 'pdf') {
            continue;
        }
        $sibdir = trim(str_replace('\\', '/', dirname((string)$sib->reference)), '/');
        if (strcasecmp($sibdir, $dirrel) !== 0) {
            continue;
        }
        if (strpos($fnlow, 'dispensa') !== false || strpos($fnlow, 'handout') !== false || strpos($rlow, 'dispensa') !== false) {
            $dispensaurl = moodle_url::make_pluginfile_url(
                (int)$sib->ctxid,
                'mod_resource',
                'content',
                (int)$sib->revision,
                '/',
                (string)$sib->filename
            )->out(false);
            $dispensaname = (string)$sib->name;
            $dispensafullpath = local_coursegenerator_manager::resolve_safe_path($repopath, (string)$sib->reference);
            break;
        }
    }
}

$anchorpages = [];
if ($dispensafullpath !== null && preg_match_all('/data-anchor="([^"]+)"/', $safesvg, $anchmatches)) {
    $decodedanchors = array_map(
        fn($a) => html_entity_decode($a, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        $anchmatches[1]
    );
    $anchorpages = cg_resolve_pdf_anchor_pages($dispensafullpath, $decodedanchors);
}

$PAGE->set_url(new moodle_url('/local/coursegenerator/mapview.php', ['courseid' => $courseid, 'ref' => $refclean]));
$PAGE->set_context($coursecontext);
$PAGE->set_title($maptitle);
$PAGE->set_heading($course->fullname);
$PAGE->set_pagelayout('incourse');

$ragajaxurl = (new moodle_url('/local/coursegenerator/mapview.php', [
    'action' => 'rag',
    'courseid' => $courseid,
    'sesskey' => sesskey(),
]))->out(false);

echo $OUTPUT->header();
?>
<style>
.cg-map-shell { display: flex; flex-direction: column; gap: 12px; }
.cg-map-toolbar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
.cg-map-layout { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 14px; align-items: start; }
@media (max-width: 960px) {
    .cg-map-layout { grid-template-columns: 1fr; }
}
.cg-map-canvas {
    background: #f8fafc;
    border: 1px solid #cbd5e1;
    border-radius: 12px;
    padding: 10px;
    overflow: auto;
    max-height: 78vh;
}
.cg-map-canvas svg {
    display: block;
    width: 100%;
    height: auto;
    transform-origin: top left;
}
.cg-map-canvas g.map-node { cursor: pointer; transition: filter 0.15s ease, opacity 0.15s ease; }
.cg-map-canvas g.map-node:hover { filter: brightness(0.95) drop-shadow(0 2px 5px rgba(15, 23, 42, 0.25)); }
.cg-map-canvas g.map-node.cg-node-active rect { stroke-width: 3.5 !important; filter: drop-shadow(0 0 6px rgba(29, 78, 216, 0.55)); }
.cg-map-panel {
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 12px;
    padding: 14px;
    position: sticky;
    top: 12px;
}
.cg-rag-item {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 8px 10px;
    margin-bottom: 8px;
    font-size: 0.875rem;
}
.cg-rag-item .cg-rag-meta { font-size: 0.75rem; color: #475569; margin-bottom: 4px; }
</style>

<div class="cg-map-shell">
    <div class="cg-map-toolbar">
        <div>
            <h3 class="h5 mb-0"><?php echo s($maptitle); ?></h3>
            <div class="small text-muted">Clicca su un nodo della mappa per aprire il riferimento alla dispensa<?php echo $ragendpoint !== '' ? ' e consultare gli approfondimenti RAG' : ''; ?>.</div>
        </div>
        <div class="btn-group btn-group-sm" role="group" aria-label="Zoom mappa">
            <button type="button" class="btn btn-outline-secondary" id="cg-map-zoom-out">−</button>
            <button type="button" class="btn btn-outline-secondary" id="cg-map-zoom-fit">Adatta</button>
            <button type="button" class="btn btn-outline-secondary" id="cg-map-zoom-in">+</button>
            <?php if ($dispensaurl !== ''): ?>
                <a class="btn btn-primary" href="<?php echo s($dispensaurl); ?>" target="_blank" rel="noopener">📄 Apri dispensa</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="cg-map-layout">
        <div class="cg-map-canvas" id="cg-map-canvas">
            <?php echo $safesvg; ?>
        </div>

        <aside class="cg-map-panel" id="cg-map-panel">
            <div id="cg-map-empty" class="text-muted small">
                Seleziona un nodo sulla mappa per visualizzare la sintesi, il collegamento alla dispensa<?php echo $ragendpoint !== '' ? ' e gli approfondimenti dal DB RAG' : ''; ?>.
            </div>
            <div id="cg-map-detail" style="display:none;">
                <div class="small text-uppercase text-muted fw-bold mb-1">Argomento</div>
                <h4 class="h6 mb-1" id="cg-node-label"></h4>
                <div class="small fw-semibold text-primary mb-2" id="cg-node-anchor"></div>
                <p class="small mb-3" id="cg-node-summary"></p>

                <?php if ($dispensaurl !== ''): ?>
                <div class="d-flex gap-2 flex-wrap mb-3">
                    <a class="btn btn-sm btn-primary" id="cg-node-dispensa" href="<?php echo s($dispensaurl); ?>" target="_blank" rel="noopener">
                        📄 Apri <?php echo s($dispensaname !== '' ? $dispensaname : 'dispensa'); ?>
                    </a>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="cg-node-copy-anchor" title="Copia l'ancora per cercarla nel PDF">
                        Copia termine
                    </button>
                </div>
                <?php endif; ?>

                <div id="cg-rag-section" style="display:none;">
                    <hr class="my-2">
                    <div class="small text-uppercase text-muted fw-bold mb-2">Approfondimenti DB RAG</div>
                    <div id="cg-rag-status" class="small text-muted mb-2"></div>
                    <div id="cg-rag-results"></div>
                </div>
            </div>
        </aside>
    </div>
</div>

<script>
(function() {
    const canvas = document.getElementById('cg-map-canvas');
    const svg = canvas ? canvas.querySelector('svg') : null;
    if (!svg) return;

    const ragConfigured = <?php echo $ragendpoint !== '' ? 'true' : 'false'; ?>;
    const ragAjaxUrl = <?php echo json_encode($ragajaxurl); ?>;
    const baseDispensaUrl = <?php echo json_encode($dispensaurl); ?>;
    const baseDispensaName = <?php echo json_encode($dispensaname !== '' ? $dispensaname : 'dispensa'); ?>;
    const anchorPages = <?php echo json_encode($anchorpages, JSON_UNESCAPED_UNICODE); ?>;

    let zoom = 1;
    function applyZoom() {
        svg.style.width = (zoom === 1) ? '100%' : (Math.round(zoom * 100) + '%');
        svg.style.maxWidth = 'none';
    }
    document.getElementById('cg-map-zoom-in').addEventListener('click', function() {
        zoom = Math.min(2.6, zoom + 0.2);
        applyZoom();
    });
    document.getElementById('cg-map-zoom-out').addEventListener('click', function() {
        zoom = Math.max(0.6, zoom - 0.2);
        applyZoom();
    });
    document.getElementById('cg-map-zoom-fit').addEventListener('click', function() {
        zoom = 1;
        applyZoom();
    });

    const emptyBox = document.getElementById('cg-map-empty');
    const detailBox = document.getElementById('cg-map-detail');
    const labelEl = document.getElementById('cg-node-label');
    const anchorEl = document.getElementById('cg-node-anchor');
    const summaryEl = document.getElementById('cg-node-summary');
    const dispensaLink = document.getElementById('cg-node-dispensa');
    const copyBtn = document.getElementById('cg-node-copy-anchor');
    const ragSection = document.getElementById('cg-rag-section');
    const ragStatus = document.getElementById('cg-rag-status');
    const ragResults = document.getElementById('cg-rag-results');

    let currentAnchor = '';
    let activeNode = null;
    let ragSeq = 0;

    if (copyBtn) {
        copyBtn.addEventListener('click', function() {
            if (!currentAnchor) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(currentAnchor).then(function() {
                    const prev = copyBtn.textContent;
                    copyBtn.textContent = '✓ Copiato';
                    setTimeout(function() { copyBtn.textContent = prev; }, 1200);
                }).catch(function() {});
            }
        });
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function nodeText(g) {
        const texts = g.querySelectorAll('text');
        return Array.prototype.map.call(texts, function(t) { return (t.textContent || '').trim(); }).filter(Boolean).join(' ');
    }

    const nodes = svg.querySelectorAll('g.map-node');
    nodes.forEach(function(g) {
        g.setAttribute('tabindex', '0');
        g.setAttribute('role', 'button');
        const handler = function() {
            if (activeNode) activeNode.classList.remove('cg-node-active');
            activeNode = g;
            g.classList.add('cg-node-active');

            const label = nodeText(g);
            const anchor = g.getAttribute('data-anchor') || '';
            const titleTag = g.querySelector('title');
            const summary = g.getAttribute('data-summary') || (titleTag ? titleTag.textContent : '') || '';
            currentAnchor = anchor || label;

            const pageNum = (anchor && anchorPages[anchor]) ? anchorPages[anchor] : 0;

            emptyBox.style.display = 'none';
            detailBox.style.display = '';
            labelEl.textContent = label || anchor || 'Nodo';
            anchorEl.textContent = anchor
                ? ('Sezione dispensa' + (pageNum > 0 ? (' (pag. ' + pageNum + ')') : '') + ': ' + anchor)
                : '';
            summaryEl.textContent = summary;

            if (dispensaLink && baseDispensaUrl) {
                dispensaLink.href = baseDispensaUrl + (pageNum > 0 ? ('#page=' + pageNum) : '');
                dispensaLink.textContent = '📄 Apri ' + baseDispensaName + (pageNum > 0 ? (' (pag. ' + pageNum + ')') : '');
            }

            if (!ragConfigured || !currentAnchor) {
                ragSection.style.display = 'none';
                return;
            }

            const mySeq = ++ragSeq;
            ragSection.style.display = '';
            ragStatus.textContent = 'Ricerca nel DB RAG…';
            ragResults.innerHTML = '';

            fetch(ragAjaxUrl + '&q=' + encodeURIComponent(currentAnchor), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (mySeq !== ragSeq) return;
                    if (!data || !data.ok || !Array.isArray(data.results) || data.results.length === 0) {
                        ragSection.style.display = 'none';
                        return;
                    }
                    ragStatus.textContent = '';
                    ragResults.innerHTML = data.results.map(function(item) {
                        const src = item.source ? item.source.split('/').pop() : 'Fonte RAG';
                        const score = (item.score !== null && item.score !== undefined) ? (' · score ' + item.score) : '';
                        return '<div class="cg-rag-item">'
                            + '<div class="cg-rag-meta">' + escapeHtml(src) + escapeHtml(score) + '</div>'
                            + '<div>' + escapeHtml(item.text) + '</div>'
                            + '</div>';
                    }).join('');
                })
                .catch(function() {
                    if (mySeq !== ragSeq) return;
                    ragSection.style.display = 'none';
                });
        };

        g.addEventListener('click', handler);
        g.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                handler();
            }
        });
    });
})();
</script>
<?php
echo $OUTPUT->footer();
