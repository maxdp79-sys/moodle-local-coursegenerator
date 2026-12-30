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
 * Main admin UI page for local_coursegenerator.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/classes/manager.php');

require_login();
$context = context_system::instance();
require_capability('local/coursegenerator:manage', $context);

$PAGE->set_url(new moodle_url('/local/coursegenerator/index.php'));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('pluginname', 'local_coursegenerator'));
$PAGE->set_heading(get_string('pluginname', 'local_coursegenerator'));

$repopath = get_config('local_coursegenerator', 'repopath');
if (empty($repopath)) {
    $repopath = $CFG->dataroot . '/repository';
}

$repoid = local_coursegenerator_manager::find_repository_id($repopath);
$rootdirs = local_coursegenerator_manager::list_directory($repopath, '');
$categories = $DB->get_records_menu('course_categories', null, 'name ASC', 'id, name');
$defaultcategory = (int)get_config('local_coursegenerator', 'category');
if (empty($defaultcategory) || !isset($categories[$defaultcategory])) {
    $defaultcategory = (int)array_key_first($categories);
}

$formats = local_coursegenerator_manager::get_available_course_formats();
$configuredfmt = (string)get_config('local_coursegenerator', 'defaultformat');
$defaultformat = 'topics';
foreach ($formats as $fmtitem) {
    if ($fmtitem['name'] === $configuredfmt) {
        $defaultformat = $configuredfmt;
        break;
    }
}

$availablemods = local_coursegenerator_manager::get_available_activity_types();
$existingcourses = local_coursegenerator_manager::get_existing_courses();
$saveddraft = local_coursegenerator_manager::load_user_draft((int)$USER->id, $repopath);

$notification = '';
if (data_submitted() && confirm_sesskey()) {
    $actionmode = optional_param('actionmode', 'create', PARAM_ALPHA);
    $coursename = trim(optional_param('coursename', '', PARAM_TEXT));
    $shortname = trim(optional_param('shortname', '', PARAM_TEXT));
    $categoryid = optional_param('categoryid', $defaultcategory, PARAM_INT);
    $courseformat = optional_param('courseformat', $defaultformat, PARAM_ALPHANUMEXT);
    $targetcourseid = optional_param('targetcourseid', 0, PARAM_INT);
    $planjson = optional_param('plan_json', '', PARAM_RAW);

    $subjectsplan = json_decode($planjson, true);

    if (!is_array($subjectsplan) || empty($subjectsplan)) {
        $notification = $OUTPUT->notification('Aggiungi almeno una cartella o modulo prima di avviare l\'operazione.', 'notifyproblem');
    } else if ($actionmode === 'update') {
        if ($targetcourseid <= 0 || !isset($existingcourses[$targetcourseid])) {
            $notification = $OUTPUT->notification('Seleziona un corso esistente valido da aggiornare.', 'notifyproblem');
        } else if ($DB->record_exists_select('local_coursegenerator_jobs', "courseid = ? AND actionmode = 'delete' AND status IN ('pending', 'running')", [$targetcourseid])) {
            $notification = $OUTPUT->notification('È in corso una rimozione in background su questo corso. Attendi il completamento dell\'elaborazione e poi riapri la modifica prima di inserire nuovi elementi.', 'notifyproblem');
        } else {
            $targetlabel = $existingcourses[$targetcourseid]->fullname;
            $jobid = local_coursegenerator_manager::queue_generation_job(
                'update',
                $targetlabel,
                '',
                0,
                '',
                $subjectsplan,
                $repopath,
                $targetcourseid
            );
            redirect(new moodle_url('/local/coursegenerator/index.php', ['queued' => $jobid]));
        }
    } else {
        if ($coursename === '') {
            $notification = $OUTPUT->notification('Inserisci il nome del corso.', 'notifyproblem');
        } else {
            $jobid = local_coursegenerator_manager::queue_generation_job(
                'create',
                $coursename,
                $shortname,
                $categoryid,
                $courseformat,
                $subjectsplan,
                $repopath,
                0
            );
            redirect(new moodle_url('/local/coursegenerator/index.php', ['queued' => $jobid]));
        }
    }
}

$queuedid = optional_param('queued', 0, PARAM_INT);
if ($queuedid > 0) {
    $queuedjob = local_coursegenerator_manager::get_job($queuedid);
    $queuedlabel = $queuedjob ? ' "' . s($queuedjob->coursename) . '"' : '';
    $verb = ($queuedjob && ($queuedjob->actionmode ?? 'create') === 'update') ? 'aggiornato' : 'costruito';
    $notification = $OUTPUT->notification(
        "Il corso{$queuedlabel} sta per essere {$verb} in background (Job #{$queuedid}). Puoi chiudere questa pagina o seguire l'avanzamento qui sotto senza rischi di timeout.",
        'notifysuccess'
    );
}

$recentjobs = local_coursegenerator_manager::get_recent_jobs(10);

echo $OUTPUT->header();
echo $notification;

$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'local_coursegenerator']);
$repostatus = $repoid !== null
    ? '<span class="badge badge-success bg-success text-white ml-2">Repository Moodle collegato (ID ' . $repoid . ') — link file attivi</span>'
    : '<span class="badge badge-warning bg-warning text-dark ml-2">Repository Moodle non associato — i file verranno copiati</span>';

echo '<div class="alert alert-light border d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">';
echo '<div><strong>Repository:</strong> <code>' . s($repopath) . '</code> ' . $repostatus . '</div>';
echo '<div class="d-flex gap-2">';
echo '<button type="button" class="btn btn-sm btn-outline-info mr-2" id="cg-save-draft-btn">Salva stato parziale</button>';
echo '<button type="button" class="btn btn-sm btn-outline-warning mr-2" id="cg-purge-cache-btn" title="Elimina subito tutti i file di cache di scansione in MoodleData">Pulisci cache</button>';
echo '<a href="' . $settingsurl->out() . '" class="btn btn-sm btn-outline-secondary">Impostazioni</a>';
echo '</div>';
echo '</div>';

if ($saveddraft !== null):
    $staleinfo = !empty($saveddraft['stale_paths'])
        ? '<br><small class="text-danger">Modifiche rilevate nel repository rispetto alla bozza: ' . s(implode(', ', $saveddraft['stale_paths'])) . '</small>'
        : '<br><small class="text-success">Controllo repository eseguito: nessuna variazione rilevata nelle cartelle salvate.</small>';
?>
<div class="alert alert-info border d-flex justify-content-between align-items-center mb-3 flex-wrap" id="cg-draft-banner">
    <div>
        <strong>Bozza salvata disponibile</strong> (salvata il <?php echo s($saveddraft['saved_at_formatted']); ?>)
        <?php echo $staleinfo; ?>
    </div>
    <div>
        <button type="button" class="btn btn-sm btn-primary mr-1" id="cg-restore-draft-btn">Ripristina stato salvato</button>
        <button type="button" class="btn btn-sm btn-outline-danger" id="cg-discard-draft-btn">Elimina bozza</button>
    </div>
</div>
<?php endif; ?>


