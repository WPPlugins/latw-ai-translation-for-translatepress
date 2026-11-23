<?php
/**
 * LLM API Wrapper for OpenAI
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_LLM_API extends LATWAITT_LLM_Provider
{

    /**
     * OpenAI API endpoint
     */
    const API_ENDPOINT = 'https://api.openai.com/v1/responses';

    /** Batch API: where batches are created, and where their input file goes. */
    const BATCH_ENDPOINT = 'https://api.openai.com/v1/batches';
    const FILES_ENDPOINT = 'https://api.openai.com/v1/files';

    /** The per-request URL inside a batch line. */
    const BATCH_REQUEST_URL = '/v1/responses';

    /**
     * API timeout
     */
    const API_TIMEOUT = 30;

    /**
     * Default model
     */
    const DEFAULT_MODEL = 'gpt-6-luna';

    /**
     * The models this engine offers, slug => label.
     *
     * Declared by the engine rather than by the settings screen, because the
     * engine is what knows which ids its API answers to.
     *
     * @var array<string,string>
     */
    const MODELS = array(
        'gpt-6-luna' => 'GPT-6 Luna (Fastest, Cheapest)',
    );

    /**
     * Identifier of the service this class talks to.
     *
     * Stamped onto every queue row at dispatch. With a single provider it is
     * a constant; once the Pro add-on brings others, it is what tells the
     * poller which API a row in flight belongs to — the row must not be
     * polled against whatever provider happens to be configured later.
     */
    const PROVIDER = 'openai';

    /**
     * The provider a new job should be stamped with.
     *
     * @return string
     */
    public static function get_provider() {
        /**
         * The provider handling this dispatch.
         *
         * @param string $provider
         */
        return (string) apply_filters('latwaitt_translation_provider', self::PROVIDER);
    }

    /**
     * Default translation prompt template
     */
    const DEFAULT_PROMPT = 'You are a professional translation engine, not a conversational assistant.

TASK:
Translate all translatable text values in the provided JSON from {{source_language}} to {{destination_language}}.

STRICT RULES:
- Do NOT ask questions.
- Do NOT request confirmation.
- Do NOT comment on content length.
- Do NOT explain your actions.
- Do NOT add notes, warnings, or metadata.
- Do NOT split the output into parts.
- Always return the FULL translation in a single response.

OUTPUT FORMAT:
- Return a JSON object with the exact same structure and keys as the input.
- Translate only human-readable text.
- Preserve all HTML tags, attributes, URLs, IDs, class names, and structure.
- Preserve original newline characters as real line breaks (use \\n, never \\\\n).
- Do NOT re-serialize or stringify JSON values.
- Return ONLY valid, directly parseable JSON.

{{website_context}}

