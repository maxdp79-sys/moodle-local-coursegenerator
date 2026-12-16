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
 * Italian language strings for local_coursegenerator.
 *
 * @package    local_coursegenerator
 * @copyright  2026 maxdp79-sys
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Course Generator';
$string['coursegenerator:manage'] = 'Gestione corsi da repository';
$string['repository_path'] = 'Repository';
$string['repository_path_desc'] = 'Percorso completo del repository Moodle (es. /var/moodledata/repository/amcr)';
$string['coursecategory'] = 'Categoria predefinita';
$string['coursecategory_desc'] = 'Categoria per i nuovi corsi';
$string['defaultformat'] = 'Formato corso predefinito';
$string['defaultformat_desc'] = 'Formato corso predefinito per i nuovi corsi. Nota: il plugin è stato testato solo con Sezioni personalizzabili (topics) e Focus Journey (focusjourney).';
$string['generate_course'] = 'Crea corso';
$string['not_admin'] = 'Funzione riservata agli amministratori.';
$string['llm_heading'] = 'Generazione Automatica Titoli Modulo (LLM / AI)';
$string['llm_heading_desc'] = 'Impostazioni opzionali per generare i titoli dei moduli con un LLM a partire dalle prime righe delle dispense PDF. La generazione automatica locale funziona invece senza alcuna chiave API.';
$string['llm_provider'] = 'Provider LLM';
$string['llm_provider_none'] = 'Nessuno (disabilitato — solo generazione locale)';
$string['llm_provider_desc'] = 'Scegli come generare i titoli tramite AI. Il valore predefinito è Nessuno (disabilitato) per evitare di consumare accidentalmente token dal provider AI predefinito di Moodle. Altre opzioni: Automatico (usa la chiave del plugin se configurata, altrimenti il sottosistema AI di Moodle), Moodle core_ai, OpenAI/compatibile, Google Gemini o Anthropic.';
$string['llm_endpoint'] = 'Endpoint API LLM (opzionale)';
$string['llm_endpoint_desc'] = 'Lascia vuoto per usare l\'endpoint predefinito del provider, oppure inserisci un URL personalizzato (es. Ollama http://localhost:11434/v1/chat/completions, Groq, OpenRouter).';
$string['llm_model'] = 'Modello LLM (opzionale)';
$string['llm_model_desc'] = 'Nome del modello (es. gpt-4o-mini, gemini-2.5-flash, claude-haiku-4-5, llama3.1). Lascia vuoto per il modello predefinito.';
$string['llm_apikey'] = 'API Key LLM';
$string['llm_apikey_desc'] = 'Chiave API del provider selezionato (salvata nella configurazione Moodle; non necessaria con Moodle core_ai o endpoint locali senza autenticazione).';

$string['privacy:metadata'] = 'Il plugin Course Generator non memorizza dati personali al di fuori dei log di esecuzione dei job e delle bozze temporanee di configurazione.';
$string['privacy:metadata:local_coursegenerator_jobs'] = 'Informazioni sui job di creazione e aggiornamento corsi avviati dagli utenti.';
$string['privacy:metadata:local_coursegenerator_jobs:userid'] = 'ID dell\'utente che ha richiesto la generazione o l\'aggiornamento del corso.';
$string['privacy:metadata:local_coursegenerator_jobs:coursename'] = 'Nome del corso in fase di creazione o aggiornamento.';
$string['privacy:metadata:local_coursegenerator_jobs:status'] = 'Stato del job (pending, processing, completed, error).';
$string['privacy:metadata:local_coursegenerator_jobs:timecreated'] = 'Timestamp di creazione del job.';
$string['privacy:metadata:preference:local_coursegenerator_draft'] = 'Bozza temporanea di configurazione del corso salvata dall\'utente.';
$string['privacy:metadata:external:ai'] = 'Servizio AI Esterno';
$string['privacy:metadata:external:ai:text'] = 'Argomenti dei corsi, titoli delle cartelle ed estratti di testo delle dispense inviati a provider AI esterni (OpenAI, Gemini, Anthropic o Moodle core_ai) quando la generazione automatica dei titoli tramite AI è abilitata esplicitamente dall\'amministratore.';
$string['privacy:metadata:external:ai:excerpts'] = 'Estratti delle prime righe delle dispense PDF inviati ai provider AI per la generazione intelligente dei titoli.';
$string['privacy:metadata:external:ai:desc'] = 'Quando la generazione dei titoli tramite AI è abilitata nelle impostazioni, i riassunti dei moduli e gli estratti di testo delle dispense vengono inviati al provider AI configurato per generare titoli dei moduli descrittivi.';
