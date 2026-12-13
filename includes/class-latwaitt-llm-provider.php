<?php
/**
 * What every translation engine has to be able to do.
 *
 * The plugin started with one engine, OpenAI, and one way of talking to it:
 * submit a non-blocking job, get a response id, poll it on the cron. That shape
 * is specific to OpenAI's Responses API and no other engine shares it — Gemini
 * has no non-blocking single request, and the machine-translation engines
 * answer immediately and have nothing to poll. So the contract here is written
 * around three dispatch modes rather than one:
 *
 *   background  submit now, poll later      (OpenAI)
 *   batch       submit a batch, poll later  (the LLM engines' cheaper tier)
 *   sync        answer in the same request  (the MT engines, and any LLM
 *                                            without an async mode)
 *
 * A subclass declares which of those it supports and implements only those.
 * {@see LATWAITT_LLM_Factory::get_dispatch_mode()} picks one per job, and the
 * queue routes accordingly.
 *
 * The prompt machinery lives here rather than in each subclass, because it is
 * the same question asked of every language model. Machine-translation engines
 * take strings, not prompts, so {@see LATWAITT_MT_Provider} overrides that part
 * wholesale.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class LATWAITT_LLM_Provider {

    /** Dispatch modes, in the order the factory prefers them. */
    const MODE_BACKGROUND = 'background';
    const MODE_BATCH      = 'batch';
    const MODE_SYNC       = 'sync';

    /** Normalized job statuses, shared by every engine. */
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED   = 'completed';
    const STATUS_FAILED      = 'failed';

    /**
     * The placeholders the core fills in when it builds a prompt.
     *
     * `{{glossary}}` is deliberately absent: the core resolves it to an empty
     * string and the add-on is what gives it a value, so the add-on is what
     * adds it to this list.
     *
     * @var string[]
     */
    const PROMPT_PLACEHOLDERS = array(
        '{{source_language}}',
        '{{destination_language}}',
        '{{website_context}}',
    );

    /** Request timeout for a poll or a submit. */
    const API_TIMEOUT = 30;

    /**
     * Request timeout for a synchronous translation.
     *
     * Much longer than API_TIMEOUT on purpose: a sync call holds the cron
     * request open until the engine answers, and a long post legitimately
     * takes minutes.
     */
    const SYNC_TIMEOUT = 600;

    /**
     * @var string
     */
    protected $api_key = '';

    /**
     * @var LATWAITT_Logger
     */
    protected $logger;

    /**
     * Timeout for translate_sync(), when a caller needs a shorter one than
     * SYNC_TIMEOUT. 0 means "use SYNC_TIMEOUT".
     *
     * @var int
     */
    protected $sync_timeout = 0;

    /**
     * Model to use instead of the one stored in the engine's own option.
     * '' means "use the option". Engines that take no model ignore it.
     *
     * @var string
     */
    protected $model_override = '';

    public function __construct() {
        $this->api_key = (string) get_option($this->get_api_key_option(), '');
        $this->logger  = LATWAITT()->logger;
    }

    /**
     * Shorten the synchronous timeout for this instance.
     *
     * TranslatePress calls our engine while a visitor waits for the page, so
     * that path cannot hold a request open for SYNC_TIMEOUT's ten minutes.
     *
     * @param int $seconds
     * @return $this
     */
    public function set_sync_timeout($seconds) {
        $this->sync_timeout = max(0, (int) $seconds);

        return $this;
    }

    /**
     * Strings per call when TranslatePress uses this engine while a page renders.
     *
     * TranslatePress checks its time budget only between chunks, so a chunk
     * has to fit in a few seconds. One request per chunk, as language models
     * and Google Translate make, fits 20 strings comfortably.
     *
     * @return int
     */
    public function get_engine_chunk_size() {
        return 20;
    }

    /**
     * @return int
     */
    protected function get_sync_timeout() {
        return $this->sync_timeout > 0 ? $this->sync_timeout : self::SYNC_TIMEOUT;
    }

    /**
     * Translate with this model instead of the configured one.
     *
     * Used by the TranslatePress engine, which may run a cheaper model than
     * the batch queue. Each engine's get_model() decides whether the value is
     * one it can run and falls back to its own option when it is not.
     *
     * @param string $model
     * @return $this
     */
    public function set_model_override($model) {
        $this->model_override = (string) $model;

        return $this;
    }

    /* ------------------------------------------------------------------
     * Identity
     * ------------------------------------------------------------------ */

    /**
     * The id this engine is recorded under in the queue's `provider` column.
     *
     * @return string
     */
    abstract public function get_provider_id();

    /**
     * Human label, for settings and for error messages.
     *
     * @return string
     */
    abstract public function get_provider_label();

    /**
     * The option holding this engine's API key.
     *
     * Each engine keeps its own, so switching away and back costs no
     * reconfiguration.
     *
     * @return string
     */
    abstract protected function get_api_key_option();

    /**
     * The model this engine is configured to use.
     *
     * @return string
     */
    abstract public function get_model();

    /**
     * @return bool
     */
    public function has_api_key() {
        return $this->api_key !== '';
    }

    /**
     * What to tell the user when has_api_key() is false.
     *
     * @return string
     */
    public function missing_key_message() {
        return sprintf(
            /* translators: %s: translation engine name */
            __('%s API key is not configured. Please add your API key in the settings.', 'latw-ai-translation-for-translatepress'),
            $this->get_provider_label()
        );
    }

    /**
     * What a site has to fill in to use this engine.
     *
     * Drives the settings screen, so a new engine needs no new markup: id,
     * label, the option names, and where to go to get a key.
     *
     * Optional, for an engine the generic two rows do not describe:
     *   key_label string 'label' override — MyMemory calls its field "Contact
     *                     Email", not "MyMemory API Key".
     *   type      string 'password' (default) or 'email' for a contact
     *                     address; changes both the input type and the sanitizer
     *                     save_settings() applies.
     *   hint      string  Sentence shown under the field, above the key/docs
     *                     links.
     *   key_link_label  string  Label of the `key_url` link, overriding the
     *                            "Get an API key" / "API documentation" default.
     *   docs_link_label string  Label of the `docs_url` link, overriding the
     *                            "Documentation" / "Usage limits" default.
     *   model_input  string  'text' to type the model id instead of picking it
     *                        from `latwaitt_models`. An engine whose
     *                        model catalogue is whatever the site's own server
     *                        happens to serve has no list to offer, and the
     *                        save path stores whatever was typed rather than
     *                        validating it against a catalogue.
     *   model_hint   string  Sentence shown under the Model field.
     *   model_placeholder string Placeholder for a free-text Model field.
     *   extra_fields array   Further rows, each:
     *                          option   string  Option it is stored in.
     *                          label    string  Field label.
     *                          type     string  'text'|'url'|'number'|'checkbox'.
     *                          hint     string  Sentence under it.
     *                          placeholder string
     *                          step     string  For 'number'.
     *                          default  string  Fallback when the option was
     *                                           never saved.
     *                          checkbox_label string Label next to a checkbox.
     *                          position string  'before_key' or 'after_model'
     *                                           (default).
     *                        Sanitized by the declared type and saved with the
     *                        rest of the General tab.
     *
     * @return array{key_option:string,model_option:string,key_url:string,docs_url:string,needs_key:bool}
     */
    public function get_provider_fields() {
        return array(
            'key_option'   => $this->get_api_key_option(),
            'model_option' => '',
            'key_url'      => '',
            'docs_url'     => '',
            'needs_key'    => true,
        );
    }

    /* ------------------------------------------------------------------
     * Dispatch modes
     * ------------------------------------------------------------------ */

    /**
     * The dispatch modes this engine can actually serve.
     *
     * @return string[]
     */
    abstract public function supported_modes();

    /**
     * @param string $mode
     * @return bool
     */
    public function supports_mode($mode) {
        return in_array($mode, $this->supported_modes(), true);
    }

    /**
     * Submit a job without waiting for it.
     *
     * Only called when supported_modes() contains MODE_BACKGROUND.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @return array|WP_Error Array with at least `id` and `status`.
     */
    public function submit_background_translation($content, $source_lang, $target_lang) {
        return new WP_Error(
            'mode_unsupported',
            sprintf(
                /* translators: %s: translation engine name */
                __('%s does not support background translation.', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label()
            )
        );
    }

    /**
     * Translate now, in this request.
     *
     * Only called when supported_modes() contains MODE_SYNC.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @return array|WP_Error The translated field map, or an error.
     */
    public function translate_sync($content, $source_lang, $target_lang) {
        return new WP_Error(
            'mode_unsupported',
            sprintf(
                /* translators: %s: translation engine name */
                __('%s does not support synchronous translation.', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label()
            )
        );
    }

    /**
     * Poll a job submitted earlier.
     *
     * @param string $response_id
     * @return array|WP_Error
     */
    abstract public function get_response_status($response_id);

    /* ------------------------------------------------------------------
     * Batch
     *
     * Default implementations rather than abstract methods: an engine that
     * does not list MODE_BATCH in supported_modes() is never asked any of
     * this, and the machine-translation engines would only be stubbing six
     * methods to say "no".
     * ------------------------------------------------------------------ */

    /**
     * Whether a stored response id belongs to this engine's batch API.
     *
     * The queue records one id per row whichever mode sent it, so the poller
     * needs to know which door to knock on.
     *
     * @param string $response_id
     * @return bool
     */
    public function is_batch_id($response_id) {
        return false;
    }

    /**
     * Submit this job as a one-request batch.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @param string $custom_id   Tag that identifies this row inside the batch.
     * @return array|WP_Error Array with at least `id` and `status`.
     */
    public function submit_batch_translation($content, $source_lang, $target_lang, $custom_id) {
        return new WP_Error(
            'mode_unsupported',
            sprintf(
                /* translators: %s: translation engine name */
                __('%s does not support batch translation.', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label()
            )
        );
    }

    /**
     * Fetch the engine's own batch object.
     *
     * @param string $batch_id
     * @return array|WP_Error
     */
    public function get_batch_status($batch_id) {
        return new WP_Error('mode_unsupported', __('This engine has no batch API.', 'latw-ai-translation-for-translatepress'));
    }

    /**
     * Map an engine's batch object onto one of the STATUS_* constants.
     *
     * @param array $batch
     * @return string
     */
    public function normalize_batch_status($batch) {
        return self::STATUS_FAILED;
    }

    /**
     * Why a batch ended in STATUS_FAILED, in words.
     *
     * @param array $batch
     * @return string
     */
    public function get_batch_failure_reason($batch) {
        return isset($batch['status']) ? 'Batch ' . $batch['status'] : 'Batch failed';
    }

    /**
     * Pull this row's result out of a finished batch.
     *
     * Returns the engine's own response body, which
     * parse_translation_response() already understands, or a WP_Error when the
     * individual request inside the batch failed.
     *
     * @param array  $batch
     * @param string $custom_id
     * @return array|WP_Error
     */
    public function get_batch_result($batch, $custom_id) {
        return new WP_Error('mode_unsupported', __('This engine has no batch API.', 'latw-ai-translation-for-translatepress'));
    }

    /**
     * Turn a raw engine response into the translated field map.
     *
     * @param array $response_data
     * @return array|WP_Error
     */
    abstract public function parse_translation_response($response_data);

    /* ------------------------------------------------------------------
     * Prompt
     * ------------------------------------------------------------------ */

    /**
     * The prompt used when the site has not stored one of its own.
     *
     * @return string
     */
    public static function get_default_prompt() {
        /**
         * The prompt used when the site has not stored one of its own.
         *
         * @param string $prompt
         */
        return (string) apply_filters('latwaitt_default_prompt', LATWAITT_LLM_API::DEFAULT_PROMPT);
    }

    /**
     * Whether the prompt may be edited on this site.
     *
     * @return bool
     */
    public static function is_prompt_editable() {
        /**
         * Whether the prompt is a field rather than a fixed text.
         *
         * The core ships one prompt and stores none, so there is nothing
         * here to edit. An extension that keeps a prompt of its own turns
         * the field on and supplies the text through
         * latwaitt_translation_prompt.
         *
         * @param bool $editable
         */
        return (bool) apply_filters('latwaitt_prompt_editable', false);
    }

    /**
     * The prompt template, before its placeholders are filled in.
     *
     * The settings screen and a running job ask the same question, so they
     * ask it the same way: the screen shows exactly the text a translation
     * would be built from. A job passes the pair it is translating; the
     * screen has no pair and passes empty strings.
     *
     * @param string $source_lang
     * @param string $target_lang
     * @return string
     */
    public static function get_prompt_template($source_lang = '', $target_lang = '') {
        /**
         * The prompt template, before its placeholders are filled in.
         *
         * The core has no stored prompt to offer, so this is where one comes
         * from on a site that keeps its own.
         *
         * @param string $prompt_template
         * @param array  $context        source_lang and target_lang of this job,
         *                               both empty when the settings screen asks.
         */
        return (string) apply_filters('latwaitt_translation_prompt', self::get_default_prompt(), array(
            'source_lang' => (string) $source_lang,
            'target_lang' => (string) $target_lang,
        ));
    }

    /**
     * What kind of thing is being translated in this job.
     *
     * A post, a taxonomy term and a batch of interface strings want different
     * instructions: a term is two or three words with no context, a string
     * batch is unrelated fragments that must each stay the same length class,
     * a post is prose. Without this the model treats a category name like a
     * paragraph and "writes it out".
     *
     * @var string
     */
    protected $payload_scope = 'post';

    /**
     * @param string $scope One of 'post', 'term', 'strings', 'page_strings'.
     * @return $this
     */
    public function set_payload_scope($scope) {
        $this->payload_scope = in_array($scope, array('post', 'term', 'strings', 'page_strings'), true) ? $scope : 'post';

        return $this;
    }

    /**
     * Original source paragraphs from the page, shown as read-only context
     * when inline HTML split continuous sentences across multiple strings.
     *
     * Empty unless enabled through `latwaitt_page_source_context` (Pro) and
     * at least one split paragraph matches the current payload.
     *
     * @var string[]
     */
    protected $source_context = array();

    /**
     * @param string[] $paragraphs
     * @return $this
     */
    public function set_source_context($paragraphs) {
        $clean = array();
        if (is_array($paragraphs)) {
            foreach ($paragraphs as $paragraph) {
                if (is_scalar($paragraph)) {
                    $text = trim((string) $paragraph);
                    if ($text !== '') {
                        $clean[] = $text;
                    }
                }
            }
        }

        $this->source_context = $clean;

        return $this;
    }

    /**
     * The SOURCE CONTEXT section carrying full original paragraphs for pages
     * whose sentences TranslatePress split across inline HTML tags.
     *
     * @return string Empty when the job carries no source paragraphs.
     */
    protected function get_source_context_block() {
        if (empty($this->source_context)) {
            return '';
        }

        $json = wp_json_encode(array_values($this->source_context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return "The SOURCE CONTEXT section below holds the original full paragraphs from this page where inline HTML formatting (such as bold text or links) split continuous sentences across separate keys in the input JSON (some middle fragments may already be translated and therefore absent from the input JSON).\n"
            . "Use these paragraphs only to understand the full sentence and keep grammar, gender, case and phrasing consistent across fragments. Translate each input key strictly as its own matching fragment — never merge fragments, leave a key empty, or move words across keys. Keep standalone short labels and technical terms natural on their own.\n"
            . "Your answer must contain ONLY the keys from the input JSON. Never translate, repeat or return anything from SOURCE CONTEXT.\n\n"
            . "SOURCE CONTEXT — original page paragraphs, for context only. Do NOT translate them and do NOT include them in your answer:\n" . $json;
    }

    /**
     * The rest of the page, already translated, for a delta-context job.
     *
     * Keyed like the source map, each entry the original and the translation
     * currently in the post. Empty for every other job.
     *
     * @var array<string,array{source:string,translation:string}>
     */
    protected $payload_context = array();

    /**
     * @param array $context
     * @return $this
     */
    public function set_payload_context($context) {
        $this->payload_context = is_array($context) ? $context : array();

        return $this;
    }

    /**
     * The REFERENCE section of a delta-context prompt.
     *
     * Instructions and data together, because one without the other invites
     * the failure it exists to prevent: a model shown the reference without
     * being told to leave it alone translates it and returns it, and a model
     * told about a reference it cannot see ignores the instruction.
     *
     * @return string Empty when the job carries no context.
     */
    protected function get_payload_context_block() {
        if (empty($this->payload_context)) {
            return '';
        }

        $reference = array();
        foreach ($this->payload_context as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $reference[] = array(
                'field'                 => (string) $key,
                'source'                => isset($entry['source']) ? (string) $entry['source'] : '',
                'published_translation' => isset($entry['translation']) ? (string) $entry['translation'] : '',
            );
        }

        if (empty($reference)) {
            return '';
        }

        $json = wp_json_encode($reference, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return "This page is already translated and only part of it changed. The input JSON holds the fields that changed; the REFERENCE section below holds the rest of the page, each field with its source text and the translation currently published for it.\n"
            . "The published translation is approved and may contain corrections made by hand. Follow its terminology, tone, register and formality exactly. Where the source you are translating uses a term that appears in REFERENCE, reuse the translation given there — do not improve on it, and do not introduce a synonym.\n"
            . "Your answer must contain ONLY the fields from the input JSON. Never translate, repeat or return anything from REFERENCE.\n\n"
            . "REFERENCE — the rest of this page, for context only. Do NOT translate it and do NOT include it in your answer:\n" . $json;
    }

    /**
     * The scope-specific paragraph appended to the prompt.
     *
     * @return string
     */
    protected function get_payload_scope_note() {
        switch ($this->payload_scope) {
            case 'term':
                $note = __('The values are taxonomy term names and descriptions. Translate them as short labels, not as prose: keep them as brief as the original, in the same grammatical form, and do not add explanations.', 'latw-ai-translation-for-translatepress');
                break;

            case 'page_strings':
                $note = sprintf(
                    /* translators: %s: examples of placeholder tokens, passed in literally so gettext does not treat them as its own placeholders. */
                    __('The values are text strings collected from a single web page: headings, paragraphs, product descriptions, buttons and notices. Inline HTML formatting (such as bold text or links) often splits continuous sentences into separate entries, so related or adjacent values may form one continuous sentence when rendered. Keep terminology, tone and grammar consistent across fragments that belong to the same sentence, while translating each key strictly as its own matching fragment — never merge entries, leave a key empty, or move words across keys. Keep standalone short labels and technical terms natural on their own, and keep placeholder tokens such as %s exactly as they are.', 'latw-ai-translation-for-translatepress'),
                    '%s, %d, {name}'
                );
                break;

            case 'strings':
                $note = sprintf(
                    /* translators: %s: examples of placeholder tokens, passed in literally so gettext does not treat them as its own placeholders. */
                    __('The values are unrelated interface strings from a website: button labels, menu items, notices. Each one is independent of the others. Keep every translation close to the original in length, because these appear in a fixed layout, and keep placeholder tokens such as %s exactly as they are.', 'latw-ai-translation-for-translatepress'),
                    '%s, %d, {name}'
                );
                break;

            default:
                $note = __('The values are fields of a single web page and belong together. Keep terminology consistent across all of them, and translate the title in the register a page title would use rather than as a sentence.', 'latw-ai-translation-for-translatepress');
        }

        /**
         * The scope-specific instruction added to the prompt.
         *
         * @param string $note
         * @param string $scope 'post', 'term', 'strings' or 'page_strings'.
         */
        return (string) apply_filters('latwaitt_payload_scope_note', $note, $this->payload_scope);
    }

    /**
     * Build the instruction sent with a translation job.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @return string
     */
    public function build_json_translation_prompt($content, $source_lang, $target_lang) {
        $prompt_template = self::get_prompt_template($source_lang, $target_lang);

        $instruction = str_replace(
            array('{{source_language}}', '{{destination_language}}'),
            array($this->get_language_name($source_lang), $this->get_language_name($target_lang)),
            $prompt_template
        );

        $website_description = (string) get_option('latwaitt_website_description', '');
        $website_context     = $website_description !== ''
            ? "Website context:\n" . $website_description
            : '';
        $instruction = str_replace('{{website_context}}', $website_context, $instruction);

        // The core ships no glossary; the Pro add-on fills this in through the
        // filter and the placeholder resolves to an empty string when nothing
        // is listening. The fourth argument is what this batch translates, so
        // an add-on can send only the entries the text uses. It is the
        // source text only: the REFERENCE section of a delta-context job is
        // never part of it, and nothing here counts it as a reason to send a
        // term.
        if (strpos($instruction, '{{glossary}}') !== false) {
            $glossary_context = array(
                'content'        => $content,
                'scope'          => $this->payload_scope,
                'source_context' => $this->source_context,
            );
            $glossary_text = (string) apply_filters('latwaitt_prompt_glossary', '', $source_lang, $target_lang, $glossary_context);
            $instruction   = str_replace('{{glossary}}', $glossary_text, $instruction);
        }

        $scope_note = $this->get_payload_scope_note();
        if ($scope_note !== '') {
            $instruction .= "\n\n" . $scope_note;
        }

        $source_context_block = $this->get_source_context_block();
        if ($source_context_block !== '') {
            $instruction .= "\n\n" . $source_context_block;
        }

        $context_block = $this->get_payload_context_block();
        if ($context_block !== '') {
            $instruction .= "\n\n" . $context_block;
        }

        $content_json = wp_json_encode(
            $content,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        return $instruction . "\n\nINPUT JSON:\n" . $content_json;
    }

    /* ------------------------------------------------------------------
     * Shared helpers
     * ------------------------------------------------------------------ */

    /**
     * @param string $code
     * @return string
     */
    protected function get_language_name($code) {
        return LATWAITT_TRP_Service::get_language_name($code);
    }

    /**
     * @return string
     */
    protected function get_effort() {
        $effort = (string) get_option('latwaitt_reasoning_effort', 'low');

        return in_array($effort, array('low', 'medium', 'high'), true) ? $effort : 'low';
    }

    /**
     * One HTTP round trip to an engine, with the logging and the error
     * unwrapping every engine needs.
     *
     * @param string $endpoint
     * @param array  $args    wp_remote_request() args; auth headers are merged in.
     * @param string $context Label for the log lines.
     * @return array|WP_Error Decoded response body.
     */
    protected function request($endpoint, $args, $context) {
        $args = array_merge(array('timeout' => self::API_TIMEOUT), $args);

        $args['headers'] = array_merge(
            isset($args['headers']) ? (array) $args['headers'] : array(),
            $this->get_auth_headers()
        );

        $this->logger->debug($context . ' request', array(
            'endpoint' => self::loggable_endpoint($endpoint),
            'method'   => isset($args['method']) ? $args['method'] : 'GET',
        ));

        $response = wp_remote_request($endpoint, $args);

        if (is_wp_error($response)) {
            $this->logger->error($context . ' failed', array(
                'endpoint'      => self::loggable_endpoint($endpoint),
                'error_message' => $response->get_error_message(),
                'error_code'    => $response->get_error_code(),
            ));

            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body        = wp_remote_retrieve_body($response);
        $data        = json_decode($body, true);

        if ($data === null && $body !== '') {
            $this->logger->error($context . ' returned unparsable JSON', array(
                'status_code'          => $status_code,
                'json_error'           => json_last_error_msg(),
                'raw_response_preview' => substr($body, 0, 1000),
            ));

            return new WP_Error('json_parse_error', __('Could not parse the response from the translation engine.', 'latw-ai-translation-for-translatepress'));
        }

        if ($status_code !== 200) {
            $message = $this->extract_error_message(is_array($data) ? $data : array());

            $this->logger->error($context . ' returned an error', array(
                'status_code'   => $status_code,
                'error_message' => $message,
                'response_body' => substr($body, 0, 1000),
            ));

            return new WP_Error('api_error', $message, array('status' => $status_code));
        }

        return is_array($data) ? $data : array();
    }

    /**
     * The endpoint as it may appear in a log: without its query string.
     *
     * The machine-translation engines send their credentials in the URL —
     * Google its API key, MyMemory the site owner's contact email — and
     * MyMemory the source text as well. The log lives in uploads/, so none of
     * that is written; the parameter names are kept for debugging.
     *
     * @param string $endpoint
     * @return string
     */
    protected static function loggable_endpoint($endpoint) {
        $parts = explode('?', (string) $endpoint, 2);

        if (!isset($parts[1])) {
            return $parts[0];
        }

        parse_str($parts[1], $params);

        return $parts[0] . ($params ? '?' . implode('&', array_map(function ($name) {
            return $name . '=…';
        }, array_keys($params))) : '');
    }

    /**
     * Auth headers for this engine. Most use a bearer token; some use their own
     * header, and the MT engines put the key in the query string and send none.
     *
     * @return array<string,string>
     */
    protected function get_auth_headers() {
        return array();
    }

    /**
     * Dig the human part out of an error body.
     *
     * @param array $data
     * @return string
     */
    protected function extract_error_message($data) {
        foreach (array(
            array('error', 'message'),
            array('message'),
            array('error'),
        ) as $path) {
            $value = $data;
            foreach ($path as $key) {
                if (!is_array($value) || !isset($value[$key])) {
                    $value = null;
                    break;
                }
                $value = $value[$key];
            }

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return __('Unknown API error', 'latw-ai-translation-for-translatepress');
    }

    /**
     * Decode the JSON document an engine answered with.
     *
     * Models wrap JSON in fences often enough that stripping them is part of
     * the job rather than an edge case.
     *
     * @param string $raw
     * @return array|WP_Error
     */
    protected function decode_translation_json($raw) {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return new WP_Error('empty_response', __('The translation engine returned an empty response.', 'latw-ai-translation-for-translatepress'));
        }

        if (strpos($raw, '```') === 0) {
            $raw = preg_replace('/^```[a-z]*\s*/i', '', $raw);
            $raw = preg_replace('/\s*```$/', '', $raw);
            $raw = trim((string) $raw);
        }

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return new WP_Error(
                'invalid_json',
                __('The translation engine did not return valid JSON.', 'latw-ai-translation-for-translatepress')
            );
        }

        return $decoded;
    }
}
