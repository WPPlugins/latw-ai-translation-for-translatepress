<?php
/**
 * Google Gemini.
 *
 * The second language model the plugin can translate with, and the first
 * engine that does not share OpenAI's shape: Gemini has no non-blocking
 * single-request mode. Its asynchronous tier is the Batch API, which trades
 * latency for about half the price and is a separate piece of work. Until that
 * lands, Gemini runs synchronously — the cron holds the request open until the
 * answer comes back, which is why SYNC_TIMEOUT is measured in minutes.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_LLM_Gemini extends LATWAITT_LLM_Provider {

    const API_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    const PROVIDER = 'gemini';

    const DEFAULT_MODEL = 'gemini-3.5-flash-lite';

    /**
     * The models this engine offers, slug => label.
     *
     * @var array<string,string>
     */
    const MODELS = array(
        'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash Lite (Fastest, Cheapest)',
    );

    /* ------------------------------------------------------------------
     * Identity
     * ------------------------------------------------------------------ */

    public function get_provider_id() {
        return self::PROVIDER;
    }

    public function get_provider_label() {
        return 'Google Gemini';
    }

    protected function get_api_key_option() {
        return 'latwaitt_gemini_api_key';
    }

    public function get_model() {
        $model = $this->model_override !== ''
            ? $this->model_override
            : (string) get_option('latwaitt_gemini_model', self::DEFAULT_MODEL);

        // The catalogue is filterable, so a model the add-on added while
        // licensed must keep working; anything nobody claims falls back rather
        // than being sent to an API that will reject it.
        $models = LATWAITT_Settings::get_models(self::PROVIDER);
        $model  = LATWAITT_Settings::migrate_model($model);

        return isset($models[$model]) ? $model : self::DEFAULT_MODEL;
    }

    public function get_provider_fields() {
        return array(
            'key_option'   => 'latwaitt_gemini_api_key',
            'model_option' => 'latwaitt_gemini_model',
            'key_url'      => 'https://aistudio.google.com/apikey',
            'docs_url'     => 'https://ai.google.dev/gemini-api/docs',
            'needs_key'    => true,
        );
    }

    /**
     * No background mode: Gemini's asynchronous tier is the Batch API.
     */
    public function supported_modes() {
        return array(self::MODE_SYNC);
    }

    protected function get_auth_headers() {
        return array(
            'x-goog-api-key' => $this->api_key,
        );
    }

    /* ------------------------------------------------------------------
     * Translation
     * ------------------------------------------------------------------ */

    /**
     * Generation settings shared by the synchronous and the future batch path.
     *
     * @return array
     */
    private function build_generation_config() {
        return array(
            // Native JSON mode — no markdown fences to strip.
            'response_mime_type' => 'application/json',
            // Reasoning effort maps onto Gemini's thinking level, which lives
            // one level down in `thinking_config`. The flat `thinking_level`
            // spelling belongs to a different API and is rejected here. The
            // plugin's low/medium/high scale is a subset of what every offered
            // model takes (Gemini 3.8 Flash accepts only low, medium and high;
            // `minimal` is an API error), and get_effort() never returns
            // anything else, so the value passes straight through.
            'thinking_config'    => array(
                'thinking_level' => $this->get_effort(),
            ),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function translate_sync($content, $source_lang, $target_lang) {
        if (!$this->has_api_key()) {
            return new WP_Error('no_api_key', __('Gemini API key is not configured', 'latw-ai-translation-for-translatepress'));
        }

        if (empty($content)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        $model  = $this->get_model();
        $prompt = $this->build_json_translation_prompt($content, $source_lang, $target_lang);

        $body = array(
            'contents'         => array(
                array(
                    'parts' => array(
                        array('text' => $prompt),
                    ),
                ),
            ),
            'generationConfig' => $this->build_generation_config(),
        );

        $this->logger->info('Submitting synchronous Gemini translation', array(
            'model'       => $model,
            'source_lang' => $source_lang,
            'target_lang' => $target_lang,
        ));

        $response = $this->request(
            self::API_BASE . '/models/' . rawurlencode($model) . ':generateContent',
            array(
                'method'  => 'POST',
                'headers' => array('Content-Type' => 'application/json'),
                'body'    => wp_json_encode($body),
                'timeout' => $this->get_sync_timeout(),
            ),
            'Gemini sync translation'
        );

        if (is_wp_error($response)) {
            return $response;
        }

        return $this->parse_translation_response($response);
    }

    /**
     * Nothing to poll: every Gemini job so far is answered in the request that
     * sent it.
     *
     * @param string $response_id
     * @return array|WP_Error
     */
    public function get_response_status($response_id) {
        return new WP_Error(
            'mode_unsupported',
            __('Gemini translations are not polled — they complete in the request that sends them.', 'latw-ai-translation-for-translatepress')
        );
    }

    /**
     * {@inheritDoc}
     */
    public function parse_translation_response($response_data) {
        if (!is_array($response_data)) {
            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        // A prompt rejected by safety filters comes back with no candidates and
        // a promptFeedback.blockReason instead.
        $block_reason = $response_data['promptFeedback']['blockReason'] ?? null;

        if ($block_reason) {
            $this->logger->error('Gemini safety filter blocked translation', array(
                'block_reason' => $block_reason,
            ));

            return new WP_Error(
                'error_content_filter',
                __('Content blocked by Gemini safety filter', 'latw-ai-translation-for-translatepress')
            );
        }

        $candidate = $response_data['candidates'][0] ?? null;

        if (!is_array($candidate)) {
            $this->logger->error('Invalid Gemini response format - no candidates', array(
                'response_keys' => array_keys($response_data),
            ));

            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        $finish_reason = $candidate['finishReason'] ?? null;

        if ($finish_reason === 'MAX_TOKENS') {
            $this->logger->error('Gemini response truncated at the output limit');

            return new WP_Error(
                'invalid_response',
                __('Translation was truncated because it exceeded the output limit', 'latw-ai-translation-for-translatepress')
            );
        }

        // Concatenate every text part — long JSON can be split across parts.
        $text = '';
        foreach ((array) ($candidate['content']['parts'] ?? array()) as $part) {
            if (isset($part['text'])) {
                $text .= $part['text'];
            }
        }

        if ($text === '') {
            $this->logger->error('Invalid Gemini response format - no text parts', array(
                'finish_reason' => $finish_reason,
            ));

            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        $translated_data = $this->decode_translation_json($text);

        if (is_wp_error($translated_data)) {
            return $translated_data;
        }

        return array(
            'translated_content' => $translated_data,
            'input_tokens_used'  => $response_data['usageMetadata']['promptTokenCount'] ?? 0,
            // Gemini reports thinking tokens separately from the answer tokens
            // but bills both as output. Counting only the answer would
            // under-report the cost, sometimes by a lot.
            'output_tokens_used' => ($response_data['usageMetadata']['candidatesTokenCount'] ?? 0)
                + ($response_data['usageMetadata']['thoughtsTokenCount'] ?? 0),
        );
    }
}
