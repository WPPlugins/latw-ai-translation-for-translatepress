<?php
/**
 * Settings screen and its save handlers.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Settings {

    /**
     * The model catalogue for one engine, slug => label.
     *
     * Single source of truth — the settings select renders from it and
     * save_settings() validates against it, so a model nothing offered
     * cannot be stored.
     *
     * Scoped to an engine because the catalogues have nothing in common: a
     * Gemini model in OpenAI's select would be offered and then rejected by
     * the API. Engines that take no model at all — MyMemory picks nothing —
     * answer with an empty array, and the screen renders no select for them.
     *
     * @param string|null $provider Engine id, or null for the active one.
     * @return array<string,string>
     */
    public static function get_models($provider = null) {
        if ($provider === null) {
            $provider = LATWAITT_LLM_Factory::get_active_provider();
        }

        switch ($provider) {
            case LATWAITT_LLM_Factory::PROVIDER_OPENAI:
                $models = LATWAITT_LLM_API::MODELS;
                break;

            case LATWAITT_LLM_Factory::PROVIDER_GEMINI:
                $models = LATWAITT_LLM_Gemini::MODELS;
                break;

            case LATWAITT_LLM_Factory::PROVIDER_GOOGLE_MT:
                $models = LATWAITT_MT_Google::MODELS;
                break;

            default:
                $models = array();
        }

        /**
         * The selectable model catalogue for one engine.
         *
         * An extension that brings engines or models of its own adds them
         * here. Anything added must also carry pricing through
         * latwaitt_model_pricing, or its translations are costed wrongly.
         *
         * @param array<string,string> $models   slug => human label
         * @param string               $provider Engine the list is for.
         */
        $models = apply_filters('latwaitt_models', $models, $provider);

        return is_array($models) ? $models : array();
    }

    /**
     * Retired model id => the newest model of the same family.
     *
     * One place for the whole plugin family. Every model type offers only its
     * newest model, so an id that left a catalogue is not "unknown" — it has a
     * successor, and a site that had it saved must land on that successor, not
     * on the engine's default (the cheapest model). The Pro add-on adds its
     * own part through the `latwaitt_model_migrations` filter.
     *
     * A key ending in `*` matches by prefix (`claude-opus-4*`).
     *
     * @return array<string,string>
     */
    public static function get_model_migrations() {
        $migrations = array(
            'gpt-5.6-luna' => 'gpt-6-luna',
            // The whole GPT-5.x line moved to GPT-6: nano to Luna, mini to
            // Terra, the rest to Sol. Terra and Sol are Pro models; on a
            // free-only site the catalogue check falls back to Luna.
            'gpt-5-nano'   => 'gpt-6-luna',
            'gpt-5.4-nano' => 'gpt-6-luna',
            'gpt-5-mini'   => 'gpt-6.1-terra',
            'gpt-5.4-mini' => 'gpt-6.1-terra',
            'gpt-5'        => 'gpt-6.2-sol',
            'gpt-5.1'      => 'gpt-6.2-sol',
            'gpt-5.2'      => 'gpt-6.2-sol',
            'gpt-5.4'      => 'gpt-6.2-sol',
            'gpt-5.5'      => 'gpt-6.2-sol',
        );

        /**
         * Retired model id => replacement.
         *
         * @param array<string,string> $migrations
         */
        $migrations = apply_filters('latwaitt_model_migrations', $migrations);

        return is_array($migrations) ? $migrations : array();
    }

    /**
     * The current id for a stored model id.
     *
     * Ids that are not retired come back unchanged, so callers can pass any
     * stored value. Whether the result is offered right now is still the
     * catalogue's call (get_models()).
     *
     * @param string $model
     * @return string
     */
    public static function migrate_model($model) {
        $model = (string) $model;

        if ($model === '') {
            return $model;
        }

        $migrations = self::get_model_migrations();

        if (isset($migrations[$model])) {
            return (string) $migrations[$model];
        }

        foreach ($migrations as $old => $new) {
            $old = (string) $old;
            if (substr($old, -1) === '*' && strpos($model, substr($old, 0, -1)) === 0) {
                return (string) $new;
            }
        }

        return $model;
    }

    /**
     * Rewrites one saved model option to the current id, so the settings
     * screen shows the model the site actually runs. Idempotent.
     *
     * @param string $option Option holding a plain model id.
     * @return bool Whether the option was changed.
     */
    public static function migrate_model_option($option) {
        $stored = get_option($option, null);

        if (!is_string($stored) || $stored === '') {
            return false;
        }

        $migrated = self::migrate_model($stored);

        if ($migrated === $stored) {
            return false;
        }

        update_option($option, $migrated);

        return true;
    }

    /**
     * Upgrades every saved model choice of the core, once a retired id is
     * found. Cheap and idempotent, so it runs on every request after the
     * add-on has attached its part of the map (init @31).
     */
    public static function migrate_stored_models() {
        self::migrate_model_option('latwaitt_openai_model');
        self::migrate_model_option('latwaitt_gemini_model');

        // "provider:model", or '' for the engine's own default.
        $choice = get_option('latwaitt_engine_model', '');

        if (is_string($choice) && strpos($choice, ':') !== false) {
            list($provider, $model) = explode(':', $choice, 2);
            $migrated = self::migrate_model($model);

            if ($migrated !== $model) {
                update_option('latwaitt_engine_model', $provider . ':' . $migrated);
            }
        }
    }

    /**
     * What each engine needs on the settings screen.
     *
     * Built from the engines themselves, so adding one needs no new markup
     * here: the screen loops over this and renders a key field, and a model
     * select where the engine has models.
     *
     * @return array<string,array>
     */
    public static function get_provider_fields() {
        $fields = array();

        foreach (array_keys(LATWAITT_LLM_Factory::get_providers()) as $provider_id) {
            $provider = LATWAITT_LLM_Factory::create_known($provider_id);

            if (!$provider instanceof LATWAITT_LLM_Provider) {
                continue;
            }

            $fields[$provider_id] = array_merge(
                array(
                    'label'     => $provider->get_provider_label(),
                    'key_label' => sprintf(
                        /* translators: %s: translation engine name */
                        __('%s API Key', 'latw-ai-translation-for-translatepress'),
                        $provider->get_provider_label()
                    ),
                    'is_mt'     => LATWAITT_LLM_Factory::is_mt_provider($provider_id),
                ),
                $provider->get_provider_fields()
            );
        }

        return $fields;
    }

    /**
     * The settings tabs the core ships, slug => human label.
     *
     * The Pro add-on appends its own (License Key, and later Automation)
     * through the latwaitt_settings_tabs filter and renders their bodies on
     * the latwaitt_settings_tab_{$tab} action.
     *
     * @return array<string,string>
     */
    public static function get_tabs() {
        $tabs = array(
            'general'     => __('General', 'latw-ai-translation-for-translatepress'),
            'translation' => __('Translation', 'latw-ai-translation-for-translatepress'),
            'advanced'    => __('Advanced', 'latw-ai-translation-for-translatepress'),
        );

        /**
         * The settings screen's tabs.
         *
         * @param array<string,string> $tabs slug => label
         */
        $tabs = apply_filters('latwaitt_settings_tabs', $tabs);

        return is_array($tabs) && !empty($tabs) ? $tabs : array('general' => __('General', 'latw-ai-translation-for-translatepress'));
    }

    /**
     * @var LATWAITT_Security
     */
    private $security;

    public function __construct() {
        $this->security = LATWAITT()->security;

        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_latwaitt_save_settings', array($this, 'save_settings'));
    }

    public function register_settings() {
        $text_options = array(
            LATWAITT_LLM_Factory::OPTION_PROVIDER,
            LATWAITT_LLM_Factory::OPTION_PROCESSING_MODE,
            'latwaitt_openai_api_key',
            'latwaitt_openai_model',
            'latwaitt_reasoning_effort',
            'latwaitt_debug_mode',
            'latwaitt_manual_check_responses',
            'latwaitt_editor_button_enabled',
            'latwaitt_engine_model',
            LATWAITT_Image_Strings::OPTION_WITH_PAGES,
            LATWAITT_SEO_Strings::OPTION_WITH_PAGES,
            LATWAITT_Slug_Strings::OPTION,
        );

        foreach ($text_options as $option) {
            register_setting('latwaitt_settings', $option, array(
                'type'              => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ));
        }

        register_setting('latwaitt_settings', 'latwaitt_website_description', array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_textarea_field',
        ));

        register_setting('latwaitt_settings', 'latwaitt_target_languages', array(
            'type'              => 'array',
            'sanitize_callback' => array($this, 'sanitize_target_languages'),
        ));

        // Every engine's own key and model option, whoever added the engine.
        foreach (self::get_provider_fields() as $field) {
            if (!empty($field['key_option']) && isset($field['type']) && $field['type'] === 'email') {
                // MyMemory's field holds a contact email, not a key.
                register_setting('latwaitt_settings', $field['key_option'], array(
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_email',
                ));
            } elseif (!empty($field['key_option'])) {
                register_setting('latwaitt_settings', $field['key_option'], array(
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ));
            }

            if (!empty($field['model_option'])) {
                register_setting('latwaitt_settings', $field['model_option'], array(
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ));
            }
        }

        /**
         * Fires after the core has registered its settings.
         *
         * Add-ons register their own options here, against the same
         * latwaitt_settings group.
         */
        do_action('latwaitt_register_settings');
    }

    /**
     * Keep only languages TranslatePress translates into (WordPress locales,
     * the default language excluded).
     *
     * @param mixed $value
     * @return string[]
     */
    public function sanitize_target_languages($value) {
        if (!is_array($value)) {
            return array();
        }

        $known = LATWAITT_TRP_Service::get_translation_languages();
        $clean = array_map('sanitize_text_field', $value);

        if (empty($known)) {
            return array_values($clean);
        }

        return array_values(array_intersect($clean, $known));
    }

    /**
     * Persist the settings for the submitted tab.
     */
    public function save_settings() {
        check_admin_referer('latwaitt_settings');

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'latw-ai-translation-for-translatepress'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer above
        $current_tab = isset($_POST['current_tab']) ? sanitize_text_field(wp_unslash($_POST['current_tab'])) : 'general';

        $touched = array();

        if ($current_tab === 'general') {
            // The engine first: everything below is validated against it.
            $provider = isset($_POST['latwaitt_llm_provider'])
                ? sanitize_text_field(wp_unslash($_POST['latwaitt_llm_provider']))
                : LATWAITT_LLM_Factory::get_active_provider();

            // Locked while the site is connected to LATW Cloud — the engine is
            // LATW Cloud until it disconnects, and the option keeps the engine
            // chosen before. The select is disabled in the view too; this is
            // the half that holds.
            if (LATWAITT_Cloud_Connection::is_connected()) {
                $provider = LATWAITT_LLM_Factory::get_active_provider();
            } elseif (array_key_exists($provider, LATWAITT_LLM_Factory::get_providers())) {
                update_option(LATWAITT_LLM_Factory::OPTION_PROVIDER, $provider);
                $touched[] = LATWAITT_LLM_Factory::OPTION_PROVIDER;
            } else {
                $provider = LATWAITT_LLM_Factory::get_active_provider();
            }

            $mode = isset($_POST['latwaitt_processing_mode'])
                ? sanitize_text_field(wp_unslash($_POST['latwaitt_processing_mode']))
                : '';

            if (array_key_exists($mode, LATWAITT_LLM_Factory::get_processing_modes())) {
                update_option(LATWAITT_LLM_Factory::OPTION_PROCESSING_MODE, $mode);
                $touched[] = LATWAITT_LLM_Factory::OPTION_PROCESSING_MODE;
            }

            // Taken from the same list the fields are rendered from, so a
            // provider can never be posted a field the save path does not
            // know about.
            $provider_fields = self::get_provider_fields();

            // Every engine's key and model are posted together, so a site can
            // fill in two engines and switch between them without retyping.
            foreach ($provider_fields as $provider_id => $field) {
                if (!empty($field['key_option']) && isset($_POST[$field['key_option']])) {
                    $posted_key = sanitize_text_field(wp_unslash($_POST[$field['key_option']]));

                    // MyMemory identifies callers by a contact email rather
                    // than a key, and the API-key sanitizer would strip the
                    // @ and the dots.
                    $key = (isset($field['type']) && $field['type'] === 'email')
                        ? sanitize_email($posted_key)
                        : $this->security->sanitize_api_key($posted_key);

                    // An empty field means "leave the stored key alone".
                    if ($key !== '') {
                        update_option($field['key_option'], $key);
                        $touched[] = $field['key_option'];
                    }
                }

                if (empty($field['model_option']) || !isset($_POST[$field['model_option']])) {
                    continue;
                }

                $model = sanitize_text_field(wp_unslash($_POST[$field['model_option']]));

                // Normally the value has to be one this engine offers, so a
                // tampered select cannot store a model nothing can run. An
                // engine marked `model_input => text` has no catalogue to
                // check against — its models are whatever the site's own
                // server serves — so there the typed value is taken as given.
                $model_is_text = isset($field['model_input']) && $field['model_input'] === 'text';

                if ($model !== '' && ($model_is_text || array_key_exists($model, self::get_models($provider_id)))) {
                    update_option($field['model_option'], $model);
                    $touched[] = $field['model_option'];
                }
            }

            // Rows an engine adds beyond the key and the model — an endpoint
            // URL, a price, a toggle. Saved unconditionally (unlike the key),
            // so a field can be cleared again, and sanitized by the type the
            // field declares.
            foreach ($provider_fields as $field) {
                if (empty($field['extra_fields']) || !is_array($field['extra_fields'])) {
                    continue;
                }

                foreach ($field['extra_fields'] as $extra) {
                    if (empty($extra['option'])) {
                        continue;
                    }

                    $extra_opt  = $extra['option'];
                    $extra_type = isset($extra['type']) ? $extra['type'] : 'text';

                    if ($extra_type === 'checkbox') {
                        // An unchecked box posts nothing, so its absence is
                        // the value rather than a field that was never
                        // rendered.
                        update_option($extra_opt, empty($_POST[$extra_opt]) ? '' : '1');
                        $touched[] = $extra_opt;
                        continue;
                    }

                    if (!isset($_POST[$extra_opt])) {
                        continue;
                    }

                    // Every field here posts a single value; anything else is
                    // not something this screen rendered.
                    $raw = is_scalar($_POST[$extra_opt]) ? sanitize_text_field(wp_unslash($_POST[$extra_opt])) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only type-tested by is_scalar() before sanitize_text_field()
                    if ($raw === null) {
                        continue;
                    }

                    if ($extra_type === 'url') {
                        $value = esc_url_raw(trim($raw));
                    } elseif ($extra_type === 'number') {
                        $value = ($raw === '') ? '' : (string) max(0, (float) $raw);
                    } else {
                        $value = $raw;
                    }

                    update_option($extra_opt, $value);
                    $touched[] = $extra_opt;
                }
            }

            $effort = isset($_POST['latwaitt_reasoning_effort']) ? sanitize_text_field(wp_unslash($_POST['latwaitt_reasoning_effort'])) : '';
            if (in_array($effort, array('low', 'medium', 'high'), true)) {
                update_option('latwaitt_reasoning_effort', $effort);
                $touched[] = 'latwaitt_reasoning_effort';
            }

            $description = isset($_POST['latwaitt_website_description'])
                ? sanitize_textarea_field(wp_unslash($_POST['latwaitt_website_description']))
                : '';
            update_option('latwaitt_website_description', $description);
            $touched[] = 'latwaitt_website_description';

        } elseif ($current_tab === 'translation') {
            // sanitize_target_languages() below also keeps only the
            // languages TranslatePress translates into.
            $raw_languages = isset($_POST['latwaitt_target_languages'])
                ? array_map('sanitize_text_field', (array) wp_unslash($_POST['latwaitt_target_languages']))
                : array();
            // Set in LATW Cloud while the site is connected (the boxes are
            // disabled, so nothing is posted): the site's own list is kept for
            // after disconnecting.
            if (!LATWAITT_Cloud_Connection::is_connected()) {
                update_option('latwaitt_target_languages', $this->sanitize_target_languages($raw_languages));
                $touched[] = 'latwaitt_target_languages';
            }

            update_option('latwaitt_editor_button_enabled', isset($_POST['latwaitt_editor_button_enabled']) ? 'yes' : 'no');
            $touched[] = 'latwaitt_editor_button_enabled';

            update_option(LATWAITT_Image_Strings::OPTION_WITH_PAGES, isset($_POST[LATWAITT_Image_Strings::OPTION_WITH_PAGES]) ? 'yes' : 'no');
            $touched[] = LATWAITT_Image_Strings::OPTION_WITH_PAGES;

            // Disabled while TranslatePress SEO Pack is inactive, so not
            // posted: preserve the default ('yes') for when SEO Pack is enabled.
            if (LATWAITT_SEO_Strings::is_seo_pack_active()) {
                update_option(LATWAITT_SEO_Strings::OPTION_WITH_PAGES, isset($_POST[LATWAITT_SEO_Strings::OPTION_WITH_PAGES]) ? 'yes' : 'no');
                $touched[] = LATWAITT_SEO_Strings::OPTION_WITH_PAGES;
            }

            // The same: a checkbox disabled without SEO Pack is not posted, so
            // the stored value (default on) is left for when it is active.
            // LATWAITT_Slug_Strings::is_enabled() also checks availability.
            if (LATWAITT_Slug_Strings::is_available()) {
                update_option(LATWAITT_Slug_Strings::OPTION, isset($_POST[LATWAITT_Slug_Strings::OPTION]) ? '1' : '0');
                $touched[] = LATWAITT_Slug_Strings::OPTION;
            }

            // Only a value the select offered: the same catalogue the
            // TranslatePress settings box validates against.
            $engine_model = isset($_POST['latwaitt_engine_model'])
                ? sanitize_text_field(wp_unslash($_POST['latwaitt_engine_model']))
                : '';
            if ($engine_model === '' || array_key_exists($engine_model, latwaitt_get_engine_model_choices())) {
                update_option('latwaitt_engine_model', $engine_model);
                $touched[] = 'latwaitt_engine_model';
            }

            // The prompt is not saved here. The core ships one and keeps no
            // setting for it, so there is no field on this tab to read back;
            // an extension that lets the site write its own stores it on
            // latwaitt_save_settings, in an option of its own.
            //
            // The gate is in two places on purpose. The view renders the
            // field only when LATWAITT_LLM_Provider::is_prompt_editable()
            // says so — that is presentation. The add-on's save handler
            // checks its licence again before it stores anything, because a
            // POST does not have to come from the rendered form.

        } elseif ($current_tab === 'advanced') {
            update_option('latwaitt_debug_mode', isset($_POST['latwaitt_debug_mode']) ? 'yes' : 'no');
            $touched[] = 'latwaitt_debug_mode';
            // Disabled while connected to LATW Cloud, so not posted: kept as it is.
            if (!LATWAITT_Cloud_Connection::is_connected()) {
                update_option('latwaitt_manual_check_responses', isset($_POST['latwaitt_manual_check_responses']) ? 'yes' : 'no');
                $touched[] = 'latwaitt_manual_check_responses';
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        /**
         * Fires while the settings form is being saved, before the redirect.
         *
         * Add-ons save the fields of their own tabs here, under the same
         * latwaitt_settings nonce that check_admin_referer() verified above —
         * no second form, no second nonce.
         *
         * @param string $current_tab The tab that was submitted.
         */
        do_action('latwaitt_save_settings', $current_tab);

        // Persistent object caches otherwise keep serving the pre-save values.
        wp_cache_delete('alloptions', 'options');
        foreach ($touched as $option) {
            wp_cache_delete($option, 'options');
        }

        wp_safe_redirect(add_query_arg(
            array('updated' => 'true', 'tab' => $current_tab),
            admin_url('admin.php?page=latwaitt-settings')
        ));
        exit;
    }

    public function render() {
        // Target languages only: TranslatePress's default language is what
        // everything is translated from.
        $latwaitt_languages = array_intersect_key(
            LATWAITT_TRP_Service::get_active_languages(),
            array_flip(LATWAITT_TRP_Service::get_translation_languages())
        );
        $latwaitt_freemium  = LATWAITT()->freemium;

        include LATWAITT_PLUGIN_DIR . 'admin/views/settings.php';
    }
}
