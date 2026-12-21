# Project Overview & Roadmap (`local_coursegenerator`)

**Current Version:** `0.4.1` (`2026122001`) · **Moodle Target:** `5.1+` (tested on `5.3` / PHP `8.4`)

---

## Architecture & File Map

| File | Purpose |
| :--- | :--- |
| `version.php` | Plugin metadata (`0.4.1`, `2026122001`, `MATURITY_BETA`). |
| `settings.php` | Admin settings (`$CFG->dataroot/repository` default, category, format, `cleanupdays`, LLM providers: OpenRouter, OpenAI, OpenAI-compatible, Z.ai, Gemini, Anthropic, `core_ai`, `auto`, `none`). |
| `index.php` | Main admin UI: create/update modes, existing course structure inspector with drag-and-drop reordering and async deletion lock/refresh, quick differential update, lazy repository tree with 1-click toggle, Discovery panel, extra-file approval UI, drag-and-drop subjects/modules, and background jobs panel. |
| `ajax.php` | AJAX JSON endpoint (`listdir`, `inspect`, `discover`, `buildplan`, `coursestructure`, `deletecoursetarget`, `movecourseitem`, `diffcourse`, `purgecache`, `savedraft`, `loaddraft`, `deletedraft`, `jobs`, `genmodtitle`). |
| `cli/cleanup.php` | Forced manual cleanup CLI script (`--cache`, `--drafts`, `--jobs`, `--all`). |
| `classes/manager.php` | Core engine: safe path resolution, tree fingerprinting, Moodledata scan cache & drafts, deep Standard & Discovery scanners (filtering `.json`/non-Moodle metadata files), pure-PHP PDF/VTT text extractor, local/LLM title generator, course creation/update/diff/move/deletion, and activity builders (`label`, `resource`, `page`, `folder`, `h5pactivity`, `pdfannotator`, `scorm`, `imscp`). |
| `classes/task/generate_course_task.php` | Ad-hoc background task executing course creation, update, and deletion jobs without HTTP timeouts. |
| `classes/task/cleanup_task.php` | Scheduled daily task purging completed/failed job rows and stale scan cache files older than `cleanupdays` (default 14 days). |
| `classes/privacy/provider.php` | Moodle GDPR Privacy API implementation (`local_coursegenerator_jobs`, user draft preference & Moodledata draft file deletion, external AI metadata). |
| `db/install.xml` & `db/upgrade.php` | Schema and upgrade steps for `local_coursegenerator_jobs`. |
| `db/tasks.php` & `db/uninstall.php` | Scheduled task registration and `$CFG->dataroot/local_coursegenerator` cleanup on uninstall. |
| `db/access.php` | `local/coursegenerator:manage` capability definition. |
| `lang/en/` & `lang/it/` | English and Italian language packs. |
| `styles.css` | Dedicated stylesheet for UI tree, selection cards, extra-file approval panel, drag handles, and progress bars. |

---

## Completed Milestones (up to `0.4.1`)

