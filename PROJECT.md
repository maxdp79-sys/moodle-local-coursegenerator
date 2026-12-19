# Project Overview & Roadmap (`local_coursegenerator`)

**Current Version:** `0.4.0` (`2026121901`) · **Moodle Target:** `5.1+` (tested on `5.3` / PHP `8.4`)

---

## Architecture & File Map

| File | Purpose |
| :--- | :--- |
| `version.php` | Plugin metadata (`0.4.0`, `2026121901`, `MATURITY_BETA`). |
| `settings.php` | Admin settings (`$CFG->dataroot/repository` default, category, format, `cleanupdays`, LLM providers: OpenRouter, OpenAI, OpenAI-compatible, Z.ai, Gemini, Anthropic, `core_ai`, `auto`, `none`). |
| `index.php` | Main admin UI: create/update modes, existing course structure inspector & deletion, quick differential update, lazy repository tree with 1-click toggle, Discovery panel, extra-file approval UI, drag-and-drop subjects/modules, and background jobs panel. |
| `ajax.php` | AJAX JSON endpoint (`listdir`, `inspect`, `discover`, `buildplan`, `coursestructure`, `deletecoursetarget`, `diffcourse`, `savedraft`, `loaddraft`, `deletedraft`, `jobs`, `genmodtitle`). |
| `classes/manager.php` | Core engine: safe path resolution, tree fingerprinting, Moodledata scan cache & drafts, deep Standard & Discovery scanners, pure-PHP PDF/VTT text extractor, local/LLM title generator, course creation/update/diff/deletion, and activity builders (`label`, `resource`, `page`, `folder`, `h5pactivity`, `pdfannotator`, `scorm`, `imscp`). |
| `classes/task/generate_course_task.php` | Ad-hoc background task executing course creation and update jobs without HTTP timeouts. |
| `classes/task/cleanup_task.php` | Scheduled daily task purging completed/failed job rows and stale scan cache files older than `cleanupdays` (default 14 days). |
| `classes/privacy/provider.php` | Moodle GDPR Privacy API implementation (`local_coursegenerator_jobs`, user draft preference & Moodledata draft file deletion, external AI metadata). |
| `db/install.xml` & `db/upgrade.php` | Schema and upgrade steps for `local_coursegenerator_jobs`. |
| `db/tasks.php` & `db/uninstall.php` | Scheduled task registration and `$CFG->dataroot/local_coursegenerator` cleanup on uninstall. |
| `db/access.php` | `local/coursegenerator:manage` capability definition. |
| `lang/en/` & `lang/it/` | English and Italian language packs. |
| `styles.css` | Dedicated stylesheet for UI tree, selection cards, extra-file approval panel, drag handles, and progress bars. |

---

## Completed Milestones (up to `0.4.0`)

- **Dynamic Paths & Clean Uninstall:** Removed hardcoded `/var/moodledata/...` paths; defaults use `$CFG->dataroot/repository` and `$CFG->dataroot/local_coursegenerator/{cache,drafts}`. Added `db/uninstall.php`.
- **Deep Standard Scanning:** Handles multi-subject/year containers (`afm`, `serv_socsan`, etc.), nested unit folders (`UD`), middle-position part tags (`_p_1_`), and ignores asset subfolders (`slides`, `images`, `M*_slides`, `M*_images`).
- **Canonical Resource Ordering:** Inside every folder/module: `video` → `dispensa` → `slides` → *other approved folder files* → `h5p` (test always last). Root-level subject files stay at subject root.
- **Extra-File Approval & Mandatory Review:** Homogeneous grouping (preventing fragmented PDF groups), automatic mandatory review alert when standard `dispensa.pdf` or `test.h5p` are missing, multi-extension selector, module filter, and per-file checkboxes (`Use all` / uncheck exceptions).
- **UI Ergonomics:** 1-click tree toggle, `Clear selection (Annulla tutto)` button, and drag-and-drop reordering for both subjects and modules.
- **Existing Course Management:** Fixed section `0` targeting, added **⚡ Quick Differential Update** (`diffcourse`) to detect only new/missing items, and **🗑 Delete** (`deletecoursetarget`) for sections and `mod_subsection` modules.
- **LLM Fixes & Providers:** Separated `OpenAI` from `OpenAI-compatible`, added `OpenRouter` (`openrouter/free`) and `Z.ai` (`glm-4.5-light`), auto-normalized `/chat/completions` endpoints, and improved error messages.
- **Maintenance:** Added daily `cleanup_task` with configurable `cleanupdays` (default 14) and updated `privacy/provider.php`.

---

## Future Roadmap / Moodle Plugins Directory Checklist

### Planned Features
- **Mind/Concept Maps Placement:** Define standard conventions and dedicated placement rules for mind maps and concept maps (after `slides`, before `h5p` test).
- **Background Bulk Deletion:** Offload multi-section course deletion to `generate_course_task` if deleting very large multi-subject courses in a single batch becomes slow.

### Moodle Plugins Directory Code Quality Items (Tracked for `0.5.0+`)
- Convert remaining hardcoded UI strings in `index.php` and `classes/manager.php` to `get_string()` entries in `lang/en/` and `lang/it/`.
- Migrate inline `<script>` in `index.php` to Mustache templates (`templates/`) + AMD JS module (`amd/src/`) using Moodle's Output API.
- Expose AJAX endpoints via Moodle External Services (`db/services.php` + `classes/external/`) instead of `ajax.php`.
- Migrate `local_coursegenerator_manager` to autoloaded namespaced classes under `classes/local/` (`namespace local_coursegenerator;`).
