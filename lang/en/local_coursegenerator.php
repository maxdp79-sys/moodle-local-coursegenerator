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
 * English language strings for local_coursegenerator.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Course Generator';
$string['coursegenerator:manage'] = 'Manage and generate courses from repository';
$string['repository_path'] = 'Repository path';
$string['repository_path_desc'] = 'Absolute path on disk to the Moodle filesystem repository directory. Default: <code>$CFG->dataroot/repository</code> (e.g. <code>/var/moodledata/repository</code>).';
$string['coursecategory'] = 'Default course category';
$string['coursecategory_desc'] = 'Default category for generated courses.';
$string['defaultformat'] = 'Default course format';
$string['defaultformat_desc'] = 'Default course format for generated courses. Note: this plugin has only been tested with <code>topics</code> (Custom sections) and <code>focusjourney</code>.';
$string['cleanupdays'] = 'Job log retention (days)';
$string['cleanupdays_desc'] = 'Automatically delete completed/failed background jobs and stale scan cache files older than this number of days via scheduled task. Set to <code>0</code> to disable automatic cleanup. Default: <code>14</code> days.';
$string['taskcleanup'] = 'Periodic cleanup of Course Generator jobs and cache';
$string['generate_course'] = 'Generate course';
$string['not_admin'] = 'Access restricted to administrators.';

$string['llm_heading'] = 'Automatic Module Title Generation (LLM)';
$string['llm_heading_desc'] = 'Optional settings for AI-powered module title generation from handout PDF excerpts. Local heuristic title generation (⚡ Auto) works without any API key. Tip: <strong>OpenRouter</strong> provides a free tier more than sufficient for generating module titles.';
$string['llm_provider'] = 'LLM provider';
$string['llm_provider_none'] = 'None (disabled — local generation only)';
$string['llm_provider_desc'] = 'Choose how AI module titles are generated. Default: <code>None</code> (disabled to avoid accidentally consuming tokens). <strong>OpenRouter</strong> and <strong>Z.ai</strong> offer free tiers suitable for titles; <strong>OpenAI</strong> uses the official API; <strong>OpenAI-compatible</strong> targets local or external endpoints (Ollama, LM Studio, Groq, vLLM).';
$string['llm_endpoint'] = 'LLM API endpoint (optional)';
$string['llm_endpoint_desc'] = 'Leave empty to use the selected provider default:<br>• <strong>OpenRouter:</strong> <code>https://openrouter.ai/api/v1/chat/completions</code><br>• <strong>OpenAI:</strong> <code>https://api.openai.com/v1/chat/completions</code><br>• <strong>Z.ai (GLM):</strong> <code>https://api.z.ai/api/paas/v4/chat/completions</code><br>• <strong>Gemini:</strong> <code>https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent</code><br>• <strong>Anthropic:</strong> <code>https://api.anthropic.com/v1/messages</code><br>• <strong>OpenAI-compatible (local/external):</strong> e.g. Ollama <code>http://localhost:11434/v1/chat/completions</code> or Groq <code>https://api.groq.com/openai/v1/chat/completions</code>';
$string['llm_model'] = 'LLM model (optional)';
$string['llm_model_desc'] = 'Leave empty for provider default, or enter a usable model identifier:<br>• <strong>OpenRouter:</strong> <code>openrouter/free</code> (or <code>meta-llama/llama-3.3-70b-instruct:free</code>)<br>• <strong>Z.ai:</strong> <code>glm-4.5-light</code> (or <code>glm-4.5-flash</code>)<br>• <strong>OpenAI:</strong> <code>gpt-4o-mini</code> (or <code>gpt-4.1-mini</code>)<br>• <strong>Gemini:</strong> <code>gemini-2.5-flash</code><br>• <strong>Anthropic:</strong> <code>claude-haiku-4-5</code><br>• <strong>OpenAI-compatible (Ollama):</strong> e.g. <code>llama3.1</code> or <code>qwen2.5</code>';
$string['llm_apikey'] = 'LLM API key';
$string['llm_apikey_desc'] = 'API key for the selected external LLM provider (stored in Moodle configuration; not needed for Moodle <code>core_ai</code> or unauthenticated local endpoints such as Ollama).';

$string['maps_heading'] = 'Interactive Mind & Concept Maps (SVG)';
$string['maps_heading_desc'] = 'SVG maps matching <code>*mappa*.svg</code> or <code>*map*.svg</code> are imported as interactive map activities linked to the matching folder handout PDF and optionally enriched via a RAG API.';
$string['rag_endpoint'] = 'RAG API endpoint (optional)';
$string['rag_endpoint_desc'] = 'Base URL of the optional RAG API service used by the interactive map viewer (e.g. <code>http://host:8006</code>, queries <code>POST /query</code>). Leave empty to link map nodes directly to the handout PDF only.';

$string['privacy:metadata'] = 'The Course Generator plugin does not store personal user data permanently outside of job execution logs and work-in-progress configuration drafts.';
$string['privacy:metadata:local_coursegenerator_jobs'] = 'Information about course generation, update, and deletion jobs requested by users (periodically purged by the cleanup scheduled task).';
$string['privacy:metadata:local_coursegenerator_jobs:userid'] = 'The ID of the user who requested the course operation.';
$string['privacy:metadata:local_coursegenerator_jobs:coursename'] = 'The name of the course being generated or updated.';
$string['privacy:metadata:local_coursegenerator_jobs:status'] = 'The status of the generation job (pending, running, completed, failed).';
$string['privacy:metadata:local_coursegenerator_jobs:timecreated'] = 'The timestamp when the job was created.';
$string['privacy:metadata:preference:local_coursegenerator_draft'] = 'Temporary work-in-progress course configuration draft saved by the user in MoodleData.';
$string['privacy:metadata:external:ai'] = 'External AI Service';
$string['privacy:metadata:external:ai:text'] = 'Course topics, subfolder titles, and handout text excerpts sent to external AI providers (OpenRouter, OpenAI, OpenAI-compatible, Z.ai, Gemini, Anthropic, or Moodle core_ai) when AI module title generation is explicitly enabled by the administrator.';
$string['privacy:metadata:external:ai:excerpts'] = 'Handout PDF first-line excerpts sent to AI providers for smart title generation.';
$string['privacy:metadata:external:ai:desc'] = 'When AI title generation is enabled in settings, module summaries and handout text excerpts are sent to the configured AI provider to generate descriptive module titles.';
