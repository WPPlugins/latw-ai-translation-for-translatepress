<?php
/**
 * Settings View
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab parameter is only used for display
$latwaitt_current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'general';
$latwaitt_tabs        = LATWAITT_Settings::get_tabs();

// Logs are not a setting, so the tab always comes last, after any tab an
// extension adds (the licence of the Pro add-on included).
unset($latwaitt_tabs['logs']);
$latwaitt_tabs['logs'] = __('Logs', 'latw-ai-translation-for-translatepress');

// An unknown tab (a Pro tab with the add-on switched off) falls back to the first one.
if (!isset($latwaitt_tabs[$latwaitt_current_tab])) {
    $latwaitt_current_tab = (string) array_key_first($latwaitt_tabs);
}
?>

<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Settings', 'latw-ai-translation-for-translatepress')); ?>
    <?php LATWAITT_Admin::page_help_buttons(); ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <?php
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display parameter only
    if (isset($_GET['updated'])):
    ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e('Settings saved successfully.', 'latw-ai-translation-for-translatepress'); ?></p>
        </div>
    <?php endif; ?>

    <h2 class="nav-tab-wrapper">
        <?php foreach ($latwaitt_tabs as $latwaitt_tab_slug => $latwaitt_tab_label): ?>
            <a href="<?php echo esc_url(add_query_arg(array('page' => 'latwaitt-settings', 'tab' => $latwaitt_tab_slug), admin_url('admin.php'))); ?>"
               class="nav-tab <?php echo $latwaitt_current_tab === $latwaitt_tab_slug ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($latwaitt_tab_label); ?>
            </a>
        <?php endforeach; ?>
    </h2>


        <?php if ($latwaitt_current_tab === 'general'): ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="latwaitt_save_settings">
        <input type="hidden" name="current_tab" value="general">
        <?php wp_nonce_field('latwaitt_settings'); ?>
            <?php
            $latwaitt_active_provider = LATWAITT_LLM_Factory::get_active_provider();
            $latwaitt_providers       = LATWAITT_LLM_Factory::get_providers();
            $latwaitt_provider_fields = LATWAITT_Settings::get_provider_fields();

            // Which dispatch modes each engine actually serves, so the
            // Processing select below only ever offers a mode the selected
            // engine can be asked to run in — no engine here has an
            // "Automatic" mode of its own to pick.
            $latwaitt_provider_modes = array();
            foreach (array_keys($latwaitt_providers) as $latwaitt_pid) {
                $latwaitt_engine = LATWAITT_LLM_Factory::create_known($latwaitt_pid);
                $latwaitt_provider_modes[$latwaitt_pid] = $latwaitt_engine instanceof LATWAITT_LLM_Provider
                    ? $latwaitt_engine->supported_modes()
                    : array(LATWAITT_LLM_Provider::MODE_SYNC);
            }

            $latwaitt_mode_providers = array();
            foreach (array_keys(LATWAITT_LLM_Factory::get_processing_modes()) as $latwaitt_mode_id) {
                $latwaitt_mode_providers[$latwaitt_mode_id] = array();
                foreach ($latwaitt_provider_modes as $latwaitt_pid => $latwaitt_modes) {
                    if (in_array($latwaitt_mode_id, $latwaitt_modes, true)) {
                        $latwaitt_mode_providers[$latwaitt_mode_id][] = $latwaitt_pid;
                    }
                }
            }

            /**
             * Render the rows an engine declares beyond its key and its model.
             *
             * @param string $latwaitt_pid      Provider id, so the row hides with the rest.
             * @param array  $latwaitt_extras   Field definitions.
             * @param string $latwaitt_position Which bucket to render now.
             */
            $latwaitt_render_extra_rows = function ($latwaitt_pid, $latwaitt_extras, $latwaitt_position) {
                foreach ($latwaitt_extras as $latwaitt_extra) {
                    if (empty($latwaitt_extra['option'])) {
                        continue;
                    }

                    $latwaitt_at = isset($latwaitt_extra['position']) ? $latwaitt_extra['position'] : 'after_model';
                    if ($latwaitt_at !== $latwaitt_position) {
                        continue;
                    }

                    $latwaitt_eopt  = $latwaitt_extra['option'];
                    $latwaitt_etype = isset($latwaitt_extra['type']) ? $latwaitt_extra['type'] : 'text';
                    $latwaitt_eval  = get_option($latwaitt_eopt, isset($latwaitt_extra['default']) ? $latwaitt_extra['default'] : '');
                    ?>
                    <tr class="latwaitt-provider-row" data-provider="<?php echo esc_attr($latwaitt_pid); ?>">
                        <th scope="row">
                            <label for="<?php echo esc_attr($latwaitt_eopt); ?>"><?php echo esc_html($latwaitt_extra['label']); ?></label>
                        </th>
                        <td>
                            <?php if ($latwaitt_etype === 'checkbox'): ?>
                                <label>
                                    <input type="checkbox" name="<?php echo esc_attr($latwaitt_eopt); ?>" id="<?php echo esc_attr($latwaitt_eopt); ?>" value="1" <?php checked('1', (string) $latwaitt_eval); ?>>
                                    <?php echo isset($latwaitt_extra['checkbox_label']) ? esc_html($latwaitt_extra['checkbox_label']) : ''; ?>
                                </label>
                            <?php else: ?>
                                <input type="<?php echo esc_attr($latwaitt_etype === 'number' ? 'number' : 'text'); ?>"
                                       name="<?php echo esc_attr($latwaitt_eopt); ?>"
                                       id="<?php echo esc_attr($latwaitt_eopt); ?>"
                                       class="regular-text"
                                       <?php if ($latwaitt_etype === 'number'): ?>
                                           step="<?php echo esc_attr(isset($latwaitt_extra['step']) ? $latwaitt_extra['step'] : '0.01'); ?>" min="0"
                                       <?php endif; ?>
                                       placeholder="<?php echo esc_attr(isset($latwaitt_extra['placeholder']) ? $latwaitt_extra['placeholder'] : ''); ?>"
                                       value="<?php echo esc_attr($latwaitt_eval); ?>">
                            <?php endif; ?>
                            <?php if (!empty($latwaitt_extra['hint'])): ?>
                                <p class="description"><?php echo wp_kses_post($latwaitt_extra['hint']); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php
                }
            };
            ?>
            <table class="form-table">
                <?php if (count($latwaitt_providers) > 1): ?>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_llm_provider"><?php esc_html_e('Engine', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <?php
                        // Locked while connected to LATW Cloud: the engine is LATW Cloud until
                        // the site disconnects. LATWAITT_Settings::save_settings() enforces the
                        // same, since a disabled select is only presentation.
                        $latwaitt_engine_locked = LATWAITT_Cloud_Connection::is_connected();
                        ?>
                        <select name="latwaitt_llm_provider" id="latwaitt_llm_provider" <?php disabled($latwaitt_engine_locked); ?>>
                            <?php foreach ($latwaitt_providers as $latwaitt_pid => $latwaitt_plabel): ?>
                                <option value="<?php echo esc_attr($latwaitt_pid); ?>" <?php selected($latwaitt_active_provider, $latwaitt_pid); ?>><?php echo esc_html($latwaitt_plabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($latwaitt_engine_locked): ?>
                            <p class="description"><?php esc_html_e('This site is connected to LATW Cloud, so every translation goes through it. Disconnect it below to choose another engine.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php else: ?>
                            <p class="description"><?php esc_html_e('Each engine keeps its own API key and model, so switching between them — and back — costs you nothing in reconfiguration.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php endif; ?>

                        <?php foreach ($latwaitt_provider_fields as $latwaitt_pid => $latwaitt_field): ?>
                            <?php if (empty($latwaitt_field['is_mt'])) { continue; } ?>
                            <div class="notice notice-warning inline latwaitt-provider-row latwaitt-field-notice" data-provider="<?php echo esc_attr($latwaitt_pid); ?>">
                                <p>
                                    <strong><?php
                                    printf(
                                        /* translators: %s: translation engine name */
                                        esc_html__('%s is a machine-translation engine, not a language model.', 'latw-ai-translation-for-translatepress'),
                                        esc_html($latwaitt_field['label'])
                                    );
                                    ?></strong>
                                    <?php esc_html_e('It translates text rather than following instructions, so the translation prompt, the website description and the reasoning effort are all ignored.', 'latw-ai-translation-for-translatepress'); ?>
                                </p>
                            </div>
                        <?php endforeach; ?>
                    </td>
                </tr>
                <?php endif; ?>

                <?php LATWAITT_Cloud_Admin::render_engine_row(); ?>

                <?php foreach ($latwaitt_provider_fields as $latwaitt_pid => $latwaitt_field): ?>
                    <?php if (empty($latwaitt_field['key_option'])) { continue; } ?>
                    <?php
                    $latwaitt_key_type   = !empty($latwaitt_field['type']) ? $latwaitt_field['type'] : 'password';
                    $latwaitt_key_extras = (isset($latwaitt_field['extra_fields']) && is_array($latwaitt_field['extra_fields']))
                        ? $latwaitt_field['extra_fields']
                        : array();
                    $latwaitt_render_extra_rows($latwaitt_pid, $latwaitt_key_extras, 'before_key');
                    ?>
                    <tr class="latwaitt-provider-row" data-provider="<?php echo esc_attr($latwaitt_pid); ?>">
                        <th scope="row">
                            <label for="<?php echo esc_attr($latwaitt_field['key_option']); ?>"><?php echo esc_html($latwaitt_field['key_label']); ?></label>
                        </th>
                        <td>
                            <input type="<?php echo esc_attr($latwaitt_key_type); ?>" name="<?php echo esc_attr($latwaitt_field['key_option']); ?>" id="<?php echo esc_attr($latwaitt_field['key_option']); ?>" class="regular-text"
                                   value="<?php echo esc_attr(get_option($latwaitt_field['key_option'], '')); ?>">
                            <p class="description">
                                <?php if (!empty($latwaitt_field['hint'])): ?>
                                    <?php echo esc_html($latwaitt_field['hint']); ?><br>
                                <?php endif; ?>
                                <?php
                                // An engine identified by a contact email has no key
                                // page to send people to — the same two links point
                                // at how the address is used and what it is worth.
                                // Either label may be overridden, for an engine that
                                // is not one service with a page of its own.
                                $latwaitt_key_link_label  = isset($latwaitt_field['key_link_label'])
                                    ? $latwaitt_field['key_link_label']
                                    : (($latwaitt_key_type === 'email')
                                        ? __('API documentation', 'latw-ai-translation-for-translatepress')
                                        : __('Get an API key', 'latw-ai-translation-for-translatepress'));
                                $latwaitt_docs_link_label = isset($latwaitt_field['docs_link_label'])
                                    ? $latwaitt_field['docs_link_label']
                                    : (($latwaitt_key_type === 'email')
                                        ? __('Usage limits', 'latw-ai-translation-for-translatepress')
                                        : __('Documentation', 'latw-ai-translation-for-translatepress'));
                                ?>
                                <?php if (!empty($latwaitt_field['key_url'])): ?>
                                    <a href="<?php echo esc_url($latwaitt_field['key_url']); ?>" target="_blank"><?php echo esc_html($latwaitt_key_link_label); ?></a>
                                <?php endif; ?>
                                <?php if (!empty($latwaitt_field['key_url']) && !empty($latwaitt_field['docs_url'])): ?>
                                    &middot;
                                <?php endif; ?>
                                <?php if (!empty($latwaitt_field['docs_url'])): ?>
                                    <a href="<?php echo esc_url($latwaitt_field['docs_url']); ?>" target="_blank"><?php echo esc_html($latwaitt_docs_link_label); ?></a>
                                <?php endif; ?>
                            </p>
                        </td>
                    </tr>
                <?php endforeach; ?>

                <?php foreach ($latwaitt_provider_fields as $latwaitt_pid => $latwaitt_field): ?>
                    <?php
                    if (empty($latwaitt_field['model_option'])) {
                        continue;
                    }
                    // A typed model id rather than a select: the engine has no catalogue
                    // to offer, because its models are whatever its endpoint serves.
                    $latwaitt_model_is_text = isset($latwaitt_field['model_input']) && $latwaitt_field['model_input'] === 'text';
                    $latwaitt_models     = LATWAITT_Settings::get_models($latwaitt_pid);
                    if (empty($latwaitt_models) && !$latwaitt_model_is_text) {
                        continue;
                    }
                    $latwaitt_current_model = get_option($latwaitt_field['model_option'], $latwaitt_model_is_text ? '' : (string) key($latwaitt_models));
                    $latwaitt_model_extras  = (isset($latwaitt_field['extra_fields']) && is_array($latwaitt_field['extra_fields']))
                        ? $latwaitt_field['extra_fields']
                        : array();
                    ?>
                    <tr class="latwaitt-provider-row" data-provider="<?php echo esc_attr($latwaitt_pid); ?>">
                        <th scope="row">
                            <label for="<?php echo esc_attr($latwaitt_field['model_option']); ?>"><?php esc_html_e('Model', 'latw-ai-translation-for-translatepress'); ?></label>
                        </th>
                        <td>
                            <?php if ($latwaitt_model_is_text): ?>
                                <?php // No catalogue to pick from: the models are whatever the configured endpoint serves. ?>
                                <input type="text" name="<?php echo esc_attr($latwaitt_field['model_option']); ?>" id="<?php echo esc_attr($latwaitt_field['model_option']); ?>" class="regular-text"
                                       placeholder="<?php echo esc_attr(isset($latwaitt_field['model_placeholder']) ? $latwaitt_field['model_placeholder'] : ''); ?>"
                                       value="<?php echo esc_attr($latwaitt_current_model); ?>">
                            <?php else: ?>
                                <select name="<?php echo esc_attr($latwaitt_field['model_option']); ?>" id="<?php echo esc_attr($latwaitt_field['model_option']); ?>">
                                    <?php foreach ($latwaitt_models as $latwaitt_model_slug => $latwaitt_model_label): ?>
                                        <option value="<?php echo esc_attr($latwaitt_model_slug); ?>" <?php selected($latwaitt_current_model, $latwaitt_model_slug); ?>><?php echo esc_html($latwaitt_model_label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <?php if (!empty($latwaitt_field['model_hint'])): ?>
                                <p class="description"><?php echo wp_kses_post($latwaitt_field['model_hint']); ?></p>
                            <?php else: ?>
                                <p class="description"><?php esc_html_e('Select the model to use for translations', 'latw-ai-translation-for-translatepress'); ?></p>
                            <?php endif; ?>
                            <?php if (!$latwaitt_model_is_text):
                                echo wp_kses_post($latwaitt_freemium->get_pro_feature_notice_html(
                                    __('The Pro version uses all the latest models, which will improve the quality and accuracy of your translations.', 'latw-ai-translation-for-translatepress'),
                                    array(
                                        __('OpenAI — the larger GPT models, up to the most capable one.', 'latw-ai-translation-for-translatepress'),
                                        __('Claude — the current Claude models by Anthropic.', 'latw-ai-translation-for-translatepress'),
                                        __('Gemini — the larger Gemini models.', 'latw-ai-translation-for-translatepress'),
                                        __('DeepL — dedicated translation engine with formality control.', 'latw-ai-translation-for-translatepress'),
                                        __('Any OpenAI-compatible endpoint — your own model on your own server, or OpenRouter and Groq.', 'latw-ai-translation-for-translatepress'),
                                    )
                                ));
                            endif; ?>
                        </td>
                    </tr>
                    <?php $latwaitt_render_extra_rows($latwaitt_pid, $latwaitt_model_extras, 'after_model'); ?>
                <?php endforeach; ?>

                <?php // Every engine takes it, except the machine-translation ones, which ignore it. ?>
                <tr class="latwaitt-llm-row">
                    <th scope="row">
                        <label for="latwaitt_reasoning_effort"><?php esc_html_e('Reasoning Effort', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <?php $latwaitt_current_effort = get_option('latwaitt_reasoning_effort', 'low'); ?>
                        <select name="latwaitt_reasoning_effort" id="latwaitt_reasoning_effort">
                            <option value="low" <?php selected($latwaitt_current_effort, 'low'); ?>><?php esc_html_e('Low', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="medium" <?php selected($latwaitt_current_effort, 'medium'); ?>><?php esc_html_e('Medium', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="high" <?php selected($latwaitt_current_effort, 'high'); ?>><?php esc_html_e('High', 'latw-ai-translation-for-translatepress'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('Controls how much reasoning the model applies. Higher effort improves quality but increases cost and time.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>

                <tr class="latwaitt-local-engine-row">
                    <th scope="row">
                        <label for="latwaitt_processing_mode"><?php esc_html_e('Processing', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <?php $latwaitt_mode = LATWAITT_LLM_Factory::get_processing_mode(); ?>
                        <select name="latwaitt_processing_mode" id="latwaitt_processing_mode">
                            <?php foreach (LATWAITT_LLM_Factory::get_processing_modes() as $latwaitt_mode_id => $latwaitt_mode_label): ?>
                                <option value="<?php echo esc_attr($latwaitt_mode_id); ?>"
                                        data-providers="<?php echo esc_attr(implode(',', $latwaitt_mode_providers[$latwaitt_mode_id])); ?>"
                                        <?php selected($latwaitt_mode, $latwaitt_mode_id); ?>><?php echo esc_html($latwaitt_mode_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('How each translation is sent to the engine and when the result comes back.', 'latw-ai-translation-for-translatepress'); ?></p>

                        <ul class="description latwaitt-desc-list">
                            <li>
                                <strong><?php esc_html_e('Synchronous', 'latw-ai-translation-for-translatepress'); ?></strong>
                                — <?php esc_html_e('the cron calls the engine and waits for the answer in the same run, so the translation appears within a minute or two. Full price. Best for short content (terms, titles, strings) and for seeing results immediately while you set things up.', 'latw-ai-translation-for-translatepress'); ?>
                            </li>
                            <li>
                                <strong><?php esc_html_e('Batch', 'latw-ai-translation-for-translatepress'); ?></strong>
                                — <?php esc_html_e('the request is handed to the engine\'s Batch API for about 50% of the normal price and polled every minute until it is ready.', 'latw-ai-translation-for-translatepress'); ?>
                                <?php esc_html_e('Most batches come back in 10–60 minutes (typically around 20–30).', 'latw-ai-translation-for-translatepress'); ?>
                                <?php esc_html_e('The only guarantee engines give is a 24-hour window, so a single job can take much longer at peak times. Best for bulk translating many or long posts, where cost matters more than speed.', 'latw-ai-translation-for-translatepress'); ?>
                            </li>
                            <li>
                                <strong><?php esc_html_e('Background', 'latw-ai-translation-for-translatepress'); ?></strong>
                                — <?php esc_html_e('OpenAI only, and the default where available. The request is started without blocking and polled every minute, usually finishing in a few minutes. Full price, but it never depends on your server surviving a long request — the safest choice for long posts on OpenAI.', 'latw-ai-translation-for-translatepress'); ?>
                            </li>
                        </ul>

                        <div class="notice notice-warning inline latwaitt-field-notice">
                            <p>
                                <strong><?php esc_html_e('Long content in Synchronous mode can fail.', 'latw-ai-translation-for-translatepress'); ?></strong>
                                <?php esc_html_e('One long post is a single HTTP request that can take minutes, so it may be cut short by a PHP, web-server or proxy timeout, and the whole translation is then retried from scratch. For long posts and bulk jobs pick Batch (or Background on OpenAI).', 'latw-ai-translation-for-translatepress'); ?>
                            </p>
                        </div>

                        <p class="description latwaitt-desc-gap">
                            <?php esc_html_e('Not every mode is available everywhere: Background works only with OpenAI, and the machine-translation engines are synchronous only. Those split content into many small requests, so Synchronous is safe for long posts there too.', 'latw-ai-translation-for-translatepress'); ?>
                        </p>
                    </td>
                </tr>

                <tr class="latwaitt-llm-row">
                    <th scope="row">
                        <label for="latwaitt_website_description"><?php esc_html_e('Website Description', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <textarea name="latwaitt_website_description" id="latwaitt_website_description" rows="5" class="large-text"><?php echo esc_textarea(get_option('latwaitt_website_description', '')); ?></textarea>
                        <p class="description"><?php esc_html_e('Describe what your website is about. This helps improve translation quality and context.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
    </form>

        <?php elseif ($latwaitt_current_tab === 'translation'): ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="latwaitt_save_settings">
        <input type="hidden" name="current_tab" value="translation">
        <?php wp_nonce_field('latwaitt_settings'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">
                        <label><?php esc_html_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <?php
                        // Set in LATW Cloud while connected: shown, not editable
                        // (LATWAITT_Cloud::target_languages()). save_settings() skips them too.
                        $latwaitt_languages_locked = LATWAITT_Cloud_Connection::is_connected();
                        if ($latwaitt_languages_locked) {
                            echo wp_kses_post(LATWAITT_Cloud::managed_notice_html(__('This site is connected to LATW Cloud: its target languages are set in LATW Cloud.', 'latw-ai-translation-for-translatepress')));
                        }
                        $latwaitt_selected_languages = get_option('latwaitt_target_languages', array());
                        ?>
                        <div class="latwaitt-choice-grid">
                        <?php foreach ($latwaitt_languages as $latwaitt_lang_code => $latwaitt_lang_data): ?>
                            <label class="latwaitt-choice">
                                <input type="checkbox" name="latwaitt_target_languages[]" value="<?php echo esc_attr($latwaitt_lang_code); ?>"
                                       <?php checked(in_array($latwaitt_lang_code, $latwaitt_selected_languages)); ?> <?php disabled($latwaitt_languages_locked); ?>>
                                <?php echo esc_html($latwaitt_lang_data['display_name'] ?? $latwaitt_lang_code); ?>
                            </label>
                        <?php endforeach; ?>
                        </div>
                        <p class="description"><?php esc_html_e('The TranslatePress languages the Pages and String Translation screens translate into.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_translate_image_texts"><?php esc_html_e('Image Texts', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(LATWAITT_Image_Strings::OPTION_WITH_PAGES); ?>" id="latwaitt_translate_image_texts" value="yes"
                                   <?php checked(LATWAITT_Image_Strings::translate_with_pages()); ?>>
                            <?php esc_html_e('Translate image texts together with the page', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('The alt texts, captions and titles of a page\'s images — featured image, product gallery and the images in its content. Turn this off to translate pages without them, for example while you are still replacing images; you can translate them later on the String Translation screen with "Appears in: Images".', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
                <?php $latwaitt_seo_pack_active = LATWAITT_SEO_Strings::is_seo_pack_active(); ?>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_translate_seo_meta"><?php esc_html_e('SEO Metadata', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(LATWAITT_SEO_Strings::OPTION_WITH_PAGES); ?>" id="latwaitt_translate_seo_meta" value="yes"
                                   <?php checked(LATWAITT_SEO_Strings::translate_with_pages()); ?> <?php disabled(!$latwaitt_seo_pack_active); ?>>
                            <?php esc_html_e('Translate SEO metadata (title, meta description, Open Graph & Twitter)', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <?php if ($latwaitt_seo_pack_active): ?>
                            <p class="description"><?php esc_html_e('Translates rendered SEO titles, meta descriptions, and Open Graph / Twitter tags (Rank Math, Yoast SEO, AIOSEO, SEOPress, and WordPress defaults) automatically with Pages and Taxonomy Translation jobs.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php else: ?>
                            <p class="description"><?php esc_html_e('Requires the TranslatePress SEO Pack add-on. Without SEO Pack, TranslatePress does not translate page titles or meta descriptions on the frontend. Once SEO Pack is active, this option turns on automatically.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php $latwaitt_slugs_available = LATWAITT_Slug_Strings::is_available(); ?>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_translate_slugs"><?php esc_html_e('URL slugs', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <?php // Disabled here and refused in LATWAITT_Slug_Strings::is_enabled() and the save handler: both are needed. ?>
                            <input type="checkbox" name="<?php echo esc_attr(LATWAITT_Slug_Strings::OPTION); ?>" id="latwaitt_translate_slugs" value="1"
                                   <?php checked((string) get_option(LATWAITT_Slug_Strings::OPTION, '1') !== '0'); ?> <?php disabled(!$latwaitt_slugs_available); ?>>
                            <?php esc_html_e('Give translated pages and categories a translated URL slug, made from their translated title', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Only missing slugs are added: a URL that already has a translated slug is never changed, so links and search results that use it keep working. The original-language URL keeps working too, because TranslatePress SEO Pack redirects it to the translated one.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php if (!$latwaitt_slugs_available): ?>
                            <p class="description"><?php esc_html_e('Requires TranslatePress SEO Pack.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if (LATWAITT_Cloud_Connection::is_connected()): ?>
                <?php // Set in LATW Cloud, and not posted from here, so a prompt stored by an extension is kept for after disconnecting. ?>
                <tr>
                    <th scope="row"><?php esc_html_e('Translation Prompt', 'latw-ai-translation-for-translatepress'); ?></th>
                    <td>
                        <?php echo wp_kses_post(LATWAITT_Cloud::managed_notice_html(__('This site is connected to LATW Cloud: the prompt, the glossary and the website description are set per site in LATW Cloud.', 'latw-ai-translation-for-translatepress'))); ?>
                    </td>
                </tr>
                <?php else: ?>
                <?php
                $latwaitt_prompt_editable = LATWAITT_LLM_Provider::is_prompt_editable();
                $latwaitt_display_prompt  = LATWAITT_LLM_Provider::get_prompt_template();
                ?>
                <tr>
                    <th scope="row">
                        <?php if ($latwaitt_prompt_editable): ?>
                            <label for="latwaitt_translation_prompt"><?php esc_html_e('Translation Prompt', 'latw-ai-translation-for-translatepress'); ?></label>
                        <?php else: ?>
                            <?php esc_html_e('Translation Prompt', 'latw-ai-translation-for-translatepress'); ?>
                        <?php endif; ?>
                    </th>
                    <td>
                        <?php if ($latwaitt_prompt_editable): ?>
                        <textarea name="latwaitt_translation_prompt" id="latwaitt_translation_prompt" rows="15" class="large-text code"><?php echo esc_textarea($latwaitt_display_prompt); ?></textarea>
                        <?php else: ?>
                        <?php
                        /*
                         * Shown, never submitted.
                         *
                         * This plugin ships one prompt and stores none, so
                         * there is no setting here to post back and therefore
                         * no form control for it — a readonly or disabled
                         * field would be a control the plugin then refuses to
                         * honour. It is printed as text instead, so it stays
                         * clear what the model is actually told.
                         */
                        ?>
                        <pre class="latwaitt-prompt-display"><?php echo esc_html($latwaitt_display_prompt); ?></pre>
                        <?php endif; ?>
                        <p class="description">
                            <?php esc_html_e('This is the prompt sent to the AI model. Variables filled in at translation time:', 'latw-ai-translation-for-translatepress'); ?><br>
                            <code>{{source_language}}</code> - <?php esc_html_e('Source language name (e.g., "English")', 'latw-ai-translation-for-translatepress'); ?><br>
                            <code>{{destination_language}}</code> - <?php esc_html_e('Target language name (e.g., "German")', 'latw-ai-translation-for-translatepress'); ?><br>
                            <code>{{website_context}}</code> - <?php esc_html_e('Website description from General settings (if set)', 'latw-ai-translation-for-translatepress'); ?><br>
                            <code>{{glossary}}</code> - <?php esc_html_e('Glossary entries for the target language (requires the Pro add-on; resolves to nothing without it)', 'latw-ai-translation-for-translatepress'); ?>
                        </p>
                        <?php
                        /**
                         * Fires right below the prompt field.
                         *
                         * The Pro add-on hangs its Reset button and its
                         * placeholder warnings here. The prompt as it is about
                         * to be shown is passed along: an extension that adds
                         * placeholders of its own needs to say which of them
                         * this text is missing, and recomputing it would risk
                         * warning about a different string than the one on
                         * screen.
                         *
                         * @param bool   $editable Whether the prompt is a field.
                         * @param string $prompt   The prompt as rendered.
                         */
                        do_action('latwaitt_after_prompt_field', $latwaitt_prompt_editable, $latwaitt_display_prompt);

                        echo wp_kses_post($latwaitt_freemium->get_pro_feature_notice_html(
                            __('In the Pro version this prompt is yours to change, and you can teach the model the words your brand must never get wrong.', 'latw-ai-translation-for-translatepress'),
                            array(
                                __('Editable translation prompt — set the tone, register and vocabulary of every translation.', 'latw-ai-translation-for-translatepress'),
                                __('Glossary — lock brand names, product names and industry terms to a fixed translation in every language, and keep the ones that should never be translated untouched.', 'latw-ai-translation-for-translatepress'),
                            )
                        ));
                        ?>
                    </td>
                </tr>
                <?php endif; ?>
                <?php
                /**
                 * Fires at the end of the Translation tab's table.
                 *
                 * Reserved for settings that belong with the translation
                 * options but ship with an add-on.
                 */
                do_action('latwaitt_settings_translation_tab_end');
                ?>
            </table>

            <h2 class="title latwaitt-section-title"><?php esc_html_e('TranslatePress', 'latw-ai-translation-for-translatepress'); ?></h2>
            <p><?php esc_html_e('How this plugin works inside TranslatePress itself: as its automatic translation engine, and in its Translation Editor.', 'latw-ai-translation-for-translatepress'); ?></p>
            <?php if (LATWAITT_Cloud_Connection::is_connected()): ?>
                <div class="notice notice-info inline"><p>
                    <?php esc_html_e('While this site is connected to LATW Cloud, both are paused: LATW Cloud translates in jobs, not while a page loads or a string is edited. New text stays untranslated until you translate the page from the Pages screen or from LATW Cloud. The settings below apply again after disconnecting.', 'latw-ai-translation-for-translatepress'); ?>
                </p></div>
            <?php endif; ?>
            <table class="form-table">
                <?php
                $latwaitt_engine_choices = latwaitt_get_engine_model_choices();
                $latwaitt_engine_current = (string) get_option('latwaitt_engine_model', '');
                ?>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_engine_model"><?php esc_html_e('Automatic translation model', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <select name="latwaitt_engine_model" id="latwaitt_engine_model">
                            <option value="" <?php selected($latwaitt_engine_current, ''); ?>><?php esc_html_e('Same engine and model as on the General tab', 'latw-ai-translation-for-translatepress'); ?></option>
                            <?php foreach ($latwaitt_engine_choices as $latwaitt_engine_value => $latwaitt_engine_label): ?>
                                <option value="<?php echo esc_attr($latwaitt_engine_value); ?>" <?php selected($latwaitt_engine_current, $latwaitt_engine_value); ?>><?php echo esc_html($latwaitt_engine_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">
                            <?php esc_html_e('Used when this plugin is the engine selected in TranslatePress → Settings → Automatic Translation: TranslatePress then translates new strings while visitors browse the site. A small, fast model keeps pages quick. Also used by the Translate with AI button in the TranslatePress editor.', 'latw-ai-translation-for-translatepress'); ?>
                        </p>
                        <p class="description">
                            <?php
                            if (LATWAITT_TRP_Service::is_engine_active()) {
                                esc_html_e('This plugin is currently TranslatePress\'s automatic translation engine.', 'latw-ai-translation-for-translatepress');
                            } else {
                                esc_html_e('This plugin is not selected as TranslatePress\'s automatic translation engine; the batch queue on the Pages and String Translation screens works either way.', 'latw-ai-translation-for-translatepress');
                            }
                            ?>
                        </p>
                        <p class="description">
                            <?php esc_html_e('When TranslatePress SEO Pack translates URL slugs automatically, it sends them to the engine selected in TranslatePress, so to this model when this plugin is selected. Pages and categories translated from this plugin\'s own screens get their slugs from the URL slugs option above instead, made from the translated title.', 'latw-ai-translation-for-translatepress'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_editor_button_enabled"><?php esc_html_e('Translation Editor', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <input type="checkbox" name="latwaitt_editor_button_enabled" id="latwaitt_editor_button_enabled" value="yes"
                                   <?php checked(get_option('latwaitt_editor_button_enabled', 'yes') !== 'no'); ?>>
                            <?php esc_html_e('Add a "Translate with AI" button to the TranslatePress Translation Editor, and a bulk action to its String Translation screen', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('The button fills the field; nothing is saved until you press Save in TranslatePress. Shown to administrators only.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
    </form>

        <?php elseif ($latwaitt_current_tab === 'advanced'): ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="latwaitt_save_settings">
        <input type="hidden" name="current_tab" value="advanced">
        <?php wp_nonce_field('latwaitt_settings'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row">
                        <label for="latwaitt_debug_mode"><?php esc_html_e('Debug Mode', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <input type="checkbox" name="latwaitt_debug_mode" id="latwaitt_debug_mode" value="yes" <?php checked(get_option('latwaitt_debug_mode'), 'yes'); ?>>
                            <?php esc_html_e('Enable debug logging', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('When enabled, detailed debug logs will be written to help diagnose translation issues. Disable in production for better performance.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="latwaitt_manual_check_responses"><?php esc_html_e('Manual Check Responses', 'latw-ai-translation-for-translatepress'); ?></label>
                    </th>
                    <td>
                        <label>
                            <?php // Disabled while connected; save_settings() leaves the stored value alone then. ?>
                            <input type="checkbox" name="latwaitt_manual_check_responses" id="latwaitt_manual_check_responses" value="yes" <?php checked(get_option('latwaitt_manual_check_responses'), 'yes'); ?> <?php disabled(LATWAITT_Cloud_Connection::is_connected()); ?>>
                            <?php esc_html_e('Enable manual check responses button', 'latw-ai-translation-for-translatepress'); ?>
                        </label>
                        <?php if (LATWAITT_Cloud_Connection::is_connected()): ?>
                            <p class="description"><strong><?php esc_html_e('Not used while this site is connected to LATW Cloud — nothing waits for WP-Cron then.', 'latw-ai-translation-for-translatepress'); ?></strong></p>
                        <?php endif; ?>
                        <p class="description"><?php esc_html_e('If WP-Cron is not working on your server, enable this option to show a "Check Responses" button on the Pages and String Translation screens. Each click does what the cron would: it sends the translations waiting in the queue to the active engine and collects the ones it is still working on in Batch or Background mode.', 'latw-ai-translation-for-translatepress'); ?></p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
    </form>
        <?php elseif ($latwaitt_current_tab === 'logs'): ?>
            <?php LATWAITT_Admin::render_logs_tab(); ?>
        <?php else: ?>
            <?php
            /**
             * Renders the body of a tab the core does not know about.
             *
             * Add-ons that appended a tab through latwaitt_settings_tabs hook
             * their markup here. A tab with nothing listening renders empty.
             */
            do_action('latwaitt_settings_tab_' . $latwaitt_current_tab);
            ?>
        <?php endif; ?>
</div>
