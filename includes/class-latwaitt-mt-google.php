<?php
/**
 * Google Cloud Translation (v2 REST, synchronous).
 *
 * v2 rather than v3 because it authenticates with a plain API key, which is
 * what the settings screen collects. v3 needs a service account and a GCP
 * project id, which is a different kind of setup entirely.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_MT_Google extends LATWAITT_MT_Provider {

    const API_ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

    const PROVIDER = 'google_translate';

    const DEFAULT_MODEL = 'google-translate-nmt';

    /**
     * v2 accepts up to 128 segments per request; the character budget keeps the
     * request comfortably inside the documented payload size.
     */
    const MAX_TEXTS = 100;
    const MAX_BYTES = 30000;

    /**
     * The models this engine offers, slug => label.
     *
     * @var array<string,string>
     */
    const MODELS = array(
        'google-translate-nmt'  => 'Neural Machine Translation',
        'google-translate-base' => 'Phrase-Based (legacy)',
    );

    /**
     * Model id => the value v2 expects in its `model` field.
     *
     * @return array<string,string>
     */
    private static function get_model_params() {
        return array(
            'google-translate-nmt'  => 'nmt',
            'google-translate-base' => 'base',
        );
    }

    /* ------------------------------------------------------------------
     * Identity
     * ------------------------------------------------------------------ */

    public function get_provider_id() {
        return self::PROVIDER;
    }

    public function get_provider_label() {
        return 'Google Translate';
    }

    protected function get_api_key_option() {
        return 'latwaitt_google_translate_api_key';
    }

    public function get_model() {
        $model = $this->model_override !== ''
            ? $this->model_override
            : (string) get_option('latwaitt_google_translate_model', self::DEFAULT_MODEL);

        return isset(self::MODELS[$model]) ? $model : self::DEFAULT_MODEL;
    }

    public function get_provider_fields() {
        return array(
            'key_option'   => 'latwaitt_google_translate_api_key',
            'model_option' => 'latwaitt_google_translate_model',
            'key_url'      => 'https://console.cloud.google.com/apis/credentials',
            'docs_url'     => 'https://cloud.google.com/translate/docs/setup',
            'needs_key'    => true,
        );
    }

    protected function get_max_texts_per_request() {
        return self::MAX_TEXTS;
    }

    protected function get_max_bytes_per_request() {
        return self::MAX_BYTES;
    }

    /* ------------------------------------------------------------------
     * Translation
     * ------------------------------------------------------------------ */

    /**
     * {@inheritDoc}
     */
    protected function translate_texts(array $texts, array $langs, $is_html) {
        $model_params = self::get_model_params();

        $body = array(
            'q'      => $texts,
            'target' => $langs['target'],
            'format' => $is_html ? 'html' : 'text',
            'model'  => isset($model_params[$this->get_model()]) ? $model_params[$this->get_model()] : 'nmt',
        );

        // Omitting the source lets Google detect it, which is better than
        // sending a code it does not recognise.
        if ($langs['source'] !== '') {
            $body['source'] = $langs['source'];
        }

        // v2 takes the key in the query string rather than a header.
        $endpoint = add_query_arg('key', rawurlencode($this->api_key), self::API_ENDPOINT);

        $data = $this->request($endpoint, array(
            'method'  => 'POST',
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode($body),
            'timeout' => $this->get_sync_timeout(),
        ), 'Google Translate');

        if (is_wp_error($data)) {
            return $data;
        }

        $translations = isset($data['data']['translations']) ? $data['data']['translations'] : null;

        if (empty($translations) || !is_array($translations)) {
            return new WP_Error('invalid_response', __('Google Translate returned no translations', 'latw-ai-translation-for-translatepress'));
        }

        $out = array();

        foreach ($translations as $translation) {
            $text = isset($translation['translatedText']) ? (string) $translation['translatedText'] : '';

            // v2 HTML-escapes its output even for plain-text segments, so
            // entities are decoded back for the plain bucket. HTML segments are
            // left alone — their entities are part of the markup.
            if (!$is_html) {
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            $out[] = $text;
        }

        // v2 reports no usage, and billing is on source characters.
        $billed = 0;
        foreach ($texts as $text) {
            $billed += function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        }

        return array(
            'texts'             => $out,
            'billed_characters' => $billed,
        );
    }

    /* ------------------------------------------------------------------
     * Languages
     * ------------------------------------------------------------------ */

    protected function map_source_language($code) {
        return $this->map_language($code);
    }

    protected function map_target_language($code) {
        return $this->map_language($code);
    }

    /**
     * Map a WordPress locale onto a Google Translate language code.
     *
     * Google uses ISO-639-1 with a handful of legacy codes and only two
     * region-qualified variants, both Chinese.
     *
     * @param string $code
     * @return string
     */
    private function map_language($code) {
        $code = strtolower(str_replace('_', '-', (string) $code));

        $map = array(
            'zh'      => 'zh-CN',
            'zh-hans' => 'zh-CN',
            'zh-cn'   => 'zh-CN',
            'zh-hant' => 'zh-TW',
            'zh-tw'   => 'zh-TW',
            'zh-hk'   => 'zh-TW',
            // Legacy codes Google still keys these languages by.
            'he'      => 'iw',
            'jv'      => 'jw',
            'fil'     => 'tl',
            // Google has one Norwegian and one Portuguese; the regional
            // variants collapse onto them.
            'nb'      => 'no',
            'nn'      => 'no',
            'pt-pt'   => 'pt',
            'pt-br'   => 'pt',
        );

        if (isset($map[$code])) {
            return $map[$code];
        }

        return $this->base_language($code);
    }
}
