<?php
/**
 * MyMemory (public /get endpoint, synchronous).
 *
 * A free translation-memory and machine-translation service with no account and
 * no API key. Requests are identified by the caller's email address, which
 * raises the anonymous daily quota (~5K characters) to the registered one
 * (~50K). The email travels in the documented `de` parameter, so the settings
 * screen collects an email and this engine stores it in the slot the base class
 * reserves for an API key.
 *
 * This is the engine someone can try without signing up for anything, so it is
 * what a site with no provider account reaches for first. The API is
 * deliberately small, and that shapes the whole class:
 *
 *   - One string per request, capped at 500 characters. Anything longer has to
 *     be cut up locally and stitched back together.
 *   - No tag handling whatsoever. HTML is split on tag boundaries and only the
 *     text nodes are sent; markup passes through untouched.
 *   - Errors arrive as HTTP 200 with a non-200 `responseStatus` in the body —
 *     quota exhausted, rate limited, bad language pair — so the body is what
 *     gets inspected, not the status code.
 *
 * Expect it to be noticeably slower than the paid engines: a single post can
 * become dozens of requests.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_MT_MyMemory extends LATWAITT_MT_Provider {

    const API_ENDPOINT = 'https://api.mymemory.translated.net/get';

    const PROVIDER = 'mymemory';

    /** The only tier there is. */
    const DEFAULT_MODEL = 'mymemory-free';

    /**
     * One text per request; the chunker only exists to keep that invariant.
     * The byte budget is irrelevant because segmentation happens inside
     * translate_texts(), so it is set high enough never to split twice.
     */
    const MAX_TEXTS = 1;
    const MAX_BYTES = 1000000;

    /** Documented `q` limit, in characters. */
    const MAX_QUERY_CHARS = 500;

    /**
     * Pause between consecutive requests, in microseconds.
     *
     * A single post can turn into dozens of segment requests, and MyMemory
     * throttles bursts from one address, so the calls are spaced out.
     */
    const REQUEST_DELAY_US = 150000;


    /**
     * Segment => translation, for this run only. A string repeated across a
     * payload then costs one request instead of many, which on a 500-character
     * limit is the difference between a page translating and timing out.
     *
     * @var array<string,string>
     */
    private $segment_cache = array();

    /**
     * @var int
     */
    private $request_count = 0;

    /* ------------------------------------------------------------------
     * Identity
     * ------------------------------------------------------------------ */

    public function get_provider_id() {
        return self::PROVIDER;
    }

    public function get_provider_label() {
        return 'MyMemory';
    }

    /**
     * MyMemory has no API key — what the base class calls a key is the contact
     * email that identifies the caller and lifts the daily quota.
     */
    protected function get_api_key_option() {
        return 'latwaitt_mymemory_email';
    }

    /**
     * Always ready: the email is optional, so its absence is no missing key.
     *
     * The base class answers from the stored "key", which here is the email,
     * and callers that ask the engine directly rather than going through
     * LATWAITT_LLM_Factory::has_api_key() — TranslatePress's on-the-fly mode
     * (LATWAITT_MT_Engine::get_api_key()) and the editor's Translate with AI
     * button — then took MyMemory without an email for an engine with no key
     * and translated nothing.
     *
     * @return bool
     */
    public function has_api_key() {
        return true;
    }

    public function get_model() {
        return self::DEFAULT_MODEL;
    }

    public function get_provider_fields() {
        return array(
            'key_option' => 'latwaitt_mymemory_email',
            'key_label'  => __('MyMemory Contact Email', 'latw-ai-translation-for-translatepress'),
            // Not a key at all — see get_api_key_option() above — so the
            // field is rendered and validated as an email address.
            'type'       => 'email',
            'hint'       => __('MyMemory has no API key. Your email is sent with every request to identify you, which raises the free quota from about 5,000 to about 50,000 characters per day.', 'latw-ai-translation-for-translatepress'),
            // One tier, no choice to offer, so the settings screen renders no
            // model select for this engine.
            'model_option' => '',
            'key_url'      => 'https://mymemory.translated.net/doc/spec.php',
            'docs_url'     => 'https://mymemory.translated.net/doc/usagelimits.php',
            // Optional: without it the engine still works, on the smaller quota.
            'needs_key'    => false,
        );
    }

    /**
     * MyMemory takes one request per string — about a second each with the
     * pause between them — so 20 strings would overrun TranslatePress's
     * ten-second page budget before it could stop.
     */
    public function get_engine_chunk_size() {
        return 3;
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
        if ($langs['source'] === '') {
            return new WP_Error('unsupported_language', sprintf(
                /* translators: %s: language code */
                __('MyMemory needs an explicit source language; %s could not be mapped.', 'latw-ai-translation-for-translatepress'),
                $langs['source_native']
            ));
        }

        $out    = array();
        $billed = 0;

        foreach ($texts as $text) {
            $translated = '';

            foreach ($this->split_into_segments($text, $is_html) as $segment) {
                if (!$segment['translate']) {
                    $translated .= $segment['text'];
                    continue;
                }

                // Whitespace is not sent — MyMemory trims it away — and is
                // restored around the translated core so the reassembled
                // string keeps its spacing.
                $core = trim($segment['text']);
                $lead = substr($segment['text'], 0, strpos($segment['text'], $core));
                $tail = substr($segment['text'], strlen($lead) + strlen($core));

                $result = $this->translate_segment($core, $langs);

                if (is_wp_error($result)) {
                    return $result;
                }

                $translated .= $lead . $result . $tail;
                $billed     += $this->char_length($core);
            }

            $out[] = $translated;
        }

        return array(
            'texts'             => $out,
            'billed_characters' => $billed,
        );
    }

    /**
     * One request, for one segment under the character limit.
     *
     * @param string $text
     * @param array  $langs
     * @return string|WP_Error
     */
    private function translate_segment($text, $langs) {
        $cache_key = $langs['source'] . '|' . $langs['target'] . '|' . $text;

        if (isset($this->segment_cache[$cache_key])) {
            return $this->segment_cache[$cache_key];
        }

        $query = array(
            'q'        => $text,
            'langpair' => $langs['source'] . '|' . $langs['target'],
            // Fall back to machine translation when the memory has no match,
            // otherwise short strings come back untranslated.
            'mt'       => '1',
        );

        if ($this->api_key !== '') {
            $query['de'] = $this->api_key;
        }

        if (self::REQUEST_DELAY_US > 0 && $this->request_count > 0) {
            usleep(self::REQUEST_DELAY_US);
        }

        $this->request_count++;

        // add_query_arg() does not encode values. Unencoded, an "&" in the
        // source ends the `q` parameter there — "fruit & vegetable drinks"
        // reached MyMemory as "fruit " — and "+", "#" and "%" are mangled too.
        $data = $this->request(
            add_query_arg(array_map('rawurlencode', $query), self::API_ENDPOINT),
            array(
                'method'  => 'GET',
                'timeout' => self::API_TIMEOUT,
            ),
            'MyMemory'
        );

        if (is_wp_error($data)) {
            return $data;
        }

        // Quota, rate-limit and language-pair problems all arrive as HTTP 200
        // with a non-200 responseStatus and the reason in responseDetails.
        $status = isset($data['responseStatus']) ? (int) $data['responseStatus'] : 0;

        if ($status !== 200) {
            $detail = isset($data['responseDetails']) && $data['responseDetails'] !== ''
                ? (string) $data['responseDetails']
                : __('unknown error', 'latw-ai-translation-for-translatepress');

            $this->logger->error('MyMemory rejected a translation request', array(
                'response_status' => $status,
                'details'         => $detail,
                'langpair'        => $query['langpair'],
            ));

            return new WP_Error('api_error', sprintf(
                /* translators: 1: MyMemory status code, 2: error detail */
                __('MyMemory error %1$s: %2$s', 'latw-ai-translation-for-translatepress'),
                $status,
                $detail
            ));
        }

        $primary = isset($data['responseData']['translatedText'])
            ? (string) $data['responseData']['translatedText']
            : '';

        if ($primary === '') {
            return new WP_Error('invalid_response', __('MyMemory returned an empty translation', 'latw-ai-translation-for-translatepress'));
        }

        // Quota warnings are occasionally delivered as the translation itself,
        // which would otherwise be written into the post as its content.
        if ($this->is_warning($primary)) {
            $this->logger->error('MyMemory returned a warning instead of a translation', array(
                'message' => $primary,
            ));

            return new WP_Error('api_error', $primary);
        }

        $translated = html_entity_decode(
            $this->select_translation($data, $primary),
            // The API HTML-escapes quotes and ampersands in its output.
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );

        $this->segment_cache[$cache_key] = $translated;

        return $translated;
    }

    /**
     * Pick the answer to use from a MyMemory response.
     *
     * MyMemory answers from a public, crowd-sourced translation memory first
     * and machine-translates as a fallback, and `translatedText` is whichever
     * scored best. A fuzzy memory match (score below 1) is a stored
     * translation of a *similar* sentence — a different number, name or
     * clause — so when the machine translation of the actual source came back
     * in `matches[]` too, that one is used instead.
     *
     * @param array  $data    Decoded response.
     * @param string $primary responseData.translatedText.
     * @return string Still HTML-escaped, as MyMemory sent it.
     */
    private function select_translation($data, $primary) {
        $score = isset($data['responseData']['match']) ? (float) $data['responseData']['match'] : 1.0;

        if ($score >= 1.0 || empty($data['matches']) || !is_array($data['matches'])) {
            return $primary;
        }

        foreach ($data['matches'] as $match) {
            if (is_array($match)
                && isset($match['created-by'], $match['translation'])
                && $match['created-by'] === 'MT!'
                && is_string($match['translation'])
                && $match['translation'] !== ''
                && !$this->is_warning($match['translation'])) {
                return $match['translation'];
            }
        }

        return $primary;
    }

    /**
     * Quota and length warnings MyMemory sometimes sends in place of a translation.
     *
     * @param string $text
     * @return bool
     */
    private function is_warning($text) {
        return strpos($text, 'MYMEMORY WARNING') !== false || strpos($text, 'QUERY LENGTH LIMIT EXCEEDED') !== false;
    }

    /* ------------------------------------------------------------------
     * Segmentation
     * ------------------------------------------------------------------ */

    /**
     * Cut a string into pieces small enough to send, marking which ones to send.
     *
     * @param string $text
     * @param bool   $is_html
     * @return array<int,array{text:string,translate:bool}>
     */
    private function split_into_segments($text, $is_html) {
        if (!$is_html) {
            return $this->split_text_node($text);
        }

        $segments = array();
        $parts    = preg_split('/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        // Text inside these elements is code, not copy, and has to survive
        // exactly as it is.
        $skip_depth = 0;

        foreach ((array) $parts as $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] === '<') {
                $segments[] = array('text' => $part, 'translate' => false);

                if (preg_match('/^<\s*(script|style)\b/i', $part)) {
                    $skip_depth++;
                } elseif ($skip_depth > 0 && preg_match('/^<\s*\/\s*(script|style)\b/i', $part)) {
                    $skip_depth--;
                }

                continue;
            }

            if ($skip_depth > 0) {
                $segments[] = array('text' => $part, 'translate' => false);
                continue;
            }

            $segments = array_merge($segments, $this->split_text_node($part));
        }

        return $segments;
    }

    /**
     * Cut one run of plain text into sendable segments.
     *
     * @param string $text
     * @return array<int,array{text:string,translate:bool}>
     */
    private function split_text_node($text) {
        if ($text === '' || !preg_match('/\p{L}/u', $text)) {
            // Whitespace, numbers and punctuation-only runs need no translating.
            return $text === '' ? array() : array(array('text' => $text, 'translate' => false));
        }

        if ($this->char_length($text) <= self::MAX_QUERY_CHARS) {
            return array(array('text' => $text, 'translate' => true));
        }

        // Sentence ends first. The separator is captured so the whitespace
        // between sentences survives reassembly.
        $pieces = preg_split(
            '/((?<=[.!?\x{2026}\x{3002}\x{FF01}\x{FF1F}])\s+)/u',
            $text,
            -1,
            PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE
        );

        if (!is_array($pieces)) {
            $pieces = array($text);
        }

        $segments = array();
        $buffer   = '';

        foreach ($pieces as $piece) {
            foreach ($this->hard_split($piece) as $unit) {
                if ($buffer !== '' && $this->char_length($buffer . $unit) > self::MAX_QUERY_CHARS) {
                    $segments[] = $this->make_segment($buffer);
                    $buffer     = '';
                }

                $buffer .= $unit;
            }
        }

        if ($buffer !== '') {
            $segments[] = $this->make_segment($buffer);
        }

        return $segments;
    }

    /**
     * @param string $text
     * @return array{text:string,translate:bool}
     */
    private function make_segment($text) {
        return array(
            'text'      => $text,
            'translate' => (bool) preg_match('/\p{L}/u', $text),
        );
    }

    /**
     * Last resort for a run with no sentence ends: split on words, and on
     * characters for a single word longer than the limit.
     *
     * @param string $text
     * @return string[]
     */
    private function hard_split($text) {
        if ($this->char_length($text) <= self::MAX_QUERY_CHARS) {
            return array($text);
        }

        $units  = array();
        $buffer = '';

        // Separators are kept, so the reassembled string is identical.
        foreach (preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $word) {
            if ($this->char_length($buffer . $word) > self::MAX_QUERY_CHARS && $buffer !== '') {
                $units[] = $buffer;
                $buffer  = '';
            }

            while ($this->char_length($word) > self::MAX_QUERY_CHARS) {
                $units[] = $this->char_substr($word, 0, self::MAX_QUERY_CHARS);
                $word    = $this->char_substr($word, self::MAX_QUERY_CHARS);
            }

            $buffer .= $word;
        }

        if ($buffer !== '') {
            $units[] = $buffer;
        }

        return $units;
    }

    /**
     * @param string $text
     * @return int
     */
    private function char_length($text) {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /**
     * @param string   $text
     * @param int      $start
     * @param int|null $length
     * @return string
     */
    private function char_substr($text, $start, $length = null) {
        if (function_exists('mb_substr')) {
            return $length === null
                ? mb_substr($text, $start, null, 'UTF-8')
                : mb_substr($text, $start, $length, 'UTF-8');
        }

        return $length === null ? substr($text, $start) : substr($text, $start, $length);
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
     * MyMemory keeps regional variants rather than collapsing them, so more
     * codes survive here than in the Google map.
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
            'pt-br'   => 'pt-BR',
            'pt-pt'   => 'pt-PT',
            'en-gb'   => 'en-GB',
            'en-us'   => 'en-US',
            'en-au'   => 'en-AU',
            'en-ca'   => 'en-CA',
            'fr-ca'   => 'fr-CA',
            'es-mx'   => 'es-MX',
            'es-ar'   => 'es-AR',
            'nb'      => 'nb',
            'nn'      => 'nn',
        );

        if (isset($map[$code])) {
            return $map[$code];
        }

        return $this->base_language($code);
    }
}
