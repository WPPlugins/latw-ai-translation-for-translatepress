<?php
/**
 * Integration with TranslatePress's own editors.
 *
 *   Translation Editor   a "Translate with AI" button next to every
 *                        translation field. It fills the field; the person
 *                        still reviews it and presses TranslatePress's Save,
 *                        which stores the string as their own correction.
 *
 *   String Translation   a bulk action that queues the selected strings for
 *                        the batch queue.
 *
 * TranslatePress's editors are a compiled Vue application with no JavaScript
 * hook API, so the button is added by watching the DOM (admin/js/editor.js).
 * The class names it looks for are not a public API and may change in a
 * TranslatePress release; the script then finds nothing, adds nothing and
 * stays silent — the editor keeps working without the button.
 *
 * Every endpoint here checks manage_options itself. Hiding the button from
 * other users is only presentation: TranslatePress lets a translator role
 * into its editor, and an API bill is not something that role should be
 * able to run up.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_TRP_Editor {

    /** Script and style handle, also the key in trp_editor_data. */
    const HANDLE = 'latwaitt-trp-editor';

    /** Nonce action for the Translate with AI button. */
    const NONCE_TRANSLATE = 'latwaitt_translate_editor_string';

    /** Nonce action for the String Translation bulk action. */
    const NONCE_BULK = 'latwaitt_st_bulk';

    /**
     * Key of our entry in TranslatePress's bulk-action list. TranslatePress
     * asks the person to type this word to confirm, and posts the request to
     * `trp_string_translation_{key}_{string type}`.
     */
    const BULK_ACTION = 'latwaitt';

    public function __construct() {
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own hooks
        add_filter('trp_editor_data', array($this, 'filter_editor_data'));
        add_filter('trp_editor_nonces', array($this, 'filter_editor_nonces'));
        add_filter('trp-scripts-for-editor', array($this, 'filter_editor_scripts'));
        add_filter('trp-styles-for-editor', array($this, 'filter_editor_styles'));
        add_filter('trp_st_default_actions', array($this, 'filter_st_actions'));
        add_filter('trp_st_editor_strings', array($this, 'filter_st_strings'));
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        add_action('wp_ajax_latwaitt_translate_editor_string', array($this, 'ajax_translate_string'));

        foreach (LATWAITT_String_Translator::get_string_types() as $type) {
            add_action('wp_ajax_trp_string_translation_' . self::BULK_ACTION . '_' . $type, array($this, 'ajax_bulk_translate'));
        }
    }

    /**
     * Whether the editor integration is switched on.
     *
     * @return bool
     */
    public static function is_enabled() {
        $enabled = get_option('latwaitt_editor_button_enabled', 'yes') !== 'no';

        /**
         * Whether the TranslatePress editor integration is active: the
         * Translate with AI button and the String Translation bulk action.
         *
         * @param bool $enabled The setting's value.
         */
        return (bool) apply_filters('latwaitt_editor_button_enabled', $enabled);
    }

    /**
     * Whether the current user gets the integration at all.
     *
     * Not while the site is connected to LATW Cloud: the button and the bulk
     * action translate on the spot with this site's own key, and a connected
     * site translates only through LATW Cloud. The AJAX handlers check the
     * same (refuse_while_cloud()) — hiding the controls is presentation.
     *
     * @return bool
     */
    private static function user_may_use() {
        return self::is_enabled() && current_user_can('manage_options') && LATWAITT_TRP_Service::is_trp_active() && !LATWAITT_TRP_Service::is_cloud_connected();
    }

    /**
     * Server-side half of the gate in user_may_use(): a connected site does
     * not translate here, whatever a stale editor page still shows.
     */
    private static function refuse_while_cloud() {
        if (LATWAITT_TRP_Service::is_cloud_connected()) {
            wp_send_json_error(array('message' => __('This site is connected to LATW Cloud, so strings are not translated here. Translate them from AI Translation → Pages or String Translation, or from LATW Cloud.', 'latw-ai-translation-for-translatepress')), 409);
        }
    }

    /**
     * Data the editor script reads.
     *
     * @return array
     */
    private static function script_data() {
        list($provider_id, $model) = LATWAITT_TRP_Service::get_engine_choice();

        return array(
            'enabled'    => self::user_may_use(),
            'ajax_url'   => admin_url('admin-ajax.php'),
            'nonce'      => wp_create_nonce(self::NONCE_TRANSLATE),
            'has_key'    => LATWAITT_LLM_Factory::has_api_key(),
            'engine'     => $provider_id !== '' ? $provider_id : LATWAITT_LLM_Factory::get_active_provider(),
            'model'      => $model,
            'models'     => function_exists('latwaitt_get_engine_model_choices') ? latwaitt_get_engine_model_choices() : array(),
            'bulkAction' => self::BULK_ACTION,
            'i18n'       => array(
                'button'      => __('Translate with AI', 'latw-ai-translation-for-translatepress'),
                'working'     => __('Translating…', 'latw-ai-translation-for-translatepress'),
                'done'        => __('Translated. Check the text, then press Save.', 'latw-ai-translation-for-translatepress'),
                'failed'      => __('AI translation failed', 'latw-ai-translation-for-translatepress'),
                'noKey'       => LATWAITT_LLM_Factory::missing_api_key_message(),
                'bulkDone'    => __('The selected strings were added to the AI translation queue.', 'latw-ai-translation-for-translatepress'),
                'bulkFailed'  => __('The strings could not be queued for AI translation.', 'latw-ai-translation-for-translatepress'),
                'bulkBadType' => __('AI translation is not available for this kind of string.', 'latw-ai-translation-for-translatepress'),
            ),
        );
    }

    /**
     * @param array $data trp_editor_data.
     * @return array
     */
    public function filter_editor_data($data) {
        // Nothing for a user who may not use the button, or with the
        // integration off: editor.js reads a missing object as "off", and
        // the page then carries no nonce for an endpoint that would refuse.
        if (is_array($data) && self::user_may_use()) {
            $data['latwaitt'] = self::script_data();
        }

        return $data;
    }

    /**
     * @param array $nonces
     * @return array
     */
    public function filter_editor_nonces($nonces) {
        if (is_array($nonces) && self::user_may_use()) {
            $nonces[self::NONCE_TRANSLATE] = wp_create_nonce(self::NONCE_TRANSLATE);
        }

        return $nonces;
    }

    /**
     * Add our script to what TranslatePress prints in its editors.
     *
     * Registered here rather than on an enqueue hook: TranslatePress's editor
     * pages print an explicit handle list, so the handle has to exist before
     * that list is printed and nowhere else.
     *
     * @param array $handles
     * @return array
     */
    public function filter_editor_scripts($handles) {
        if (!is_array($handles) || !self::user_may_use()) {
            return $handles;
        }

        wp_register_script(self::HANDLE, LATWAITT_PLUGIN_URL . 'admin/js/editor.js', array(), LATWAITT_VERSION, false);
        wp_localize_script(self::HANDLE, 'latwaittEditor', self::script_data());

        $handles[] = self::HANDLE;

        return $handles;
    }

    /**
     * @param array $handles
     * @return array
     */
    public function filter_editor_styles($handles) {
        if (!is_array($handles) || !self::user_may_use()) {
            return $handles;
        }

        wp_register_style(self::HANDLE, LATWAITT_PLUGIN_URL . 'admin/css/editor.css', array(), LATWAITT_VERSION);

        $handles[] = self::HANDLE;

        return $handles;
    }

    /**
     * Add "Translate with AI" to String Translation's bulk actions.
     *
     * @param array $actions
     * @return array
     */
    public function filter_st_actions($actions) {
        if (!is_array($actions) || !self::user_may_use()) {
            return $actions;
        }

        $actions['bulk_actions'][self::BULK_ACTION] = array(
            'name'  => __('Translate with AI (queue)', 'latw-ai-translation-for-translatepress'),
            'nonce' => wp_create_nonce(self::NONCE_BULK),
        );

        return $actions;
    }

    /**
     * The confirmation text TranslatePress shows before running our bulk
     * action — it looks it up as `{action}_warning`.
     *
     * @param array $strings
     * @return array
     */
    public function filter_st_strings($strings) {
        if (is_array($strings) && self::user_may_use()) {
            $strings[self::BULK_ACTION . '_warning'] = __('The selected strings will be queued for AI translation into the language chosen in the filter, or into every target language when none is chosen. Only strings that are still untranslated are sent; strings someone translated by hand are never changed.', 'latw-ai-translation-for-translatepress');
        }

        return $strings;
    }

    /* ------------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------------ */

    /**
     * Translate one string for the editor button. Nothing is saved: the
     * answer goes into the field and TranslatePress saves it when the person
     * does.
     */
    public function ajax_translate_string() {
        check_ajax_referer(self::NONCE_TRANSLATE, 'nonce');

        // The button is only printed for these users; this is the gate.
        if (!current_user_can('manage_options') || !self::is_enabled()) {
            wp_send_json_error(array('message' => __('Permission denied', 'latw-ai-translation-for-translatepress')), 403);
        }
        self::refuse_while_cloud();

        // The source string may carry inline markup, so it gets the same
        // sanitizer TranslatePress applies to editor strings (wp_kses_post()
        // when TranslatePress's helper is missing), not sanitize_text_field(),
        // which would strip the tags the translation has to keep.
        $original    = isset($_POST['original']) ? self::sanitize_editor_string(wp_unslash($_POST['original'])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_editor_string()
        $target_lang = isset($_POST['target_lang']) ? sanitize_text_field(wp_unslash($_POST['target_lang'])) : '';
        $type        = isset($_POST['type']) && sanitize_key(wp_unslash($_POST['type'])) === 'gettext' ? 'gettext' : 'regular';

        if (trim($original) === '' || !isset(LATWAITT_TRP_Service::get_active_languages()[$target_lang])) {
            wp_send_json_error(array('message' => __('Invalid parameters', 'latw-ai-translation-for-translatepress')), 400);
        }

        $source_lang = $type === 'gettext'
            ? LATWAITT_TRP_Service::get_gettext_source_language($target_lang)
            : LATWAITT_TRP_Service::get_default_language();

        if ($source_lang === $target_lang) {
            wp_send_json_error(array('message' => __('Source and target language are the same.', 'latw-ai-translation-for-translatepress')), 400);
        }

        $provider = LATWAITT_TRP_Service::create_engine_provider();

        if (!$provider || !$provider->has_api_key()) {
            wp_send_json_error(array('message' => LATWAITT_LLM_Factory::missing_api_key_message()));
        }

        $provider->set_payload_scope($type === 'gettext' ? 'strings' : 'page_strings');
        $provider->set_sync_timeout(60);

        $result = $provider->translate_sync(array('s0' => $original), $source_lang, $target_lang);

        if (is_wp_error($result)) {
            LATWAITT_TRP_Service::log('editor translation failed', array('error' => $result->get_error_message()), 'error');
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        $translation = isset($result['translated_content']['s0']) && is_scalar($result['translated_content']['s0'])
            ? (string) $result['translated_content']['s0']
            : '';

        if (trim($translation) === '') {
            wp_send_json_error(array('message' => __('The engine returned no translation.', 'latw-ai-translation-for-translatepress')));
        }

        wp_send_json_success(array(
            'translation' => self::sanitize_editor_string($translation),
        ));
    }

    /**
     * Sanitize a string that may hold inline HTML, the way TranslatePress
     * sanitizes the strings its own editor saves.
     *
     * @param mixed $value
     * @return string
     */
    private static function sanitize_editor_string($value) {
        if (!is_scalar($value)) {
            return '';
        }

        return function_exists('trp_sanitize_string') ? (string) trp_sanitize_string((string) $value) : wp_kses_post((string) $value);
    }

    /**
     * Queue strings selected in TranslatePress's String Translation screen.
     *
     * TranslatePress posts the selected rows as its own dictionary objects;
     * the original id is read the same way its delete action reads it.
     */
    public function ajax_bulk_translate() {
        check_ajax_referer(self::NONCE_BULK, 'security');

        // The bulk action is only offered to these users; this is the gate.
        if (!current_user_can('manage_options') || !self::is_enabled()) {
            wp_send_json_error(array('message' => __('Permission denied', 'latw-ai-translation-for-translatepress')), 403);
        }
        self::refuse_while_cloud();

        $action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        $type   = substr($action, strlen('trp_string_translation_' . self::BULK_ACTION . '_'));

        if (!in_array($type, LATWAITT_String_Translator::get_string_types(), true)) {
            wp_send_json_error(array('message' => __('AI translation is not available for this kind of string.', 'latw-ai-translation-for-translatepress')), 400);
        }

        if (!LATWAITT_LLM_Factory::has_api_key()) {
            wp_send_json_error(array('message' => LATWAITT_LLM_Factory::missing_api_key_message()));
        }

        // TranslatePress posts both as JSON. json_decode() does not sanitize,
        // so every decoded value goes through sanitize_text_field() before it
        // is read; the ids are additionally cast to int below and the language
        // is checked against the configured ones.
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded JSON, sanitized value by value with map_deep()
        $strings = isset($_POST['strings']) ? map_deep((array) json_decode((string) wp_unslash($_POST['strings']), true), 'sanitize_text_field') : array();
        $query   = isset($_POST['query']) ? map_deep((array) json_decode((string) wp_unslash($_POST['query']), true), 'sanitize_text_field') : array();
        // phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        $default     = LATWAITT_TRP_Service::get_default_language();
        $string_ids  = array();

        foreach ((array) $strings as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $original_id = 0;

            if (!empty($entry['originalId'])) {
                $original_id = (int) $entry['originalId'];
            } elseif (!empty($entry['translationsArray']) && is_array($entry['translationsArray'])) {
                foreach ($entry['translationsArray'] as $lang => $row) {
                    if ($lang !== $default && is_array($row) && !empty($row['original_id'])) {
                        $original_id = (int) $row['original_id'];
                        break;
                    }
                }
            }

            if ($original_id > 0) {
                $string_ids[] = LATWAITT_String_Translator::make_id($type, $original_id);
            }
        }

        $string_ids = array_values(array_unique($string_ids));

        if (empty($string_ids)) {
            wp_send_json_error(array('message' => __('No strings selected.', 'latw-ai-translation-for-translatepress')), 400);
        }

        $chosen = is_array($query) && !empty($query['language']) ? sanitize_text_field((string) $query['language']) : '';
        $langs  = LATWAITT_String_Translator::get_target_languages($type, (array) get_option('latwaitt_target_languages', array()));

        if ($chosen !== '') {
            $langs = in_array($chosen, $langs, true) ? array($chosen) : array();
        }

        $queued = array();
        $errors = array();

        foreach ($langs as $lang) {
            $result = LATWAITT_String_Translator::dispatch_string_translation($string_ids, '', $lang);

            if (is_wp_error($result)) {
                $errors[] = $result->get_error_message();
                continue;
            }

            $queued = array_merge($queued, $result);
        }

        if (empty($queued)) {
            wp_send_json_error(array(
                'message' => !empty($errors) ? implode(' ', array_unique($errors)) : __('Nothing was queued.', 'latw-ai-translation-for-translatepress'),
            ));
        }

        wp_send_json_success(array(
            'queued'  => count($queued),
            'message' => sprintf(
                /* translators: %d: number of strings */
                _n('%d string was queued for AI translation.', '%d strings were queued for AI translation.', count($string_ids), 'latw-ai-translation-for-translatepress'),
                count($string_ids)
            ),
        ));
    }
}