<form method="post" id="cg-form">
    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
    <input type="hidden" name="plan_json" id="cg-plan-json" value="">

    <!-- 1. Operazione e Dati del Corso -->
    <div class="card mb-3 shadow-sm">
        <div class="card-body">
            <h4 class="card-title mb-3">1. Operazione e Impostazioni Corso</h4>
            <div class="mb-3">
                <div class="btn-group btn-group-toggle" role="group">
                    <label class="btn btn-outline-primary active" id="cg-op-create-lbl">
                        <input type="radio" name="actionmode" value="create" checked> Crea nuovo corso
                    </label>
                    <label class="btn btn-outline-primary" id="cg-op-update-lbl">
                        <input type="radio" name="actionmode" value="update"> Aggiorna corso esistente (aggiunge senza cancellare)
                    </label>
                </div>
            </div>

            <div id="cg-create-fields" class="row">
                <div class="col-md-4 mb-2">
                    <label class="font-weight-bold" for="cg-coursename">Nome del corso *</label>
                    <input type="text" id="cg-coursename" name="coursename" class="form-control" placeholder="es. ITT Informatica - 1° Anno">
                </div>
                <div class="col-md-2 mb-2">
                    <label class="font-weight-bold" for="cg-shortname">Nome breve (opz.)</label>
                    <input type="text" id="cg-shortname" name="shortname" class="form-control" placeholder="es. inf1">
                </div>
                <div class="col-md-3 mb-2">
                    <label class="font-weight-bold" for="cg-categoryid">Categoria</label>
                    <select id="cg-categoryid" name="categoryid" class="form-control">
                        <?php foreach ($categories as $cid => $cname): ?>
                            <option value="<?php echo (int)$cid; ?>" <?php echo ((int)$cid === $defaultcategory) ? 'selected' : ''; ?>>
                                <?php echo s($cname); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-2">
                    <label class="font-weight-bold" for="cg-format">Formato corso</label>
                    <select id="cg-format" name="courseformat" class="form-control">
                        <?php foreach ($formats as $fmt): ?>
                            <option value="<?php echo s($fmt['name']); ?>" <?php echo ($fmt['name'] === $defaultformat) ? 'selected' : ''; ?>>
                                <?php echo s($fmt['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="form-text text-muted">Testato ufficialmente solo con <strong>topics</strong> (Sezioni personalizzabili) e <strong>focusjourney</strong>.</small>
                </div>
            </div>

            <div id="cg-update-fields" style="display:none;">
                <div class="row">
                    <div class="col-md-4 mb-2">
                        <label class="font-weight-bold" for="cg-course-filter">Filtra corsi</label>
                        <input type="text" id="cg-course-filter" class="form-control" placeholder="Cerca per nome o nome breve...">
                    </div>
                    <div class="col-md-8 mb-2">
                        <label class="font-weight-bold" for="cg-target-course">Corso di destinazione *</label>
                        <div class="d-flex align-items-center flex-wrap" style="gap: 8px;">
                            <select id="cg-target-course" name="targetcourseid" class="form-control" style="flex: 1 1 260px; min-width: 0;">
                                <option value="0">-- Seleziona un corso esistente --</option>
                                <?php foreach ($existingcourses as $ec): ?>
                                    <option value="<?php echo (int)$ec->id; ?>">
                                        <?php echo s($ec->fullname . ' (' . $ec->shortname . ') [' . $ec->format . ']'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" id="cg-quick-diff-btn" class="btn btn-info text-nowrap" disabled title="Scansiona il repository e prepara solo i moduli/file nuovi o mancanti rispetto a questo corso">⚡ Aggiornamento rapido (novità)</button>
                            <a href="#" id="cg-target-course-backup" target="_blank" rel="noopener" class="btn btn-warning text-nowrap disabled" aria-disabled="true" tabindex="-1" title="Seleziona prima un corso per aprire la procedura di backup di Moodle">Effettua backup del corso ↗</a>
                        </div>
                        <small class="form-text text-muted" id="cg-target-course-info">Selezionando un corso vedrai qui sotto la sua struttura attuale (sezioni, moduli e attività già presenti).</small>
                    </div>
                </div>

                <!-- Contenuto attuale del corso selezionato -->
                <div id="cg-existing-course-box" class="border rounded p-2 mt-2 bg-light" style="display:none;">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                        <div>
                            <strong class="text-dark">Contenuto attuale del corso:</strong>
                            <span id="cg-existing-course-title" class="text-primary font-weight-bold"></span>
                            <button type="button" class="btn btn-sm btn-outline-primary ml-2" id="cg-existing-refresh-btn" title="Ricarica la struttura aggiornata del corso da Moodle">↻ Aggiorna corso</button>
                            <a href="#" id="cg-existing-course-link" target="_blank" class="btn btn-sm btn-outline-secondary ml-1">Apri corso ↗</a>
                        </div>
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <input type="text" id="cg-existing-filter" class="form-control form-control-sm mr-1" style="width:210px;" placeholder="Cerca sezione/modulo/attività...">
                            <button type="button" class="btn btn-sm btn-outline-secondary mr-1" id="cg-existing-expand-all">Espandi tutto</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="cg-existing-collapse-all">Comprimi tutto</button>
                        </div>
                    </div>
                    <div id="cg-existing-status-banner" class="alert alert-warning py-1 px-2 mb-2" style="display:none; font-size:13px;"></div>
                    <div id="cg-bulk-delete-bar" class="alert alert-danger py-1 px-2 mb-2 d-flex justify-content-between align-items-center flex-wrap" style="display:none !important; font-size:13px;">
                        <span id="cg-bulk-delete-text"></span>
                        <div class="d-flex align-items-center" style="gap: 6px;">
                            <button type="button" class="btn btn-sm btn-danger font-weight-bold" id="cg-bulk-delete-run">🗑 Elimina selezionati in background</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="cg-bulk-delete-clear">Deseleziona</button>
                        </div>
                    </div>
                    <div id="cg-diff-summary-banner" class="alert alert-info py-1 px-2 mb-2" style="display:none; font-size:13px;"></div>
                    <div id="cg-diff-audit-box" class="bg-white border rounded p-2 mb-2" style="display:none; font-size:13px;"></div>
                    <div id="cg-active-target-banner" class="alert alert-secondary py-1 px-2 mb-2 d-flex justify-content-between align-items-center flex-wrap" style="font-size:13px;">
                        <span id="cg-active-target-text">Destinazione predefinita: <strong>+ Nuova sezione in fondo</strong> (clicca su una sezione, modulo o attività qui sotto per fissarla come destinazione attiva — trascina con <strong>⋮⋮</strong> per riordinare nel corso)</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0" id="cg-clear-active-target" style="display:none;">Ripristina (+ Nuova sezione)</button>
                    </div>
                    <div id="cg-existing-course-tree" class="bg-white border rounded p-2" style="max-height: 340px; overflow-y: auto;"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- 2. Scelta Modalità Scansione + Albero Repository -->
    <div class="card mb-3 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
                <h4 class="card-title mb-0">2. Modalità Lettura Repository e Sfoglia Cartelle</h4>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="cg-force-rescan">
                    <label class="form-check-label small text-muted" for="cg-force-rescan">Forza riscansione (ignora cache MoodleData)</label>
                </div>
            </div>

            <div class="row mb-3">
                <div class="col-md-6 mb-2">
                    <label class="border rounded p-2 d-block bg-light" style="cursor:pointer;">
                        <input type="radio" name="scanmode" value="standard" checked>
                        <strong>Modalità Standard</strong>
                        <div class="small text-muted">Usa la struttura documentata nel README (<code>video.mp4</code>, <code>dispensa.pdf</code>/<code>handout</code>/<code>brochure</code>, <code>slides.pdf</code>, <code>test.h5p</code>). Se trova file extra non previsti, ti avvisa chiedendoti se ignorarli o come mapparli.</div>
                    </label>
                </div>
                <div class="col-md-6 mb-2">
                    <label class="border rounded p-2 d-block bg-light" style="cursor:pointer;">
                        <input type="radio" name="scanmode" value="discovery">
                        <strong>Modalità Discovery (Personalizzata)</strong>
                        <div class="small text-muted">Per qualsiasi struttura di cartelle e nomi file: scansiona la cartella, rileva profondità e gruppi omogenei di file, suggerisce i componenti Moodle attivi e consente sia regole di gruppo (Automatica) che modifiche per singolo file (Manuale).</div>
                    </label>
                </div>
            </div>

            <p class="text-muted small mb-2">Clicca su <strong>▶</strong> o sul nome di una cartella per espanderla; clicca su <strong id="cg-tree-action-label">+ Seleziona (Standard)</strong> per ispezionare e preparare la cartella.</p>
            <div class="border rounded p-2 bg-white" style="max-height: 360px; overflow-y: auto;">
                <?php if (empty($rootdirs)): ?>
                    <div class="alert alert-warning mb-0">Nessuna cartella trovata in <code><?php echo s($repopath); ?></code></div>
                <?php else: ?>
                    <ul class="cg-tree" id="cg-repo-tree">
                        <?php foreach ($rootdirs as $dir): ?>
                            <li data-relpath="<?php echo s($dir['relpath']); ?>" data-loaded="0">
                                <div class="cg-node-row">
                                    <span class="cg-toggle <?php echo $dir['has_children'] ? '' : 'empty'; ?>" data-action="toggle">▶</span>
                                    <span class="cg-folder-name" data-action="toggle">📁 <?php echo s($dir['name']); ?></span>
                                    <button type="button" class="btn btn-sm btn-outline-primary cg-add-btn" data-relpath="<?php echo s($dir['relpath']); ?>">+ Seleziona</button>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- 3. Pannello Discovery (visibile dopo scansione in modalita Discovery) -->
    <div class="card mb-3 shadow-sm border-warning" id="cg-discovery-panel" style="display:none;">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap">
                <h4 class="card-title text-warning mb-0">3. Analisi Discovery — Configurazione per Gruppi Omogenei (Modalità Automatica)</h4>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="cg-discovery-close">Chiudi pannello</button>
            </div>
            <div id="cg-discovery-summary" class="alert alert-light border small mb-2"></div>
            <div class="row mb-3 align-items-end">
                <div class="col-md-5">
                    <label class="font-weight-bold small" for="cg-discovery-role">Ruolo della cartella selezionata</label>
                    <select id="cg-discovery-role" class="form-control form-control-sm">
                        <option value="course">Corso intero (sottocartelle = Materie → Moduli)</option>
                        <option value="subject">Materia (sottocartelle = Moduli)</option>
                        <option value="module">Singolo Modulo (sottocartelle = Parti / File)</option>
                        <option value="flat">Cartella piatta (tutti i file in un modulo)</option>
                    </select>
                </div>
                <div class="col-md-7 text-right">
                    <button type="button" class="btn btn-success btn-sm" id="cg-discovery-apply-btn">Applica regole e aggiungi a Elementi Selezionati ↓</button>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered bg-white mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>Gruppo risorse</th>
                            <th>Azione</th>
                            <th>Componente Moodle suggerito</th>
                            <th>File (Link / Incorpora)</th>
                            <th>Regola titolo</th>
                        </tr>
                    </thead>
                    <tbody id="cg-discovery-groups-tbody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- 4. Elementi Selezionati (Modalità Manuale + titoli editabili) -->
    <div class="card mb-4 shadow-sm border-primary">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap">
                <h4 class="card-title text-primary mb-0">4. Elementi Selezionati (Modalità Manuale e Anteprima Finale)</h4>
                <div class="d-flex align-items-center" style="gap: 8px;">
                    <button type="button" class="btn btn-sm btn-outline-danger" id="cg-clear-plan-btn" style="display:none;">✕ Pulisci selezione (Annulla tutto)</button>
                    <span class="badge badge-primary bg-primary text-white" id="cg-selected-summary">0 materie</span>
                </div>
            </div>
            <p class="text-muted small mb-2">Puoi modificare liberamente i nomi di materia e moduli; espandendo un modulo con <strong>▶</strong> accedi alla <strong>Modalità Manuale</strong> per cambiare componente Moodle, link/incorporamento o titolo su ogni singolo file.</p>
            <div id="cg-selected-container" class="p-2 border rounded bg-light" style="min-height: 80px;">
                <div class="text-muted text-center py-3" id="cg-empty-msg">Nessuna cartella selezionata. Seleziona una modalità e poi una cartella dall'albero sopra.</div>
            </div>
        </div>
    </div>

    <div class="text-center mb-4">
        <button type="submit" class="btn btn-primary btn-lg px-5" id="cg-submit-btn">Avvia Generazione in Background</button>
    </div>
</form>

<!-- Stato Job in Background (a fine pagina, contratto di default) -->
<div class="card mb-5 shadow-sm" id="cg-jobs-card" <?php echo empty($recentjobs) ? 'style="display:none;"' : ''; ?>>
    <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap" id="cg-jobs-header" style="cursor:pointer;" role="button" aria-expanded="false">
        <div class="d-flex align-items-center flex-wrap" style="gap: 8px;">
            <span id="cg-jobs-toggle-icon" class="font-weight-bold">▶</span>
            <h5 class="mb-0">Attività di Generazione in Background</h5>
            <span class="badge badge-secondary bg-secondary text-white" id="cg-jobs-summary"></span>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="cg-refresh-jobs">Aggiorna stato</button>
    </div>
    <div class="card-body" id="cg-jobs-body" style="display:none;">
        <div id="cg-jobs-list"></div>
    </div>
</div>

<script>
(function() {
    const ajaxUrl = <?php echo json_encode((new moodle_url('/local/coursegenerator/ajax.php'))->out(false)); ?>;
    const backupBaseUrl = <?php echo json_encode((new moodle_url('/backup/backup.php'))->out(false)); ?>;
    const settingsUrl = <?php echo json_encode($settingsurl->out(false)); ?>;
    const sesskey = <?php echo json_encode(sesskey()); ?>;
    const availableMods = <?php echo json_encode($availablemods); ?>;
    const llmEnabled = <?php echo json_encode(local_coursegenerator_manager::is_llm_enabled()); ?>;
    const llmConfigured = <?php echo json_encode(local_coursegenerator_manager::is_llm_configured()); ?>;
    let selectedPlan = [];
    let currentDiscovery = null;
    let targetCourseStructure = null;
    let activeUpdateTarget = null;

    const treeEl = document.getElementById('cg-repo-tree');
    const selectedContainer = document.getElementById('cg-selected-container');
    const summaryBadge = document.getElementById('cg-selected-summary');
    const formEl = document.getElementById('cg-form');
    const planInput = document.getElementById('cg-plan-json');
    const jobsCard = document.getElementById('cg-jobs-card');
    const jobsHeader = document.getElementById('cg-jobs-header');
    const jobsBody = document.getElementById('cg-jobs-body');
    const jobsToggleIcon = document.getElementById('cg-jobs-toggle-icon');
    const jobsSummary = document.getElementById('cg-jobs-summary');
    const jobsList = document.getElementById('cg-jobs-list');
    const refreshJobsBtn = document.getElementById('cg-refresh-jobs');
    let jobsExpanded = false;
    const submitBtn = document.getElementById('cg-submit-btn');
    const forceRescanChk = document.getElementById('cg-force-rescan');

    const createFields = document.getElementById('cg-create-fields');
    const updateFields = document.getElementById('cg-update-fields');
    const targetCourseSelect = document.getElementById('cg-target-course');
    const targetCourseBackupBtn = document.getElementById('cg-target-course-backup');
    const quickDiffBtn = document.getElementById('cg-quick-diff-btn');
    const clearPlanBtn = document.getElementById('cg-clear-plan-btn');
    const courseFilterInput = document.getElementById('cg-course-filter');
    const targetCourseInfo = document.getElementById('cg-target-course-info');
    const existingCourseBox = document.getElementById('cg-existing-course-box');
    const existingCourseTitle = document.getElementById('cg-existing-course-title');
    const existingCourseLink = document.getElementById('cg-existing-course-link');
    const existingRefreshBtn = document.getElementById('cg-existing-refresh-btn');
    const existingStatusBanner = document.getElementById('cg-existing-status-banner');
    const diffSummaryBanner = document.getElementById('cg-diff-summary-banner');
    const diffAuditBox = document.getElementById('cg-diff-audit-box');
    const existingCourseTree = document.getElementById('cg-existing-course-tree');
    const existingFilterInput = document.getElementById('cg-existing-filter');
    const existingExpandAllBtn = document.getElementById('cg-existing-expand-all');
    const existingCollapseAllBtn = document.getElementById('cg-existing-collapse-all');
    const activeTargetBanner = document.getElementById('cg-active-target-banner');
    const activeTargetText = document.getElementById('cg-active-target-text');
    const clearActiveTargetBtn = document.getElementById('cg-clear-active-target');

    const discoveryPanel = document.getElementById('cg-discovery-panel');
    const discoverySummary = document.getElementById('cg-discovery-summary');
    const discoveryRole = document.getElementById('cg-discovery-role');
    const discoveryTbody = document.getElementById('cg-discovery-groups-tbody');
    const discoveryApplyBtn = document.getElementById('cg-discovery-apply-btn');
    const discoveryCloseBtn = document.getElementById('cg-discovery-close');
    const treeActionLabel = document.getElementById('cg-tree-action-label');

    const saveDraftBtn = document.getElementById('cg-save-draft-btn');
    const purgeCacheBtn = document.getElementById('cg-purge-cache-btn');
    const restoreDraftBtn = document.getElementById('cg-restore-draft-btn');
    const discardDraftBtn = document.getElementById('cg-discard-draft-btn');
    const draftBanner = document.getElementById('cg-draft-banner');
    const bulkDeleteBar = document.getElementById('cg-bulk-delete-bar');
    const bulkDeleteText = document.getElementById('cg-bulk-delete-text');
    const bulkDeleteRunBtn = document.getElementById('cg-bulk-delete-run');
    const bulkDeleteClearBtn = document.getElementById('cg-bulk-delete-clear');

    let pollTimer = null;
    let dragState = null;
    let existingDragState = null;
    let activeDeleteJobId = 0;
    let activeDeleteCourseId = 0;
    let existingCourseBusy = false;
    let selectedDeleteTargets = [];

    function attachHandleDrag(cardEl, handleEl, onDragStart, onDragEnd) {
        if (!cardEl || !handleEl) return;
        cardEl.draggable = false;
        const enableDrag = function() { cardEl.draggable = true; };
        const disableDrag = function() { cardEl.draggable = false; };
        handleEl.addEventListener('pointerdown', enableDrag);
        handleEl.addEventListener('mousedown', enableDrag);
        handleEl.addEventListener('pointerup', disableDrag);
        cardEl.addEventListener('dragstart', function(e) {
            if (!cardEl.draggable) {
                e.preventDefault();
                return;
            }
            cardEl.classList.add('cg-dragging');
            onDragStart(e);
        });
        cardEl.addEventListener('dragend', function(e) {
            cardEl.classList.remove('cg-dragging');
            cardEl.classList.remove('cg-drag-over', 'cg-drop-before', 'cg-drop-after');
            cardEl.draggable = false;
            if (onDragEnd) onDragEnd(e);
        });
    }

    function clearDropHighlights(root) {
        if (!root) return;
        root.querySelectorAll('.cg-drag-over, .cg-drop-before, .cg-drop-after').forEach(function(el) {
            el.classList.remove('cg-drag-over', 'cg-drop-before', 'cg-drop-after');
        });
    }

    function updateExistingCourseLockBanner() {
        if (!existingStatusBanner) return;
        const curCid = targetCourseStructure && targetCourseStructure.course ? targetCourseStructure.course.id : 0;
        const locked = !!(activeDeleteJobId > 0 && activeDeleteCourseId === curCid);
        if (locked) {
            existingStatusBanner.style.display = '';
            existingStatusBanner.className = 'alert alert-warning py-1 px-2 mb-2';
            existingStatusBanner.innerHTML = '<strong>⏳ Eliminazione in background in corso (Job #' + activeDeleteJobId + ').</strong> Per evitare conflitti, le altre operazioni su questo corso sono bloccate finché non termina. Al completamento la struttura verrà aggiornata automaticamente.';
        } else if (existingCourseBusy) {
            existingStatusBanner.style.display = '';
            existingStatusBanner.className = 'alert alert-info py-1 px-2 mb-2';
            existingStatusBanner.textContent = 'Aggiornamento ordine / struttura del corso in corso...';
        } else {
            existingStatusBanner.style.display = 'none';
            existingStatusBanner.textContent = '';
        }
        if (quickDiffBtn) {
            quickDiffBtn.disabled = (curCid <= 0 || locked || existingCourseBusy);
        }
        if (submitBtn && getActionMode() === 'update') {
            submitBtn.disabled = locked || existingCourseBusy;
            submitBtn.textContent = locked
                ? 'Eliminazione in corso — attendi prima di inserire'
                : 'Avvia Aggiornamento Corso in Background';
        }
    }

    async function refreshExistingCourseStructure(cid) {
        cid = parseInt(cid, 10) || 0;
        if (cid <= 0) return;
        selectedDeleteTargets = [];
        updateBulkDeleteBar();
        targetCourseInfo.textContent = 'Caricamento struttura e contenuti del corso...';
        const resp = await fetchJson({ action: 'coursestructure', courseid: cid });
        if ((parseInt(targetCourseSelect ? targetCourseSelect.value : 0, 10) || 0) !== cid) {
            return;
        }
        if (resp.ok && resp.data) {
            targetCourseStructure = resp.data;
            updateTargetBackupBtn(resp.data.course.id, resp.data.course.backupurl);
            targetCourseInfo.textContent = 'Caricate ' + resp.data.sections.length + ' sezioni dal corso "' + resp.data.course.fullname + '".';
        } else {
            targetCourseInfo.textContent = resp.error || 'Impossibile caricare la struttura del corso.';
        }
        updateExistingCourseLockBanner();
        renderExistingCourseTree();
        renderSelectedPlan();
    }

    async function performExistingCourseMove(itemtype, itemid, targettype, targetid, position) {
        if (!targetCourseStructure || !targetCourseStructure.course) return;
        const cid = targetCourseStructure.course.id;
        if (activeDeleteJobId > 0 && activeDeleteCourseId === cid) return;
        existingCourseBusy = true;
        updateExistingCourseLockBanner();
        try {
            const resp = await fetchJson({
                action: 'movecourseitem',
                courseid: cid,
                itemtype: itemtype,
                itemid: itemid,
                targettype: targettype,
                targetid: targetid,
                position: position || 'before'
            });
            if (resp.ok && resp.structure) {
                targetCourseStructure = resp.structure;
            } else {
                alert((resp && resp.error) ? resp.error : 'Impossibile spostare l\'elemento nel corso.');
            }
        } catch (err) {
            alert('Errore di rete durante lo spostamento nel corso.');
        }
        existingCourseBusy = false;
        updateExistingCourseLockBanner();
        renderExistingCourseTree();
        renderSelectedPlan();
    }

    function updateBulkDeleteBar() {
        if (!bulkDeleteBar || !bulkDeleteText) return;
        const curCid = targetCourseStructure && targetCourseStructure.course ? targetCourseStructure.course.id : 0;
        const locked = !!(activeDeleteJobId > 0 && activeDeleteCourseId === curCid) || existingCourseBusy;
        if (selectedDeleteTargets.length === 0 || curCid <= 0) {
            bulkDeleteBar.style.setProperty('display', 'none', 'important');
            bulkDeleteText.textContent = '';
            return;
        }
        bulkDeleteBar.style.setProperty('display', 'flex', 'important');
        bulkDeleteText.innerHTML = '<strong>' + selectedDeleteTargets.length + '</strong> elementi selezionati da rimuovere: <small>' +
            escHtml(selectedDeleteTargets.slice(0, 4).map(t => t.name).join(', ')) + (selectedDeleteTargets.length > 4 ? '…' : '') +
            '</small> — <span class="text-muted">Approva ed esegui la rimozione prima di inserire nuovi elementi.</span>';
        if (bulkDeleteRunBtn) bulkDeleteRunBtn.disabled = locked;
    }

    function toggleDeleteTarget(type, id, name, checked) {
        const key = type + ':' + id;
        selectedDeleteTargets = selectedDeleteTargets.filter(t => (t.type + ':' + t.id) !== key);
        if (checked) {
            selectedDeleteTargets.push({ type: type, id: id, name: name });
        }
        updateBulkDeleteBar();
    }

    if (bulkDeleteClearBtn) {
        bulkDeleteClearBtn.addEventListener('click', function() {
            selectedDeleteTargets = [];
            updateBulkDeleteBar();
            renderExistingCourseTree();
        });
    }

    if (bulkDeleteRunBtn) {
        bulkDeleteRunBtn.addEventListener('click', async function() {
            if (!targetCourseStructure || !targetCourseStructure.course || selectedDeleteTargets.length === 0) return;
            const cid = targetCourseStructure.course.id;
            if (activeDeleteJobId > 0 && activeDeleteCourseId === cid) {
                alert('È già in corso un\'eliminazione su questo corso (Job #' + activeDeleteJobId + '). Attendi il completamento.');
                return;
            }
            const preview = selectedDeleteTargets.slice(0, 6).map(t => '• ' + t.name).join('\n') + (selectedDeleteTargets.length > 6 ? '\n…' : '');
            if (!confirm('ATTENZIONE: vuoi eliminare definitivamente in background ' + selectedDeleteTargets.length + ' elementi dal corso?\n\n' + preview + '\n\nLe altre modifiche resteranno bloccate fino al completamento.')) {
                return;
            }
            try {
                const resp = await fetchJson({
                    action: 'deletecoursetarget',
                    courseid: cid,
                    targets_json: JSON.stringify(selectedDeleteTargets)
                });
                if (resp.ok && resp.queued && resp.jobid) {
                    activeDeleteJobId = resp.jobid;
                    activeDeleteCourseId = cid;
                    selectedDeleteTargets = [];
                    activeUpdateTarget = null;
                    updateActiveTargetBanner();
                    updateBulkDeleteBar();
                    setJobsExpanded(true);
                    updateExistingCourseLockBanner();
                    renderExistingCourseTree();
                    await loadJobs();
                } else {
                    alert((resp && resp.error) ? resp.error : 'Impossibile avviare l\'eliminazione batch.');
                }
            } catch (err) {
                alert('Errore di rete durante l\'accodamento dell\'eliminazione batch.');
            }
        });
    }

    if (purgeCacheBtn) {
        purgeCacheBtn.addEventListener('click', async function() {
            if (!confirm('Svuotare subito tutti i file di cache di scansione salvati in MoodleData?')) {
                return;
            }
            purgeCacheBtn.disabled = true;
            const orig = purgeCacheBtn.textContent;
            purgeCacheBtn.textContent = 'Pulizia…';
            try {
                const resp = await fetchJson({ action: 'purgecache' });
                if (resp.ok) {
                    const n = (resp.purged && resp.purged.cache_files) ? resp.purged.cache_files : 0;
                    alert('Cache svuotata (' + n + ' file rimossi).');
                } else {
                    alert(resp.error || 'Errore durante la pulizia della cache.');
                }
            } catch (err) {
                alert('Errore di rete durante la pulizia della cache.');
            }
            purgeCacheBtn.textContent = orig;
            purgeCacheBtn.disabled = false;
        });
    }

    async function queueDeleteExistingTarget(targettype, targetid, targetname, confirmMsg) {
        if (!targetCourseStructure || !targetCourseStructure.course) return;
        const cid = targetCourseStructure.course.id;
        if (activeDeleteJobId > 0 && activeDeleteCourseId === cid) {
            alert('È già in corso un\'eliminazione su questo corso (Job #' + activeDeleteJobId + '). Attendi il completamento.');
            return;
        }
        if (!confirm(confirmMsg)) {
            return;
        }
        try {
            const resp = await fetchJson({
                action: 'deletecoursetarget',
                courseid: cid,
                targettype: targettype,
                targetid: targetid,
                targetname: targetname
            });
            if (resp.ok && resp.queued && resp.jobid) {
                activeDeleteJobId = resp.jobid;
                activeDeleteCourseId = cid;
                selectedDeleteTargets = [];
                if (activeUpdateTarget) {
                    activeUpdateTarget = null;
                    updateActiveTargetBanner();
                }
                updateBulkDeleteBar();
                setJobsExpanded(true);
                updateExistingCourseLockBanner();
                renderExistingCourseTree();
                await loadJobs();
            } else {
                alert((resp && resp.error) ? resp.error : 'Impossibile avviare l\'eliminazione.');
            }
        } catch (err) {
            alert('Errore di rete durante l\'accodamento dell\'eliminazione.');
        }
    }

    function syncTreeSelectionButtons() {
        if (!treeEl) return;
        const sm = getScanMode();
        treeEl.querySelectorAll('.cg-add-btn').forEach(function(btn) {
            const rel = btn.getAttribute('data-relpath') || '';
            const isSelected = (sm === 'standard') && selectedPlan.some(function(s) {
                return s.source_relpath === rel || s.relpath === rel;
            });
            if (isSelected) {
                btn.textContent = '✓ Selezionato';
                btn.classList.remove('btn-outline-primary');
                btn.classList.add('btn-success');
                btn.title = 'Clicca di nuovo per deselezionare e rimuovere questa cartella';
            } else {
                btn.textContent = (sm === 'discovery') ? '+ Analizza' : '+ Seleziona';
                btn.classList.remove('btn-success');
                btn.classList.add('btn-outline-primary');
                btn.title = '';
            }
        });
        if (clearPlanBtn) {
            clearPlanBtn.style.display = selectedPlan.length > 0 ? '' : 'none';
        }
    }

    function escHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function getActionMode() {
        const el = document.querySelector('input[name="actionmode"]:checked');
        return el ? el.value : 'create';
    }

    function getScanMode() {
        const el = document.querySelector('input[name="scanmode"]:checked');
        return el ? el.value : 'standard';
    }

    async function fetchJson(params) {
        const body = new URLSearchParams(Object.assign({ sesskey: sesskey }, params));
        const res = await fetch(ajaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: body.toString()
        });
        return await res.json();
    }

    // Operation mode switch: Create vs Update existing course.
    document.querySelectorAll('input[name="actionmode"]').forEach(function(radio) {
        radio.addEventListener('change', function() {
            const mode = getActionMode();
            document.getElementById('cg-op-create-lbl').classList.toggle('active', mode === 'create');
            document.getElementById('cg-op-update-lbl').classList.toggle('active', mode === 'update');
            createFields.style.display = (mode === 'create') ? '' : 'none';
            updateFields.style.display = (mode === 'update') ? '' : 'none';
            submitBtn.textContent = (mode === 'update')
                ? 'Avvia Aggiornamento Corso in Background'
                : 'Avvia Generazione in Background';
            renderSelectedPlan();
        });
    });

    // Scan mode switch: Standard vs Discovery.
    document.querySelectorAll('input[name="scanmode"]').forEach(function(radio) {
        radio.addEventListener('change', function() {
            const sm = getScanMode();
            treeActionLabel.textContent = (sm === 'discovery')
                ? '+ Analizza (Discovery)'
                : '+ Seleziona (Standard)';
            syncTreeSelectionButtons();
        });
    });

    if (clearPlanBtn) {
        clearPlanBtn.addEventListener('click', function() {
            selectedPlan = [];
            if (discoveryPanel) discoveryPanel.style.display = 'none';
            renderSelectedPlan();
            syncTreeSelectionButtons();
        });
    }

    if (quickDiffBtn) {
        quickDiffBtn.addEventListener('click', async function() {
            const cid = targetCourseSelect ? (parseInt(targetCourseSelect.value, 10) || 0) : 0;
            if (cid <= 0) {
                alert('Seleziona prima un corso esistente.');
                return;
            }
            const explicitPaths = Array.from(new Set(selectedPlan.map(s => s.source_relpath || s.relpath).filter(Boolean)));
            quickDiffBtn.disabled = true;
            const origText = quickDiffBtn.textContent;
            quickDiffBtn.textContent = 'Analisi novità…';
            try {
                const resp = await fetchJson({
                    action: 'diffcourse',
                    courseid: cid,
                    paths_json: JSON.stringify(explicitPaths)
                });
                const renderDiffAudit = function(data) {
                    if (!diffAuditBox) return;
                    const presentCnt = data.skipped_existing_count || 0;
                    const newCnt = data.new_activities_count || 0;
                    const extraCnt = data.new_extra_files_count || 0;
                    const missCnt = data.missing_in_repo_count || 0;
                    const missList = Array.isArray(data.missing_in_repo) ? data.missing_in_repo : [];
                    let html = '<div class="d-flex flex-wrap align-items-center" style="gap:8px;">'
                        + '<span class="badge bg-success text-white px-2 py-1">✓ Presenti in entrambi: ' + presentCnt + '</span>'
                        + '<span class="badge ' + (newCnt > 0 ? 'bg-primary' : 'bg-secondary') + ' text-white px-2 py-1">+ Mancanti nel corso (standard): ' + newCnt + '</span>'
                        + (extraCnt > 0 ? ('<span class="badge bg-info text-white px-2 py-1">? Extra nel repository: ' + extraCnt + '</span>') : '')
                        + '<span class="badge ' + (missCnt > 0 ? 'bg-danger' : 'bg-secondary') + ' text-white px-2 py-1">⚠ Nel corso ma assenti nel repository: ' + missCnt + '</span>'
                        + '</div>';
                    if (missCnt > 0 && missList.length > 0) {
                        html += '<details class="mt-2"><summary style="cursor:pointer;"><strong>Mostra file nel corso non trovati nel repository (' + missCnt + ')</strong></summary>'
                            + '<div class="table-responsive mt-1" style="max-height:220px; overflow-y:auto;">'
                            + '<table class="table table-sm table-bordered mb-0" style="font-size:12px;">'
                            + '<thead><tr><th>Sezione / Modulo</th><th>Attività</th><th>Percorso mancante nel repository</th></tr></thead><tbody>'
                            + missList.map(function(item) {
                                const loc = item.section_name + (item.subsection_name ? (' → ' + item.subsection_name) : '');
                                return '<tr><td>' + escHtml(loc) + '</td><td>' + escHtml(item.name) + ' <span class="text-muted">[' + escHtml(item.modname) + ']</span></td><td><code>' + escHtml(item.ref) + '</code></td></tr>';
                            }).join('')
                            + '</tbody></table></div>'
                            + (missCnt > missList.length ? ('<div class="small text-muted mt-1">Mostrati i primi ' + missList.length + ' di ' + missCnt + '.</div>') : '')
                            + '</details>';
                    }
                    diffAuditBox.innerHTML = html;
                    diffAuditBox.style.display = '';
                };

                if (!resp.ok) {
                    if (diffAuditBox) diffAuditBox.style.display = 'none';
                    if (diffSummaryBanner) {
                        diffSummaryBanner.style.display = '';
                        diffSummaryBanner.className = 'alert alert-danger py-1 px-2 mb-2';
                        diffSummaryBanner.textContent = resp.error || 'Impossibile confrontare il corso con il repository.';
                    } else {
                        alert(resp.error || 'Impossibile confrontare il corso con il repository.');
                    }
                } else if (!resp.subjects || resp.subjects.length === 0) {
                    renderDiffAudit(resp);
                    if (diffSummaryBanner) {
                        diffSummaryBanner.style.display = '';
                        diffSummaryBanner.className = (resp.missing_in_repo_count || 0) > 0 ? 'alert alert-warning py-1 px-2 mb-2' : 'alert alert-success py-1 px-2 mb-2';
                        diffSummaryBanner.textContent = (resp.missing_in_repo_count || 0) > 0
                            ? ('⚠ Nessun nuovo file nel repository, ma ' + resp.missing_in_repo_count + ' link del corso non risultano più nel repository.')
                            : ('✓ Corso già allineato! Cartelle verificate: ' + (resp.scanned_paths || []).join(', ') + ' (' + (resp.skipped_existing_count || 0) + ' risorse già presenti).');
                    }
                } else {
                    renderDiffAudit(resp);
                    selectedPlan = [];
                    addInspectedStandardFolder({
                        relpath: '',
                        subjects: resp.subjects
                    });
                    const extraCnt = resp.new_extra_files_count || 0;
                    const newCnt = resp.new_activities_count || 0;
                    const missCnt = resp.missing_in_repo_count || 0;
                    if (diffSummaryBanner) {
                        diffSummaryBanner.style.display = '';
                        diffSummaryBanner.className = 'alert alert-info py-1 px-2 mb-2';
                        diffSummaryBanner.textContent = '⚡ Trovati ' + newCnt + ' nuovi elementi standard'
                            + (extraCnt > 0 ? (' e ' + extraCnt + ' file extra da verificare') : '')
                            + (missCnt > 0 ? (' — ⚠ ' + missCnt + ' link del corso non più presenti nel repo') : '')
                            + ' in: ' + (resp.scanned_paths || []).join(', ')
                            + ' (' + (resp.skipped_existing_count || 0) + ' già presenti saltati).';
                    }
                }
            } catch (err) {
                alert('Errore di rete durante l\'aggiornamento rapido.');
            }
            quickDiffBtn.textContent = origText;
            quickDiffBtn.disabled = false;
        });
    }

    function updateTargetBackupBtn(courseId, explicitUrl) {
        const cid = parseInt(courseId, 10) || 0;
        if (quickDiffBtn) {
            quickDiffBtn.disabled = (cid <= 0);
        }
        if (!targetCourseBackupBtn) return;
        if (cid > 0) {
            const url = explicitUrl || (backupBaseUrl + (backupBaseUrl.indexOf('?') === -1 ? '?id=' : '&id=') + cid);
            targetCourseBackupBtn.href = url;
            targetCourseBackupBtn.classList.remove('disabled');
            targetCourseBackupBtn.setAttribute('aria-disabled', 'false');
            targetCourseBackupBtn.removeAttribute('tabindex');
            targetCourseBackupBtn.title = 'Apri la procedura di backup di Moodle in una nuova scheda prima di modificare il corso';
        } else {
            targetCourseBackupBtn.href = '#';
            targetCourseBackupBtn.classList.add('disabled');
            targetCourseBackupBtn.setAttribute('aria-disabled', 'true');
            targetCourseBackupBtn.setAttribute('tabindex', '-1');
            targetCourseBackupBtn.title = 'Seleziona prima un corso per aprire la procedura di backup di Moodle';
        }
    }
    if (targetCourseBackupBtn) {
        targetCourseBackupBtn.addEventListener('click', function(e) {
            if (this.getAttribute('aria-disabled') === 'true') {
                e.preventDefault();
            }
        });
    }
    if (targetCourseSelect) {
        updateTargetBackupBtn(targetCourseSelect.value);
    }

    // Filter existing courses dropdown.
    if (courseFilterInput && targetCourseSelect) {
        const allOptions = Array.from(targetCourseSelect.options).map(o => ({ value: o.value, text: o.textContent }));
        courseFilterInput.addEventListener('input', function() {
            const q = this.value.trim().toLowerCase();
            const cur = targetCourseSelect.value;
            targetCourseSelect.innerHTML = '';
            allOptions.forEach(function(opt) {
                if (opt.value === '0' || opt.text.toLowerCase().indexOf(q) !== -1) {
                    const o = document.createElement('option');
                    o.value = opt.value;
                    o.textContent = opt.text;
                    if (opt.value === cur) o.selected = true;
                    targetCourseSelect.appendChild(o);
                }
            });
            if (targetCourseSelect.value !== cur) {
                updateTargetBackupBtn(targetCourseSelect.value);
            }
        });
    }

    function updateActiveTargetBanner() {
        if (!activeTargetBanner || !activeTargetText || !clearActiveTargetBtn) return;
        if (!activeUpdateTarget) {
            activeTargetBanner.className = 'alert alert-secondary py-1 px-2 mb-2 d-flex justify-content-between align-items-center flex-wrap';
            activeTargetText.innerHTML = 'Destinazione predefinita: <strong>+ Nuova sezione in fondo</strong> (clicca su una sezione, modulo o attività qui sotto per fissarla come destinazione attiva)';
            clearActiveTargetBtn.style.display = 'none';
        } else {
            activeTargetBanner.className = 'alert alert-success py-1 px-2 mb-2 d-flex justify-content-between align-items-center flex-wrap';
            activeTargetText.innerHTML = '<strong>✓ Destinazione attiva:</strong> ' + escHtml(activeUpdateTarget.label) + ' <small class="text-muted">(applicata agli elementi selezionati e alle prossime cartelle che aggiungerai)</small>';
            clearActiveTargetBtn.style.display = '';
        }
    }

    function applyTargetToSubject(subj, tgt) {
        if (!tgt) return;
        subj.target_sectionnum = tgt.secnum;
        subj.target_position = 0;
        (subj.modules || []).forEach(function(m) {
            if (tgt.type === 'section') {
                m.target_sectionnum = -1;
                m.position = 'end';
                m.before_cmid = 0;
            } else if (tgt.type === 'subsection') {
                m.target_sectionnum = tgt.modsecnum;
                m.position = 'end';
                m.before_cmid = 0;
            } else if (tgt.type === 'before') {
                m.target_sectionnum = tgt.modsecnum;
                m.position = 'before';
                m.before_cmid = tgt.before_cmid;
            }
            (m.activities || []).forEach(function(act) {
                act.target_sectionnum = -3;
                act.position = '';
                act.before_cmid = 0;
            });
        });
    }

    function setActiveUpdateTarget(tgt) {
        activeUpdateTarget = tgt;
        if (tgt && selectedPlan.length > 0) {
            selectedPlan.forEach(function(s) {
                applyTargetToSubject(s, tgt);
            });
        }
        updateActiveTargetBanner();
        renderExistingCourseTree();
        renderSelectedPlan();
    }

    if (clearActiveTargetBtn) {
        clearActiveTargetBtn.addEventListener('click', function() {
            activeUpdateTarget = null;
            selectedPlan.forEach(function(s) {
                s.target_sectionnum = -1;
                s.target_position = 0;
                (s.modules || []).forEach(function(m) {
                    m.target_sectionnum = -1;
                    m.position = 'end';
                    m.before_cmid = 0;
                });
            });
            updateActiveTargetBanner();
            renderExistingCourseTree();
            renderSelectedPlan();
        });
    }

    function renderExistingCourseTree(expandAllState) {
        if (!existingCourseBox || !existingCourseTree) return;
        if (!targetCourseStructure || !targetCourseStructure.sections) {
            existingCourseBox.style.display = 'none';
            existingCourseTree.innerHTML = '';
            return;
        }
        existingCourseBox.style.display = '';
        existingCourseTitle.textContent = targetCourseStructure.course.fullname + ' (' + targetCourseStructure.course.shortname + ')';
        if (existingCourseLink && targetCourseStructure.course.courseurl) {
            existingCourseLink.href = targetCourseStructure.course.courseurl;
        }

        const curCid = targetCourseStructure.course.id;
        const isCourseLocked = !!(activeDeleteJobId > 0 && activeDeleteCourseId === curCid) || existingCourseBusy;
        const q = existingFilterInput ? existingFilterInput.value.trim().toLowerCase() : '';
        existingCourseTree.innerHTML = '';

        let visibleSections = 0;
        targetCourseStructure.sections.forEach(function(sec) {
            if (typeof expandAllState === 'boolean') {
                sec._expanded = expandAllState;
                (sec.subsections || []).forEach(function(sub) { sub._expanded = expandAllState; });
            }

            const secMatch = !q || sec.name.toLowerCase().indexOf(q) !== -1;
            const matchingDirect = (sec.activities || []).filter(a => !q || secMatch || a.name.toLowerCase().indexOf(q) !== -1 || a.modname.toLowerCase().indexOf(q) !== -1);
            const matchingSubs = (sec.subsections || []).filter(function(sub) {
                if (!q || secMatch || sub.name.toLowerCase().indexOf(q) !== -1) return true;
                return (sub.activities || []).some(a => a.name.toLowerCase().indexOf(q) !== -1 || a.modname.toLowerCase().indexOf(q) !== -1);
            });

            if (q && !secMatch && matchingDirect.length === 0 && matchingSubs.length === 0) {
                return;
            }
            visibleSections++;
            const isSecExpanded = q ? true : !!sec._expanded;

            const isSecActive = !!(activeUpdateTarget && activeUpdateTarget.secnum === sec.sectionnum);
            const secCard = document.createElement('div');
            secCard.className = 'border rounded mb-2 ' + (isSecActive ? 'border-success bg-white' : 'bg-white');
            if (isSecActive) secCard.style.boxShadow = '0 0 0 2px rgba(40,167,69,0.25)';

            const secHead = document.createElement('div');
            secHead.className = 'd-flex align-items-center justify-content-between px-2 py-1 border-bottom flex-wrap ' + (isSecActive ? 'bg-success text-white' : 'bg-light');
            secHead.style.gap = '6px';

            const left = document.createElement('div');
            left.className = 'd-flex align-items-center';
            left.style.gap = '6px';

            if (sec.sectionnum > 0 && !isCourseLocked) {
                const secHandle = document.createElement('span');
                secHandle.className = 'cg-drag-handle' + (isSecActive ? ' text-white' : '');
                secHandle.textContent = '⋮⋮';
                secHandle.title = 'Trascina per riordinare questa sezione nel corso';
                attachHandleDrag(secCard, secHandle, function(e) {
                    existingDragState = { type: 'section', id: sec.sectionid };
                    e.dataTransfer.effectAllowed = 'move';
                    e.dataTransfer.setData('text/plain', 'sec:' + sec.sectionid);
                }, function() {
                    existingDragState = null;
                    clearDropHighlights(existingCourseTree);
                });
                left.appendChild(secHandle);

                secCard.addEventListener('dragover', function(e) {
                    if (!existingDragState) return;
                    if (existingDragState.type === 'section' && existingDragState.id !== sec.sectionid) {
                        e.preventDefault();
                        const rect = secCard.getBoundingClientRect();
                        secCard.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                        secCard.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
                    } else if (existingDragState.type === 'subsection' || existingDragState.type === 'activity') {
                        e.preventDefault();
                        secHead.classList.add('cg-drag-over');
                    }
                });
                secCard.addEventListener('dragleave', function(e) {
                    if (!secCard.contains(e.relatedTarget)) {
                        secCard.classList.remove('cg-drop-before', 'cg-drop-after');
                        secHead.classList.remove('cg-drag-over');
                    }
                });
                secCard.addEventListener('drop', function(e) {
                    if (!existingDragState) return;
                    e.preventDefault();
                    e.stopPropagation();
                    const isBefore = secCard.classList.contains('cg-drop-before');
                    clearDropHighlights(existingCourseTree);
                    const ds = existingDragState;
                    existingDragState = null;
                    if (ds.type === 'section' && ds.id !== sec.sectionid) {
                        performExistingCourseMove('section', ds.id, 'section', sec.sectionid, isBefore ? 'before' : 'after');
                    } else if (ds.type === 'subsection' || ds.type === 'activity') {
                        performExistingCourseMove(ds.type, ds.id, 'section', sec.sectionid, 'end');
                    }
                });
            }

            const expBtn = document.createElement('button');
            expBtn.type = 'button';
            expBtn.className = 'btn btn-sm btn-outline-secondary';
            expBtn.style.padding = '0px 6px';
            expBtn.textContent = isSecExpanded ? '▼' : '▶';
            expBtn.onclick = function() {
                sec._expanded = !sec._expanded;
                renderExistingCourseTree();
            };

            if (sec.sectionnum > 0) {
                const secDelChk = document.createElement('input');
                secDelChk.type = 'checkbox';
                secDelChk.disabled = isCourseLocked;
                secDelChk.title = 'Seleziona sezione per eliminazione multipla';
                secDelChk.checked = selectedDeleteTargets.some(t => t.type === 'section' && t.id === sec.sectionid);
                secDelChk.onchange = function() {
                    toggleDeleteTarget('section', sec.sectionid, sec.name, this.checked);
                };
                left.appendChild(secDelChk);
            }

            const titleSpan = document.createElement('span');
            titleSpan.className = 'font-weight-bold';
            titleSpan.style.cursor = 'pointer';
            titleSpan.textContent = sec.name + (sec.visible === 0 ? ' (nascosta)' : '');
            titleSpan.onclick = function() {
                sec._expanded = !sec._expanded;
                renderExistingCourseTree();
            };

            const countSpan = document.createElement('small');
            countSpan.className = isSecActive ? 'text-white-50' : 'text-muted';
            countSpan.textContent = '(' + (sec.subsections ? sec.subsections.length : 0) + ' moduli, ' + (sec.total_activities || 0) + ' attività)';

            left.appendChild(expBtn);
            left.appendChild(titleSpan);
            left.appendChild(countSpan);

            const isExactSecOnly = !!(activeUpdateTarget && activeUpdateTarget.type === 'section' && activeUpdateTarget.secnum === sec.sectionnum);
            const secRight = document.createElement('div');
            secRight.className = 'd-flex align-items-center';
            secRight.style.gap = '6px';

            const pickSecBtn = document.createElement('button');
            pickSecBtn.type = 'button';
            pickSecBtn.className = isExactSecOnly ? 'btn btn-sm btn-light font-weight-bold text-success' : (isSecActive ? 'btn btn-sm btn-outline-light' : 'btn btn-sm btn-outline-primary');
            pickSecBtn.textContent = isExactSecOnly ? '✓ Sezione attiva' : 'Usa questa sezione';
            pickSecBtn.title = 'Imposta questa sezione come destinazione (i moduli aggiunti diventeranno nuove sottosezioni in questa sezione)';
            pickSecBtn.onclick = function() {
                setActiveUpdateTarget({
                    type: 'section',
                    secnum: sec.sectionnum,
                    modsecnum: -1,
                    before_cmid: 0,
                    label: 'Sezione "' + sec.name + '" (nuovi moduli dentro questa sezione)'
                });
            };
            secRight.appendChild(pickSecBtn);

            if (sec.sectionnum > 0) {
                const delSecBtn = document.createElement('button');
                delSecBtn.type = 'button';
                delSecBtn.className = isSecActive ? 'btn btn-sm btn-danger' : 'btn btn-sm btn-outline-danger';
                delSecBtn.textContent = '🗑 Elimina';
                delSecBtn.disabled = isCourseLocked;
                delSecBtn.title = 'Avvia l\'eliminazione in background di questa materia/sezione dal corso';
                delSecBtn.onclick = function() {
                    queueDeleteExistingTarget(
                        'section',
                        sec.sectionid,
                        sec.name,
                        'ATTENZIONE: vuoi eliminare definitivamente in background la sezione "' + sec.name + '" e tutti i suoi moduli/attività (' + (sec.total_activities || 0) + ') dal corso?\n\nLe altre modifiche resteranno bloccate fino al completamento.'
                    );
                };
                secRight.appendChild(delSecBtn);
            }

            secHead.appendChild(left);
            secHead.appendChild(secRight);
            secCard.appendChild(secHead);

            if (isSecExpanded) {
                const secBody = document.createElement('div');
                secBody.className = 'p-2';

                if (matchingDirect.length > 0) {
                    const dirList = document.createElement('div');
                    dirList.className = 'mb-2 pl-2';
                    matchingDirect.forEach(function(a) {
                        const isBeforeDirect = !!(activeUpdateTarget && activeUpdateTarget.type === 'before' && activeUpdateTarget.before_cmid === a.cmid);
                        const row = document.createElement('div');
                        row.className = 'small py-1 px-1 border-bottom d-flex align-items-center justify-content-between' + (isBeforeDirect ? ' bg-info text-white rounded' : '');
                        const leftA = document.createElement('span');
                        leftA.className = 'd-flex align-items-center';
                        leftA.style.gap = '4px';
                        if (!isCourseLocked) {
                            const aHandle = document.createElement('span');
                            aHandle.className = 'cg-drag-handle' + (isBeforeDirect ? ' text-white' : '');
                            aHandle.textContent = '⋮⋮';
                            aHandle.title = 'Trascina per spostare questa attività nel corso';
                            attachHandleDrag(row, aHandle, function(e) {
                                e.stopPropagation();
                                existingDragState = { type: 'activity', id: a.cmid };
                                e.dataTransfer.effectAllowed = 'move';
                                e.dataTransfer.setData('text/plain', 'act:' + a.cmid);
                            }, function() {
                                existingDragState = null;
                                clearDropHighlights(existingCourseTree);
                            });
                            leftA.appendChild(aHandle);
                            row.addEventListener('dragover', function(e) {
                                if (!existingDragState || existingDragState.type === 'section' || existingDragState.id === a.cmid) return;
                                e.preventDefault();
                                e.stopPropagation();
                                const rect = row.getBoundingClientRect();
                                row.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                                row.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
                            });
                            row.addEventListener('dragleave', function() {
                                row.classList.remove('cg-drop-before', 'cg-drop-after');
                            });
                            row.addEventListener('drop', function(e) {
                                if (!existingDragState || existingDragState.type === 'section' || existingDragState.id === a.cmid) return;
                                e.preventDefault();
                                e.stopPropagation();
                                const isBefore = row.classList.contains('cg-drop-before');
                                clearDropHighlights(existingCourseTree);
                                const ds = existingDragState;
                                existingDragState = null;
                                performExistingCourseMove(ds.type, ds.id, 'activity', a.cmid, isBefore ? 'before' : 'after');
                            });
                        }
                        const txtA = document.createElement('span');
                        txtA.innerHTML = '<span class="badge badge-secondary bg-secondary text-white mr-1">' + escHtml(a.modname) + '</span> ' +
                            escHtml(a.name) + (a.visible === 0 ? ' <em class="text-muted">(nascosto)</em>' : '');
                        leftA.appendChild(txtA);
                        const btnA = document.createElement('button');
                        btnA.type = 'button';
                        btnA.className = isBeforeDirect ? 'btn btn-sm btn-light text-info font-weight-bold py-0 px-1' : 'btn btn-sm btn-outline-info py-0 px-1';
                        btnA.style.fontSize = '11px';
                        btnA.textContent = isBeforeDirect ? '✓ Prima di questa' : 'Inserisci prima di questa';
                        btnA.onclick = function() {
                            setActiveUpdateTarget({
                                type: 'before',
                                secnum: sec.sectionnum,
                                modsecnum: sec.sectionnum,
                                before_cmid: a.cmid,
                                label: 'Sezione "' + sec.name + '" → prima di "' + a.name + '"'
                            });
                        };
                        row.appendChild(leftA);
                        row.appendChild(btnA);
                        dirList.appendChild(row);
                    });
                    secBody.appendChild(dirList);
                }

                if (matchingSubs.length > 0) {
                    matchingSubs.forEach(function(sub) {
                        const isSubActive = !!(activeUpdateTarget && activeUpdateTarget.modsecnum === sub.sectionnum);
                        const isExactSubOnly = !!(activeUpdateTarget && activeUpdateTarget.type === 'subsection' && activeUpdateTarget.modsecnum === sub.sectionnum);
                        const isSubExpanded = q ? true : !!sub._expanded;
                        const subBox = document.createElement('div');
                        subBox.className = 'border rounded mb-1 ml-2' + (isSubActive ? ' border-success' : '');

                        const subHead = document.createElement('div');
                        subHead.className = 'd-flex align-items-center justify-content-between px-2 py-1 flex-wrap ' + (isSubActive ? 'bg-success text-white' : 'bg-light');
                        subHead.style.gap = '6px';

                        const sLeft = document.createElement('div');
                        sLeft.className = 'd-flex align-items-center';
                        sLeft.style.gap = '6px';

                        if (!isCourseLocked) {
                            const subHandle = document.createElement('span');
                            subHandle.className = 'cg-drag-handle' + (isSubActive ? ' text-white' : '');
                            subHandle.textContent = '⋮⋮';
                            subHandle.title = 'Trascina per spostare questo modulo nel corso';
                            attachHandleDrag(subBox, subHandle, function(e) {
                                e.stopPropagation();
                                existingDragState = { type: 'subsection', id: sub.cmid };
                                e.dataTransfer.effectAllowed = 'move';
                                e.dataTransfer.setData('text/plain', 'sub:' + sub.cmid);
                            }, function() {
                                existingDragState = null;
                                clearDropHighlights(existingCourseTree);
                            });
                            sLeft.appendChild(subHandle);

                            subBox.addEventListener('dragover', function(e) {
                                if (!existingDragState || existingDragState.type === 'section') return;
                                if (existingDragState.type === 'subsection' && existingDragState.id === sub.cmid) return;
                                e.preventDefault();
                                e.stopPropagation();
                                if (existingDragState.type === 'subsection') {
                                    const rect = subBox.getBoundingClientRect();
                                    subBox.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                                    subBox.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
                                } else {
                                    subHead.classList.add('cg-drag-over');
                                }
                            });
                            subBox.addEventListener('dragleave', function(e) {
                                if (!subBox.contains(e.relatedTarget)) {
                                    subBox.classList.remove('cg-drop-before', 'cg-drop-after');
                                    subHead.classList.remove('cg-drag-over');
                                }
                            });
                            subBox.addEventListener('drop', function(e) {
                                if (!existingDragState || existingDragState.type === 'section') return;
                                e.preventDefault();
                                e.stopPropagation();
                                const isBefore = subBox.classList.contains('cg-drop-before');
                                clearDropHighlights(existingCourseTree);
                                const ds = existingDragState;
                                existingDragState = null;
                                if (ds.type === 'subsection' && ds.id !== sub.cmid) {
                                    performExistingCourseMove('subsection', ds.id, 'subsection', sub.cmid, isBefore ? 'before' : 'after');
                                } else if (ds.type === 'activity') {
                                    performExistingCourseMove('activity', ds.id, 'section', sub.sectionid, 'end');
                                }
                            });
                        }

                        const sExpBtn = document.createElement('button');
                        sExpBtn.type = 'button';
                        sExpBtn.className = 'btn btn-sm btn-light border';
                        sExpBtn.style.padding = '0px 6px';
                        sExpBtn.textContent = isSubExpanded ? '▼' : '▶';
                        sExpBtn.onclick = function() {
                            sub._expanded = !sub._expanded;
                            renderExistingCourseTree();
                        };

                        const subDelChk = document.createElement('input');
                        subDelChk.type = 'checkbox';
                        subDelChk.disabled = isCourseLocked;
                        subDelChk.title = 'Seleziona modulo per eliminazione multipla';
                        subDelChk.checked = selectedDeleteTargets.some(t => t.type === 'subsection' && t.id === sub.cmid);
                        subDelChk.onchange = function() {
                            toggleDeleteTarget('subsection', sub.cmid, sub.name, this.checked);
                        };
                        sLeft.appendChild(subDelChk);

                        const sTitle = document.createElement('span');
                        sTitle.className = 'font-weight-bold small';
                        sTitle.style.cursor = 'pointer';
                        sTitle.textContent = '📂 ' + sub.name + ' (' + (sub.activities ? sub.activities.length : 0) + ' attività)';
                        sTitle.onclick = function() {
                            sub._expanded = !sub._expanded;
                            renderExistingCourseTree();
                        };

                        sLeft.appendChild(sExpBtn);
                        sLeft.appendChild(sTitle);

                        const subRight = document.createElement('div');
                        subRight.className = 'd-flex align-items-center';
                        subRight.style.gap = '6px';

                        const pickSubBtn = document.createElement('button');
                        pickSubBtn.type = 'button';
                        pickSubBtn.className = isExactSubOnly ? 'btn btn-sm btn-light text-success font-weight-bold' : (isSubActive ? 'btn btn-sm btn-outline-light' : 'btn btn-sm btn-outline-success');
                        pickSubBtn.textContent = isExactSubOnly ? '✓ Modulo attivo' : 'Inserisci in questo modulo';
                        pickSubBtn.onclick = function() {
                            setActiveUpdateTarget({
                                type: 'subsection',
                                secnum: sec.sectionnum,
                                modsecnum: sub.sectionnum,
                                before_cmid: 0,
                                label: 'Sezione "' + sec.name + '" → Modulo "' + sub.name + '"'
                            });
                        };
                        subRight.appendChild(pickSubBtn);

                        const delSubBtn = document.createElement('button');
                        delSubBtn.type = 'button';
                        delSubBtn.className = isSubActive ? 'btn btn-sm btn-danger' : 'btn btn-sm btn-outline-danger';
                        delSubBtn.textContent = '🗑';
                        delSubBtn.disabled = isCourseLocked;
                        delSubBtn.title = 'Avvia l\'eliminazione in background di questo modulo dal corso';
                        delSubBtn.onclick = function() {
                            queueDeleteExistingTarget(
                                'subsection',
                                sub.cmid,
                                sub.name,
                                'ATTENZIONE: vuoi eliminare definitivamente in background il modulo "' + sub.name + '" (' + (sub.activities ? sub.activities.length : 0) + ' attività) dal corso?\n\nLe altre modifiche resteranno bloccate fino al completamento.'
                            );
                        };
                        subRight.appendChild(delSubBtn);

                        subHead.appendChild(sLeft);
                        subHead.appendChild(subRight);
                        subBox.appendChild(subHead);

                        if (isSubExpanded) {
                            const subActs = (sub.activities || []).filter(a => !q || secMatch || sub.name.toLowerCase().indexOf(q) !== -1 || a.name.toLowerCase().indexOf(q) !== -1 || a.modname.toLowerCase().indexOf(q) !== -1);
                            const actBody = document.createElement('div');
                            actBody.className = 'px-3 py-1 bg-white';
                            if (subActs.length === 0) {
                                actBody.innerHTML = '<small class="text-muted">Modulo vuoto</small>';
                            } else {
                                subActs.forEach(function(a) {
                                    const isBeforeSubAct = !!(activeUpdateTarget && activeUpdateTarget.type === 'before' && activeUpdateTarget.before_cmid === a.cmid);
                                    const aRow = document.createElement('div');
                                    aRow.className = 'small py-1 px-1 border-bottom d-flex align-items-center justify-content-between' + (isBeforeSubAct ? ' bg-info text-white rounded' : '');
                                    const leftSubA = document.createElement('span');
                                    leftSubA.className = 'd-flex align-items-center';
                                    leftSubA.style.gap = '4px';
                                    if (!isCourseLocked) {
                                        const saHandle = document.createElement('span');
                                        saHandle.className = 'cg-drag-handle' + (isBeforeSubAct ? ' text-white' : '');
                                        saHandle.textContent = '⋮⋮';
                                        saHandle.title = 'Trascina per spostare questa attività nel corso';
                                        attachHandleDrag(aRow, saHandle, function(e) {
                                            e.stopPropagation();
                                            existingDragState = { type: 'activity', id: a.cmid };
                                            e.dataTransfer.effectAllowed = 'move';
                                            e.dataTransfer.setData('text/plain', 'act:' + a.cmid);
                                        }, function() {
                                            existingDragState = null;
                                            clearDropHighlights(existingCourseTree);
                                        });
                                        leftSubA.appendChild(saHandle);
                                        aRow.addEventListener('dragover', function(e) {
                                            if (!existingDragState || existingDragState.type !== 'activity' || existingDragState.id === a.cmid) return;
                                            e.preventDefault();
                                            e.stopPropagation();
                                            const rect = aRow.getBoundingClientRect();
                                            aRow.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                                            aRow.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
                                        });
                                        aRow.addEventListener('dragleave', function() {
                                            aRow.classList.remove('cg-drop-before', 'cg-drop-after');
                                        });
                                        aRow.addEventListener('drop', function(e) {
                                            if (!existingDragState || existingDragState.type !== 'activity' || existingDragState.id === a.cmid) return;
                                            e.preventDefault();
                                            e.stopPropagation();
                                            const isBefore = aRow.classList.contains('cg-drop-before');
                                            clearDropHighlights(existingCourseTree);
                                            const ds = existingDragState;
                                            existingDragState = null;
                                            performExistingCourseMove('activity', ds.id, 'activity', a.cmid, isBefore ? 'before' : 'after');
                                        });
                                    }
                                    const txtSubA = document.createElement('span');
                                    txtSubA.innerHTML = '<span class="badge badge-info bg-info text-white mr-1">' + escHtml(a.modname) + '</span> ' +
                                        escHtml(a.name) + (a.visible === 0 ? ' <em class="text-muted">(nascosto)</em>' : '');
                                    leftSubA.appendChild(txtSubA);
                                    const btnSubA = document.createElement('button');
                                    btnSubA.type = 'button';
                                    btnSubA.className = isBeforeSubAct ? 'btn btn-sm btn-light text-info font-weight-bold py-0 px-1' : 'btn btn-sm btn-outline-info py-0 px-1';
                                    btnSubA.style.fontSize = '11px';
                                    btnSubA.textContent = isBeforeSubAct ? '✓ Prima di questa' : 'Inserisci prima di questa';
                                    btnSubA.onclick = function() {
                                        setActiveUpdateTarget({
                                            type: 'before',
                                            secnum: sec.sectionnum,
                                            modsecnum: sub.sectionnum,
                                            before_cmid: a.cmid,
                                            label: 'Sezione "' + sec.name + '" → Modulo "' + sub.name + '" → prima di "' + a.name + '"'
                                        });
                                    };
                                    aRow.appendChild(leftSubA);
                                    aRow.appendChild(btnSubA);
                                    actBody.appendChild(aRow);
                                });
                            }
                            subBox.appendChild(actBody);
                        }

                        secBody.appendChild(subBox);
                    });
                } else if (matchingDirect.length === 0) {
                    secBody.innerHTML = '<small class="text-muted">Sezione vuota</small>';
                }

                secCard.appendChild(secBody);
            }

            existingCourseTree.appendChild(secCard);
        });

        if (visibleSections === 0) {
            existingCourseTree.innerHTML = '<div class="text-muted small text-center py-2">Nessuna sezione o attività corrispondente al filtro.</div>';
        }
    }

    if (existingFilterInput) {
        existingFilterInput.addEventListener('input', function() { renderExistingCourseTree(); });
    }
    if (existingExpandAllBtn) {
        existingExpandAllBtn.addEventListener('click', function() { renderExistingCourseTree(true); });
    }
    if (existingCollapseAllBtn) {
        existingCollapseAllBtn.addEventListener('click', function() { renderExistingCourseTree(false); });
    }

    if (existingRefreshBtn) {
        existingRefreshBtn.addEventListener('click', function() {
            const cid = targetCourseSelect ? (parseInt(targetCourseSelect.value, 10) || 0) : 0;
            if (cid > 0) refreshExistingCourseStructure(cid);
        });
    }

    if (targetCourseSelect) {
        targetCourseSelect.addEventListener('change', async function() {
            const cid = parseInt(this.value, 10) || 0;
            targetCourseStructure = null;
            activeUpdateTarget = null;
            if (diffSummaryBanner) diffSummaryBanner.style.display = 'none';
            if (diffAuditBox) diffAuditBox.style.display = 'none';
            updateTargetBackupBtn(cid);
            updateActiveTargetBanner();
            if (cid <= 0) {
                targetCourseInfo.textContent = 'Selezionando un corso vedrai qui sotto la sua struttura attuale (sezioni, moduli e attività già presenti).';
                updateExistingCourseLockBanner();
                renderExistingCourseTree();
                renderSelectedPlan();
                return;
            }
            await refreshExistingCourseStructure(cid);
        });
    }

    function setJobsExpanded(expanded) {
        jobsExpanded = !!expanded;
        if (jobsBody) {
            jobsBody.style.display = jobsExpanded ? '' : 'none';
        }
        if (jobsToggleIcon) {
            jobsToggleIcon.textContent = jobsExpanded ? '▼' : '▶';
        }
        if (jobsHeader) {
            jobsHeader.setAttribute('aria-expanded', jobsExpanded ? 'true' : 'false');
        }
    }

    if (jobsHeader) {
        jobsHeader.addEventListener('click', function(e) {
            if (e.target.closest('#cg-refresh-jobs')) {
                return;
            }
            setJobsExpanded(!jobsExpanded);
        });
    }

    // Background jobs polling.
    function renderJobs(jobs) {
        if (!jobs || jobs.length === 0) {
            jobsCard.style.display = 'none';
            return;
        }
        jobsCard.style.display = '';
        let hasActive = false;
        let activeCount = 0;
        let html = '<div class="list-group">';
        jobs.forEach(function(j) {
            if (j.status === 'pending' || j.status === 'running') {
                hasActive = true;
                activeCount++;
            }
            let badgeClass = 'badge-secondary bg-secondary text-white';
            let statusLabel = 'In coda';
            if (j.status === 'running') {
                badgeClass = 'badge-primary bg-primary text-white';
                statusLabel = 'In esecuzione (' + j.processed_items + '/' + j.total_items + ')';
            } else if (j.status === 'completed') {
                badgeClass = 'badge-success bg-success text-white';
                statusLabel = 'Completato';
            } else if (j.status === 'failed') {
                badgeClass = 'badge-danger bg-danger text-white';
                statusLabel = 'Errore';
            }
            let opTag = '<span class="badge badge-dark bg-dark text-white mr-1">Nuovo</span>';
            if (j.actionmode === 'update') {
                opTag = '<span class="badge badge-info bg-info text-white mr-1">Aggiorna</span>';
            } else if (j.actionmode === 'delete') {
                opTag = '<span class="badge badge-danger bg-danger text-white mr-1">Elimina</span>';
            }

            html += '<div class="list-group-item">';
            html += '<div class="d-flex justify-content-between align-items-center flex-wrap">';
            html += '<div>' + opTag + '<strong>#' + j.id + ' ' + escHtml(j.coursename) + '</strong> <small class="text-muted">(' + escHtml(j.timecreated) + ')</small></div>';
            html += '<div><span class="badge ' + badgeClass + '">' + escHtml(statusLabel) + '</span>';
            if (j.status === 'completed' && j.courseurl) {
                html += ' <a href="' + escHtml(j.courseurl) + '" target="_blank" class="btn btn-sm btn-success ml-2">Apri corso</a>';
                html += ' <a href="' + escHtml(j.backupurl) + '" target="_blank" class="btn btn-sm btn-outline-primary ml-1">Esporta .mbz</a>';
            }
            html += '</div></div>';
            if (j.status === 'pending' || j.status === 'running') {
                html += '<div class="cg-progress-wrap"><div class="cg-progress-bar" style="width:' + j.percent + '%"></div></div>';
            }
            if (j.progress_message) {
                html += '<div class="small text-muted mt-1">' + escHtml(j.progress_message) + '</div>';
            }
            if (j.status === 'failed' && j.error_message) {
                html += '<div class="small text-danger mt-1">' + escHtml(j.error_message) + '</div>';
            }
            html += '</div>';
        });
        html += '</div>';
        jobsList.innerHTML = html;

        if (jobsSummary) {
            const tot = jobs.length;
            if (activeCount > 0) {
                jobsSummary.className = 'badge badge-primary bg-primary text-white';
                jobsSummary.textContent = tot + (tot === 1 ? ' lavoro' : ' lavori') + ' (' + activeCount + ' in corso)';
            } else {
                jobsSummary.className = 'badge badge-secondary bg-secondary text-white';
                jobsSummary.textContent = tot + (tot === 1 ? ' lavoro' : ' lavori');
            }
        }

        // Track active/completed background deletion jobs for the selected course and auto-refresh structure.
        const activeDel = jobs.find(j => j.actionmode === 'delete' && (j.status === 'pending' || j.status === 'running'));
        if (activeDel) {
            const changed = (activeDeleteJobId !== activeDel.id || activeDeleteCourseId !== (activeDel.courseid || 0));
            activeDeleteJobId = activeDel.id;
            activeDeleteCourseId = activeDel.courseid || 0;
            updateExistingCourseLockBanner();
            updateBulkDeleteBar();
            if (changed) {
                renderExistingCourseTree();
            }
        } else if (activeDeleteJobId > 0) {
            const finishedDel = jobs.find(j => j.id === activeDeleteJobId);
            const refreshCid = activeDeleteCourseId;
            activeDeleteJobId = 0;
            activeDeleteCourseId = 0;
            if (finishedDel && targetCourseStructure && targetCourseStructure.course && targetCourseStructure.course.id === refreshCid) {
                refreshExistingCourseStructure(refreshCid);
            } else {
                updateExistingCourseLockBanner();
                updateBulkDeleteBar();
            }
        }

        if (hasActive && !pollTimer) {
            pollTimer = setInterval(loadJobs, 3000);
        } else if (!hasActive && pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    async function loadJobs() {
        try {
            const resp = await fetchJson({ action: 'jobs' });
            if (resp.ok) {
                renderJobs(resp.jobs);
            }
        } catch (e) {}
    }

    if (refreshJobsBtn) {
        refreshJobsBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            loadJobs();
        });
    }
    loadJobs();

    // Save / Restore / Discard partial draft in Moodledata.
    if (saveDraftBtn) {
        saveDraftBtn.addEventListener('click', async function() {
            saveDraftBtn.disabled = true;
            const draft = {
                actionmode: getActionMode(),
                scanmode: getScanMode(),
                coursename: document.getElementById('cg-coursename').value,
                shortname: document.getElementById('cg-shortname').value,
                categoryid: document.getElementById('cg-categoryid').value,
                courseformat: document.getElementById('cg-format').value,
                targetcourseid: targetCourseSelect ? targetCourseSelect.value : '0',
                selectedPlan: selectedPlan
            };
            const resp = await fetchJson({ action: 'savedraft', draft_json: JSON.stringify(draft) });
            saveDraftBtn.disabled = false;
            if (resp.ok) {
                alert('Stato parziale salvato in MoodleData (' + resp.saved_at + ').');
            } else {
                alert(resp.error || 'Errore durante il salvataggio della bozza.');
            }
        });
    }

    if (restoreDraftBtn) {
        restoreDraftBtn.addEventListener('click', async function() {
            const resp = await fetchJson({ action: 'loaddraft' });
            if (!resp.ok || !resp.draft) {
                alert('Nessuna bozza trovata.');
                return;
            }
            const d = resp.draft;
            if (d.actionmode) {
                const r = document.querySelector('input[name="actionmode"][value="' + d.actionmode + '"]');
                if (r) { r.checked = true; r.dispatchEvent(new Event('change')); }
            }
            if (d.scanmode) {
                const s = document.querySelector('input[name="scanmode"][value="' + d.scanmode + '"]');
                if (s) { s.checked = true; s.dispatchEvent(new Event('change')); }
            }
            if (d.coursename !== undefined) document.getElementById('cg-coursename').value = d.coursename;
            if (d.shortname !== undefined) document.getElementById('cg-shortname').value = d.shortname;
            if (d.categoryid !== undefined) document.getElementById('cg-categoryid').value = d.categoryid;
            if (d.courseformat !== undefined) document.getElementById('cg-format').value = d.courseformat;
            if (d.targetcourseid && targetCourseSelect) {
                targetCourseSelect.value = d.targetcourseid;
                targetCourseSelect.dispatchEvent(new Event('change'));
            }
            selectedPlan = Array.isArray(d.selectedPlan) ? d.selectedPlan : [];
            renderSelectedPlan();
            syncTreeSelectionButtons();
            if (draftBanner) draftBanner.style.display = 'none';
        });
    }

    if (discardDraftBtn) {
        discardDraftBtn.addEventListener('click', async function() {
            await fetchJson({ action: 'deletedraft' });
            if (draftBanner) draftBanner.style.display = 'none';
        });
    }

    // Repository lazy tree interactions (1-click toggle in Standard mode).
    if (treeEl) {
        treeEl.addEventListener('click', async function(e) {
            const addBtn = e.target.closest('.cg-add-btn');
            if (addBtn) {
                const relpath = addBtn.getAttribute('data-relpath');
                const force = (forceRescanChk && forceRescanChk.checked) ? 1 : 0;
                const sm = getScanMode();

                if (sm === 'standard') {
                    const already = selectedPlan.some(function(s) {
                        return s.source_relpath === relpath || s.relpath === relpath;
                    });
                    if (already) {
                        selectedPlan = selectedPlan.filter(function(s) {
                            return s.source_relpath !== relpath && s.relpath !== relpath;
                        });
                        renderSelectedPlan();
                        syncTreeSelectionButtons();
                        return;
                    }
                }

                addBtn.disabled = true;
                addBtn.textContent = 'Scansione...';
                try {
                    if (sm === 'discovery') {
                        const resp = await fetchJson({ action: 'discover', path: relpath, role: 'auto', force: force });
                        if (resp.ok && resp.data) {
                            openDiscoveryPanel(resp.data);
                            addBtn.textContent = 'Analizzato ✓';
                        } else {
                            alert(resp.error || 'Impossibile analizzare la cartella');
                            addBtn.textContent = '+ Analizza';
                        }
                    } else {
                        const resp = await fetchJson({ action: 'inspect', path: relpath, force: force });
                        if (resp.ok && resp.data) {
                            addInspectedStandardFolder(resp.data);
                            syncTreeSelectionButtons();
                        } else {
                            alert(resp.error || 'Impossibile leggere la cartella');
                            addBtn.textContent = '+ Seleziona';
                        }
                    }
                } catch (err) {
                    alert('Errore di rete');
                    addBtn.textContent = '+ Seleziona';
                }
                addBtn.disabled = false;
                return;
            }

            const toggleTarget = e.target.closest('[data-action="toggle"]');
            if (toggleTarget) {
                const li = toggleTarget.closest('li');
                const toggleBtn = li.querySelector(':scope > .cg-node-row > .cg-toggle');
                if (!toggleBtn || toggleBtn.classList.contains('empty')) {
                    return;
                }
                const relpath = li.getAttribute('data-relpath');
                let subUl = li.querySelector(':scope > ul');

                if (li.getAttribute('data-loaded') === '0') {
                    toggleBtn.textContent = '…';
                    const resp = await fetchJson({ action: 'listdir', path: relpath });
                    if (resp.ok) {
                        subUl = document.createElement('ul');
                        resp.dirs.forEach(function(d) {
                            const childLi = document.createElement('li');
                            childLi.setAttribute('data-relpath', d.relpath);
                            childLi.setAttribute('data-loaded', '0');
                            childLi.innerHTML =
                                '<div class="cg-node-row">' +
                                    '<span class="cg-toggle ' + (d.has_children ? '' : 'empty') + '" data-action="toggle">▶</span>' +
                                    '<span class="cg-folder-name" data-action="toggle">📁 ' + escHtml(d.name) + '</span>' +
                                    '<button type="button" class="btn btn-sm btn-outline-primary cg-add-btn" data-relpath="' + escHtml(d.relpath) + '">+ Seleziona</button>' +
                                '</div>';
                            subUl.appendChild(childLi);
                        });
                        li.appendChild(subUl);
                        li.setAttribute('data-loaded', '1');
                        toggleBtn.textContent = '▼';
                        syncTreeSelectionButtons();
                    } else {
                        toggleBtn.textContent = '▶';
                    }
                } else if (subUl) {
                    const isHidden = subUl.style.display === 'none';
                    subUl.style.display = isHidden ? '' : 'none';
                    toggleBtn.textContent = isHidden ? '▼' : '▶';
                }
            }
        });
    }

    // Discovery Panel rendering and application.
    function buildGroupRowHtml(g, onChangePrefix) {
        const modOptions = (g.allowed_modtypes && g.allowed_modtypes.length ? g.allowed_modtypes : Object.keys(availableMods))
            .filter(m => !!availableMods[m])
            .map(m => '<option value="' + escHtml(m) + '"' + (g.modtype === m ? ' selected' : '') + '>' + escHtml(availableMods[m]) + '</option>')
            .join('');

        return '' +
            '<td><strong>' + escHtml(g.pattern) + '</strong> <span class="badge badge-secondary bg-secondary text-white">' + g.count + '</span>' +
                (g.samples && g.samples.length ? '<br><small class="text-muted">Es: ' + escHtml(g.samples.join(', ')) + '</small>' : '') +
                (g.reason ? '<br><small class="text-info">' + escHtml(g.reason) + '</small>' : '') +
            '</td>' +
            '<td><select class="form-control form-control-sm ' + onChangePrefix + '-action" data-key="' + escHtml(g.key) + '">' +
                '<option value="use"' + (g.action === 'use' ? ' selected' : '') + '>Usa</option>' +
                '<option value="ignore"' + (g.action === 'ignore' ? ' selected' : '') + '>Ignora</option>' +
            '</select></td>' +
            '<td><select class="form-control form-control-sm ' + onChangePrefix + '-modtype" data-key="' + escHtml(g.key) + '">' + modOptions + '</select></td>' +
            '<td><select class="form-control form-control-sm ' + onChangePrefix + '-storage" data-key="' + escHtml(g.key) + '">' +
                '<option value="linked"' + (g.storage === 'linked' ? ' selected' : '') + '>Linkato (repository)</option>' +
                '<option value="embedded"' + (g.storage === 'embedded' ? ' selected' : '') + '>Incorporato (copiato)</option>' +
            '</select></td>' +
            '<td>' +
                '<select class="form-control form-control-sm mb-1 ' + onChangePrefix + '-trule" data-key="' + escHtml(g.key) + '">' +
                    '<option value="part"' + (g.title_rule === 'part' ? ' selected' : '') + '>Parte X</option>' +
                    '<option value="filename_clean"' + (g.title_rule === 'filename_clean' ? ' selected' : '') + '>Nome file pulito</option>' +
                    '<option value="folder"' + (g.title_rule === 'folder' ? ' selected' : '') + '>Nome cartella</option>' +
                    '<option value="test_pattern"' + (g.title_rule === 'test_pattern' ? ' selected' : '') + '>test materia modulo X parte Y</option>' +
                    '<option value="custom_pattern"' + (g.title_rule === 'custom_pattern' ? ' selected' : '') + '>Personalizzato...</option>' +
                '</select>' +
                '<input type="text" class="form-control form-control-sm ' + onChangePrefix + '-customtitle" data-key="' + escHtml(g.key) + '" placeholder="es. Dialoghi Modulo {modulo}" value="' + escHtml(g.custom_title || '') + '" style="display:' + (g.title_rule === 'custom_pattern' ? '' : 'none') + ';">' +
            '</td>';
    }

    function openDiscoveryPanel(data) {
        currentDiscovery = data;
        discoveryPanel.style.display = '';
        const cacheBadge = data.from_cache
            ? '<span class="badge badge-info bg-info text-white ml-2">Da cache MoodleData (aggiornata)</span>'
            : '<span class="badge badge-success bg-success text-white ml-2">Scansione fresca salvata in cache</span>';

        discoverySummary.innerHTML =
            '<strong>Cartella:</strong> <code>' + escHtml(data.relpath || '/') + '</code> ' + cacheBadge +
            ' — Trovate <strong>' + data.stats.dirs + '</strong> sottocartelle, <strong>' + data.stats.files + '</strong> file in <strong>' + data.stats.groups + '</strong> gruppi omogenei.';

        discoveryRole.value = data.active_role || data.detected_role || 'subject';
        discoveryTbody.innerHTML = '';

        data.groups.forEach(function(g) {
            const tr = document.createElement('tr');
            tr.innerHTML = buildGroupRowHtml(g, 'cg-disc');
            discoveryTbody.appendChild(tr);
        });

        discoveryPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    if (discoveryTbody) {
        discoveryTbody.addEventListener('change', function(e) {
            if (!currentDiscovery) return;
            const key = e.target.getAttribute('data-key');
            const g = currentDiscovery.groups.find(x => x.key === key);
            if (!g) return;
            if (e.target.classList.contains('cg-disc-action')) g.action = e.target.value;
            if (e.target.classList.contains('cg-disc-modtype')) {
                g.modtype = e.target.value;
                if (['scorm', 'imscp', 'page'].includes(g.modtype)) {
                    g.storage = 'embedded';
                    const st = discoveryTbody.querySelector('.cg-disc-storage[data-key="' + CSS.escape(key) + '"]');
                    if (st) st.value = 'embedded';
                }
            }
            if (e.target.classList.contains('cg-disc-storage')) g.storage = e.target.value;
            if (e.target.classList.contains('cg-disc-trule')) {
                g.title_rule = e.target.value;
                const inp = discoveryTbody.querySelector('.cg-disc-customtitle[data-key="' + CSS.escape(key) + '"]');
                if (inp) inp.style.display = (g.title_rule === 'custom_pattern') ? '' : 'none';
            }
        });
        discoveryTbody.addEventListener('input', function(e) {
            if (!currentDiscovery) return;
            if (e.target.classList.contains('cg-disc-customtitle')) {
                const key = e.target.getAttribute('data-key');
                const g = currentDiscovery.groups.find(x => x.key === key);
                if (g) g.custom_title = e.target.value;
            }
        });
    }

    if (discoveryCloseBtn) {
        discoveryCloseBtn.addEventListener('click', function() {
            discoveryPanel.style.display = 'none';
        });
    }

    if (discoveryApplyBtn) {
        discoveryApplyBtn.addEventListener('click', async function() {
            if (!currentDiscovery) return;
            discoveryApplyBtn.disabled = true;
            discoveryApplyBtn.textContent = 'Generazione anteprima...';
            const resp = await fetchJson({
                action: 'buildplan',
                path: currentDiscovery.relpath,
                role: discoveryRole.value,
                rules_json: JSON.stringify(currentDiscovery.groups)
            });
            discoveryApplyBtn.disabled = false;
            discoveryApplyBtn.textContent = 'Applica regole e aggiungi a Elementi Selezionati ↓';

            if (!resp.ok || !resp.data || !resp.data.subjects || resp.data.subjects.length === 0) {
                alert((resp && resp.error) ? resp.error : 'Nessuna risorsa attiva selezionata.');
                return;
            }

            resp.data.subjects.forEach(function(s) {
                if (s.relpath && selectedPlan.some(x => x.relpath === s.relpath)) {
                    if (!confirm('Attenzione: la cartella "' + s.relpath + '" è già stata aggiunta in Elementi Selezionati. Vuoi aggiungerla comunque un\'altra volta?')) {
                        return;
                    }
                }
                const subjNew = {
                    uid: Date.now() + '_' + Math.random().toString(36).slice(2, 7),
                    title: s.title,
                    relpath: s.relpath,
                    fingerprint: resp.data.fingerprint || '',
                    target_sectionnum: -1,
                    expanded: true,
                    extra_groups: [],
                    ignore_all_extra: true,
                    modules: s.modules.map(function(m) {
                        return {
                            title: m.title,
                            relpath: m.relpath || '',
                            target_sectionnum: -1,
                            enabled: true,
                            expanded: false,
                            activities: m.activities
                        };
                    })
                };
                if (getActionMode() === 'update' && activeUpdateTarget) {
                    applyTargetToSubject(subjNew, activeUpdateTarget);
                }
                selectedPlan.push(subjNew);
            });
            discoveryPanel.style.display = 'none';
            renderSelectedPlan();
        });
    }

    function sortModuleActivities(mod) {
        if (!mod || !Array.isArray(mod.activities)) return;
        const typeRank = { video: 10, audio: 10, dispensa: 20, slides: 30, pdf: 40, image: 40, text: 40, archive: 40, other: 40, h5p: 80, mappa: 90 };
        const modRel = String(mod.relpath || '').replace(/\/+$/, '');
        mod.activities.forEach(function(a, idx) { a._origIdx = idx; });
        mod.activities.sort(function(a, b) {
            const da = String(a.dir_relpath || '').replace(/\/+$/, '');
            const db = String(b.dir_relpath || '').replace(/\/+$/, '');
            const aRoot = (!da || da === modRel);
            const bRoot = (!db || db === modRel);
            if (aRoot !== bRoot) {
                return aRoot ? 1 : -1;
            }
            if (da !== db) {
                // Keep parent-folder files (e.g. "Esercizi di fine unità/modulo.pdf") after their child part folders.
                if (da && db && db.indexOf(da + '/') === 0) return 1;
                if (da && db && da.indexOf(db + '/') === 0) return -1;
                return da.localeCompare(db, undefined, { numeric: true, sensitivity: 'base' });
            }
            const ra = typeRank[a.type] || 50;
            const rb = typeRank[b.type] || 50;
            if (ra !== rb) return ra - rb;
            return (a._origIdx || 0) - (b._origIdx || 0);
        });
    }

    function addInspectedStandardFolder(data) {
        const subjectsList = (Array.isArray(data.subjects) && data.subjects.length > 0)
            ? data.subjects
            : [{
                subject_name: data.subject_name,
                relpath: data.relpath,
                fingerprint: data.fingerprint || '',
                from_cache: !!data.from_cache,
                modules: data.modules || [],
                extra_groups: data.extra_groups || [],
                missing_dispensa: !!data.missing_dispensa,
                missing_h5p: !!data.missing_h5p,
                requires_extra_review: !!data.requires_extra_review,
                target_sectionnum: data.target_sectionnum !== undefined ? data.target_sectionnum : -1
            }];

        const sourceRel = data.relpath || '';
        let addedAny = false;

        subjectsList.forEach(function(subData) {
            const hasMods = subData.modules && subData.modules.length > 0;
            const hasExtra = subData.extra_groups && subData.extra_groups.length > 0;
            if (!hasMods && !hasExtra) {
                return;
            }
            addedAny = true;
            const needsReview = !!subData.requires_extra_review;
            const subjectItem = {
                uid: Date.now() + '_' + Math.random().toString(36).slice(2, 7),
                source_relpath: sourceRel || subData.relpath,
                title: subData.subject_name,
                relpath: subData.relpath,
                fingerprint: subData.fingerprint || '',
                from_cache: !!(subData.from_cache || data.from_cache),
                target_sectionnum: (subData.target_sectionnum !== undefined) ? subData.target_sectionnum : -1,
                expanded: true,
                ignore_all_extra: !needsReview,
                extra_applied: false,
                missing_dispensa: !!subData.missing_dispensa,
                missing_h5p: !!subData.missing_h5p,
                requires_extra_review: needsReview,
                extra_mod_filter: '__all__',
                extra_groups: (subData.extra_groups || []).map(function(g) {
                    const files = (g.files || []).map(function(f) {
                        return Object.assign({ selected: true }, f);
                    });
                    return Object.assign({}, g, {
                        files: files,
                        samples: files.slice(0, 3).map(f => f.filename),
                        _filesExpanded: false
                    });
                }),
                root_activities: [],
                modules: (subData.modules || []).map(function(m) {
                    const modObj = {
                        title: m.title,
                        relpath: m.relpath || '',
                        modnum: m.modnum || '',
                        target_sectionnum: (m.target_sectionnum !== undefined) ? m.target_sectionnum : -1,
                        enabled: m.enabled !== undefined ? !!m.enabled : true,
                        expanded: !!m.expanded,
                        activities: (m.activities || []).map(function(a) {
                            return {
                                type: a.type || 'pdf',
                                modtype: a.modtype || (a.type === 'video' ? 'label' : (a.type === 'h5p' ? 'h5pactivity' : (a.type === 'mappa' ? 'url' : 'resource'))),
                                storage: a.storage || (a.type === 'h5p' ? 'embedded' : 'linked'),
                                name: a.name,
                                filename: a.filename,
                                relpath: a.relpath,
                                dir_relpath: a.dir_relpath || '',
                                partnum: a.partnum || '',
                                hash: a.hash || '',
                                position: a.position || '',
                                before_cmid: a.before_cmid ? parseInt(a.before_cmid, 10) : 0,
                                enabled: a.enabled !== undefined ? !!a.enabled : true
                            };
                        })
                    };
                    sortModuleActivities(modObj);
                    return modObj;
                })
            };
            if (getActionMode() === 'update' && activeUpdateTarget) {
                applyTargetToSubject(subjectItem, activeUpdateTarget);
            }
            selectedPlan.push(subjectItem);
        });

        if (!addedAny) {
            alert('Nessun modulo o file trovato in: ' + sourceRel);
            return;
        }
        renderSelectedPlan();
        syncTreeSelectionButtons();
    }

    function applyExtraGroupsToSubject(subj) {
        if (!subj.extra_groups || subj.extra_groups.length === 0) return;
        if (!Array.isArray(subj.root_activities)) subj.root_activities = [];

        subj.extra_groups.forEach(function(g) {
            if (subj.ignore_all_extra || g.action !== 'use') {
                return;
            }
            (g.files || []).forEach(function(f) {
                if (f.selected === false) {
                    return;
                }
                const cleanfile = f.filename.replace(/\.[^.]+$/, '').replace(/_/g, ' ').trim();
                const cleanfolder = (f.foldername || '').replace(/_/g, ' ').trim();
                let actname = cleanfile;
                if (g.title_rule === 'part') {
                    actname = f.partnum ? ('parte ' + f.partnum) : cleanfile;
                } else if (g.title_rule === 'folder') {
                    actname = cleanfolder || cleanfile;
                } else if (g.title_rule === 'test_pattern') {
                    actname = ('test ' + subj.title.toLowerCase() + (f.modnum ? ' modulo ' + f.modnum : '') + (f.partnum ? ' parte ' + f.partnum : '')).trim();
                } else if (g.title_rule === 'custom_pattern' && g.custom_title) {
                    actname = g.custom_title
                        .replace(/\{materia\}/g, subj.title)
                        .replace(/\{modulo\}/g, f.modnum || '1')
                        .replace(/\{parte\}/g, f.partnum || '1')
                        .replace(/\{file\}/g, cleanfile)
                        .replace(/\{cartella\}/g, cleanfolder);
                }

                const actObj = {
                    type: g.category || 'other',
                    modtype: g.modtype || 'resource',
                    storage: g.storage || 'linked',
                    name: actname,
                    filename: f.filename,
                    relpath: f.relpath,
                    dir_relpath: f.dir_relpath || '',
                    partnum: f.partnum || '',
                    hash: f.hash || '',
                    enabled: true
                };

                if (f.is_subject_root) {
                    if (!subj.root_activities.some(a => a.relpath === f.relpath)) {
                        subj.root_activities.push(actObj);
                    }
                    return;
                }

                let targetMod = subj.modules.find(m => m.relpath === f.module_relpath);
                if (!targetMod) {
                    targetMod = subj.modules[0];
                }
                if (!targetMod) {
                    targetMod = {
                        title: f.module_title || 'Modulo Extra',
                        relpath: f.module_relpath || subj.relpath,
                        modnum: f.modnum || '',
                        target_sectionnum: -1,
                        enabled: true,
                        expanded: false,
                        activities: []
                    };
                    subj.modules.push(targetMod);
                }

                if (!targetMod.activities.some(a => a.relpath === f.relpath)) {
                    targetMod.activities.push(actObj);
                    sortModuleActivities(targetMod);
                }
            });
        });
        subj.extra_applied = true;
        renderSelectedPlan();
    }

    function findCourseSectionInfo(secnum) {
        if (!targetCourseStructure || !targetCourseStructure.sections) return null;
        for (const sec of targetCourseStructure.sections) {
            if (String(sec.sectionnum) === String(secnum)) return { type: 'section', data: sec };
            for (const sub of (sec.subsections || [])) {
                if (String(sub.sectionnum) === String(secnum)) return { type: 'subsection', data: sub, parent: sec };
            }
        }
        return null;
    }

    function buildTargetDestinationSelect(currentVal, specialOptions, maxWidth) {
        const sel = document.createElement('select');
        sel.className = 'form-control form-control-sm';
        sel.style.maxWidth = maxWidth || '240px';
        specialOptions.forEach(function(sp) {
            const o = document.createElement('option');
            o.value = String(sp.value);
            o.textContent = sp.label;
            if (String(currentVal) === String(sp.value)) o.selected = true;
            sel.appendChild(o);
        });
        if (targetCourseStructure && targetCourseStructure.sections) {
            targetCourseStructure.sections.forEach(function(sec) {
                const grp = document.createElement('optgroup');
                grp.label = sec.name;
                const secOpt = document.createElement('option');
                secOpt.value = String(sec.sectionnum);
                secOpt.textContent = 'Nella sezione: ' + sec.name;
                if (String(currentVal) === String(sec.sectionnum)) secOpt.selected = true;
                grp.appendChild(secOpt);
                (sec.subsections || []).forEach(function(sub) {
                    const subOpt = document.createElement('option');
                    subOpt.value = String(sub.sectionnum);
                    subOpt.textContent = '↳ Modulo: ' + sub.name;
                    if (String(currentVal) === String(sub.sectionnum)) subOpt.selected = true;
                    grp.appendChild(subOpt);
                });
                sel.appendChild(grp);
            });
        }
        return sel;
    }

    function buildPositionSelect(targetSecNum, curPos, curBeforeCmid, includeInherit, onChange) {
        const sel = document.createElement('select');
        sel.className = 'form-control form-control-sm';
        sel.style.maxWidth = '210px';

        const addOpt = function(val, label, selected) {
            const o = document.createElement('option');
            o.value = val;
            o.textContent = label;
            if (selected) o.selected = true;
            sel.appendChild(o);
        };

        if (includeInherit) {
            addOpt('inherit', 'Posizione: dal modulo', !curPos);
        }
        addOpt('end', 'Alla fine', curPos === 'end' || (!includeInherit && !curPos));
        addOpt('start', "All'inizio", curPos === 'start');

        if (targetSecNum >= 0) {
            const info = findCourseSectionInfo(targetSecNum);
            if (info && info.data) {
                const acts = info.data.activities || [];
                acts.forEach(function(a) {
                    const val = 'before:' + a.cmid;
                    addOpt(val, 'Prima di: ' + a.name, curPos === 'before' && String(curBeforeCmid) === String(a.cmid));
                });
                if (info.type === 'section' && info.data.subsections) {
                    info.data.subsections.forEach(function(sub) {
                        if (sub.cmid) {
                            const val = 'before:' + sub.cmid;
                            addOpt(val, 'Prima del modulo: ' + sub.name, curPos === 'before' && String(curBeforeCmid) === String(sub.cmid));
                        }
                    });
                }
            }
        }

        sel.onchange = function() {
            const v = this.value;
            if (v === 'inherit') {
                onChange('', 0);
            } else if (v.indexOf('before:') === 0) {
                onChange('before', parseInt(v.slice(7), 10) || 0);
            } else {
                onChange(v, 0);
            }
        };
        return sel;
    }

    function getActivityDuplicateInfo(act, effectiveSecNum, planRefCounts) {
        const isUpdate = (getActionMode() === 'update');
        const reasons = [];
        const normRef = String(act.relpath || '').replace(/\\/g, '/').replace(/^\/+/, '');

        if (normRef && planRefCounts[normRef] > 1) {
            reasons.push('Duplicato nel piano selezionato (' + planRefCounts[normRef] + 'x)');
        }

        if (isUpdate && targetCourseStructure) {
            const refsMap = targetCourseStructure.existing_refs || {};
            const hashesMap = targetCourseStructure.existing_hashes || {};
            if (normRef && refsMap[normRef] && refsMap[normRef].length > 0) {
                reasons.push('Già presente nel corso (percorso repository): ' + refsMap[normRef].slice(0, 2).join('; '));
            } else if (act.hash && hashesMap[act.hash] && hashesMap[act.hash].length > 0) {
                reasons.push('Già presente nel corso (identico contenuto file): ' + hashesMap[act.hash].slice(0, 2).join('; '));
            } else if (effectiveSecNum >= 0) {
                const info = findCourseSectionInfo(effectiveSecNum);
                if (info && info.data && info.data.activities) {
                    const actNameLower = String(act.name || '').trim().toLowerCase();
                    const actFileLower = String(act.filename || '').trim().toLowerCase();
                    const match = info.data.activities.find(function(ea) {
                        if (actNameLower && String(ea.name || '').trim().toLowerCase() === actNameLower) return true;
                        if (actFileLower && Array.isArray(ea.filenames) && ea.filenames.some(fn => String(fn).toLowerCase() === actFileLower)) return true;
                        return false;
                    });
                    if (match) {
                        reasons.push('Risorsa simile già presente in questa destinazione: "' + match.name + '"');
                    }
                }
            }
        }
        return reasons;
    }

    function renderSelectedPlan() {
        summaryBadge.textContent = selectedPlan.length + (selectedPlan.length === 1 ? ' materia' : ' materie');
        if (clearPlanBtn) {
            clearPlanBtn.style.display = selectedPlan.length > 0 ? '' : 'none';
        }
        const isUpdate = (getActionMode() === 'update');

        if (selectedPlan.length === 0) {
            selectedContainer.innerHTML = '<div class="text-muted text-center py-3">Nessuna cartella selezionata. Seleziona una modalità e poi una cartella dall\'albero sopra.</div>';
            syncTreeSelectionButtons();
            return;
        }

        // Precompute refpath counts in current plan and duplicate stats.
        const planRefCounts = {};
        selectedPlan.forEach(function(subj) {
            (subj.modules || []).forEach(function(mod) {
                (mod.activities || []).forEach(function(act) {
                    if (!act.enabled) return;
                    const nr = String(act.relpath || '').replace(/\\/g, '/').replace(/^\/+/, '');
                    if (nr) planRefCounts[nr] = (planRefCounts[nr] || 0) + 1;
                });
            });
        });

        let totalEnabledDups = 0;
        const dupDetails = [];
        selectedPlan.forEach(function(subj) {
            (subj.modules || []).forEach(function(mod) {
                let modDups = 0;
                (mod.activities || []).forEach(function(act) {
                    const actDestVal = (act.target_sectionnum !== undefined && act.target_sectionnum >= 0) ? act.target_sectionnum : -3;
                    const effSec = (actDestVal >= 0) ? actDestVal : (mod.target_sectionnum >= 0 ? mod.target_sectionnum : (subj.target_sectionnum >= 0 ? subj.target_sectionnum : -1));
                    const reasons = getActivityDuplicateInfo(act, effSec, planRefCounts);
                    act._dupReasons = reasons;
                    if (reasons.length > 0 && act.enabled) {
                        modDups++;
                        totalEnabledDups++;
                        if (dupDetails.length < 4) dupDetails.push(act.name + ' (' + act.filename + ')');
                    }
                });
                mod._dupCount = modDups;
            });
        });

        selectedContainer.innerHTML = '';

        if (totalEnabledDups > 0) {
            const dupBar = document.createElement('div');
            dupBar.className = 'alert alert-warning d-flex justify-content-between align-items-center flex-wrap mb-2 py-2';
            const leftMsg = document.createElement('div');
            leftMsg.innerHTML = '<strong>⚠ Avviso duplicati:</strong> rilevati <strong>' + totalEnabledDups + '</strong> file/risorse già presenti nel corso selezionato o duplicati nel piano' +
                (dupDetails.length ? ' <small class="text-muted">(es. ' + escHtml(dupDetails.join(', ')) + ')</small>' : '') + '.';
            const uncheckBtn = document.createElement('button');
            uncheckBtn.type = 'button';
            uncheckBtn.className = 'btn btn-sm btn-warning font-weight-bold';
            uncheckBtn.textContent = 'Deseleziona risorse già presenti';
            uncheckBtn.onclick = function() {
                const seenRefs = {};
                selectedPlan.forEach(function(subj) {
                    (subj.modules || []).forEach(function(mod) {
                        (mod.activities || []).forEach(function(act) {
                            const nr = String(act.relpath || '').replace(/\\/g, '/').replace(/^\/+/, '');
                            const inCourse = isUpdate && targetCourseStructure && act._dupReasons && act._dupReasons.some(r => r.indexOf('Già presente') === 0 || r.indexOf('Risorsa simile') === 0);
                            if (inCourse) {
                                act.enabled = false;
                            } else if (nr && seenRefs[nr]) {
                                act.enabled = false;
                            } else if (nr && act.enabled) {
                                seenRefs[nr] = true;
                            }
                        });
                    });
                });
                renderSelectedPlan();
            };
            dupBar.appendChild(leftMsg);
            dupBar.appendChild(uncheckBtn);
            selectedContainer.appendChild(dupBar);
        }
        selectedPlan.forEach(function(subj, sIdx) {
            const card = document.createElement('div');
            card.className = 'cg-sel-card shadow-sm mb-2 p-2 border rounded bg-white';
            card.dataset.index = sIdx;
            card.addEventListener('dragover', function(e) {
                if (!dragState || dragState.type !== 'subject' || dragState.sIdx === sIdx) return;
                e.preventDefault();
                const rect = card.getBoundingClientRect();
                card.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                card.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
            });
            card.addEventListener('dragleave', function(e) {
                if (!card.contains(e.relatedTarget)) {
                    card.classList.remove('cg-drop-before', 'cg-drop-after');
                }
            });
            card.addEventListener('drop', function(e) {
                if (!dragState || dragState.type !== 'subject') return;
                e.preventDefault();
                const isBefore = card.classList.contains('cg-drop-before');
                clearDropHighlights(selectedContainer);
                const fromIdx = dragState.sIdx;
                dragState = null;
                if (fromIdx !== sIdx) {
                    const moved = selectedPlan.splice(fromIdx, 1)[0];
                    let insertIdx = isBefore ? sIdx : sIdx + 1;
                    if (fromIdx < insertIdx) insertIdx--;
                    selectedPlan.splice(insertIdx, 0, moved);
                    renderSelectedPlan();
                }
            });

            const header = document.createElement('div');
            header.className = 'cg-sel-header';

            const subjDragHandle = document.createElement('span');
            subjDragHandle.className = 'cg-drag-handle';
            subjDragHandle.textContent = '⋮⋮';
            subjDragHandle.title = 'Trascina per riordinare questa materia';
            attachHandleDrag(card, subjDragHandle, function(e) {
                dragState = { type: 'subject', sIdx: sIdx };
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', 'subj:' + sIdx);
            }, function() {
                dragState = null;
                clearDropHighlights(selectedContainer);
            });
            header.appendChild(subjDragHandle);

            const expBtn = document.createElement('button');
            expBtn.type = 'button';
            expBtn.className = 'btn btn-sm btn-outline-secondary';
            expBtn.textContent = subj.expanded ? '▼' : '▶';
            expBtn.onclick = function() { subj.expanded = !subj.expanded; renderSelectedPlan(); };

            const titleInput = document.createElement('input');
            titleInput.type = 'text';
            titleInput.className = 'form-control form-control-sm font-weight-bold';
            titleInput.value = subj.title;
            titleInput.style.maxWidth = '280px';
            titleInput.oninput = function() { subj.title = this.value; };

            const pathTag = document.createElement('small');
            pathTag.className = 'text-muted flex-grow-1';
            pathTag.textContent = subj.relpath + ' (' + subj.modules.length + ' moduli)' + (subj.from_cache ? ' • cache' : '');

            header.appendChild(expBtn);
            header.appendChild(titleInput);
            header.appendChild(pathTag);

            if (isUpdate && targetCourseStructure && targetCourseStructure.sections) {
                const secSel = document.createElement('select');
                secSel.className = 'form-control form-control-sm';
                secSel.style.maxWidth = '250px';
                const newOpt = document.createElement('option');
                newOpt.value = '-1';
                newOpt.textContent = '+ Nuova sezione (Materia) in fondo';
                secSel.appendChild(newOpt);
                targetCourseStructure.sections.forEach(function(sec) {
                    if (sec.sectionnum > 0) {
                        const posOpt = document.createElement('option');
                        posOpt.value = 'newpos:' + sec.sectionnum;
                        posOpt.textContent = '+ Nuova sezione prima di: ' + sec.name;
                        if (subj.target_sectionnum === -1 && String(subj.target_position) === String(sec.sectionnum)) posOpt.selected = true;
                        secSel.appendChild(posOpt);
                    }
                });
                targetCourseStructure.sections.forEach(function(sec) {
                    const o = document.createElement('option');
                    o.value = String(sec.sectionnum);
                    o.textContent = 'In sezione: ' + sec.name;
                    if (String(subj.target_sectionnum) === String(sec.sectionnum)) o.selected = true;
                    secSel.appendChild(o);
                });
                secSel.onchange = function() {
                    if (this.value.indexOf('newpos:') === 0) {
                        subj.target_sectionnum = -1;
                        subj.target_position = parseInt(this.value.slice(7), 10) || 0;
                    } else {
                        subj.target_sectionnum = parseInt(this.value, 10);
                        subj.target_position = 0;
                    }
                    renderSelectedPlan();
                };
                header.appendChild(secSel);
            }

            const upBtn = document.createElement('button');
            upBtn.type = 'button';
            upBtn.className = 'btn btn-sm btn-light border';
            upBtn.textContent = '↑';
            upBtn.disabled = (sIdx === 0);
            upBtn.onclick = function() {
                const tmp = selectedPlan[sIdx - 1];
                selectedPlan[sIdx - 1] = selectedPlan[sIdx];
                selectedPlan[sIdx] = tmp;
                renderSelectedPlan();
            };

            const downBtn = document.createElement('button');
            downBtn.type = 'button';
            downBtn.className = 'btn btn-sm btn-light border';
            downBtn.textContent = '↓';
            downBtn.disabled = (sIdx === selectedPlan.length - 1);
            downBtn.onclick = function() {
                const tmp = selectedPlan[sIdx + 1];
                selectedPlan[sIdx + 1] = selectedPlan[sIdx];
                selectedPlan[sIdx] = tmp;
                renderSelectedPlan();
            };

            const bulkAutoBtn = document.createElement('button');
            bulkAutoBtn.type = 'button';
            bulkAutoBtn.className = 'btn btn-sm btn-outline-secondary';
            bulkAutoBtn.textContent = '⚡ Titoli auto';
            bulkAutoBtn.title = 'Genera localmente i titoli di tutti i moduli abilitati dalle dispense PDF / sottocartelle (senza AI esterna)';
            bulkAutoBtn.onclick = function() { generateAllModuleTitles(subj, 'local', bulkAutoBtn); };

            const bulkLlmBtn = document.createElement('button');
            bulkLlmBtn.type = 'button';
            bulkLlmBtn.className = llmConfigured ? 'btn btn-sm btn-outline-info' : 'btn btn-sm btn-outline-secondary';
            bulkLlmBtn.textContent = '✨ Titoli AI';
            bulkLlmBtn.title = llmConfigured
                ? 'Genera i titoli di tutti i moduli abilitati con LLM dalle prime righe delle dispense PDF'
                : 'Richiede configurazione provider LLM o Moodle AI in Impostazioni';
            bulkLlmBtn.onclick = function() { generateAllModuleTitles(subj, 'llm', bulkLlmBtn); };

            const remBtn = document.createElement('button');
            remBtn.type = 'button';
            remBtn.className = 'btn btn-sm btn-outline-danger';
            remBtn.textContent = '✕';
            remBtn.onclick = function() {
                selectedPlan.splice(sIdx, 1);
                renderSelectedPlan();
                syncTreeSelectionButtons();
            };

            if (subj.extra_groups && subj.extra_groups.length > 0 && subj.extra_applied) {
                const reopenExtraBtn = document.createElement('button');
                reopenExtraBtn.type = 'button';
                reopenExtraBtn.className = 'btn btn-sm btn-outline-warning';
                reopenExtraBtn.textContent = '⚙ File extra';
                reopenExtraBtn.title = 'Riapri gestione file extra / non previsti';
                reopenExtraBtn.onclick = function() {
                    subj.extra_applied = false;
                    subj.ignore_all_extra = false;
                    renderSelectedPlan();
                };
                header.appendChild(reopenExtraBtn);
            }
            header.appendChild(bulkAutoBtn);
            if (llmEnabled) {
                header.appendChild(bulkLlmBtn);
            }
            header.appendChild(upBtn);
            header.appendChild(downBtn);
            header.appendChild(remBtn);
            card.appendChild(header);

            if (subj.expanded) {
                const body = document.createElement('div');
                body.className = 'py-1';

                // Extra non-standard files warning & granular approval (Standard mode).
                if (subj.extra_groups && subj.extra_groups.length > 0 && !subj.extra_applied) {
                    const extraBox = document.createElement('div');
                    extraBox.className = 'cg-extra-box';

                    const modFilter = subj.extra_mod_filter || '__all__';
                    const fileMatchesModFilter = function(f) {
                        if (modFilter === '__all__') return true;
                        if (modFilter === '__root__') return !!f.is_subject_root;
                        return (f.module_relpath || '') === modFilter;
                    };

                    const totalExtra = subj.extra_groups.reduce((acc, g) => acc + (g.files || []).filter(fileMatchesModFilter).length, 0);
                    const totalSel = subj.extra_groups.reduce(function(acc, g) {
                        if (g.action !== 'use') return acc;
                        return acc + (g.files || []).filter(f => fileMatchesModFilter(f) && f.selected !== false).length;
                    }, 0);

                    const topRow = document.createElement('div');
                    topRow.className = 'd-flex justify-content-between align-items-center flex-wrap mb-2';
                    const warnReasons = [];
                    if (subj.missing_dispensa) warnReasons.push('PDF dispensa standard mancanti');
                    if (subj.missing_h5p) warnReasons.push('Test H5P standard mancanti');
                    const reasonHtml = warnReasons.length > 0
                        ? '<div class="small text-danger font-weight-bold">⚠ Verifica obbligatoria (' + escHtml(warnReasons.join(', ')) + '): approva o deseleziona i file trovati qui sotto.</div>'
                        : '';
                    topRow.innerHTML = '<div><strong>⚠ File non previsti dallo standard rilevati:</strong> ' + subj.extra_groups.length + ' gruppi (' + totalSel + '/' + totalExtra + ' file selezionati)' + reasonHtml + '</div>';

                    const ignLabel = document.createElement('label');
                    ignLabel.className = 'mb-0 font-weight-bold';
                    const ignChk = document.createElement('input');
                    ignChk.type = 'checkbox';
                    ignChk.className = 'mr-1';
                    ignChk.checked = !!subj.ignore_all_extra;
                    ignChk.onchange = function() {
                        subj.ignore_all_extra = this.checked;
                        renderSelectedPlan();
                    };
                    ignLabel.appendChild(ignChk);
                    ignLabel.appendChild(document.createTextNode('Ignora tutti i file non previsti'));
                    topRow.appendChild(ignLabel);
                    extraBox.appendChild(topRow);

                    if (!subj.ignore_all_extra) {
                        // Extension multi-filter & per-module filter toolbar.
                        const toolbar = document.createElement('div');
                        toolbar.className = 'bg-white border rounded p-2 mb-2 d-flex flex-wrap align-items-center';
                        toolbar.style.gap = '10px';

                        // Collect unique extensions across extra_groups.
                        const extCounts = {};
                        subj.extra_groups.forEach(function(g) {
                            const ex = (g.ext || '').toLowerCase() || 'other';
                            const cnt = (g.files || []).filter(fileMatchesModFilter).length;
                            if (cnt > 0) extCounts[ex] = (extCounts[ex] || 0) + cnt;
                        });
                        if (!subj._extMultiFilter) {
                            subj._extMultiFilter = {};
                            Object.keys(extCounts).forEach(function(ex) {
                                subj._extMultiFilter[ex] = subj.extra_groups.some(g => (g.ext || '').toLowerCase() === ex && g.action === 'use');
                            });
                        }

                        const extWrap = document.createElement('div');
                        extWrap.className = 'd-flex align-items-center flex-wrap';
                        extWrap.style.gap = '6px';
                        extWrap.innerHTML = '<strong class="small">Estensioni:</strong>';
                        Object.keys(extCounts).forEach(function(ex) {
                            const lbl = document.createElement('label');
                            lbl.className = 'small mb-0 border rounded px-2 py-0 bg-light';
                            lbl.style.cursor = 'pointer';
                            const cb = document.createElement('input');
                            cb.type = 'checkbox';
                            cb.className = 'mr-1';
                            cb.checked = !!subj._extMultiFilter[ex];
                            cb.onchange = function() { subj._extMultiFilter[ex] = this.checked; };
                            lbl.appendChild(cb);
                            lbl.appendChild(document.createTextNode('.' + ex + ' (' + extCounts[ex] + ')'));
                            extWrap.appendChild(lbl);
                        });

                        const applyExtBtn = document.createElement('button');
                        applyExtBtn.type = 'button';
                        applyExtBtn.className = 'btn btn-sm btn-outline-primary py-0';
                        applyExtBtn.textContent = 'Usa estensioni selezionate';
                        applyExtBtn.onclick = function() {
                            subj.extra_groups.forEach(function(g) {
                                const ex = (g.ext || '').toLowerCase() || 'other';
                                const want = !!subj._extMultiFilter[ex];
                                (g.files || []).forEach(function(f) {
                                    if (fileMatchesModFilter(f)) f.selected = want;
                                });
                                if (modFilter === '__all__') {
                                    g.action = want ? 'use' : 'ignore';
                                } else if (want) {
                                    g.action = 'use';
                                }
                            });
                            renderSelectedPlan();
                        };

                        const useAllBtn = document.createElement('button');
                        useAllBtn.type = 'button';
                        useAllBtn.className = 'btn btn-sm btn-outline-success py-0';
                        useAllBtn.textContent = 'Usa tutti';
                        useAllBtn.onclick = function() {
                            Object.keys(extCounts).forEach(ex => { subj._extMultiFilter[ex] = true; });
                            subj.extra_groups.forEach(function(g) {
                                g.action = 'use';
                                (g.files || []).forEach(function(f) {
                                    if (fileMatchesModFilter(f)) f.selected = true;
                                });
                            });
                            renderSelectedPlan();
                        };

                        const noneBtn = document.createElement('button');
                        noneBtn.type = 'button';
                        noneBtn.className = 'btn btn-sm btn-outline-secondary py-0';
                        noneBtn.textContent = 'Deseleziona tutti';
                        noneBtn.onclick = function() {
                            Object.keys(extCounts).forEach(ex => { subj._extMultiFilter[ex] = false; });
                            subj.extra_groups.forEach(function(g) {
                                (g.files || []).forEach(function(f) {
                                    if (fileMatchesModFilter(f)) f.selected = false;
                                });
                                if (modFilter === '__all__') g.action = 'ignore';
                            });
                            renderSelectedPlan();
                        };

                        extWrap.appendChild(applyExtBtn);
                        extWrap.appendChild(useAllBtn);
                        extWrap.appendChild(noneBtn);
                        toolbar.appendChild(extWrap);

                        // Module filter dropdown.
                        const modFilterSel = document.createElement('select');
                        modFilterSel.className = 'form-control form-control-sm';
                        modFilterSel.style.maxWidth = '240px';
                        const allModOpt = document.createElement('option');
                        allModOpt.value = '__all__';
                        allModOpt.textContent = 'Filtro modulo: Tutti i moduli';
                        if (modFilter === '__all__') allModOpt.selected = true;
                        modFilterSel.appendChild(allModOpt);
                        const hasRootFiles = subj.extra_groups.some(g => (g.files || []).some(f => f.is_subject_root));
                        if (hasRootFiles) {
                            const rOpt = document.createElement('option');
                            rOpt.value = '__root__';
                            rOpt.textContent = 'Solo file nella root materia';
                            if (modFilter === '__root__') rOpt.selected = true;
                            modFilterSel.appendChild(rOpt);
                        }
                        (subj.modules || []).forEach(function(m) {
                            const o = document.createElement('option');
                            o.value = m.relpath;
                            o.textContent = 'Modulo: ' + m.title;
                            if (modFilter === m.relpath) o.selected = true;
                            modFilterSel.appendChild(o);
                        });
                        modFilterSel.onchange = function() {
                            subj.extra_mod_filter = this.value;
                            renderSelectedPlan();
                        };
                        toolbar.appendChild(modFilterSel);
                        extraBox.appendChild(toolbar);

                        const tblWrap = document.createElement('div');
                        tblWrap.className = 'table-responsive';
                        const tbl = document.createElement('table');
                        tbl.className = 'table table-sm table-bordered bg-white mb-2';
                        tbl.innerHTML = '<thead class="thead-light"><tr><th>Gruppo omogeneo / File singoli</th><th>Azione</th><th>Componente Moodle</th><th>Link / Incorpora</th><th>Regola titolo</th></tr></thead>';
                        const tb = document.createElement('tbody');
                        subj.extra_groups.forEach(function(g) {
                            const visibleFiles = (g.files || []).filter(fileMatchesModFilter);
                            if (visibleFiles.length === 0) return;

                            const selCount = (g.action === 'use') ? visibleFiles.filter(f => f.selected !== false).length : 0;
                            const tr = document.createElement('tr');
                            tr.innerHTML = buildGroupRowHtml(g, 'cg-ext');
                            const firstTd = tr.querySelector('td');
                            if (firstTd) {
                                const ctrlBar = document.createElement('div');
                                ctrlBar.className = 'mt-1 d-flex align-items-center flex-wrap';
                                ctrlBar.style.gap = '6px';

                                const grpChk = document.createElement('input');
                                grpChk.type = 'checkbox';
                                grpChk.checked = (g.action === 'use' && selCount > 0);
                                grpChk.title = 'Seleziona/Deseleziona tutti i file di questo gruppo';
                                grpChk.onchange = function() {
                                    const chk = this.checked;
                                    g.action = chk ? 'use' : 'ignore';
                                    visibleFiles.forEach(f => { f.selected = chk; });
                                    renderSelectedPlan();
                                };

                                const cntBadge = document.createElement('span');
                                cntBadge.className = selCount > 0 ? 'badge badge-success bg-success text-white' : 'badge badge-secondary bg-secondary text-white';
                                cntBadge.textContent = selCount + '/' + visibleFiles.length + ' selezionati';

                                const toggleFilesBtn = document.createElement('button');
                                toggleFilesBtn.type = 'button';
                                toggleFilesBtn.className = 'btn btn-sm btn-outline-secondary py-0 px-1';
                                toggleFilesBtn.style.fontSize = '11px';
                                toggleFilesBtn.textContent = (g._filesExpanded ? '▼ Nascondi file' : '▶ Scegli singoli (' + visibleFiles.length + ')');
                                toggleFilesBtn.onclick = function() {
                                    g._filesExpanded = !g._filesExpanded;
                                    renderSelectedPlan();
                                };

                                ctrlBar.appendChild(grpChk);
                                ctrlBar.appendChild(cntBadge);
                                ctrlBar.appendChild(toggleFilesBtn);
                                firstTd.appendChild(ctrlBar);
                            }
                            tb.appendChild(tr);

                            if (g._filesExpanded) {
                                const filesTr = document.createElement('tr');
                                const filesTd = document.createElement('td');
                                filesTd.colSpan = 5;
                                filesTd.className = 'bg-light p-2';
                                const listDiv = document.createElement('div');
                                listDiv.className = 'cg-ext-files-list';

                                visibleFiles.forEach(function(f) {
                                    const fRow = document.createElement('label');
                                    fRow.className = 'cg-ext-file-item mb-0';
                                    fRow.style.cursor = 'pointer';
                                    const fChk = document.createElement('input');
                                    fChk.type = 'checkbox';
                                    fChk.checked = (g.action === 'use' && f.selected !== false);
                                    fChk.onchange = function() {
                                        f.selected = this.checked;
                                        if (this.checked && g.action !== 'use') g.action = 'use';
                                        renderSelectedPlan();
                                    };
                                    const fName = document.createElement('span');
                                    fName.className = 'font-weight-bold';
                                    fName.textContent = f.filename;
                                    const fLoc = document.createElement('small');
                                    fLoc.className = 'text-muted ml-auto';
                                    fLoc.textContent = f.is_subject_root
                                        ? 'Root materia'
                                        : ((f.module_title || '') + (f.foldername ? ' → ' + f.foldername : ''));

                                    fRow.appendChild(fChk);
                                    fRow.appendChild(fName);
                                    fRow.appendChild(fLoc);
                                    listDiv.appendChild(fRow);
                                });
                                filesTd.appendChild(listDiv);
                                filesTr.appendChild(filesTd);
                                tb.appendChild(filesTr);
                            }
                        });
                        tbl.appendChild(tb);
                        tblWrap.appendChild(tbl);
                        extraBox.appendChild(tblWrap);

                        tb.addEventListener('change', function(e) {
                            const key = e.target.getAttribute('data-key');
                            if (!key) return;
                            const g = subj.extra_groups.find(x => x.key === key);
                            if (!g) return;
                            if (e.target.classList.contains('cg-ext-action')) {
                                g.action = e.target.value;
                                if (g.action === 'use') {
                                    (g.files || []).forEach(f => { if (f.selected === undefined) f.selected = true; });
                                }
                                renderSelectedPlan();
                                return;
                            }
                            if (e.target.classList.contains('cg-ext-modtype')) g.modtype = e.target.value;
                            if (e.target.classList.contains('cg-ext-storage')) g.storage = e.target.value;
                            if (e.target.classList.contains('cg-ext-trule')) {
                                g.title_rule = e.target.value;
                                const inp = tb.querySelector('.cg-ext-customtitle[data-key="' + CSS.escape(key) + '"]');
                                if (inp) inp.style.display = (g.title_rule === 'custom_pattern') ? '' : 'none';
                            }
                        });
                        tb.addEventListener('input', function(e) {
                            if (e.target.classList.contains('cg-ext-customtitle')) {
                                const key = e.target.getAttribute('data-key');
                                const g = subj.extra_groups.find(x => x.key === key);
                                if (g) g.custom_title = e.target.value;
                            }
                        });

                        const applyExtraBtn = document.createElement('button');
                        applyExtraBtn.type = 'button';
                        applyExtraBtn.className = 'btn btn-sm btn-warning font-weight-bold';
                        applyExtraBtn.textContent = '✓ Approva e posiziona i file extra selezionati (' + totalSel + ')';
                        applyExtraBtn.onclick = function() { applyExtraGroupsToSubject(subj); };
                        extraBox.appendChild(applyExtraBtn);
                    }

                    body.appendChild(extraBox);
                }

                // Render root-level subject activities if present.
                if (Array.isArray(subj.root_activities) && subj.root_activities.length > 0) {
                    const rootBox = document.createElement('div');
                    rootBox.className = 'cg-mod-card border-info';
                    rootBox.innerHTML = '<div class="cg-mod-header bg-light"><strong>📌 Risorse nella root della materia</strong> <small class="text-muted">(' + subj.root_activities.length + ' attività)</small></div>';
                    const rootList = document.createElement('div');
                    rootList.className = 'cg-act-list';
                    subj.root_activities.forEach(function(ra) {
                        const rRow = document.createElement('div');
                        rRow.className = 'cg-act-row';
                        const rChk = document.createElement('input');
                        rChk.type = 'checkbox';
                        rChk.checked = ra.enabled !== false;
                        rChk.onchange = function() { ra.enabled = this.checked; };
                        const rBadge = document.createElement('span');
                        rBadge.className = 'cg-badge cg-badge-' + (ra.type || 'other');
                        rBadge.textContent = ra.filename;
                        const rInp = document.createElement('input');
                        rInp.type = 'text';
                        rInp.className = 'form-control form-control-sm';
                        rInp.style.flex = '1';
                        rInp.value = ra.name;
                        rInp.oninput = function() { ra.name = this.value; };
                        rRow.appendChild(rChk);
                        rRow.appendChild(rBadge);
                        rRow.appendChild(rInp);
                        rootList.appendChild(rRow);
                    });
                    rootBox.appendChild(rootList);
                    body.appendChild(rootBox);
                }

                subj.modules.forEach(function(mod, mIdx) {
                    const modCard = document.createElement('div');
                    modCard.className = 'cg-mod-card';
                    modCard.addEventListener('dragover', function(e) {
                        if (!dragState || dragState.type !== 'module' || dragState.subjUid !== subj.uid || dragState.mIdx === mIdx) return;
                        e.preventDefault();
                        e.stopPropagation();
                        const rect = modCard.getBoundingClientRect();
                        modCard.classList.toggle('cg-drop-before', e.clientY < rect.top + rect.height / 2);
                        modCard.classList.toggle('cg-drop-after', e.clientY >= rect.top + rect.height / 2);
                    });
                    modCard.addEventListener('dragleave', function(e) {
                        if (!modCard.contains(e.relatedTarget)) {
                            modCard.classList.remove('cg-drop-before', 'cg-drop-after');
                        }
                    });
                    modCard.addEventListener('drop', function(e) {
                        if (!dragState || dragState.type !== 'module' || dragState.subjUid !== subj.uid) return;
                        e.preventDefault();
                        e.stopPropagation();
                        const isBefore = modCard.classList.contains('cg-drop-before');
                        clearDropHighlights(selectedContainer);
                        const fromM = dragState.mIdx;
                        dragState = null;
                        if (fromM !== mIdx) {
                            const movedM = subj.modules.splice(fromM, 1)[0];
                            let insertM = isBefore ? mIdx : mIdx + 1;
                            if (fromM < insertM) insertM--;
                            subj.modules.splice(insertM, 0, movedM);
                            renderSelectedPlan();
                        }
                    });

                    const modHeader = document.createElement('div');
                    modHeader.className = 'cg-mod-header';

                    const modDragHandle = document.createElement('span');
                    modDragHandle.className = 'cg-drag-handle';
                    modDragHandle.textContent = '⋮⋮';
                    modDragHandle.title = 'Trascina per riordinare questo modulo';
                    attachHandleDrag(modCard, modDragHandle, function(e) {
                        e.stopPropagation();
                        dragState = { type: 'module', subjUid: subj.uid, mIdx: mIdx };
                        e.dataTransfer.effectAllowed = 'move';
                        e.dataTransfer.setData('text/plain', 'mod:' + subj.uid + ':' + mIdx);
                    }, function() {
                        dragState = null;
                        clearDropHighlights(selectedContainer);
                    });
                    modHeader.appendChild(modDragHandle);

                    const modExp = document.createElement('button');
                    modExp.type = 'button';
                    modExp.className = 'btn btn-sm btn-light border';
                    modExp.style.padding = '1px 6px';
                    modExp.textContent = mod.expanded ? '▼' : '▶';
                    modExp.onclick = function() { mod.expanded = !mod.expanded; renderSelectedPlan(); };

                    const modChk = document.createElement('input');
                    modChk.type = 'checkbox';
                    modChk.checked = mod.enabled;
                    modChk.onchange = function() { mod.enabled = this.checked; };

                    const modLabel = document.createElement('small');
                    modLabel.className = 'text-muted text-nowrap font-weight-bold';
                    modLabel.textContent = 'Titolo modulo:';

                    const modInput = document.createElement('input');
                    modInput.type = 'text';
                    modInput.className = 'form-control form-control-sm font-weight-bold';
                    modInput.style.flex = '1';
                    modInput.style.minWidth = '180px';
                    modInput.placeholder = 'es. Modulo 1 - Titolo argomento';
                    modInput.value = mod.title;
                    modInput.oninput = function() { mod.title = this.value; };
                    mod._inputEl = modInput;

                    const modAutoBtn = document.createElement('button');
                    modAutoBtn.type = 'button';
                    modAutoBtn.className = 'btn btn-sm btn-outline-secondary';
                    modAutoBtn.style.padding = '1px 7px';
                    modAutoBtn.textContent = '⚡ Auto';
                    modAutoBtn.title = 'Genera titolo localmente dalle dispense PDF / sottocartelle';
                    modAutoBtn.onclick = function() { generateSingleModuleTitle(subj, mod, 'local', modAutoBtn); };

                    const modLlmBtn = document.createElement('button');
                    modLlmBtn.type = 'button';
                    modLlmBtn.className = llmConfigured ? 'btn btn-sm btn-outline-info' : 'btn btn-sm btn-outline-secondary';
                    modLlmBtn.style.padding = '1px 7px';
                    modLlmBtn.textContent = '✨ AI';
                    modLlmBtn.title = llmConfigured
                        ? 'Genera titolo con LLM dalle prime righe delle dispense PDF'
                        : 'Richiede configurazione provider LLM o Moodle AI in Impostazioni';
                    modLlmBtn.onclick = function() { generateSingleModuleTitle(subj, mod, 'llm', modLlmBtn); };

                    modHeader.appendChild(modExp);
                    modHeader.appendChild(modChk);
                    modHeader.appendChild(modLabel);
                    modHeader.appendChild(modInput);
                    modHeader.appendChild(modAutoBtn);
                    if (llmEnabled) {
                        modHeader.appendChild(modLlmBtn);
                    }

                    if (isUpdate && targetCourseStructure && targetCourseStructure.sections) {
                        const modTargetSel = buildTargetDestinationSelect(
                            mod.target_sectionnum !== undefined ? mod.target_sectionnum : -1,
                            [
                                { value: -1, label: '+ Nuova sottosezione (Modulo)' },
                                { value: -2, label: 'Direttamente nella sezione sopra' },
                            ],
                            '235px'
                        );
                        modTargetSel.title = 'Scegli in quale sezione o modulo esistente inserire questo modulo';
                        modTargetSel.onchange = function() {
                            mod.target_sectionnum = parseInt(this.value, 10);
                            mod.position = 'end';
                            mod.before_cmid = 0;
                            renderSelectedPlan();
                        };
                        modHeader.appendChild(modTargetSel);

                        const effectiveModSec = (mod.target_sectionnum >= 0) ? mod.target_sectionnum : (subj.target_sectionnum >= 0 ? subj.target_sectionnum : -1);
                        const modPosSel = buildPositionSelect(
                            effectiveModSec,
                            mod.position || 'end',
                            mod.before_cmid || 0,
                            false,
                            function(pos, bcmid) {
                                mod.position = pos;
                                mod.before_cmid = bcmid;
                            }
                        );
                        modPosSel.title = 'Posizione di inserimento nella sezione/modulo di destinazione';
                        modHeader.appendChild(modPosSel);
                    }

                    if (mod._dupCount > 0) {
                        const dupModBadge = document.createElement('span');
                        dupModBadge.className = 'badge badge-warning bg-warning text-dark';
                        dupModBadge.textContent = '⚠ ' + mod._dupCount + ' già presenti';
                        modHeader.appendChild(dupModBadge);
                    }

                    const actCount = document.createElement('small');
                    actCount.className = 'text-muted text-nowrap';
                    actCount.textContent = mod.activities.length + ' attività';
                    modHeader.appendChild(actCount);
                    modCard.appendChild(modHeader);

                    if (mod.expanded) {
                        const actList = document.createElement('div');
                        actList.className = 'cg-act-list';
                        mod.activities.forEach(function(act) {
                            const row = document.createElement('div');
                            row.className = 'cg-act-row';

                            const actChk = document.createElement('input');
                            actChk.type = 'checkbox';
                            actChk.checked = act.enabled;
                            actChk.onchange = function() {
                                act.enabled = this.checked;
                                renderSelectedPlan();
                            };

                            const badge = document.createElement('span');
                            badge.className = 'cg-badge cg-badge-' + (act.type || 'other');
                            badge.textContent = act.filename;

                            const modSel = document.createElement('select');
                            modSel.className = 'form-control form-control-sm';
                            modSel.style.maxWidth = '185px';
                            Object.keys(availableMods).forEach(function(mkey) {
                                const o = document.createElement('option');
                                o.value = mkey;
                                o.textContent = availableMods[mkey];
                                if ((act.modtype || 'resource') === mkey) o.selected = true;
                                modSel.appendChild(o);
                            });
                            modSel.onchange = function() { act.modtype = this.value; };

                            const storSel = document.createElement('select');
                            storSel.className = 'form-control form-control-sm';
                            storSel.style.maxWidth = '130px';
                            [['linked', 'Linkato'], ['embedded', 'Incorporato']].forEach(function(pair) {
                                const o = document.createElement('option');
                                o.value = pair[0];
                                o.textContent = pair[1];
                                if ((act.storage || 'linked') === pair[0]) o.selected = true;
                                storSel.appendChild(o);
                            });
                            storSel.onchange = function() { act.storage = this.value; };

                            const actInput = document.createElement('input');
                            actInput.type = 'text';
                            actInput.className = 'form-control form-control-sm';
                            actInput.style.flex = '1';
                            actInput.style.minWidth = '180px';
                            actInput.value = act.name;
                            actInput.oninput = function() { act.name = this.value; };

                            row.appendChild(actChk);
                            row.appendChild(badge);
                            if (act._dupReasons && act._dupReasons.length > 0 && act.enabled) {
                                const dupBadge = document.createElement('span');
                                dupBadge.className = 'badge badge-warning bg-warning text-dark';
                                dupBadge.title = act._dupReasons.join(' | ');
                                dupBadge.textContent = '⚠ Già presente';
                                row.appendChild(dupBadge);
                            }
                            row.appendChild(modSel);
                            row.appendChild(storSel);
                            row.appendChild(actInput);

                            if (isUpdate && targetCourseStructure && targetCourseStructure.sections) {
                                const actDestVal = (act.target_sectionnum !== undefined && act.target_sectionnum >= 0) ? act.target_sectionnum : -3;
                                const actDestSel = buildTargetDestinationSelect(
                                    actDestVal,
                                    [{ value: -3, label: 'Destinazione: dal modulo' }],
                                    '210px'
                                );
                                actDestSel.title = 'Scegli una sezione o modulo specifico per questa singola risorsa';
                                actDestSel.onchange = function() {
                                    act.target_sectionnum = parseInt(this.value, 10);
                                    if (act.target_sectionnum < 0) {
                                        act.position = '';
                                        act.before_cmid = 0;
                                    } else if (!act.position) {
                                        act.position = 'end';
                                    }
                                    renderSelectedPlan();
                                };
                                row.appendChild(actDestSel);

                                const effectiveActSec = (actDestVal >= 0) ? actDestVal : (mod.target_sectionnum >= 0 ? mod.target_sectionnum : (subj.target_sectionnum >= 0 ? subj.target_sectionnum : -1));
                                const actPosSel = buildPositionSelect(
                                    effectiveActSec,
                                    act.position || '',
                                    act.before_cmid || 0,
                                    true,
                                    function(pos, bcmid) {
                                        act.position = pos;
                                        act.before_cmid = bcmid;
                                    }
                                );
                                actPosSel.title = 'Posizione della risorsa nella sezione/modulo';
                                row.appendChild(actPosSel);
                            }

                            actList.appendChild(row);
                        });
                        modCard.appendChild(actList);
                    }

                    body.appendChild(modCard);
                });
                card.appendChild(body);
            }

            selectedContainer.appendChild(card);
        });
    }

    async function requestModuleTitle(subj, mod, mode) {
        const minimalActs = (mod.activities || []).map(function(a) {
            return { type: a.type || '', filename: a.filename || '', relpath: a.relpath || '' };
        });
        return await fetchJson({
            action: 'genmodtitle',
            mode: mode,
            subject: subj.title || '',
            modtitle: mod.title || '',
            modnum: mod.modnum || '',
            modrelpath: mod.relpath || '',
            activities_json: JSON.stringify(minimalActs)
        });
    }

    async function generateSingleModuleTitle(subj, mod, mode, btnEl) {
        const origText = btnEl.textContent;
        btnEl.disabled = true;
        btnEl.textContent = '…';
        try {
            const resp = await requestModuleTitle(subj, mod, mode);
            if (resp.ok && resp.title) {
                mod.title = resp.title;
                if (mod._inputEl) {
                    mod._inputEl.value = resp.title;
                }
                btnEl.textContent = '✓';
                setTimeout(function() { btnEl.textContent = origText; }, 1200);
            } else {
                btnEl.textContent = origText;
                if (resp && resp.not_configured) {
                    if (confirm((resp.error || 'LLM non configurato.') + '\n\nVuoi aprire le Impostazioni di Course Generator?')) {
                        window.location.href = settingsUrl;
                    }
                } else {
                    alert((resp && resp.error) ? resp.error : 'Impossibile generare il titolo del modulo.');
                }
            }
        } catch (err) {
            btnEl.textContent = origText;
            alert('Errore di rete durante la generazione del titolo.');
        }
        btnEl.disabled = false;
    }

    async function generateAllModuleTitles(subj, mode, btnEl) {
        const mods = (subj.modules || []).filter(m => m.enabled);
        if (mods.length === 0) {
            alert('Nessun modulo abilitato in questa materia.');
            return;
        }
        const origText = btnEl.textContent;
        btnEl.disabled = true;
        let okCount = 0;
        for (let i = 0; i < mods.length; i++) {
            btnEl.textContent = (i + 1) + '/' + mods.length + '…';
            try {
                const resp = await requestModuleTitle(subj, mods[i], mode);
                if (resp.ok && resp.title) {
                    mods[i].title = resp.title;
                    if (mods[i]._inputEl) {
                        mods[i]._inputEl.value = resp.title;
                    }
                    okCount++;
                } else if (resp && resp.not_configured) {
                    btnEl.textContent = origText;
                    btnEl.disabled = false;
                    if (confirm((resp.error || 'LLM non configurato.') + '\n\nVuoi aprire le Impostazioni di Course Generator?')) {
                        window.location.href = settingsUrl;
                    }
                    return;
                }
            } catch (err) {}
        }
        btnEl.textContent = '✓ (' + okCount + '/' + mods.length + ')';
        btnEl.disabled = false;
        setTimeout(function() { btnEl.textContent = origText; }, 2000);
    }

    formEl.addEventListener('submit', function(e) {
        const mode = getActionMode();
        if (selectedPlan.length === 0) {
            e.preventDefault();
            alert('Seleziona almeno una cartella o modulo prima di procedere.');
            return;
        }
        if (mode === 'create' && !document.getElementById('cg-coursename').value.trim()) {
            e.preventDefault();
            alert('Inserisci il nome del corso.');
            return;
        }
        if (mode === 'update' && (!targetCourseSelect || parseInt(targetCourseSelect.value, 10) <= 0)) {
            e.preventDefault();
            alert('Seleziona un corso esistente da aggiornare.');
            return;
        }
        if (mode === 'update' && selectedDeleteTargets.length > 0) {
            e.preventDefault();
            alert('Hai ' + selectedDeleteTargets.length + ' elementi selezionati per l\'eliminazione. Esegui prima la rimozione (o deselezionali), attendi il completamento dell\'elaborazione e poi riapri la modifica per inserire nuovi contenuti.');
            return;
        }
        if (mode === 'update' && activeDeleteJobId > 0 && activeDeleteCourseId === (parseInt(targetCourseSelect.value, 10) || 0)) {
            e.preventDefault();
            alert('È in corso un\'eliminazione su questo corso (Job #' + activeDeleteJobId + '). Attendi il completamento e riapri la modifica prima di avviare nuovi inserimenti.');
            return;
        }
        const unreviewedSubj = selectedPlan.find(function(s) {
            return s.requires_extra_review && !s.ignore_all_extra && !s.extra_applied;
        });
        if (unreviewedSubj) {
            e.preventDefault();
            alert('Attenzione: nella materia "' + unreviewedSubj.title + '" mancano PDF/H5P standard e ci sono file extra da approvare. Clicca su "✓ Approva e posiziona i file extra selezionati" oppure spunta "Ignora tutti i file non previsti" prima di procedere.');
            return;
        }
        let dupCount = 0;
        selectedPlan.forEach(function(s) {
            (s.modules || []).forEach(function(m) {
                if (!m.enabled) return;
                (m.activities || []).forEach(function(a) {
                    if (a.enabled && a._dupReasons && a._dupReasons.length > 0) dupCount++;
                });
            });
        });
        if (dupCount > 0) {
            if (!confirm('Attenzione: ci sono ' + dupCount + ' risorse già presenti nel corso o duplicate nel piano selezionato. Vuoi inserirle comunque (oppure annulla e usa "Deseleziona risorse già presenti")?')) {
                e.preventDefault();
                return;
            }
        }
        planInput.value = JSON.stringify(selectedPlan);
    });
})();
</script>
<?php

echo $OUTPUT->footer();