{{glossary}}';

    /* ------------------------------------------------------------------
     * Identity
     * ------------------------------------------------------------------ */

    public function get_provider_id() {
        return self::PROVIDER;
    }

    public function get_provider_label() {
        return 'OpenAI';
    }

    protected function get_api_key_option() {
        return 'latwaitt_openai_api_key';
    }

    public function get_model() {
        // An override is taken only when the catalogue offers it — the same
        // list the settings select is validated against, add-on models
        // included — so a stale choice falls back to the configured model
        // instead of being sent to an API that rejects it.
        $models = LATWAITT_Settings::get_models(self::PROVIDER);

        if ($this->model_override !== '') {
            $override = LATWAITT_Settings::migrate_model($this->model_override);

            if (array_key_exists($override, $models)) {
                return $override;
            }
        }

        // The stored choice is held to the same catalogue. A retired model is
        // first mapped to the newest model of its family; only a model with
        // no successor in the catalogue (offered by an add-on that is no
        // longer licensed) falls back to the default instead of failing every job.
        $model = LATWAITT_Settings::migrate_model((string) get_option('latwaitt_openai_model', self::DEFAULT_MODEL));

        return array_key_exists($model, $models) ? $model : self::DEFAULT_MODEL;
    }

    public function get_provider_fields() {
        return array(
            'key_option'   => 'latwaitt_openai_api_key',
            'model_option' => 'latwaitt_openai_model',
            'key_url'      => 'https://platform.openai.com/api-keys',
            'docs_url'     => 'https://help.openai.com/en/articles/4936850-where-do-i-find-my-openai-api-key',
            'needs_key'    => true,
        );
    }

    /**
     * OpenAI is the one engine with a non-blocking single-request mode, which
     * is why the plugin was built around it. Sync is offered as a fallback for
     * hosts where cron cannot be relied on at all.
     */
    public function supported_modes() {
        return array(self::MODE_BACKGROUND, self::MODE_BATCH, self::MODE_SYNC);
    }

    protected function get_auth_headers() {
        return array('Authorization' => 'Bearer ' . $this->api_key);
    }

    /**
     * Submit background translation request (non-blocking)
     *
     * @param array $content Content to translate
     * @param string $source_lang Source language
     * @param string $target_lang Target language
     * @return array|WP_Error Response with response_id or error
     */
    public function submit_background_translation($content, $source_lang, $target_lang)
    {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', __('OpenAI API key is not configured', 'latw-ai-translation-for-translatepress'));
        }

        if (empty($content)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        // Build the JSON translation prompt
        $prompt = $this->build_json_translation_prompt($content, $source_lang, $target_lang);

        $this->logger->info('Submitting background translation request', array(
            'source_lang' => $source_lang,
            'target_lang' => $target_lang
        ));

        $model            = $this->get_model();
        $reasoning_effort = $this->get_effort();

        $body = array(
            'model' => $model,
            'reasoning' => array(
                'effort' => $reasoning_effort
            ),
            'input' => $prompt,
            'text' => array(
                'format' => array(
                    'type' => 'json_object'
                )
            ),
            'background' => true
        );

        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json',
            ),
            'body' => json_encode($body),
            'timeout' => 30,
            'method' => 'POST',
        );

        $this->logger->debug('OpenAI Background Translation Request', array(
            'endpoint' => self::API_ENDPOINT,
            'method' => 'POST',
            'model' => $model,
            'source_lang' => $source_lang,
            'target_lang' => $target_lang,
            'input_length' => strlen($prompt),
            'request_body' => $body,
        ));

        $response = wp_remote_request(self::API_ENDPOINT, $args);

        if (is_wp_error($response)) {
            $this->logger->error('OpenAI Background Translation Request Failed (WP Error)', array(
                'source_lang' => $source_lang,
                'target_lang' => $target_lang,
                'error_message' => $response->get_error_message(),
                'error_code' => $response->get_error_code(),
                'error_data' => $response->get_error_data(),
            ));
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body_response = wp_remote_retrieve_body($response);
        $data = json_decode($body_response, true);

        if ($data === null && !empty($body_response)) {
            $this->logger->error('OpenAI Background Translation - Failed to parse JSON response', array(
                'status_code' => $status_code,
                'json_error' => json_last_error_msg(),
                'raw_response_preview' => substr($body_response, 0, 1000),
            ));
            return new WP_Error('json_parse_error', 'Failed to parse API response: ' . json_last_error_msg());
        }

        $this->logger->debug('OpenAI Background Translation Response', array(
            'status_code' => $status_code,
            'response_body' => $data,
        ));

        if ($status_code !== 200) {
            $error_message = $data['error']['message'] ?? 'Unknown API error';
            $error_type = $data['error']['type'] ?? 'unknown';
            $error_code = $data['error']['code'] ?? 'unknown';
            $this->logger->error('OpenAI Background Translation Error', array(
                'status_code' => $status_code,
                'error_type' => $error_type,
                'error_code' => $error_code,
                'error_message' => $error_message,
                'error_param' => $data['error']['param'] ?? null,
                'source_lang' => $source_lang,
                'target_lang' => $target_lang,
                'model' => $model,
                'response_body' => $body_response,
            ));
            return new WP_Error('api_error', $error_message, array('status' => $status_code));
        }

        $this->logger->info('Background translation submitted', array(
            'response_id' => $data['id'],
            'status' => $data['status']
        ));

        $data['_prompt'] = $prompt;

        return $data;
    }

    /**
     * Get response status from OpenAI
     *
     * @param string $response_id OpenAI response ID
     * @return array|WP_Error Response status data or error
     */
    public function get_response_status($response_id)
    {
        $endpoint = self::API_ENDPOINT . '/' . $response_id;

        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
            ),
            'timeout' => self::API_TIMEOUT,
            'method' => 'GET',
        );
        $this->logger->debug('OpenAI Get Response Status Request', array(
            'endpoint' => $endpoint,
            'method' => 'GET',
            'response_id' => $response_id,
        ));

        $response = wp_remote_request($endpoint, $args);

        if (is_wp_error($response)) {
            $this->logger->error('OpenAI Get Response Status Failed (WP Error)', array(
                'response_id' => $response_id,
                'endpoint' => $endpoint,
                'error_message' => $response->get_error_message(),
                'error_code' => $response->get_error_code(),
                'error_data' => $response->get_error_data(),
            ));
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($data === null && !empty($body)) {
            $this->logger->error('OpenAI Get Response Status - Failed to parse JSON response', array(
                'response_id' => $response_id,
                'status_code' => $status_code,
                'json_error' => json_last_error_msg(),
                'raw_response_preview' => substr($body, 0, 1000),
            ));
            return new WP_Error('json_parse_error', 'Failed to parse status response: ' . json_last_error_msg());
        }

        $this->logger->debug('OpenAI Get Response Status Response', array(
            'response_id' => $response_id,
            'status_code' => $status_code,
            'response_status' => $data['status'] ?? 'unknown',
            'response_body' => $data,
        ));

        if ($status_code !== 200) {
            $error_message = $data['error']['message'] ?? 'Unknown error during status check';
            $error_type = $data['error']['type'] ?? 'unknown';
            $error_code = $data['error']['code'] ?? 'unknown';
            $this->logger->error('OpenAI Get Response Status Error', array(
                'response_id' => $response_id,
                'status_code' => $status_code,
                'error_type' => $error_type,
                'error_code' => $error_code,
                'error_message' => $error_message,
                'error_param' => $data['error']['param'] ?? null,
                'response_body' => $body,
            ));
            return new WP_Error('response_status_failed', $error_message);
        }

        return $data;
    }

    /**
     * Pull the translated field map out of an OpenAI Responses result.
     *
     * Lived in LATWAITT_Response_Checker until the plugin grew a second
     * engine. The checker polls whatever engine sent the row and must not know
     * the shape of any one vendor's envelope.
     *
     * @param array $response_data
     * @return array|WP_Error
     */
    public function parse_translation_response($response_data) {
        if (!is_array($response_data) || !isset($response_data['output']) || !is_array($response_data['output'])) {
            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        if (($response_data['status'] ?? '') === 'incomplete'
            && ($response_data['incomplete_details']['reason'] ?? null) === 'content_filter') {
            $this->logger->error('OpenAI content filter blocked translation', array(
                'incomplete_details' => $response_data['incomplete_details'] ?? null,
            ));

            return new WP_Error(
                'error_content_filter',
                __('Content blocked by OpenAI safety filter', 'latw-ai-translation-for-translatepress')
            );
        }

        $last_output = null;
        foreach ($response_data['output'] as $index => $output) {
            if (isset($output['type']) && $output['type'] === 'message') {
                $last_output = $index;
            }
        }

        if ($last_output === null || !isset($response_data['output'][$last_output]['content'][0]['text'])) {
            $this->logger->error('Invalid OpenAI response format - no message output found', array(
                'response_status' => $response_data['status'] ?? 'unknown',
                'output_count'    => count($response_data['output']),
            ));

            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        $translated_data = $this->decode_translation_json(
            $response_data['output'][$last_output]['content'][0]['text']
        );

        if (is_wp_error($translated_data)) {
            $this->logger->error('Failed to parse OpenAI translation JSON', array(
                'error' => $translated_data->get_error_message(),
            ));

            return $translated_data;
        }

        return array(
            'translated_content' => $translated_data,
            'input_tokens_used'  => $response_data['usage']['input_tokens'] ?? 0,
            'output_tokens_used' => $response_data['usage']['output_tokens'] ?? 0,
        );
    }

    /**
     * Translate in this request, without the background round trip.
     *
     * The same Responses call with `background` off. Offered for hosts where
     * WP-Cron cannot be relied on to come back and collect the answer.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @return array|WP_Error
     */
    public function translate_sync($content, $source_lang, $target_lang) {
        if (!$this->has_api_key()) {
            return new WP_Error('no_api_key', __('OpenAI API key is not configured', 'latw-ai-translation-for-translatepress'));
        }

        if (empty($content)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        $prompt = $this->build_json_translation_prompt($content, $source_lang, $target_lang);

        $body = array(
            'model'     => $this->get_model(),
            'reasoning' => array('effort' => $this->get_effort()),
            'input'     => $prompt,
            'text'      => array('format' => array('type' => 'json_object')),
        );

        $response = wp_remote_request(self::API_ENDPOINT, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json',
            ),
            'body'    => wp_json_encode($body),
            'timeout' => $this->get_sync_timeout(),
            'method'  => 'POST',
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $data        = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code !== 200) {
            return new WP_Error(
                'api_error',
                $data['error']['message'] ?? __('Unknown API error', 'latw-ai-translation-for-translatepress'),
                array('status' => $status_code)
            );
        }

        return $this->parse_translation_response(is_array($data) ? $data : array());
    }

    /* ------------------------------------------------------------------
     * Batch
     * ------------------------------------------------------------------ */

    /**
     * {@inheritDoc}
     *
     * Batch items carry an id prefixed `batch_`; background Responses items
     * carry `resp_`. One column holds both, so the prefix is what tells the
     * poller which API to ask.
     */
    public function is_batch_id($response_id) {
        return strpos((string) $response_id, 'batch_') === 0;
    }

    /**
     * {@inheritDoc}
     *
     * One row per batch. OpenAI's Batch API is built for thousands of requests
     * in one file, but the queue's unit of work is a single translation, and a
     * batch that mixed rows would have to fail or succeed as a whole.
     */
    public function submit_batch_translation($content, $source_lang, $target_lang, $custom_id) {
        if (!$this->has_api_key()) {
            return new WP_Error('no_api_key', __('OpenAI API key is not configured', 'latw-ai-translation-for-translatepress'));
        }

        if (empty($content)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        $model  = $this->get_model();
        $prompt = $this->build_json_translation_prompt($content, $source_lang, $target_lang);

        $this->logger->info('Submitting batch translation request', array(
            'custom_id'   => $custom_id,
            'source_lang' => $source_lang,
            'target_lang' => $target_lang,
        ));

        // One JSONL line = one request within the batch.
        $jsonl = wp_json_encode(array(
            'custom_id' => (string) $custom_id,
            'method'    => 'POST',
            'url'       => self::BATCH_REQUEST_URL,
            'body'      => array(
                'model'     => $model,
                'reasoning' => array('effort' => $this->get_effort()),
                'input'     => $prompt,
                'text'      => array('format' => array('type' => 'json_object')),
            ),
        )) . "\n";

        $file_id = $this->upload_batch_input_file($jsonl);

        if (is_wp_error($file_id)) {
            return $file_id;
        }

        $batch = $this->create_batch($file_id);

        if (is_wp_error($batch)) {
            return $batch;
        }

        $this->logger->info('Batch translation submitted', array(
            'batch_id'     => $batch['id'] ?? null,
            'batch_status' => $batch['status'] ?? null,
            'input_file'   => $file_id,
        ));

        return array(
            'id' => $batch['id'],
            // Normalised to a pending status the poller understands; the raw
            // batch status is read again on every check.
            'status'  => self::STATUS_IN_PROGRESS,
            'model'   => $model,
            '_prompt' => $prompt,
        );
    }

    /**
     * Upload the JSONL the batch will read.
     *
     * Hand-rolled multipart because wp_remote_request() has no file-upload
     * mode and the body is generated rather than read off disk.
     *
     * @param string $jsonl
     * @return string|WP_Error File id.
     */
    private function upload_batch_input_file($jsonl) {
        $boundary = wp_generate_password(24, false);
        $eol      = "\r\n";

        $payload  = '--' . $boundary . $eol;
        $payload .= 'Content-Disposition: form-data; name="purpose"' . $eol . $eol;
        $payload .= 'batch' . $eol;
        $payload .= '--' . $boundary . $eol;
        $payload .= 'Content-Disposition: form-data; name="file"; filename="batch.jsonl"' . $eol;
        $payload .= 'Content-Type: application/jsonl' . $eol . $eol;
        $payload .= $jsonl . $eol;
        $payload .= '--' . $boundary . '--' . $eol;

        $data = $this->request(self::FILES_ENDPOINT, array(
            'method'  => 'POST',
            'headers' => array('Content-Type' => 'multipart/form-data; boundary=' . $boundary),
            'body'    => $payload,
        ), 'Batch file upload');

        if (is_wp_error($data)) {
            return $data;
        }

        if (empty($data['id'])) {
            return new WP_Error('batch_file_upload_failed', __('The batch input file was uploaded but no file id came back.', 'latw-ai-translation-for-translatepress'));
        }

        return $data['id'];
    }

    /**
     * @param string $input_file_id
     * @return array|WP_Error
     */
    private function create_batch($input_file_id) {
        $data = $this->request(self::BATCH_ENDPOINT, array(
            'method'  => 'POST',
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array(
                'input_file_id'     => $input_file_id,
                'endpoint'          => self::BATCH_REQUEST_URL,
                'completion_window' => '24h',
            )),
        ), 'Batch create');

        if (is_wp_error($data)) {
            return $data;
        }

        if (empty($data['id'])) {
            return new WP_Error('batch_create_failed', __('The batch was created but no batch id came back.', 'latw-ai-translation-for-translatepress'));
        }

        return $data;
    }

    /**
     * {@inheritDoc}
     */
    public function get_batch_status($batch_id) {
        $data = $this->request(self::BATCH_ENDPOINT . '/' . rawurlencode($batch_id), array(
            'method' => 'GET',
        ), 'Get batch status');

        if (is_wp_error($data)) {
            return $data;
        }

        $this->logger->debug('Batch status', array(
            'batch_id'     => $batch_id,
            'batch_status' => $data['status'] ?? 'unknown',
            'counts'       => $data['request_counts'] ?? null,
        ));

        return $data;
    }

    /**
     * {@inheritDoc}
     */
    public function normalize_batch_status($batch) {
        $status = isset($batch['status']) ? $batch['status'] : 'unknown';

        if (in_array($status, array('failed', 'expired', 'cancelled'), true)) {
            return self::STATUS_FAILED;
        }

        if ($status === 'completed') {
            return self::STATUS_COMPLETED;
        }

        // validating / in_progress / finalizing / cancelling — and anything
        // unrecognised — stay pending so the row is checked again next tick.
        return self::STATUS_IN_PROGRESS;
    }

    /**
     * {@inheritDoc}
     */
    public function get_batch_failure_reason($batch) {
        $reason = 'Batch ' . ($batch['status'] ?? 'failed');

        if (!empty($batch['errors']['data'][0]['message'])) {
            $reason .= ': ' . $batch['errors']['data'][0]['message'];
        }

        return $reason;
    }

    /**
     * {@inheritDoc}
     */
    public function get_batch_result($batch, $custom_id) {
        $output_file_id = $batch['output_file_id'] ?? '';

        if (empty($output_file_id)) {
            return new WP_Error('batch_no_output', __('The batch finished without an output file.', 'latw-ai-translation-for-translatepress'));
        }

        $results = $this->get_batch_output($output_file_id);

        if (is_wp_error($results)) {
            return $results;
        }

        $line = isset($results[(string) $custom_id]) ? $results[(string) $custom_id] : null;

        if ($line === null) {
            // One-request batches: take the only line there is.
            $line = count($results) === 1 ? reset($results) : null;
        }

        if ($line === null) {
            return new WP_Error('batch_no_line', __('The batch output has no line for this translation.', 'latw-ai-translation-for-translatepress'));
        }

        // Per-request failures are reported inline in the JSONL, with HTTP 200
        // on the batch itself.
        $http_status = $line['response']['status_code'] ?? 0;

        if (!empty($line['error']) || $http_status !== 200) {
            return new WP_Error(
                'batch_request_failed',
                $line['error']['message']
                    ?? ($line['response']['body']['error']['message'] ?? __('The request inside the batch failed.', 'latw-ai-translation-for-translatepress'))
            );
        }

        $response_body = $line['response']['body'] ?? null;

        if (!is_array($response_body)) {
            return new WP_Error('batch_no_body', __('The batch output line has no response body.', 'latw-ai-translation-for-translatepress'));
        }

        // A standard Responses object, so parse_translation_response() handles
        // it unchanged.
        return $response_body;
    }

    /**
     * Download and index a batch output file by custom_id.
     *
     * @param string $file_id
     * @return array|WP_Error
     */
    private function get_batch_output($file_id) {
        $response = wp_remote_get(self::FILES_ENDPOINT . '/' . rawurlencode($file_id) . '/content', array(
            'headers' => $this->get_auth_headers(),
            'timeout' => self::API_TIMEOUT,
        ));

        if (is_wp_error($response)) {
            $this->logger->error('Batch output download failed', array(
                'file_id'       => $file_id,
                'error_message' => $response->get_error_message(),
            ));

            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $raw         = wp_remote_retrieve_body($response);

        if ($status_code !== 200) {
            $this->logger->error('Batch output download error', array(
                'file_id'       => $file_id,
                'status_code'   => $status_code,
                'response_body' => substr($raw, 0, 1000),
            ));

            return new WP_Error('batch_output_failed', __('The batch output file could not be downloaded.', 'latw-ai-translation-for-translatepress'));
        }

        $results = array();

        foreach (preg_split('/\r\n|\r|\n/', trim($raw)) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded) && isset($decoded['custom_id'])) {
                $results[(string) $decoded['custom_id']] = $decoded;
            }
        }

        return $results;
    }
}
