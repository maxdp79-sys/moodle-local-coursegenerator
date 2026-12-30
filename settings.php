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
 * Admin settings and navigation links for local_coursegenerator.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('courses', new admin_externalpage(
        'local_coursegenerator_tool',
        get_string('pluginname', 'local_coursegenerator'),
        new moodle_url('/local/coursegenerator/index.php'),
        'local/coursegenerator:manage'
    ));

    $settings = new admin_settingpage(
        'local_coursegenerator',
        get_string('pluginname', 'local_coursegenerator')
    );

    if ($ADMIN->fulltree) {
        global $DB, $CFG;

        $settings->add(new admin_setting_configtext(
            'local_coursegenerator/repopath',
            get_string('repository_path', 'local_coursegenerator'),
            get_string('repository_path_desc', 'local_coursegenerator'),
            rtrim((string)$CFG->dataroot, '/') . '/repository',
            PARAM_PATH
        ));

        $categories = $DB->get_records_menu('course_categories', null, 'sortorder ASC', 'id, name');
        if (!empty($categories)) {
            $defaultcat = array_key_first($categories);
            $settings->add(new admin_setting_configselect(
                'local_coursegenerator/category',
                get_string('coursecategory', 'local_coursegenerator'),
                get_string('coursecategory_desc', 'local_coursegenerator'),
                $defaultcat,
                $categories
            ));
        }

        $installedformats = core_component::get_plugin_list('format');
        $formatoptions = [];
        foreach (array_keys($installedformats) as $fmt) {
            $label = get_string_manager()->string_exists('pluginname', 'format_' . $fmt)
                ? get_string('pluginname', 'format_' . $fmt)
                : $fmt;
            if (in_array($fmt, ['topics', 'focusjourney'], true)) {
                $label .= ' (tested)';
            }
            $formatoptions[$fmt] = $label . ' [' . $fmt . ']';
        }
        if (!empty($formatoptions)) {
            $defaultfmt = isset($formatoptions['topics']) ? 'topics' : array_key_first($formatoptions);
            $settings->add(new admin_setting_configselect(
                'local_coursegenerator/defaultformat',
                get_string('defaultformat', 'local_coursegenerator'),
                get_string('defaultformat_desc', 'local_coursegenerator'),
                $defaultfmt,
                $formatoptions
            ));
        }

        $settings->add(new admin_setting_configtext(
            'local_coursegenerator/cleanupdays',
            get_string('cleanupdays', 'local_coursegenerator'),
            get_string('cleanupdays_desc', 'local_coursegenerator'),
            14,
            PARAM_INT
        ));

        $settings->add(new admin_setting_heading(
            'local_coursegenerator/llm_heading',
            get_string('llm_heading', 'local_coursegenerator'),
            get_string('llm_heading_desc', 'local_coursegenerator')
        ));

        $provideroptions = [
            'none' => get_string('llm_provider_none', 'local_coursegenerator'),
            'openrouter' => 'OpenRouter (consigliato — piano free / multi-modello)',
            'openai' => 'OpenAI (endpoint ufficiale api.openai.com)',
            'openai_compat' => 'OpenAI-compatibile (locale o esterno: Ollama, LM Studio, Groq, vLLM)',
            'zai' => 'Z.ai / GLM (glm-4.5-light — piano free)',
            'gemini' => 'Google Gemini API',
            'anthropic' => 'Anthropic Claude API',
            'core_ai' => 'Moodle AI subsystem (core_ai)',
            'auto' => 'Automatico (Plugin API o Moodle core_ai)',
        ];
        $settings->add(new admin_setting_configselect(
            'local_coursegenerator/llm_provider',
            get_string('llm_provider', 'local_coursegenerator'),
            get_string('llm_provider_desc', 'local_coursegenerator'),
            'none',
            $provideroptions
        ));

        $settings->add(new admin_setting_configtext(
            'local_coursegenerator/llm_endpoint',
            get_string('llm_endpoint', 'local_coursegenerator'),
            get_string('llm_endpoint_desc', 'local_coursegenerator'),
            '',
            PARAM_RAW_TRIMMED
        ));

        $settings->add(new admin_setting_configtext(
            'local_coursegenerator/llm_model',
            get_string('llm_model', 'local_coursegenerator'),
            get_string('llm_model_desc', 'local_coursegenerator'),
            '',
            PARAM_RAW_TRIMMED
        ));

        $settings->add(new admin_setting_configpasswordunmask(
            'local_coursegenerator/llm_apikey',
            get_string('llm_apikey', 'local_coursegenerator'),
            get_string('llm_apikey_desc', 'local_coursegenerator'),
            ''
        ));

        $settings->add(new admin_setting_heading(
            'local_coursegenerator/maps_heading',
            get_string('maps_heading', 'local_coursegenerator'),
            get_string('maps_heading_desc', 'local_coursegenerator')
        ));

        $settings->add(new admin_setting_configtext(
            'local_coursegenerator/rag_endpoint',
            get_string('rag_endpoint', 'local_coursegenerator'),
            get_string('rag_endpoint_desc', 'local_coursegenerator'),
            '',
            PARAM_RAW_TRIMMED
        ));
    }

    $ADMIN->add('localplugins', $settings);
}
