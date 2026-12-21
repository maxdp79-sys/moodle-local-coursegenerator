# Moodle Course Generator (`local_coursegenerator`)

**Version:** `0.4.1` (Beta) · **License:** GNU GPL v3.0 or later · **Component:** `local_coursegenerator`

A Moodle local plugin that automates creating, updating, and cleaning up courses directly from a server filesystem repository. Administrators can either follow a fast **Standard** folder structure (with deep recursive scanning and multi-subject/year expansion) or use **Discovery (Custom)** mode to scan arbitrary directory trees, map homogeneous file groups to active Moodle modules, fine-tune individual items manually, and execute course generation asynchronously in the background.

> **Disclaimer:** This plugin was developed for a specific personal workflow and as a hobby project. It is provided **"AS IS" without warranty of any kind** (under the terms of the GNU GPLv3). **Always take a full backup of your Moodle database and `moodledata` directory — and test on a staging instance first — before creating or modifying courses on a production platform.**

---

## Requirements & Tested Environment

* **Moodle:** `5.1+` required (`4.x` is not supported)
* **PHP:** `8.3+` recommended
* **Tested environment:** Moodle `5.3` with PHP `8.4`
* **Tested course formats:** Custom sections (`topics`) and Focus Journey (`focusjourney`). Any other enabled course format can be selected in the UI and plugin settings, though only `topics` and `focusjourney` have been directly tested.
* **Moodle Cron:** Required for executing background ad-hoc tasks (`\local_coursegenerator\task\generate_course_task`) and periodic cleanup (`\local_coursegenerator\task\cleanup_task`).

---

## Key Features

1. **Two Repository Reading Modes (selected before browsing):**
   * **Standard Mode (Deep Recursive):** Automatically handles nested structures (e.g. `Curriculum / Subject / Year / Module / UD / Part`), expands multi-subject or multi-year parent folders, and recognizes multilingual filenames (`video`/`lezione`, `dispensa`/`handout`/`brochure`/`notes`/`workbook`, `slides`/`presentation`, `test`/`quiz`/`exam`). Inside each folder/module, activities follow the fixed order: `video` → `dispensa` → `slides` → *approved extra resources* → **`h5p` (test) always last**.
   * **Discovery (Custom) Mode:** Recursively inspects arbitrary folder structures, estimates the folder role (*Full course / Subject / Single module / Flat folder*), groups homogeneous files across subfolders, and suggests suitable active Moodle modules.
2. **Granular Extra-File Approval & Mandatory Review:**
   * Non-standard files found inside folders are grouped homogeneously by pattern/extension (`extra_groups`).
   * When standard handout PDFs or H5P tests are missing in a scanned folder, the plugin automatically flags the extra-files panel for review before submission.
   * Approve or ignore by group, filter by multiple file extensions simultaneously (e.g. `.pdf` + `.h5p`), filter by module, or expand any group to uncheck individual files while preserving exact module/folder placement (and placing root-level files directly at subject root).
3. **Interactive Tree Selection, Clear All & Drag-and-Drop:**
   * **1-click tree toggle** in Standard Mode (click once to select, click again to deselect) plus a **Clear selection (Annulla tutto)** button.
   * **Drag-and-drop** reordering (plus `↑` / `↓` buttons) for both subjects and modules, editable subject/module/activity titles, and per-file Manual Mode overrides (`label`, `resource`, `page`, `folder`, `h5pactivity`, `pdfannotator`, `scorm`, `imscp`).
4. **Create, Update, Quick Differential Update & Delete on Existing Courses:**
   * **Create New Course:** Configure name, optional shortname, category, and course format (1 section per page where supported).
   * **Update Existing Course:** Open Moodle's course backup page (`Effettua backup del corso`) in a new tab, inspect current sections and delegated subsections (`mod_subsection`), duplicate-check against `mdl_files_reference` and content hashes, and append new subjects, modules, or single activities without overwriting existing content.
   * **⚡ Quick Differential Update:** Re-scans linked repository folders and prepares only missing/new modules or activities, pre-mapped to matching existing sections and subsections.
   * **🗑 Async Selective & Batch Deletion + Course Reordering:** Select one or more subjects (top-level sections) or modules (`mod_subsection`), approve removal, and execute deletion asynchronously in the background via `generate_course_task` (avoiding HTTP/Cloudflare timeouts, locking conflicting edits/inserts, reporting partial errors, and auto-refreshing the tree when done). Existing course sections, modules, and activities can be reordered directly via drag-and-drop (`⋮⋮`).
5. **Automatic Module Title Generation (Local & Optional AI/LLM):**
   * **Local heuristic (`⚡ Auto` / `⚡ Titoli auto`):** Reads headings directly from `dispensa` PDFs (pure-PHP stream + CMap decoder, falling back to `.vtt` subtitles and subfolder names) with zero external API calls.
   * **LLM / AI (`✨ AI` / `✨ Titoli AI`):** Disabled by default (`None`) so it never consumes tokens from Moodle's default AI provider unintentionally. When explicitly enabled by an administrator, supports **OpenRouter** (free tier `openrouter/free`), **OpenAI** (`api.openai.com`), **OpenAI-compatible** local/external endpoints (Ollama, LM Studio, Groq, vLLM), **Z.ai / GLM** (`glm-4.5-light`), **Google Gemini**, **Anthropic Claude**, and Moodle's `core_ai` subsystem. Topics and first-line excerpts from handouts/subtitles are sent to the configured provider; an API key may be required depending on the provider.
