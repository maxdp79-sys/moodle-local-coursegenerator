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
$string['repository_path_desc'] = 'Percorso assoluto del repository filesystem Moodle sul server. Predefinito: <code>$CFG->dataroot/repository</code> (es. <code>/var/moodledata/repository</code> o sottocartella dedicata).';
$string['coursecategory'] = 'Categoria predefinita';
$string['coursecategory_desc'] = 'Categoria per i nuovi corsi.';
$string['defaultformat'] = 'Formato corso predefinito';
$string['defaultformat_desc'] = 'Formato corso predefinito per i nuovi corsi. Nota: il plugin è stato testato ufficialmente con Sezioni personalizzabili (<code>topics</code>) e Focus Journey (<code>focusjourney</code>).';
$string['cleanupdays'] = 'Conservazione log lavori (giorni)';
$string['cleanupdays_desc'] = 'Elimina automaticamente tramite task pianificato i job completati/falliti e i file di cache obsoleti più vecchi del numero di giorni indicato. Inserisci <code>0</code> per disabilitare la pulizia automatica. Predefinito: <code>14</code> giorni.';
$string['taskcleanup'] = 'Pulizia periodica lavori e cache di Course Generator';
$string['generate_course'] = 'Crea corso';
$string['not_admin'] = 'Funzione riservata agli amministratori.';

$string['llm_heading'] = 'Generazione Automatica Titoli Modulo (LLM / AI)';
$string['llm_heading_desc'] = 'Impostazioni opzionali per generare i titoli dei moduli con un LLM a partire dalle prime righe delle dispense PDF. La generazione automatica locale (⚡ Auto) funziona invece senza alcuna chiave API. Consiglio: <strong>OpenRouter</strong> offre un piano gratuito più che sufficiente per generare i titoli dei moduli.';
$string['llm_provider'] = 'Provider LLM';
$string['llm_provider_none'] = 'Nessuno (disabilitato — solo generazione locale)';
$string['llm_provider_desc'] = 'Scegli il provider AI per i titoli. Predefinito: <code>Nessuno</code> (per evitare consumi accidentali di token). <strong>OpenRouter</strong> e <strong>Z.ai</strong> offrono piani gratuiti adatti ai titoli; <strong>OpenAI</strong> usa l\'API ufficiale; <strong>OpenAI-compatibile</strong> è pensato per endpoint locali o esterni (Ollama, LM Studio, Groq, vLLM).';
$string['llm_endpoint'] = 'Endpoint API LLM (opzionale)';
$string['llm_endpoint_desc'] = 'Lascia vuoto per usare l\'endpoint predefinito del provider selezionato:<br>• <strong>OpenRouter:</strong> <code>https://openrouter.ai/api/v1/chat/completions</code><br>• <strong>OpenAI:</strong> <code>https://api.openai.com/v1/chat/completions</code><br>• <strong>Z.ai (GLM):</strong> <code>https://api.z.ai/api/paas/v4/chat/completions</code><br>• <strong>Gemini:</strong> <code>https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent</code><br>• <strong>Anthropic:</strong> <code>https://api.anthropic.com/v1/messages</code><br>• <strong>OpenAI-compatibile (locale/esterno):</strong> es. Ollama <code>http://localhost:11434/v1/chat/completions</code> oppure Groq <code>https://api.groq.com/openai/v1/chat/completions</code>';
$string['llm_model'] = 'Modello LLM (opzionale)';
$string['llm_model_desc'] = 'Lascia vuoto per usare il modello predefinito del provider, oppure indica un modello valido:<br>• <strong>OpenRouter:</strong> <code>openrouter/free</code> (oppure <code>meta-llama/llama-3.3-70b-instruct:free</code>)<br>• <strong>Z.ai:</strong> <code>glm-4.5-light</code> (o <code>glm-4.5-flash</code>)<br>• <strong>OpenAI:</strong> <code>gpt-4o-mini</code> (o <code>gpt-4.1-mini</code>)<br>• <strong>Gemini:</strong> <code>gemini-2.5-flash</code><br>• <strong>Anthropic:</strong> <code>claude-haiku-4-5</code><br>• <strong>OpenAI-compatibile (Ollama):</strong> es. <code>llama3.1</code> o <code>qwen2.5</code>';
$string['llm_apikey'] = 'API Key LLM';
$string['llm_apikey_desc'] = 'Chiave API del provider selezionato (salvata nella configurazione Moodle; non necessaria con Moodle <code>core_ai</code> o endpoint locali senza autenticazione come Ollama).';

$string['maps_heading'] = 'Mappe Mentali e Concettuali Interattive (SVG)';
$string['maps_heading_desc'] = 'Le mappe SVG che contengono <code>mappa</code> o <code>map</code> nel nome vengono importate come attività interattive collegate alla dispensa PDF della stessa cartella e, se configurato, interrogate anche sul DB RAG.';
$string['rag_endpoint'] = 'Endpoint API RAG (opzionale)';
$string['rag_endpoint_desc'] = 'URL base del servizio API RAG opzionale usato dal visualizzatore interattivo delle mappe (es. <code>http://host:8006</code>, interroga <code>POST /query</code>). Lascia vuoto per mantenere solo il collegamento diretto alla dispensa PDF.';

$string['privacy:metadata'] = 'Il plugin Course Generator non memorizza dati personali al di fuori dei log di esecuzione dei job e delle bozze temporanee di configurazione.';
$string['privacy:metadata:local_coursegenerator_jobs'] = 'Informazioni sui job di creazione, aggiornamento ed eliminazione corsi avviati dagli utenti (rimossi periodicamente dal task di pulizia).';
$string['privacy:metadata:local_coursegenerator_jobs:userid'] = 'ID dell\'utente che ha richiesto l\'operazione sul corso.';
$string['privacy:metadata:local_coursegenerator_jobs:coursename'] = 'Nome del corso in fase di creazione o aggiornamento.';
$string['privacy:metadata:local_coursegenerator_jobs:status'] = 'Stato del job (pending, running, completed, failed).';
$string['privacy:metadata:local_coursegenerator_jobs:timecreated'] = 'Timestamp di creazione del job.';
$string['privacy:metadata:preference:local_coursegenerator_draft'] = 'Bozza temporanea di configurazione del corso salvata dall\'utente in MoodleData.';
$string['privacy:metadata:external:ai'] = 'Servizio AI Esterno';
$string['privacy:metadata:external:ai:text'] = 'Argomenti dei corsi, titoli delle cartelle ed estratti di testo delle dispense inviati a provider AI esterni (OpenRouter, OpenAI, OpenAI-compatibile, Z.ai, Gemini, Anthropic o Moodle core_ai) quando la generazione automatica dei titoli tramite AI è abilitata esplicitamente dall\'amministratore.';
$string['privacy:metadata:external:ai:excerpts'] = 'Estratti delle prime righe delle dispense PDF inviati ai provider AI per la generazione intelligente dei titoli.';
$string['privacy:metadata:external:ai:desc'] = 'Quando la generazione dei titoli tramite AI è abilitata nelle impostazioni, i riassunti dei moduli e gli estratti di testo delle dispense vengono inviati al provider AI configurato per generare titoli dei moduli descrittivi.';
