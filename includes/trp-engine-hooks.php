<?php
/**
 * Callbacks that register this plugin as a TranslatePress engine.
 *
 * Required from the main plugin file at file scope, where the four
 * add_filter()/add_action() calls live: TranslatePress resolves its active
 * engine on plugins_loaded @2, before this plugin's own plugins_loaded @10
 * bootstrap, so anything registered later would never be asked.
 *
 * Nothing in this file may reference a TranslatePress class at load time, and
 * the engine class itself is only required inside
 * latwaitt_register_engine_class() — see class-latwaitt-mt-engine.php.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Map our engine key to its class. Fires on plugins_loaded @2.
 *
 * @param array $engines value => class name.
 * @return array
 */
function latwaitt_register_engine_class($engines) {
    if (!is_array($engines)) {
        $engines = array();
    }

    // TRP_Machine_Translator exists by now (TranslatePress required it on
    // plugins_loaded @1); requiring the subclass any earlier is a fatal error.
    // `false` on both checks of our class: the Composer classmap lists it, so
    // an autoloading class_exists() would require the file even when
    // TranslatePress's parent class is missing — the same fatal error.
    if (class_exists('TRP_Machine_Translator') && !class_exists('LATWAITT_MT_Engine', false)) {
        require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-mt-engine.php';
    }

    if (class_exists('LATWAITT_MT_Engine', false)) {
        $engines['latwaitt_ai'] = 'LATWAITT_MT_Engine';
    }

    return $engines;
}

/**
 * Add our engine to TranslatePress's engine select.
 *
 * @param array $engines List of [ 'value' => ..., 'label' => ... ].
 * @return array
 */
function latwaitt_register_engine_option($engines) {
    if (!is_array($engines)) {
        $engines = array();
    }

    $engines[] = array(
        'value' => 'latwaitt_ai',
        'label' => __('LATW AI Translation (OpenAI, Gemini, Google, MyMemory)', 'latw-ai-translation-for-translatepress'),
    );

    return $engines;
}

/**
 * Engines and models the on-the-fly mode can use, "provider:model" => label.
 *
 * Built from the same catalogue as this plugin's own settings, so a model the
 * add-on adds shows up here too.
 *
 * @return array<string,string>
 */
function latwaitt_get_engine_model_choices() {
    if (!class_exists('LATWAITT_LLM_Factory') || !class_exists('LATWAITT_Settings')) {
        return array();
    }

    $choices = array();

    foreach (LATWAITT_LLM_Factory::get_providers() as $provider_id => $provider_label) {
        // LATW Cloud translates in jobs, never while a page renders.
        if ($provider_id === LATWAITT_LLM_Factory::PROVIDER_CLOUD) {
            continue;
        }

        $models = LATWAITT_Settings::get_models($provider_id);

        if (empty($models)) {
            $choices[$provider_id . ':'] = $provider_label;
            continue;
        }

        foreach ($models as $model_id => $model_label) {
            $choices[$provider_id . ':' . $model_id] = $provider_label . ' — ' . $model_label;
        }
    }

    return $choices;
}

/**
 * Our engine's box on TranslatePress → Automatic Translation.
 *
 * TranslatePress shows the `.trp-engine` container whose id matches the
 * selected engine, so this is visible only when ours is picked. API keys are
 * not asked for here: they live in this plugin's settings, once, for both
 * the on-the-fly mode and the batch queue.
 *
 * @param array $mt_settings TranslatePress's machine-translation settings.
 */
function latwaitt_render_engine_settings($mt_settings) {
    $latwaitt_choices  = latwaitt_get_engine_model_choices();
    $latwaitt_current  = (string) get_option('latwaitt_engine_model', '');
    $latwaitt_has_key  = class_exists('LATWAITT_LLM_Factory') && LATWAITT_LLM_Factory::has_api_key();
    $latwaitt_settings = admin_url('admin.php?page=latwaitt-settings');
    ?>
    <div class="trp-engine trp-automatic-translation-engine__container" id="latwaitt_ai">
        <span class="trp-primary-text-bold"><?php esc_html_e('Model for automatic translation', 'latw-ai-translation-for-translatepress'); ?></span>

        <div class="trp-automatic-translation-api-key-container">
            <select name="trp_machine_translation_settings[latwaitt-engine-model]" id="latwaitt-engine-model" class="trp-select">
                <option value="" <?php selected($latwaitt_current, ''); ?>><?php esc_html_e('Same as in AI Translation settings', 'latw-ai-translation-for-translatepress'); ?></option>
                <?php foreach ($latwaitt_choices as $latwaitt_value => $latwaitt_label) : ?>
                    <option value="<?php echo esc_attr($latwaitt_value); ?>" <?php selected($latwaitt_current, $latwaitt_value); ?>><?php echo esc_html($latwaitt_label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php if (class_exists('LATWAITT_TRP_Service') && LATWAITT_TRP_Service::is_cloud_connected()) : ?>
            <span class="trp-error-inline trp-settings-error-text">
                <?php echo esc_html(LATWAITT_TRP_Service::cloud_engine_message()); ?>
            </span>
        <?php elseif (!$latwaitt_has_key) : ?>
            <span class="trp-error-inline trp-settings-error-text">
                <?php echo esc_html(class_exists('LATWAITT_LLM_Factory') ? LATWAITT_LLM_Factory::missing_api_key_message() : ''); ?>
            </span>
        <?php endif; ?>

        <span class="trp-description-text">
            <?php esc_html_e('TranslatePress sends new strings to this model while visitors browse your site. A small, fast model keeps pages quick; pages that are not finished within TranslatePress\'s time limit are completed on the next visit.', 'latw-ai-translation-for-translatepress'); ?>
            <br>
            <?php
            printf(
                /* translators: %s: link to the plugin's settings screen */
                esc_html__('API keys, the website description and the batch queue are set up in %s.', 'latw-ai-translation-for-translatepress'),
                '<a href="' . esc_url($latwaitt_settings) . '">' . esc_html__('AI Translation → Settings', 'latw-ai-translation-for-translatepress') . '</a>'
            );
            ?>
            <br>
            <?php esc_html_e('Translating URL slugs automatically needs the TranslatePress SEO Pack add-on.', 'latw-ai-translation-for-translatepress'); ?>
        </span>
    </div>
    <?php
}

/**
 * Store our model choice when TranslatePress saves its settings.
 *
 * The field is posted inside TranslatePress's own option array because it
 * sits in TranslatePress's form, but it is stored in this plugin's option and
 * left out of TranslatePress's: the returned $settings is TranslatePress's
 * own sanitized copy, which never carried the key.
 *
 * @param array $settings    TranslatePress's sanitized settings.
 * @param array $mt_settings The raw posted values.
 * @return array
 */
function latwaitt_sanitize_engine_settings($settings, $mt_settings = array()) {
    if (!is_array($mt_settings) || !isset($mt_settings['latwaitt-engine-model'])) {
        return $settings;
    }

    // options.php already checked TranslatePress's capability; this option is
    // ours, so it gets our own check too rather than trusting the form's.
    if (!current_user_can('manage_options')) {
        return $settings;
    }

    $choice = sanitize_text_field((string) $mt_settings['latwaitt-engine-model']);

    if ($choice === '' || array_key_exists($choice, latwaitt_get_engine_model_choices())) {
        update_option('latwaitt_engine_model', $choice);
    }

    return $settings;
}