- **Dynamic Paths & Clean Uninstall (`0.4.0`):** Removed hardcoded `/var/moodledata/...` paths; defaults use `$CFG->dataroot/repository` and `$CFG->dataroot/local_coursegenerator/{cache,drafts}`. Added `db/uninstall.php`.
- **Deep Standard Scanning (`0.4.0`):** Handles multi-subject/year containers (`afm`, `serv_socsan`, etc.), nested unit folders (`UD`), middle-position part tags (`_p_1_`), and ignores asset subfolders (`slides`, `images`, `M*_slides`, `M*_images`).
- **Canonical Resource Ordering (`0.4.0`):** Inside every folder/module: `video` → `dispensa` → `slides` → *other approved folder files* → `h5p` (test always last). Root-level subject files stay at subject root.
- **Extra-File Approval & Mandatory Review (`0.4.0`):** Homogeneous grouping, mandatory review alert when standard `dispensa.pdf` or `test.h5p` are missing, multi-extension selector, module filter, and per-file checkboxes (`Use all` / uncheck exceptions).
- **UI Ergonomics & Maintenance (`0.4.0`):** 1-click tree toggle, `Clear selection (Annulla tutto)` button, separated `OpenAI` / `OpenAI-compatible` / `OpenRouter` / `Z.ai`, daily `cleanup_task` (`cleanupdays`, default 14), and updated `privacy/provider.php`.
- **Handle-Scoped Drag-and-Drop in Selected Plan (`0.4.1`):** Fixed subject and module drag-and-drop by adding `⋮⋮` drag handles and activating `draggable` only while dragging from the handle (eliminating input/select conflicts and border flicker).
- **Async Course Deletion & UI Lock/Auto-Refresh (`0.4.1`):** `deletecoursetarget` now queues a background `generate_course_task` (`actionmode = 'delete'`) with progress tracking in the jobs panel, locks other edits on that course while running, and automatically refreshes the course tree when finished (plus manual `↻ Aggiorna corso` button).
- **Existing Course Drag-and-Drop Reordering (`0.4.1`):** Sections (`sectionnum > 0`), delegated subsections (`mod_subsection`), and activities can now be dragged and reordered directly inside `#cg-existing-course-tree` via `movecourseitem` + Moodle 5.3 `formatactions`.
- **Improved Quick Differential Update (`0.4.1`):** `diff_course_against_repo()` now matches renamed subsections by repository reference prefix, scopes hash deduplication to the matched module/section, avoids generic-filename (`dispensa.pdf`, `video.mp4`, `slides.pdf`) false skips against activities that have distinct repository refs, and reports `new_extra_files_count` in a status banner.
- **Ignore `.json` & Non-Moodle System Files (`0.4.1`):** `is_ignored_file_name()` completely excludes `.json`, `.lock`, `.log`, `.tmp`, `.bak`, scripts, binaries, and OS junk files from both Standard `extra_groups` and Discovery scans (with bumped cache keys `standard_v3:` / `discover_v2:`).
- **Forced Manual Cleanup (`0.4.1`):** Added `purge_storage_and_jobs()` (reused by `cleanup_task` with `$cutoff`), `cli/cleanup.php` (`--cache`, `--drafts`, `--jobs`, `--all`), `purgecache` AJAX endpoint, and the `Pulisci cache` button in `index.php`.
- **Batch Multi-Target Background Deletion & Server-Side Lock (`0.4.1`):** Added `queue_bulk_delete_job()` / `delete_course_targets_batch()` with checkboxes and approval bar in `#cg-existing-course-tree`, server-side concurrency check preventing overlapping delete jobs on the same course, partial-failure warnings in job logs, submit blocking when deletions are selected or running, and dropped wasted `get_course_structure()` calls inside background deletes.
- **Parent-Folder Ordering Fix (`0.4.1`):** Kept module/unit-root files (e.g. `Esercizi fine modulo.pdf`) after their child part subfolders in both `build_plan_from_discovery()` and `sortModuleActivities()`.

---

## Remaining TODO / Future Roadmap

### Planned Features
- **Mind/Concept Maps Placement & Generation *(needs deeper analysis)*:** Define standard conventions and placement rules (after `slides`, before `h5p` test), and evaluate background generation from handout PDF text (pure-PHP SVG from configured LLM such as Qwen vs local heading-tree fallback, optional repository `.svg` persistence).

### Moodle Plugins Directory Code Quality Items (Tracked for `0.5.0+`)
- Convert remaining hardcoded UI strings in `index.php` and `classes/manager.php` to `get_string()` entries in `lang/en/` and `lang/it/`.
- Migrate inline `<script>` in `index.php` to Mustache templates (`templates/`) + AMD JS module (`amd/src/`) using Moodle's Output API.
- Expose AJAX endpoints via Moodle External Services (`db/services.php` + `classes/external/`) instead of `ajax.php`.
- Migrate `local_coursegenerator_manager` to autoloaded namespaced classes under `classes/local/` (`namespace local_coursegenerator;`).