6. **MoodleData Scan Cache, Drafts, Cleanup & Clean Uninstall:**
   * Folder scans and partial drafts are stored dynamically under `$CFG->dataroot/local_coursegenerator/` (no hardcoded paths) with directory modification-time freshness checks.
   * Scheduled task (`\local_coursegenerator\task\cleanup_task`) purges completed/failed job logs and expired scan caches older than a configurable retention period (default: **14 days**). A manual **`Pulisci cache`** button and CLI script (`php local/coursegenerator/cli/cleanup.php --all`) allow immediate forced cleanup on low-disk setups.
   * Uninstalling the plugin removes `$CFG->dataroot/local_coursegenerator/` cleanly via `db/uninstall.php`, and `classes/privacy/provider.php` implements Moodle's Privacy API (GDPR metadata, export, and deletion).
7. **Asynchronous Background Execution:**
   * Course creation and updates run via Moodle ad-hoc background tasks with live progress polling in a collapsible jobs panel at the bottom of the page, preventing browser/HTTP timeouts on large courses.

---

## Standard Mode Directory Structure

In **Standard Mode**, the filesystem repository (default `$CFG->dataroot/repository`) can follow either the standard 3–4 level layout or deeper curriculum trees (numeric year directories such as `01`, `02`, `04` are detected automatically):

```text
repository_root/
├── [CurriculumOrSubject]/        (e.g., "mat", "ita", "afm/eco_azi", "serv_socsan/ser_soc")
│   └── [YearFolder]/             (optional, e.g., "01", "02", "04")
│       └── [ModuleFolder]/       (e.g., "modulo 1", "M01_...", "Modulo1_...")
│           └── [UDFolder]/       (optional intermediate unit folder, e.g., "UD 1 ...")
│               └── [PartFolder]/ (optional, e.g., "M01_..._p1")
│                   ├── video.mp4
│                   ├── dispensa.pdf
│                   ├── slides.pdf
│                   └── test.h5p
```

### Standard File Mapping Rules

| File Type / Synonyms | Moodle Activity | Default Storage | Default Title |
| :--- | :--- | :--- | :--- |
| `video.mp4` (`lesson`, `lezione`, `lecture`, `clase`, `cours`, `clip`) | Label (`mod_label`, HTML5 `<video>`) | Linked | `parte X` |
| `dispensa.pdf` (`dispense`, `appunti`, `riassunto`/`riassunti`, `sintesi`, `scheda`/`schede`, `spiegazione`/`spiegazioni`, `manuale`/`manuali`, `guida`, `compendio`, `teoria`, `approfondimento`, `fascicolo`, `materiale`, `lettura`, `note`, `testo`, plus EN/FR/ES: `handout`, `brochure`, `notes`, `workbook`, `manual`, `dossier`, `guia`, `summary`, `study_guide`, `reading`, `syllabus`, `fiche`) | Resource (`mod_resource`) | Linked | `dispensa` |
| `slides.pdf` / `slide.pdf` (`presentation`, `presentazione`, `diapositivas`, `diapos`) | Resource (`mod_resource`) | Linked | `slides` |
| `test.h5p` / `quiz.h5p` (`exam`, `esame`, `examen`, `evaluacion`, `verifica`) | H5P Activity (`mod_h5pactivity`, 70% pass grade) | Embedded | `test <subject> modulo X parte Y` |

Any prefix/suffix matching those tokens (e.g. `*-lezione.mp4`, `*-dispensa.pdf`, `*-slides.pdf`, `*-quiz.h5p`) is also recognized automatically. `lezione.pdf` and subtitle/metadata files (`.vtt`, `.srt`, `.json`, `.txt`) are excluded by default unless explicitly enabled.

### Custom Title Placeholders

When choosing the **Custom (`Personalizzato...`)** title rule in Discovery Mode or for unexpected file groups, you can use these placeholders:

* `{materia}` — Subject name
* `{modulo}` — Module number
* `{parte}` — Part number
* `{file}` — Clean filename without extension
* `{cartella}` — Parent folder name

Example: `Dialoghi Modulo {modulo}` produces `Dialoghi Modulo 1`, `Dialoghi Modulo 2`, etc.

---

## Linked vs Embedded Files

* **Linked (Repository Reference):** Stores only a reference in `mdl_files_reference` instead of duplicating large videos/PDFs in Moodle's filepool. This requires an enabled Moodle **File system** repository instance pointing to the exact same directory configured in Course Generator's settings. If no matching File system repository instance is found, the plugin automatically falls back to copying files.
* **Embedded (Copied):** Copies the file into Moodle's internal filepool. Recommended (and automatically suggested) for `h5pactivity`, `scorm`, `imscp`, and `page` resources.

---

## Installation & Setup

1. Place the plugin folder into `<moodle_root>/public/local/coursegenerator` (or `<moodle_root>/local/coursegenerator` depending on your Moodle directory layout).
2. Navigate to **Site Administration > Notifications** (or run `php admin/cli/upgrade.php --non-interactive`) to install/upgrade the `local_coursegenerator_jobs` table, scheduled task, and `local/coursegenerator:manage` capability.
3. Ensure the web server and cron user (e.g. `www-data`) has read permissions on the repository directory and write permissions on `$CFG->dataroot`.
4. Ensure Moodle **cron** runs regularly so background generation and cleanup tasks execute promptly.
5. Configure defaults at **Site Administration > Plugins > Local plugins > Course Generator** (repository path defaulting to `$CFG->dataroot/repository`, default category, default course format, job/cache retention days, and optional LLM provider/endpoint/model/API key).
6. Access the tool at **Site Administration > Courses > Course Generator** (`/local/coursegenerator/index.php`) — restricted to administrators/managers with `local/coursegenerator:manage`.

---

## License & Copyright

* Copyright (C) 2026 `maxdp79-sys`
* Licensed under the **GNU General Public License v3.0 or later** (see `LICENSE`). Any distributed modifications must also be released under the GNU GPLv3+.
