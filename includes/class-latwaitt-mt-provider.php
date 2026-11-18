<?php
/**
 * Shared base for machine-translation engines.
 *
 * Google Translate and MyMemory are not prompted. They take a list of source
 * strings and hand back the same list translated — which makes them a poor fit
 * for the prompt-driven flow and a very good fit for the same *interface*. This
 * class adapts one onto the other:
 *
 *   - The payload the queue sends is a key => string map, sometimes nested.
 *     It is flattened to a list of strings, translated, and folded back onto a
 *     copy of the original structure, so the answer has exactly the keys that
 *     were sent. Nothing the engine never saw can be reshaped by it.
 *   - Neither engine has an asynchronous tier, so these are sync-only. The
 *     factory routes them accordingly.
 *   - Billing is per character, not per token. `input_tokens_used` carries the
 *     billed character count with a zero output count, and the cost estimator
 *     prices these engines per 1K characters.
 *
 * The prompt, the website description and the reasoning effort do not apply to
 * them, and the settings screen hides those fields while one is selected rather
 * than leaving controls on screen that do nothing.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class LATWAITT_MT_Provider extends LATWAITT_LLM_Provider {

    /**
     * How many strings may go in one request.
     *
     * @return int
     */
    abstract protected function get_max_texts_per_request();

    /**
     * How many bytes of source text may go in one request.
     *
     * @return int
     */
    abstract protected function get_max_bytes_per_request();

    /**
     * Translate one chunk.
     *
     * @param string[] $texts   Source strings, in order.
     * @param array    $langs   source / target / source_native / target_native.
     * @param bool     $is_html Whether the chunk carries markup.
     * @return array{texts:string[],billed_characters:int}|WP_Error
     */
    abstract protected function translate_texts(array $texts, array $langs, $is_html);

    /**
     * Map a WordPress locale (as TranslatePress stores it) onto the engine's source code.
     *
     * @param string $code
     * @return string
     */
    abstract protected function map_source_language($code);

    /**
     * Map a WordPress locale (as TranslatePress stores it) onto the engine's target code.
     *
     * @param string $code
     * @return string Empty when the engine cannot translate into it.
     */
    abstract protected function map_target_language($code);

    /**
     * Neither engine has an asynchronous tier.
     */
    public function supported_modes() {
        return array(self::MODE_SYNC);
    }

    /**
     * There is nothing to poll: these engines answer in the request that sends.
     *
     * @param string $response_id
     * @return WP_Error
     */
    public function get_response_status($response_id) {
        return new WP_Error(
            'mode_unsupported',
            sprintf(
                /* translators: %s: translation engine name */
                __('%s translations are not polled — they complete in the request that sends them.', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label()
            )
        );
    }

    /**
     * Machine translation takes text, not instructions.
     *
     * Returning the payload as JSON rather than a prompt keeps the signature
     * honest for anything that still calls it — but nothing on this path does,
     * because translate_sync() below never builds a prompt.
     *
     * @param array  $content
     * @param string $source_lang
     * @param string $target_lang
     * @return string
     */
    public function build_json_translation_prompt($content, $source_lang, $target_lang) {
        return (string) wp_json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * {@inheritDoc}
     */
    public function translate_sync($content, $source_lang, $target_lang) {
        $fields = $this->get_provider_fields();

        if (!empty($fields['needs_key']) && !$this->has_api_key()) {
            return new WP_Error('no_api_key', sprintf(
                /* translators: %s: translation engine name */
                __('%s API key is not configured', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label()
            ));
        }

        if (empty($content)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        $strings = array();
        $this->collect_strings($content, array(), $strings);

        if (empty($strings)) {
            return new WP_Error('empty_content', __('Content to translate is empty', 'latw-ai-translation-for-translatepress'));
        }

        $target = $this->map_target_language($target_lang);

        if ($target === '') {
            return new WP_Error('unsupported_language', sprintf(
                /* translators: 1: translation engine name, 2: language code */
                __('%1$s does not support the target language %2$s', 'latw-ai-translation-for-translatepress'),
                $this->get_provider_label(),
                $target_lang
            ));
        }

        $langs = array(
            'source'        => $this->map_source_language($source_lang),
            'target'        => $target,
            'source_native' => $source_lang,
            'target_native' => $target_lang,
        );

        $this->logger->info('Submitting synchronous ' . $this->get_provider_label() . ' translation', array(
            'source_lang' => $langs['source'],
            'target_lang' => $langs['target'],
            'strings'     => count($strings),
        ));

        $translated_content = $content;
        $billed_characters  = 0;

        // HTML and plain strings go separately: markup needs tag handling, and
        // plain text must not be treated — and re-escaped — as HTML.
        foreach (array(true, false) as $is_html) {
            $bucket = array();

            foreach ($strings as $index => $entry) {
                if ($entry['is_html'] === $is_html) {
                    $bucket[$index] = $entry['text'];
                }
            }

            if (empty($bucket)) {
                continue;
            }

            foreach ($this->chunk_texts($bucket) as $chunk) {
                $result = $this->translate_texts(array_values($chunk), $langs, $is_html);

                if (is_wp_error($result)) {
                    return $result;
                }

                $texts = isset($result['texts']) && is_array($result['texts']) ? $result['texts'] : array();

                // A short answer would silently shift every following string
                // onto the wrong field, so the whole job fails instead.
                if (count($texts) !== count($chunk)) {
                    $this->logger->error($this->get_provider_label() . ' returned a mismatched number of translations', array(
                        'sent'     => count($chunk),
                        'received' => count($texts),
                    ));

                    return new WP_Error('invalid_response', sprintf(
                        /* translators: %s: translation engine name */
                        __('%s returned a mismatched number of translations', 'latw-ai-translation-for-translatepress'),
                        $this->get_provider_label()
                    ));
                }

                $billed_characters += isset($result['billed_characters']) ? (int) $result['billed_characters'] : 0;

                $position = 0;
                foreach ($chunk as $index => $unused) {
                    $this->set_path($translated_content, $strings[$index]['path'], $texts[$position]);
                    $position++;
                }
            }
        }

        return $this->parse_translation_response(array(
            'latwaitt_mt' => array(
                'translated_content' => $translated_content,
                'billed_characters'  => $billed_characters,
            ),
        ));
    }

    /**
     * {@inheritDoc}
     *
     * `input_tokens_used` carries billed characters — the cost estimator prices
     * these engines per 1K characters with a zero output rate.
     */
    public function parse_translation_response($response_data) {
        $payload = isset($response_data['latwaitt_mt']) ? $response_data['latwaitt_mt'] : null;

        if (!is_array($payload) || !isset($payload['translated_content'])) {
            $this->logger->error('Invalid ' . $this->get_provider_label() . ' response format', array(
                'response_keys' => is_array($response_data) ? array_keys($response_data) : gettype($response_data),
            ));

            return new WP_Error('invalid_response', __('Invalid API response format', 'latw-ai-translation-for-translatepress'));
        }

        return array(
            'translated_content' => $payload['translated_content'],
            'input_tokens_used'  => (int) ($payload['billed_characters'] ?? 0),
            'output_tokens_used' => 0,
        );
    }

    /* ------------------------------------------------------------------
     * Flatten and rebuild
     * ------------------------------------------------------------------ */

    /**
     * Walk the payload and collect every translatable string with its path.
     *
     * @param mixed $node
     * @param array $path Keys leading to $node.
     * @param array $out  Collected ['path', 'text', 'is_html'] entries.
     */
    private function collect_strings($node, array $path, array &$out) {
        if (is_string($node)) {
            if (trim($node) !== '') {
                $out[] = array(
                    'path'    => $path,
                    'text'    => $node,
                    'is_html' => (bool) preg_match('/<[a-z!\/][^>]*>/i', $node),
                );
            }

            return;
        }

        if (is_array($node)) {
            foreach ($node as $key => $value) {
                $child_path   = $path;
                $child_path[] = $key;
                $this->collect_strings($value, $child_path, $out);
            }
        }
    }

    /**
     * Write a value back at the path it was collected from.
     *
     * @param array $target
     * @param array $path
     * @param mixed $value
     */
    private function set_path(array &$target, array $path, $value) {
        $ref = &$target;

        foreach ($path as $key) {
            $ref = &$ref[$key];
        }

        $ref = $value;
    }

    /**
     * Split a bucket into requests the engine will accept.
     *
     * @param array<int,string> $texts
     * @return array<int,array<int,string>>
     */
    private function chunk_texts(array $texts) {
        $max_items = max(1, (int) $this->get_max_texts_per_request());
        $max_bytes = max(1, (int) $this->get_max_bytes_per_request());

        $chunks = array();
        $chunk  = array();
        $bytes  = 0;

        foreach ($texts as $index => $text) {
            $length = strlen($text);

            if (!empty($chunk) && (count($chunk) >= $max_items || $bytes + $length > $max_bytes)) {
                $chunks[] = $chunk;
                $chunk    = array();
                $bytes    = 0;
            }

            $chunk[$index] = $text;
            $bytes        += $length;
        }

        if (!empty($chunk)) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * Base language subtag, lowercased ('pt-br' => 'pt').
     *
     * @param string $code
     * @return string
     */
    protected function base_language($code) {
        $code  = strtolower(str_replace('_', '-', (string) $code));
        $parts = explode('-', $code);

        return $parts[0];
    }
}
