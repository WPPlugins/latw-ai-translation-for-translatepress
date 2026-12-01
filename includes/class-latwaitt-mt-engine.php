<?php
/**
 * This plugin as a TranslatePress machine-translation engine.
 *
 * With "LATW AI Translation" chosen in TranslatePress → Automatic Translation,
 * TranslatePress calls translate_array() itself while a page renders, for
 * every string it has no translation for yet, and saves the answers as its
 * own machine translations. That is the "on the fly" mode; the batch queue
 * is the other one, and the two share TranslatePress's locks so a string is
 * never paid for twice.
 *
 * NEVER require this file at file scope. The class extends
 * TRP_Machine_Translator, which TranslatePress loads on plugins_loaded @1 —
 * after this plugin's main file, since "latw-…" sorts before
 * "translatepress-…" in active_plugins. It is required inside the
 * trp_automatic_translation_engines_classes callback, which TranslatePress
 * fires on plugins_loaded @2, when the parent class exists.
 *
 * For the same reason nothing here may touch this plugin's own classes before
 * translate_array() runs: TranslatePress instantiates the engine on
 * plugins_loaded @2, and those classes are required at @10.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_MT_Engine extends TRP_Machine_Translator {

    /**
     * Seconds one engine call may take on this path.
     *
     * The same 45 s TranslatePress's own engines use, and for the same
     * reason: it has to stay below the 50 s lock timeout, or a concurrent
     * request could take over a lock whose call is still in flight and pay
     * for the string again.
     */
    const REQUEST_TIMEOUT = 45;

    /**
     * Translate a set of strings, keeping the input keys.
     *
     * TranslatePress has already masked placeholders, dropped strings that
     * are too short and claimed the locks by the time this runs; what comes
     * back is unmasked and saved by TranslatePress. A string the engine did
     * not answer is simply absent, so TranslatePress tries it again on a
     * later page load instead of saving the original as its translation.
     *
     * @param array       $new_strings          key => string.
     * @param string      $target_language_code WordPress locale.
     * @param string|null $source_language_code WordPress locale.
     * @return array key => translation, a subset of $new_strings' keys.
     */
    public function translate_array($new_strings, $target_language_code, $source_language_code = null) {
        if ($source_language_code === null) {
            $source_language_code = $this->settings['default-language'];
        }

        if (empty($new_strings) || !is_array($new_strings) || !$this->verify_request_parameters($target_language_code, $source_language_code)) {
            return array();
        }

        $provider = class_exists('LATWAITT_TRP_Service') ? LATWAITT_TRP_Service::create_engine_provider() : null;
        if (!$provider) {
            return array();
        }

        // TranslatePress sends strings from the rendered page in DOM order, so
        // adjacent entries frequently form one sentence split by inline HTML.
        $provider->set_payload_scope('page_strings');
        $provider->set_sync_timeout(self::REQUEST_TIMEOUT);

        // The request-wide deadline TranslatePress keeps in a global, shared
        // by the dictionary and gettext passes. Checked between chunks, so a
        // slow model gives up the rest of the page to the next page load
        // rather than holding this one open.
        global $trp_machine_translation_deadline;
        $deadline = isset($trp_machine_translation_deadline)
            ? (float) $trp_machine_translation_deadline
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter
            : microtime(true) + (float) apply_filters('trp_machine_translation_time_budget', 10);

        $translated = array();

        foreach (array_chunk($new_strings, $this->get_chunk_size(), true) as $chunk) {
            if (microtime(true) > $deadline) {
                self::log('time budget spent, leaving the rest for the next page load', array(
                    'translated' => count($translated),
                    'remaining'  => count($new_strings) - count($translated),
                ));
                break;
            }

            // Keys are rewritten to s0, s1, … : TranslatePress's keys are DOM
            // node numbers, and a JSON list of them would be sent as an array
            // the model is free to reorder.
            $payload = array();
            $keys    = array();
            $i       = 0;
            foreach ($chunk as $key => $string) {
                $payload['s' . $i] = (string) $string;
                $keys['s' . $i]    = $key;
                $i++;
            }

            $result = $provider->translate_sync($payload, $source_language_code, $target_language_code);

            // TranslatePress's log (Automatic Translation → Log queries).
            $this->machine_translator_logger->log(array(
                'strings'     => serialize($chunk), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the format TranslatePress's own log table stores
                'response'    => serialize(is_wp_error($result) ? $result->get_error_message() : $result), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- as above
                'lang_source' => $source_language_code,
                'lang_target' => $target_language_code,
            ));

            if (is_wp_error($result) || !is_array($result) || !isset($result['translated_content']) || !is_array($result['translated_content'])) {
                // A failing key or an unreachable API fails every chunk the
                // same way; stop instead of repeating it for the whole page.
                self::log('engine call failed', array(
                    'provider' => $provider->get_provider_id(),
                    'error'    => is_wp_error($result) ? $result->get_error_message() : 'unusable response',
                ), 'error');
                break;
            }

            $this->machine_translator_logger->count_towards_quota($chunk);

            foreach ($keys as $payload_key => $original_key) {
                $value = isset($result['translated_content'][$payload_key]) ? $result['translated_content'][$payload_key] : null;

                if (is_scalar($value) && trim((string) $value) !== '') {
                    $translated[$original_key] = (string) $value;
                }
            }

            if ($this->machine_translator_logger->quota_exceeded()) {
                break;
            }
        }

        return $translated;
    }

    /**
     * Something non-empty when the chosen engine can translate.
     *
     * TranslatePress only asks whether a key exists; the key itself stays in
     * this plugin's settings and never enters TranslatePress's.
     *
     * @return string|false
     */
    public function get_api_key() {
        $provider = class_exists('LATWAITT_TRP_Service') ? LATWAITT_TRP_Service::create_engine_provider() : null;

        return $provider && $provider->has_api_key() ? 'latwaitt' : false;
    }

    /**
     * Strings per engine request.
     *
     * TranslatePress saves after every chunk and checks its time budget only
     * between chunks, so a smaller chunk loses less work to an aborted page
     * load and overruns the budget by less; a larger one pays the prompt
     * overhead fewer times. The engine decides: 20 for one request per chunk,
     * fewer for MyMemory, which makes a request per string.
     *
     * @return int
     */
    public function get_chunk_size() {
        $provider = class_exists('LATWAITT_TRP_Service') ? LATWAITT_TRP_Service::create_engine_provider() : null;
        $size     = $provider ? $provider->get_engine_chunk_size() : 20;

        /**
         * How many strings go to the engine in one on-the-fly request.
         *
         * @param int $size 20, or 3 for MyMemory.
         */
        return max(1, (int) apply_filters('latwaitt_engine_chunk_size', $size));
    }

    /**
     * Language codes this engine accepts.
     *
     * Language models and both machine-translation engines here cover every
     * language TranslatePress offers, so this answers with all of them rather
     * than calling an API: TranslatePress would otherwise mark a language
     * "unsupported" whenever the check failed.
     *
     * @return string[]
     */
    public function get_supported_languages() {
        $all = is_object($this->trp_languages) ? array_keys((array) $this->trp_languages->get_languages()) : array();

        return array_values(array_unique($this->get_engine_specific_language_codes($all)));
    }

    /**
     * Languages for which this engine honours a formal/informal choice: none.
     *
     * TranslatePress's settings page reads 'formality-supported-languages'
     * from the stored engine data without checking it exists, and stores it
     * only for an engine that has this method. Without it, choosing this
     * engine left a PHP warning on TranslatePress → Settings → Automatic
     * Translation. Google's engine answers the same empty list.
     *
     * @return array
     */
    public function check_formality() {
        return array();
    }

    /**
     * @param string[] $languages WordPress locales.
     * @return string[] ISO codes, as TranslatePress maps them.
     */
    public function get_engine_specific_language_codes($languages) {
        return array_values($this->trp_languages->get_iso_codes((array) $languages));
    }

    /**
     * The same shape TranslatePress's engines answer, for its settings page.
     *
     * @return array{message:string,error:bool}
     */
    public function check_api_key_validity() {
        if (class_exists('LATWAITT_TRP_Service') && LATWAITT_TRP_Service::is_cloud_connected()) {
            return array('message' => LATWAITT_TRP_Service::cloud_engine_message(), 'error' => true);
        }

        if ($this->get_api_key()) {
            return array('message' => '', 'error' => false);
        }

        return array(
            'message' => class_exists('LATWAITT_LLM_Factory')
                ? LATWAITT_LLM_Factory::missing_api_key_message()
                : __('Set up an engine in AI Translation → Settings.', 'latw-ai-translation-for-translatepress'),
            'error'   => true,
        );
    }

    /**
     * One real translation for TranslatePress's "Test API credentials" popup.
     *
     * Without this the parent's empty stub answers null, and TranslatePress
     * reports a successful check with nothing in the popup, even with no key
     * set. The popup shows the HTTP request TranslatePress captured; it masks
     * an Authorization header itself, but not Gemini's x-goog-api-key header
     * or Google Translate's key= in the URL. Those reach only a
     * manage_options user, who sees the same key in AI Translation → Settings.
     *
     * @return array|WP_Error Shaped like a wp_remote_*() response, which the popup expects.
     */
    public function test_request() {
        if (class_exists('LATWAITT_TRP_Service') && LATWAITT_TRP_Service::is_cloud_connected()) {
            return new WP_Error('latwaitt_cloud_connected', LATWAITT_TRP_Service::cloud_engine_message());
        }

        $provider = class_exists('LATWAITT_TRP_Service') ? LATWAITT_TRP_Service::create_engine_provider() : null;
        if (!$provider || !$provider->has_api_key()) {
            $validity = $this->check_api_key_validity();
            return new WP_Error('latwaitt_no_engine', $validity['message']);
        }

        $source = $this->settings['default-language'];
        $target = '';
        foreach ((array) $this->settings['translation-languages'] as $language) {
            if ($language !== $source) {
                $target = $language;
                break;
            }
        }
        if ($target === '') {
            return new WP_Error('latwaitt_no_language', __('Add a second language in TranslatePress → General first.', 'latw-ai-translation-for-translatepress'));
        }

        $provider->set_payload_scope('strings');
        $provider->set_sync_timeout(self::REQUEST_TIMEOUT);

        $result = $provider->translate_sync(array('s0' => 'about'), $source, $target);

        if (is_wp_error($result)) {
            return $result;
        }
        if (!is_array($result) || empty($result['translated_content']['s0'])) {
            return new WP_Error('latwaitt_unusable_response', __('The engine answered, but without a translation.', 'latw-ai-translation-for-translatepress'));
        }

        return array(
            'response' => array('code' => 200, 'message' => 'OK'),
            'body'     => wp_json_encode(array(
                'provider'    => $provider->get_provider_id(),
                'source'      => $source,
                'target'      => $target,
                'original'    => 'about',
                'translation' => $result['translated_content']['s0'],
            ), JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @param string $message
     * @param array  $context
     * @param string $level
     */
    private static function log($message, $context = array(), $level = 'info') {
        if (class_exists('LATWAITT_TRP_Service')) {
            LATWAITT_TRP_Service::log('engine: ' . $message, $context, $level);
        }
    }
}
