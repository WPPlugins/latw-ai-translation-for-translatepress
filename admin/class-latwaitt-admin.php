<?php
/**
 * Admin screens and the queries behind them.
 *
 * TranslatePress keeps no translated posts: a page is translated in place,
 * string by string, in its dictionary tables. The Pages screen lists
 * the posts TranslatePress has collected strings from, with how many of them
 * are still untranslated per language; every query behind it lives in
 * {@see LATWAITT_TRP_Service}.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Admin {

    /**
     * Top-level menu slug, also used to target the menu item in CSS.
     */
    const MENU_SLUG = 'latwaitt-dashboard';

    public function __construct() {
        $this->init_hooks();
    }

    private function init_hooks() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_notices', array($this, 'api_key_notice'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('admin_enqueue_scripts', array($this, 'dequeue_foreign_scripts'), 100);
        add_filter('admin_body_class', array($this, 'admin_body_class'));
        add_filter('plugin_action_links_' . LATWAITT_PLUGIN_BASENAME, array($this, 'plugin_action_links'));
    }

    /**
     * Say so when the selected engine has no API key.
     *
     * Asks the factory, not a hardcoded option: the site may be translating
     * with Gemini, DeepL or Google Translate, and MyMemory needs no key at all.
     * A notice naming OpenAI on a site that never chose OpenAI sends people to
     * fill in a field the plugin does not read.
     *
     * Lives in the core because the engine and its key are the core's: the
     * add-on speaks about the licence and nothing else.
     */
    public function api_key_notice() {
        $screen = get_current_screen();

        // Only on this plugin's own screens — a site-wide nag helps nobody.
        if (!$screen || strpos($screen->id, 'latwaitt') === false) {
            return;
        }

        if (!current_user_can('manage_options') || LATWAITT_LLM_Factory::has_api_key()) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%1$s</strong> %2$s %3$s</p></div>',
            esc_html__('LATW AI Translation for TranslatePress:', 'latw-ai-translation-for-translatepress'),
            esc_html(LATWAITT_LLM_Factory::missing_api_key_message()),
            sprintf(
                '<a href="%1$s">%2$s</a>',
                esc_url(admin_url('admin.php?page=latwaitt-settings&tab=general')),
                esc_html__('Open settings', 'latw-ai-translation-for-translatepress')
            )
        );
    }

    /**
     * URL of the full-colour brand mark, used on the plugin's own screens.
     */
    public static function logo_url() {
        return LATWAITT_PLUGIN_URL . 'admin/images/latw-logo-color.svg';
    }

    /**
     * Monochrome brand mark as a base64 data URI, for the admin menu icon.
     *
     * WordPress renders an icon_url starting with 'data:image/svg+xml;base64,'
     * as a background-image with the `svg` class, which wp-admin/js/svg-painter.js
     * then recolours to the active admin colour scheme by rewriting every
     * fill="..." in the markup. Passing a plain file URL instead would emit a
     * bare <img> that no colour scheme can touch, so the icon must be inlined
     * here for theming to work.
     *
     * @return string Empty string when the asset cannot be read.
     */
    public static function logo_data_uri() {
        static $data_uri = null;

        if ($data_uri === null) {
            // The plugin's own SVG, shipped in this directory, encoded inline so
            // WordPress can colour the menu icon. Nothing is fetched, decoded or
            // executed — base64 here is the data: URI format, not obfuscation.
            $path = LATWAITT_PLUGIN_DIR . 'admin/images/latw-logo.svg';
            $svg  = is_readable($path) ? file_get_contents($path) : false;
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- local asset, see above.
            $data_uri = $svg ? 'data:image/svg+xml;base64,' . base64_encode($svg) : '';
        }

        return $data_uri;
    }

    /**
     * Brand mark for page headings.
     *
     * The full-colour artwork on a white tile (.latwaitt-page-logo in
     * admin.css). The white artwork is the icon of the Translate button
     * (.latwaitt-mark) and of the sidebar menu.
     */
    public static function logo_html() {
        return '<img src="' . esc_url(self::logo_url()) . '" class="latwaitt-page-logo" alt="" />';
    }

    /**
     * Opening of a screen's heading: brand tile, product line and the title.
     *
     * Close it with page_header_close(); anything echoed in between (buttons
     * of the screen) sits on the right of the title.
     *
     * @param string $title Screen title, already translated.
     */
    public static function page_header_open($title) {
        echo '<div class="latwaitt-head">';
        echo wp_kses_post(self::logo_html());
        echo '<div class="latwaitt-head-title">';
        echo '<span class="latwaitt-eyebrow">LATW for TranslatePress</span>';
        echo '<h1 class="wp-heading-inline">' . esc_html($title) . '</h1>';
        echo '</div>';
        echo '<div class="latwaitt-head-actions">';
    }

    /**
     * Close of page_header_open(). WordPress moves the admin notices right
     * below the `wp-header-end` marker, so they never split the heading.
     */
    public static function page_header_close() {
        echo '</div></div><hr class="wp-header-end">';
        self::render_cron_stalled_banner();
    }

    /**
     * The bulk actions of a listing, the same on every screen: one action is
     * a single button ("Translate Selected…"), two or more an action select
     * and Apply. The options of an action are asked in its window
     * (partials/translate-modal.php for 'translate'), never beside the button.
     *
     * admin.js handles a click on Apply: 'translate' opens the screen's
     * translate window, any other action is announced with the jQuery event
     * `latwaitt:bulk-action` (action, { screen, context, $button }) for the
     * add-on that registered it.
     *
     * @param string $screen    'pages', 'taxonomy', 'media' or 'strings'.
     * @param string $context   Post type, taxonomy, string type, or ''.
     * @param string $status_id Id of the inline status next to the button, or ''.
     * @param string $after     Markup an older seam printed for this area
     *                          (latwaitt_translations_table_actions), already
     *                          escaped by whoever printed it.
     */
    public static function render_bulk_actions($screen, $context = '', $status_id = '', $after = '') {
        // The Pages screen translates from each row; bulk translation there is
        // the add-on's, which adds 'translate' through the filter below.
        $latwaitt_bulk_actions = array();
        if ($screen !== 'pages') {
            $latwaitt_bulk_actions['translate'] = array(
                'label'  => __('Translate', 'latw-ai-translation-for-translatepress'),
                'button' => __('Translate Selected…', 'latw-ai-translation-for-translatepress'),
            );
        }

        /**
         * The bulk actions of a listing.
         *
         * Each entry: key => [ label (in the select), button (optional, the
         * button's text when it is the only action), disabled (bool),
         * title (optional, why it is disabled) ]. 'translate' is handled by
         * the core; for any other key the core triggers the jQuery event
         * `latwaitt:bulk-action` on document with (action, { screen,
         * context, $button }). A disabled entry is presentation only: the
         * endpoint behind it must refuse the request too.
         *
         * @param array  $actions The actions so far.
         * @param string $screen  'pages', 'taxonomy', 'media' or 'strings'.
         * @param string $context Post type (pages), taxonomy (taxonomy),
         *                        string type (strings), '' (media).
         */
        $latwaitt_bulk_actions = (array) apply_filters('latwaitt_bulk_actions', $latwaitt_bulk_actions, $screen, $context);

        $latwaitt_bulk_screen    = (string) $screen;
        $latwaitt_bulk_context   = (string) $context;
        $latwaitt_bulk_status_id = (string) $status_id;
        $latwaitt_bulk_after     = (string) $after;

        include LATWAITT_PLUGIN_DIR . 'admin/views/partials/bulk-actions.php';
    }

    /**
     * Whether a screen shows its own "Check Responses" button: the option is
     * on and the WP-Cron banner (which carries the
     * same button) is not already on the screen.
     *
     * @return bool
     */
    public static function show_check_responses_button() {
        return get_option('latwaitt_manual_check_responses') === 'yes'
            && !LATWAITT_Response_Checker::is_stalled();
    }

    /**
     * Card on top of every plugin screen while WP-Cron is confirmed not to
     * run (see LATWAITT_Response_Checker::is_stalled()), with a button that
     * processes the queue by hand — shown whatever the Advanced settings say,
     * since without it nothing would ever be translated. Typical on WordPress
     * Playground and on hosts that disable WP-Cron.
     */
    public static function render_cron_stalled_banner() {
        if (!LATWAITT_Response_Checker::is_stalled()) {
            return;
        }

        $queue  = LATWAITT()->queue->get_queue_status();
        $open   = (int) $queue['pending'] + (int) $queue['in_progress'];
        $health = admin_url('admin.php?page=latwaitt-dashboard#latwaitt-cron-health');
        ?>
        <div class="latwaitt-cron-banner" role="status">
            <span class="dashicons dashicons-clock" aria-hidden="true"></span>
            <div class="latwaitt-cron-banner-body">
                <p class="latwaitt-cron-banner-title"><?php esc_html_e('WP-Cron is not running on this site', 'latw-ai-translation-for-translatepress'); ?></p>
                <p>
                    <?php esc_html_e('Translations are sent and collected in the background by WP-Cron, which has not run here. Until it does, queued translations will not move on their own — press the button to process the queue now. Press it again later to collect translations that are still in progress.', 'latw-ai-translation-for-translatepress'); ?>
                    <a href="<?php echo esc_url($health); ?>"><?php esc_html_e('WP-Cron Health', 'latw-ai-translation-for-translatepress'); ?></a>
                </p>
                <?php if ($open > 0) : ?>
                    <p class="latwaitt-cron-banner-count">
                        <?php
                        printf(
                            /* translators: %s: number of translations waiting in the queue */
                            esc_html(_n('%s translation waiting in the queue.', '%s translations waiting in the queue.', $open, 'latw-ai-translation-for-translatepress')),
                            esc_html(number_format_i18n($open))
                        );
                        ?>
                    </p>
                <?php endif; ?>
            </div>
            <button type="button" class="button button-primary latwaitt-check-responses-btn">
                <span class="dashicons dashicons-update" aria-hidden="true"></span>
                <?php esc_html_e('Process queue now', 'latw-ai-translation-for-translatepress'); ?>
            </button>
        </div>
        <?php
    }

    /**
     * Docs and Support buttons for the heading of the Dashboard and Settings screens.
     * Echo it between page_header_open() and page_header_close().
     */
    public static function page_help_buttons() {
        $subject = rawurlencode('LATW for TranslatePress ' . LATWAITT_VERSION . ' — support');
        ?>
        <a class="button" href="https://docs.latw.ai/latw-for-translatepress/" target="_blank" rel="noopener noreferrer">
            <span class="dashicons dashicons-book-alt" aria-hidden="true"></span>
            <?php esc_html_e('Docs', 'latw-ai-translation-for-translatepress'); ?>
            <span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'latw-ai-translation-for-translatepress'); ?></span>
        </a>
        <a class="button" href="<?php echo esc_url('mailto:szymon.zawadzki@latw.ai?subject=' . $subject); ?>">
            <span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
            <?php esc_html_e('Support', 'latw-ai-translation-for-translatepress'); ?>
        </a>
        <?php
    }

    /**
     * Marks the plugin's own screens, so the stylesheet is scoped to them.
     *
     * @param string $classes Space-separated body classes.
     * @return string
     */
    public function admin_body_class($classes) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen && strpos($screen->id, 'latwaitt') !== false) {
            $classes .= ' latwaitt-ui';
        }

        return $classes;
    }

    /* ------------------------------------------------------------------
     * Menu & assets
     * ------------------------------------------------------------------ */

    public function add_admin_menu() {
        add_menu_page(
            __('AI Translation', 'latw-ai-translation-for-translatepress'),
            __('AI Translation', 'latw-ai-translation-for-translatepress'),
            'manage_options',
            self::MENU_SLUG,
            array($this, 'render_dashboard'),
            self::logo_data_uri() ?: 'dashicons-translation',
            80
        );

        $submenus = array(
            'latwaitt-dashboard'            => array(__('Dashboard', 'latw-ai-translation-for-translatepress'), 'render_dashboard'),
            // The slug predates the screen's name and stays: it is in bookmarks,
            // in the add-on, and in every link below.
            'latwaitt-translations'         => array(__('Pages', 'latw-ai-translation-for-translatepress'), 'render_translations'),
            'latwaitt-taxonomy-translation' => array(__('Taxonomy Translation', 'latw-ai-translation-for-translatepress'), 'render_taxonomy_translation'),
            'latwaitt-media-translation'    => array(__('Media', 'latw-ai-translation-for-translatepress'), 'render_media_translation'),
            'latwaitt-string-translations'  => array(__('String Translation', 'latw-ai-translation-for-translatepress'), 'render_string_translations'),
        );

        foreach ($submenus as $slug => $item) {
            add_submenu_page(
                self::MENU_SLUG,
                $item[0],
                $item[0],
                'manage_options',
                $slug,
                array($this, $item[1])
            );
        }

        /**
         * Fires after the translation screens, before History and Settings.
         *
         * Add-ons append their own submenus here — the Pro add-on puts the
         * Glossary back this way, right below String Translation. The
         * capability stays a hard 'manage_options' on both sides: a
         * filterable capability is worth only as much as its weakest caller.
         *
         * @param string $parent_slug The menu these pages hang under.
         */
        do_action('latwaitt_admin_menu', self::MENU_SLUG);

        $submenus = array(
            'latwaitt-history'  => array(__('History', 'latw-ai-translation-for-translatepress'), 'render_history'),
            'latwaitt-settings' => array(__('Settings', 'latw-ai-translation-for-translatepress'), 'render_settings'),
        );

        foreach ($submenus as $slug => $item) {
            add_submenu_page(
                self::MENU_SLUG,
                $item[0],
                $item[0],
                'manage_options',
                $slug,
                array($this, $item[1])
            );
        }

        // The logs are the last Settings tab now. The old address stays
        // registered, off the menu, and only sends bookmarks there.
        $latwaitt_logs_hook = add_submenu_page(
            'options.php',
            __('Logs', 'latw-ai-translation-for-translatepress'),
            __('Logs', 'latw-ai-translation-for-translatepress'),
            'manage_options',
            'latwaitt-logs',
            '__return_null'
        );
        if ($latwaitt_logs_hook) {
            add_action('load-' . $latwaitt_logs_hook, array($this, 'redirect_logs'));
        }
    }

    /**
     * Loads the confirmation dialog (admin/js/confirm.js) and its style.
     * Safe to call more than once; the add-on may call it too.
     */
    public static function enqueue_confirm() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        wp_enqueue_style('latwaitt-confirm', LATWAITT_PLUGIN_URL . 'admin/css/confirm.css', array(), LATWAITT_VERSION);
        wp_enqueue_script('latwaitt-confirm', LATWAITT_PLUGIN_URL . 'admin/js/confirm.js', array(), LATWAITT_VERSION, true);
        wp_localize_script('latwaitt-confirm', 'latwaittConfirmL10n', array(
            'ok'     => __('OK', 'latw-ai-translation-for-translatepress'),
            'cancel' => __('Cancel', 'latw-ai-translation-for-translatepress'),
        ));
    }

    /**
     * Scripts other plugins load on these screens by mistake.
     *
     * WooCommerce loads its category drag-and-drop ordering on any admin
     * page whose URL has ?taxonomy=product_cat, which the Taxonomy
     * Translation filter produces. It adds an empty handle column that
     * squeezes the Name column, and dragging a row would save a new
     * category order in the shop. Priority 100: after WooCommerce enqueued it.
     *
     * @param string $hook Current admin page hook.
     */
    public function dequeue_foreign_scripts($hook) {
        if (strpos($hook, 'latwaitt-taxonomy-translation') === false) {
            return;
        }
        wp_dequeue_script('woocommerce_term_ordering');
    }

    public function enqueue_scripts($hook) {
        if (strpos($hook, 'latwaitt') === false) {
            return;
        }

        wp_enqueue_style(
            'latwaitt-admin-css',
            LATWAITT_PLUGIN_URL . 'admin/css/admin.css',
            array(),
            LATWAITT_VERSION
        );

        // The plugin's own confirmation dialog, in place of the browser's
        // confirm() box. Every confirmation on these screens goes through it.
        self::enqueue_confirm();

        wp_enqueue_script(
            'latwaitt-admin-js',
            LATWAITT_PLUGIN_URL . 'admin/js/admin.js',
            array('jquery', 'latwaitt-confirm'),
            LATWAITT_VERSION,
            true
        );

        // The Dashboard's only script: the WP-CLI copy button. It reads
        // latwaittAdmin.i18n, hence the dependency.
        if (strpos($hook, 'latwaitt-dashboard') !== false) {
            wp_enqueue_script(
                'latwaitt-dashboard-js',
                LATWAITT_PLUGIN_URL . 'admin/js/dashboard.js',
                array('latwaitt-admin-js'),
                LATWAITT_VERSION,
                true
            );
        }

        // 'latwaitt-translations' is not a substring of
        // 'latwaitt-string-translations', so this matches the String
        // Translation screen and nothing else.
        if (strpos($hook, 'latwaitt-string-translations') !== false) {
            wp_enqueue_script(
                'latwaitt-string-translations-js',
                LATWAITT_PLUGIN_URL . 'admin/js/string-translations.js',
                array('jquery', 'latwaitt-admin-js'),
                LATWAITT_VERSION,
                true
            );
        }

        if (strpos($hook, 'latwaitt-taxonomy-translation') !== false) {
            wp_enqueue_script(
                'latwaitt-taxonomy-translation-js',
                LATWAITT_PLUGIN_URL . 'admin/js/taxonomy-translation.js',
                array('jquery', 'latwaitt-admin-js'),
                LATWAITT_VERSION,
                true
            );
        }

        if (strpos($hook, 'latwaitt-media-translation') !== false) {
            wp_enqueue_script(
                'latwaitt-media-translation-js',
                LATWAITT_PLUGIN_URL . 'admin/js/media-translation.js',
                array('jquery', 'latwaitt-admin-js'),
                LATWAITT_VERSION,
                true
            );

            // Only this screen's own texts; the shared ones (status labels,
            // "Loading…", the request error) come from latwaittAdmin.i18n.
            wp_localize_script('latwaitt-media-translation-js', 'latwaittMedia', array(
                'i18n' => array(
                    /* translators: %s: title or file name of the image whose texts are shown */
                    'previewTitle'   => __('Texts of “%s”', 'latw-ai-translation-for-translatepress'),
                    'colField'       => __('Text of the image', 'latw-ai-translation-for-translatepress'),
                    'colText'        => __('Text', 'latw-ai-translation-for-translatepress'),
                    'colCollected'   => __('TranslatePress', 'latw-ai-translation-for-translatepress'),
                    'fieldTitle'     => __('Title', 'latw-ai-translation-for-translatepress'),
                    'fieldAlt'       => __('Alt text', 'latw-ai-translation-for-translatepress'),
                    'fieldCaption'   => __('Caption', 'latw-ai-translation-for-translatepress'),
                    'fieldDesc'      => __('Description', 'latw-ai-translation-for-translatepress'),
                    'collected'      => __('Collected', 'latw-ai-translation-for-translatepress'),
                    'notCollected'   => __('Not collected', 'latw-ai-translation-for-translatepress'),
                    'fileName'       => __('A file name, not translated', 'latw-ai-translation-for-translatepress'),
                    'empty'          => __('Empty', 'latw-ai-translation-for-translatepress'),
                    'selectImages'   => __('Select at least one image to translate.', 'latw-ai-translation-for-translatepress'),
                ),
            ));
        }

        if (strpos($hook, 'latwaitt-settings') !== false) {
            wp_enqueue_script(
                'latwaitt-settings-js',
                LATWAITT_PLUGIN_URL . 'admin/js/settings.js',
                array(),
                LATWAITT_VERSION,
                true
            );

            // The General tab's engine switcher compares the selected engine
            // against these ids, so they have to come from the factory rather
            // than be spelled out again in JavaScript.
            wp_localize_script('latwaitt-settings-js', 'latwaittSettings', array(
                'mtProviders'    => array_values(LATWAITT_LLM_Factory::get_mt_providers()),
                'cloudProvider'  => LATWAITT_LLM_Factory::PROVIDER_CLOUD,
                'openaiProvider' => LATWAITT_LLM_Factory::PROVIDER_OPENAI,
                'syncMode'       => LATWAITT_LLM_Provider::MODE_SYNC,
                'backgroundMode' => LATWAITT_LLM_Provider::MODE_BACKGROUND,
            ));
        }

        /**
         * The data object handed to admin.js as latwaittAdmin.
         *
         * Add-ons add their own keys here rather than localizing a second
         * object — pro.js enqueues with latwaitt-admin-js as a dependency and
         * reads the same object.
         *
         * @param array $data
         */
        wp_localize_script('latwaitt-admin-js', 'latwaittAdmin', apply_filters('latwaitt_admin_localize', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('latwaitt_action'),
            'strings'  => array(
                'confirm_translate' => __('Are you sure you want to translate this post?', 'latw-ai-translation-for-translatepress'),
                'translating'       => __('Translating...', 'latw-ai-translation-for-translatepress'),
                'success'           => __('Translation completed successfully', 'latw-ai-translation-for-translatepress'),
                'error'             => __('Translation failed', 'latw-ai-translation-for-translatepress'),
            ),
            'i18n' => array(
                'cancelConfirm' => __('Are you sure you want to cancel this translation?', 'latw-ai-translation-for-translatepress'),
                'cancelConfirmCloud' => __("Are you sure you want to cancel this translation?\n\nIf LATW Cloud is already translating it, it can't be cancelled any more: the AI provider charges for it either way, so it will be written to your site and billed.", 'latw-ai-translation-for-translatepress'),
                /* translators: Shown on the copy button for a couple of seconds after the WP-CLI command has been copied. */
                'copied'        => __('Copied!', 'latw-ai-translation-for-translatepress'),

                // The Translate Again modal, whose table admin.js builds.
                /* translators: %d: number of pages about to be translated again */
                'againConfirm'      => __('Translate %d page(s) again from scratch? Every string of the page is replaced in the selected languages, including translations you corrected by hand.', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of pages about to be translated again, keeping hand corrections */
                'againConfirmMachine' => __('Translate %d page(s) again? Every machine translation of the page is replaced in the selected languages. Translations you corrected by hand are kept.', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of pages about to be translated again, keeping hand corrections and translations made with LATW */
                'againConfirmKeepLatw' => __('Translate %d page(s) again? Machine translations of the page are replaced in the selected languages, except the ones made with LATW. Translations you corrected by hand are kept.', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of pages selected in the Translate Again window, across all its pages */
                'pagesSelected'     => __('%d page(s) selected', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of pages that match the search in the Translate Again window */
                'selectAllMatching' => __('Select all %d matching pages', 'latw-ai-translation-for-translatepress'),
                'clearSelection'    => __('Clear selection', 'latw-ai-translation-for-translatepress'),
                /* translators: 1: number of pages selected, 2: number of pages that matched */
                'selectedLimit'     => __('Only the first %1$d of %2$d matching pages were selected.', 'latw-ai-translation-for-translatepress'),
                'itemsPerPage'      => __('Items per page', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of items per page */
                'perPage'           => __('%d / page', 'latw-ai-translation-for-translatepress'),
                'searchPages'       => __('Search pages…', 'latw-ai-translation-for-translatepress'),
                'noSearchMatch'     => __('No pages found matching your search.', 'latw-ai-translation-for-translatepress'),
                'noTranslatedPages' => __('No page of this type has a translation yet.', 'latw-ai-translation-for-translatepress'),
                'colTitle'          => __('Title', 'latw-ai-translation-for-translatepress'),
                'colStatus'         => __('Status', 'latw-ai-translation-for-translatepress'),
                'colLanguages'      => __('Languages', 'latw-ai-translation-for-translatepress'),
                'colModified'       => __('Last Modified', 'latw-ai-translation-for-translatepress'),
                'colActions'        => __('Actions', 'latw-ai-translation-for-translatepress'),
                'published'         => __('Published', 'latw-ai-translation-for-translatepress'),
                'draft'             => __('Draft', 'latw-ai-translation-for-translatepress'),
                'allLanguages'      => __('All Languages', 'latw-ai-translation-for-translatepress'),
                'queued'         => __('Queued', 'latw-ai-translation-for-translatepress'),
                'translate'      => __('Translate', 'latw-ai-translation-for-translatepress'),
                'loadPages'      => __('Load Pages', 'latw-ai-translation-for-translatepress'),

                // Notices admin.js shows on the page instead of alert(), and
                // the labels of the buttons it is busy with.
                'selectLanguage'    => __('Select at least one language to translate.', 'latw-ai-translation-for-translatepress'),
                'selectPage'        => __('Select at least one page to translate.', 'latw-ai-translation-for-translatepress'),
                'selectContentType' => __('Select a content type.', 'latw-ai-translation-for-translatepress'),
                'selectStrings'     => __('Select at least one string.', 'latw-ai-translation-for-translatepress'),
                'selectStringLangs' => __('Select at least one target language for the chosen strings.', 'latw-ai-translation-for-translatepress'),
                'selectTerms'       => __('Select at least one term to translate.', 'latw-ai-translation-for-translatepress'),
                // The bulk translate window (partials/translate-modal.php).
                /* translators: %d: number of selected pages, terms, images or strings */
                'modalSelected'     => __('Selected: %d', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: comma-separated names of the languages that will be translated */
                'modalLanguages'    => __('Languages: %s. To change them, untick or tick them in the rows.', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of taxonomy term translations queued */
                'termsQueued'                => __('%d translation(s) added to the queue. LATW prepares them in the background — you can close this window.', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of pages about to be queued */
                'queueConfirm'      => __('Queue %d page(s) for translation?', 'latw-ai-translation-for-translatepress'),
                'queueFailed'       => __('The translation could not be queued.', 'latw-ai-translation-for-translatepress'),
                'loadFailed'        => __('The pages could not be loaded.', 'latw-ai-translation-for-translatepress'),
                'cancelFailed'      => __('The translation could not be cancelled.', 'latw-ai-translation-for-translatepress'),
                'checkFailed'       => __('The responses could not be checked.', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: what is known about the failed request, such as "HTTP 504 Gateway Timeout" or "no answer from the server" */
                'requestFailed'     => __('The request failed: %s', 'latw-ai-translation-for-translatepress'),
                'requestTimeout'    => __('the server did not answer in time', 'latw-ai-translation-for-translatepress'),
                'requestNoAnswer'   => __('no answer from the server (the connection was closed or blocked)', 'latw-ai-translation-for-translatepress'),
                'requestUnreadable' => __('the server’s answer could not be read', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: an identifier of the request set by the hosting company's proxy, such as a Cloudflare Ray ID */
                'requestId'         => __('request ID %s', 'latw-ai-translation-for-translatepress'),
                'queueing'          => __('Queueing…', 'latw-ai-translation-for-translatepress'),
                'loading'           => __('Loading…', 'latw-ai-translation-for-translatepress'),
                'cancelling'        => __('Cancelling…', 'latw-ai-translation-for-translatepress'),
                'cancel'            => __('Cancel', 'latw-ai-translation-for-translatepress'),
                'cancelTranslation' => __('Cancel translation', 'latw-ai-translation-for-translatepress'),
                'keepTranslation'   => __('Keep it', 'latw-ai-translation-for-translatepress'),
                'cancelled'         => __('Translation cancelled', 'latw-ai-translation-for-translatepress'),
                'checking'          => __('Checking…', 'latw-ai-translation-for-translatepress'),

                // The string batch details modal, whose table admin.js builds.
                /* translators: %d: ID of the queued string batch */
                'batchTitle'        => __('String batch #%d', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: status of the queued job, such as "completed" */
                'batchStatus'       => __('status: %s', 'latw-ai-translation-for-translatepress'),
                /* translators: %d: number of strings in the batch */
                'batchCount'        => __('strings: %d', 'latw-ai-translation-for-translatepress'),
                'colId'             => __('ID', 'latw-ai-translation-for-translatepress'),
                'colKind'           => __('Kind', 'latw-ai-translation-for-translatepress'),
                'colName'           => __('Name', 'latw-ai-translation-for-translatepress'),
                'colSource'         => __('Source', 'latw-ai-translation-for-translatepress'),
                'colTranslation'    => __('Translation', 'latw-ai-translation-for-translatepress'),
                'close'             => __('Close', 'latw-ai-translation-for-translatepress'),
                'error'             => __('Error', 'latw-ai-translation-for-translatepress'),
                'unsavedChanges'    => __('Unsaved changes', 'latw-ai-translation-for-translatepress'),

                // The strings preview window (Pages and Taxonomy Translation),
                // whose table admin.js builds. The mode labels are the
                // Taxonomy Translation screen's own.
                /* translators: %s: title of the page or name of the term whose strings are shown */
                'previewTitle'       => __('Strings of “%s”', 'latw-ai-translation-for-translatepress'),
                'previewMode'        => __('If you translate now with', 'latw-ai-translation-for-translatepress'),
                'modeMissing'        => __('Missing translations only', 'latw-ai-translation-for-translatepress'),
                'modeMachine'        => __('Translate again: machine translations only', 'latw-ai-translation-for-translatepress'),
                'modeKeepLatw'       => __('Translate again: machine translations, except those made with LATW', 'latw-ai-translation-for-translatepress'),
                'modeAll'            => __('Translate again: everything, from scratch', 'latw-ai-translation-for-translatepress'),
                'filterAll'          => __('All', 'latw-ai-translation-for-translatepress'),
                'statusMissing'      => __('Not translated', 'latw-ai-translation-for-translatepress'),
                'statusMachine'      => __('Translated automatically', 'latw-ai-translation-for-translatepress'),
                'statusLatw'         => __('Translated with LATW', 'latw-ai-translation-for-translatepress'),
                'statusManual'       => __('Translated by hand', 'latw-ai-translation-for-translatepress'),
                'statusMachineHint'  => __('A machine translation LATW did not make, such as one from TranslatePress AI or another engine.', 'latw-ai-translation-for-translatepress'),
                'statusManualHint'   => __('TranslatePress marks this string as corrected by hand, for example because it was saved in its translation editor.', 'latw-ai-translation-for-translatepress'),
                'willSend'           => __('Will be sent', 'latw-ai-translation-for-translatepress'),
                'reasonTranslated'   => __('Kept: already translated', 'latw-ai-translation-for-translatepress'),
                'reasonManual'       => __('Kept: translated by hand. Only “everything, from scratch” replaces it.', 'latw-ai-translation-for-translatepress'),
                'reasonLatw'         => __('Kept: translated with LATW', 'latw-ai-translation-for-translatepress'),
                'reasonDuplicate'    => __('Sent once: the same text appears above', 'latw-ai-translation-for-translatepress'),
                /* translators: 1: number of strings a translation started now would send, 2: number of all strings shown */
                'previewSummary'     => __('%1$d of %2$d strings would be sent.', 'latw-ai-translation-for-translatepress'),
                'previewReadOnly'    => __('Read-only. Nothing is sent or changed here; to correct a translation, use TranslatePress’s translation editor.', 'latw-ai-translation-for-translatepress'),
                'previewEmptyFilter' => __('No strings in this view.', 'latw-ai-translation-for-translatepress'),
                'colSendNow'         => __('If you translate now', 'latw-ai-translation-for-translatepress'),
                'previewLanguages'   => __('Language', 'latw-ai-translation-for-translatepress'),
            ),
        )));
    }

    public function plugin_action_links($links) {
        array_unshift($links, sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url('admin.php?page=latwaitt-settings')),
            esc_html__('Settings', 'latw-ai-translation-for-translatepress')
        ));

        return $links;
    }

    /* ------------------------------------------------------------------
     * TranslatePress readers
     * ------------------------------------------------------------------ */

    /**
     * Post types listed on the Pages screen: every public type.
     *
     * TranslatePress translates whatever is rendered, so there is no
     * per-type switch to honour; a type simply has no rows until
     * TranslatePress has collected strings from one of its posts.
     *
     * @return array<string,WP_Post_Type>
     */
    private function get_translatable_post_types() {
        return get_post_types(array('public' => true), 'objects');
    }

    /**
     * Turn the service's page rows into the rows the Translations view
     * renders — the same shape every LATW build hands that view.
     *
     * A language is 'translated' when TranslatePress has nothing left
     * untranslated for the page in it, 'outdated' when some strings are
     * translated and some are not — the page was translated and has had
     * new text since (a changed sentence is a new original with no
     * translation) — and 'missing' when nothing is translated yet.
     *
     * Each row also carries `wanted_languages`: the languages that still need
     * work (missing, outdated, not read yet), narrowed by the Language and
     * Translation state filters. They are the boxes the screen ticks and what
     * "select all that match" queues. A page not read yet counts as missing.
     *
     * @param array    $items            Rows from get_pages_with_untranslated().
     * @param string[] $target_languages
     * @param array    $filters          normalize_post_filters() output; missing keys mean "no filter".
     * @return array
     */
    private function annotate_translation_status(array $items, array $target_languages, array $filters = array()) {
        $filter_lang  = isset($filters['filter_lang']) ? (string) $filters['filter_lang'] : '';
        $filter_state = isset($filters['filter_state']) ? (string) $filters['filter_state'] : '';

        $post_ids    = array_keys($items);
        $active_jobs = LATWAITT()->queue->get_active_jobs_for('trp_page_job', $post_ids);
        $languages   = LATWAITT_TRP_Service::get_active_languages();
        $source_lang = LATWAITT_TRP_Service::get_default_language();

        $posts = array();
        foreach ($items as $post_id => $item) {
            $jobs     = isset($active_jobs[$post_id]) ? $active_jobs[$post_id] : array();
            $langs    = array();
            $missing  = array();
            $existing = array();
            $outdated = array();
            $wanted   = array();

            foreach ($target_languages as $lang) {
                if ($lang === $source_lang || !isset($item['untranslated'][$lang])) {
                    continue;
                }

                $left = (int) $item['untranslated'][$lang];
                $done = isset($item['translated'][$lang]) ? (int) $item['translated'][$lang] : 0;

                if ($left === 0 && $done === 0 && empty($item['seen'])) {
                    // TranslatePress has not read this page yet: nothing is
                    // known, so nothing is claimed. It is queued like any
                    // other and read at that moment.
                    $state     = 'unseen';
                    $missing[] = $lang;
                } elseif ($left === 0) {
                    $state      = 'translated';
                    $existing[] = $lang;
                } else {
                    $state     = $done > 0 ? 'outdated' : 'missing';
                    $missing[] = $lang;

                    if ($state === 'outdated') {
                        $outdated[] = $lang;
                    }
                }

                if ($state !== 'translated'
                    && ($filter_lang === '' || $lang === $filter_lang)
                    && ($filter_state === '' || $filter_state === ($state === 'outdated' ? 'outdated' : 'missing'))
                ) {
                    $wanted[] = $lang;
                }

                $langs[] = array(
                    'code'          => $lang,
                    'label'         => isset($languages[$lang]) ? $languages[$lang]['display_name'] : $lang,
                    'state'         => $state,
                    'untranslated'  => $left,
                    'translated_id' => 0,
                    'queue_status'  => isset($jobs[$lang]) ? $jobs[$lang] : '',
                );
            }

            $posts[] = array(
                'id'                    => (int) $post_id,
                'title'                 => $item['title'],
                'status'                => $item['status'],
                'modified'              => $item['modified'],
                'source_lang'           => $source_lang,
                // Kept for the view and the latwaitt_translations_table_row
                // seam; TranslatePress reads the rendered page, so no builder
                // is ever out of reach and this is always empty.
                'blocked_builder'       => '',
                'langs'                 => $langs,
                'missing_languages'     => $missing,
                'existing_translations' => $existing,
                'outdated_languages'    => $outdated,
                'wanted_languages'      => $wanted,
            );
        }

        return $posts;
    }

    /* ------------------------------------------------------------------
     * Screen: Translations
     * ------------------------------------------------------------------ */

    /**
     * One page of posts: those TranslatePress has collected strings from,
     * and published ones it has not read yet (listed without counts).
     *
     * @return array{posts:array,total:int}
     */
    private function query_original_posts($post_type, $target_languages, $page, $per_page, $filters, array $annotate = array()) {
        $result = LATWAITT_TRP_Service::get_pages_with_untranslated(
            (array) $target_languages,
            array_merge(array('include_unseen' => true), $filters, array('post_type' => (string) $post_type)),
            $page,
            $per_page
        );

        return array(
            'posts' => $this->annotate_translation_status($result['items'], (array) $target_languages, $annotate),
            'total' => (int) $result['total'],
        );
    }

    /**
     * The Pages screen's filters and sort order, read from a request.
     *
     * One reading for the page (the query string) and for "select all that
     * match" (the filters the page hands back), so both mean the same thing.
     * Anything unknown falls back to "no filter".
     *
     * @param mixed    $raw              Unslashed $_GET, or the decoded filters of an AJAX request.
     * @param string[] $target_languages Languages from the settings.
     * @return array{filter_status:string,filter_author:int,filter_cat:int,filter_tag:int,filter_lang:string,filter_state:string,orderby:string,order:string}
     */
    public static function normalize_post_filters($raw, array $target_languages) {
        $raw = is_array($raw) ? $raw : array();
        $get = function ($key) use ($raw) {
            return isset($raw[$key]) && is_scalar($raw[$key]) ? sanitize_text_field((string) $raw[$key]) : '';
        };

        $status = $get('filter_status');
        if (!in_array($status, array('publish', 'draft'), true)) {
            $status = '';
        }

        $lang = $get('filter_lang');
        if (!in_array($lang, $target_languages, true)) {
            $lang = '';
        }

        $state = $get('filter_state');
        if (!in_array($state, array('missing', 'outdated'), true)) {
            $state = '';
        }

        // Source Language is not a sort key: TranslatePress has one source
        // language for the whole site, so every row would carry the same one.
        $orderby = $get('orderby');
        if (!in_array($orderby, array('title', 'date'), true)) {
            $orderby = '';
        }

        return array(
            'filter_status' => $status,
            'filter_author' => absint($get('filter_author')),
            'filter_cat'    => absint($get('filter_cat')),
            'filter_tag'    => absint($get('filter_tag')),
            'filter_lang'   => $lang,
            'filter_state'  => $state,
            'orderby'       => $orderby,
            'order'         => strtolower($get('order')) === 'asc' ? 'asc' : 'desc',
        );
    }

    /**
     * The filters of the screen as the service's query takes them, for one
     * post type (a category or tag filter means nothing on a type without it).
     *
     * @param string $post_type
     * @param string $search    Title search.
     * @param array  $filters   normalize_post_filters() output; missing keys mean "no filter".
     * @return array
     */
    private function service_filters($post_type, $search, array $filters) {
        return array(
            'search'   => (string) $search,
            'status'   => isset($filters['filter_status']) ? (string) $filters['filter_status'] : '',
            'author'   => isset($filters['filter_author']) ? (int) $filters['filter_author'] : 0,
            'category' => is_object_in_taxonomy($post_type, 'category') && isset($filters['filter_cat']) ? (int) $filters['filter_cat'] : 0,
            'tag'      => is_object_in_taxonomy($post_type, 'post_tag') && isset($filters['filter_tag']) ? (int) $filters['filter_tag'] : 0,
            'language' => isset($filters['filter_lang']) ? (string) $filters['filter_lang'] : '',
            'state'    => isset($filters['filter_state']) ? (string) $filters['filter_state'] : '',
            'orderby'  => isset($filters['orderby']) ? (string) $filters['orderby'] : '',
            'order'    => isset($filters['order']) ? (string) $filters['order'] : 'desc',
        );
    }

    /**
     * Posts grouped by post type for the tabbed list.
     *
     * @param array $filters normalize_post_filters() output; missing keys mean "no filter".
     */
    private function get_posts_for_translation($target_languages, $post_type = null, $page = 1, $per_page = 20, $search = '', array $filters = array()) {
        if (empty($target_languages)) {
            return array();
        }

        $per_page      = max(1, (int) $per_page);
        $posts_by_type = array();

        foreach ($this->get_translatable_post_types() as $pt) {
            if ($post_type !== null && $pt->name !== $post_type) {
                continue;
            }

            $result = $this->query_original_posts($pt->name, $target_languages, $page, $per_page, $this->service_filters($pt->name, $search, $filters), $filters);

            $posts_by_type[$pt->name] = array(
                'label'        => $pt->label,
                'posts'        => $result['posts'],
                'total_posts'  => $result['total'],
                'total_pages'  => max(1, (int) ceil($result['total'] / $per_page)),
                'current_page' => $page,
                'per_page'     => $per_page,
            );
        }

        return $posts_by_type;
    }

    /**
     * The posts of one type that match the Pages screen's filters, not paged:
     * what "select all that match" works from, so it is the same list the
     * screen shows. By default posts with nothing to translate in the
     * languages the filters ask for are left out (what a translation is
     * queued from); an action that is not about translating, such as
     * regenerating URL slugs, asks for every match.
     *
     * @param string[] $target_languages
     * @param string   $post_type
     * @param string   $search       Title search.
     * @param array    $filters      normalize_post_filters() output.
     * @param int      $limit        Most posts returned.
     * @param bool     $needing_only Leave out posts with nothing left to translate.
     * @return array{posts:array,total:int} Posts as the screen lists them,
     *         including 'wanted_languages'; total is every post that matches,
     *         which may be more than were returned.
     */
    public function get_matching_posts(array $target_languages, $post_type, $search, array $filters, $limit = 1000, $needing_only = true) {
        $result = $this->query_original_posts(
            (string) $post_type,
            $target_languages,
            1,
            max(1, (int) $limit),
            $this->service_filters((string) $post_type, $search, $filters),
            $filters
        );

        $posts = $needing_only
            ? array_values(array_filter($result['posts'], function ($post) {
                return !empty($post['wanted_languages']);
            }))
            : $result['posts'];

        return array('posts' => $posts, 'total' => (int) $result['total']);
    }

    /**
     * Posts of one post type that have a translation in at least one
     * language, for the "Translate Again" picker.
     *
     * A post queued from here is translated again (force_full) in the
     * languages picked: its machine translations are replaced, and with
     * again_scope 'all' its hand corrections too. Each
     * post offers the languages it has a translation in
     * (`translated_languages`); `outdated_languages` and `untranslated` stay
     * in the payload for the `latwaitt:retranslate-row` seam.
     *
     * @param string   $post_type
     * @param string[] $target_languages
     * @param int      $page
     * @param int      $per_page
     * @param string   $search
     * @return array{posts:array,total:int,page:int,per_page:int,total_pages:int}
     */
    public function get_translated_posts_for_modal($post_type, $target_languages, $page = 1, $per_page = 20, $search = '') {
        $per_page = max(1, (int) $per_page);

        $result = $this->query_original_posts($post_type, $target_languages, $page, $per_page, array(
            'search'          => $search,
            'has_translation' => true,
        ));

        $posts = array_map(function ($post) {
            $untranslated = array();
            $translated   = array();
            foreach ($post['langs'] as $lang) {
                if ($lang['state'] === 'outdated') {
                    $untranslated[$lang['code']] = (int) $lang['untranslated'];
                }
                if ($lang['state'] === 'translated' || $lang['state'] === 'outdated') {
                    $translated[] = $lang['code'];
                }
            }

            return array(
                'id'                   => $post['id'],
                'title'                => $post['title'],
                'status'               => $post['status'],
                'modified'             => mysql2date('Y-m-d H:i', $post['modified']),
                'source_lang'          => $post['source_lang'],
                // the languages the page has a translation in: what Translate Again replaces
                'translated_languages' => $translated,
                'outdated_languages'   => $post['outdated_languages'],
                // language => strings still to translate there
                'untranslated'         => $untranslated,
                'queued_languages'     => array_keys(array_filter(wp_list_pluck($post['langs'], 'queue_status', 'code'))),
            );
        }, $result['posts']);

        return array(
            'posts'       => $posts,
            'total'       => $result['total'],
            'page'        => (int) $page,
            'per_page'    => $per_page,
            'total_pages' => max(1, (int) ceil($result['total'] / $per_page)),
        );
    }

    /**
     * Every post the Translate Again modal would list for this search, as
     * ids, newest first — its "select all that match". At most $limit; the
     * total says how many matched.
     *
     * @param string   $post_type
     * @param string[] $target_languages
     * @param string   $search
     * @param int      $limit
     * @return array{ids:int[],total:int}
     */
    public function get_translated_post_ids_for_modal($post_type, $target_languages, $search, $limit) {
        $result = LATWAITT_TRP_Service::get_pages_with_untranslated(
            (array) $target_languages,
            array(
                'include_unseen'  => true,
                'post_type'       => (string) $post_type,
                'search'          => (string) $search,
                'has_translation' => true,
                'ids_only'        => true,
            ),
            1,
            max(1, (int) $limit)
        );

        return array(
            'ids'   => array_map('intval', array_keys($result['items'])),
            'total' => (int) $result['total'],
        );
    }

    /**
     * Per-post-type counts for the tab bar. Types with no post to list are
     * left out.
     */
    private function get_post_type_counts($target_languages) {
        if (empty($target_languages)) {
            return array();
        }

        $counts = array();

        foreach ($this->get_translatable_post_types() as $pt) {
            $result = LATWAITT_TRP_Service::get_pages_with_untranslated((array) $target_languages, array('post_type' => $pt->name, 'include_unseen' => true), 1, 1);

            if ((int) $result['total'] > 0) {
                $counts[$pt->name] = array(
                    'name'  => $pt->name,
                    'label' => $pt->label,
                    'count' => (int) $result['total'],
                );
            }
        }

        return $counts;
    }

    public function render_translations() {
        // The cron reads LATW's earlier translations a slice at a time; it
        // may be idle (LATW Cloud as the engine, nothing queued), so opening
        // a screen that offers "keep LATW translations" moves it on too.
        LATWAITT_String_Registry::backfill_step();

        $latwaitt_target_languages = get_option('latwaitt_target_languages', array());

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only page, no mutation
        $latwaitt_current_tab   = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        $latwaitt_current_page  = isset($_GET['paged']) ? absint($_GET['paged']) : 1;
        $latwaitt_search_query  = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $latwaitt_per_page_raw  = isset($_GET['per_page']) ? intval($_GET['per_page']) : 20;
        $latwaitt_per_page      = in_array($latwaitt_per_page_raw, array(20, 50, 100), true) ? $latwaitt_per_page_raw : 20;
        $latwaitt_queue_paged   = max(1, isset($_GET['queue_paged']) ? absint($_GET['queue_paged']) : 1);
        // The filters and the sort order, read the same way "select all that
        // match" reads them.
        $latwaitt_filters       = self::normalize_post_filters(wp_unslash($_GET), (array) $latwaitt_target_languages);
        $latwaitt_filter_status = $latwaitt_filters['filter_status'];
        $latwaitt_filter_author = $latwaitt_filters['filter_author'];
        $latwaitt_filter_cat    = $latwaitt_filters['filter_cat'];
        $latwaitt_filter_tag    = $latwaitt_filters['filter_tag'];
        $latwaitt_filter_lang   = $latwaitt_filters['filter_lang'];
        $latwaitt_filter_state  = $latwaitt_filters['filter_state'];
        $latwaitt_orderby       = $latwaitt_filters['orderby'];
        $latwaitt_order         = $latwaitt_filters['order'];
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $latwaitt_post_types = $this->get_post_type_counts($latwaitt_target_languages);

        if (empty($latwaitt_current_tab) && !empty($latwaitt_post_types)) {
            $first                = reset($latwaitt_post_types);
            $latwaitt_current_tab = $first['name'];
        }

        $latwaitt_filter_authors    = array();
        $latwaitt_filter_categories = array();
        $latwaitt_filter_tags       = array();
        $latwaitt_pt_supports_cat   = false;
        $latwaitt_pt_supports_tag   = false;

        if (!empty($latwaitt_current_tab)) {
            $latwaitt_filter_authors = get_users(array(
                'fields'      => array('ID', 'display_name'),
                'orderby'     => 'display_name',
                'order'       => 'ASC',
                'capability'  => array('edit_posts'),
            ));

            $latwaitt_pt_supports_cat = is_object_in_taxonomy($latwaitt_current_tab, 'category');
            $latwaitt_pt_supports_tag = is_object_in_taxonomy($latwaitt_current_tab, 'post_tag');

            if ($latwaitt_pt_supports_cat) {
                $terms                      = get_terms(array('taxonomy' => 'category', 'hide_empty' => false, 'orderby' => 'name'));
                $latwaitt_filter_categories = is_wp_error($terms) ? array() : $terms;
            } else {
                $latwaitt_filter_cat            = 0;
                $latwaitt_filters['filter_cat'] = 0;
            }

            if ($latwaitt_pt_supports_tag) {
                $terms                = get_terms(array('taxonomy' => 'post_tag', 'hide_empty' => false, 'orderby' => 'name', 'number' => 200));
                $latwaitt_filter_tags = is_wp_error($terms) ? array() : $terms;
            } else {
                $latwaitt_filter_tag            = 0;
                $latwaitt_filters['filter_tag'] = 0;
            }
        }

        $latwaitt_posts_to_translate = array();
        if (!empty($latwaitt_current_tab)) {
            $latwaitt_posts_to_translate = $this->get_posts_for_translation(
                $latwaitt_target_languages,
                $latwaitt_current_tab,
                $latwaitt_current_page,
                $latwaitt_per_page,
                $latwaitt_search_query,
                $latwaitt_filters
            );
        }

        $latwaitt_current_tab_data = isset($latwaitt_posts_to_translate[$latwaitt_current_tab])
            ? $latwaitt_posts_to_translate[$latwaitt_current_tab]
            : null;

        $latwaitt_queue_data  = LATWAITT()->queue->get_queue_items($latwaitt_queue_paged, 20);
        $latwaitt_queue_items = $latwaitt_queue_data['items'];

        $latwaitt_base_url        = admin_url('admin.php?page=latwaitt-translations');
        $latwaitt_active_languages = LATWAITT_TRP_Service::get_active_languages();

        include LATWAITT_PLUGIN_DIR . 'admin/views/translations.php';
    }

    /* ------------------------------------------------------------------
     * Screen: String translation
     * ------------------------------------------------------------------ */

    /**
     * In-flight string jobs, as [ string_id => [ lang => status ] ].
     *
     * Dictionary and gettext rows are numbered by different tables, so their
     * ids collide; ask for one element_type at a time.
     *
     * @param string $element_type 'trp_string_job' or 'trp_gettext_job'.
     */
    public function get_string_queue_status($element_type = 'trp_string_job') {
        // The dispatch skips the same strings, on the server.
        return LATWAITT_String_Translator::get_active_refs($element_type);
    }

    public function render_string_translations() {
        // The cron reads LATW's earlier translations a slice at a time; it
        // may be idle (LATW Cloud as the engine, nothing queued), so opening
        // a screen that offers "keep LATW translations" moves it on too.
        LATWAITT_String_Registry::backfill_step();

        $latwaitt_target_languages = get_option('latwaitt_target_languages', array());
        $latwaitt_active_languages = LATWAITT_TRP_Service::get_active_languages();
        $latwaitt_freemium         = LATWAITT()->freemium;

        $latwaitt_string_types = LATWAITT_String_Translator::get_string_types();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only filters
        $latwaitt_string_type   = isset($_GET['string_type']) ? sanitize_key(wp_unslash($_GET['string_type'])) : '';
        $latwaitt_domain        = isset($_GET['domain']) ? sanitize_text_field(wp_unslash($_GET['domain'])) : '';
        $latwaitt_source_lang   = '';
        $latwaitt_language      = isset($_GET['language']) ? sanitize_text_field(wp_unslash($_GET['language'])) : '';
        $latwaitt_status_filter = isset($_GET['status_filter']) ? sanitize_text_field(wp_unslash($_GET['status_filter'])) : 'untranslated_any';
        $latwaitt_search        = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $latwaitt_orderby       = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : '';
        $latwaitt_order         = isset($_GET['order']) && strtolower(sanitize_key(wp_unslash($_GET['order']))) === 'asc' ? 'asc' : 'desc';
        $latwaitt_placement     = isset($_GET['placement']) ? sanitize_key(wp_unslash($_GET['placement'])) : '';
        $latwaitt_show_noise    = isset($_GET['show_noise']) && absint(wp_unslash($_GET['show_noise'])) === 1;
        $latwaitt_paged         = max(1, isset($_GET['paged']) ? absint($_GET['paged']) : 1);
        $latwaitt_per_page_raw  = isset($_GET['per_page']) ? intval(wp_unslash($_GET['per_page'])) : 20;
        $latwaitt_per_page      = in_array($latwaitt_per_page_raw, array(20, 50, 100), true) ? $latwaitt_per_page_raw : 20;
        $latwaitt_queue_paged   = max(1, isset($_GET['queue_paged']) ? absint($_GET['queue_paged']) : 1);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (!in_array($latwaitt_string_type, $latwaitt_string_types, true)) {
            $latwaitt_string_type = !empty($latwaitt_string_types) ? $latwaitt_string_types[0] : LATWAITT_String_Translator::TYPE_REGULAR;
        }

        if (!in_array($latwaitt_orderby, array('string', 'domain'), true)) {
            $latwaitt_orderby = '';
        }

        if (!in_array($latwaitt_status_filter, array('untranslated_any', 'translated_all', 'not_translated', 'machine', 'human', ''), true)) {
            $latwaitt_status_filter = 'untranslated_any';
        }

        $latwaitt_is_gettext        = $latwaitt_string_type === LATWAITT_String_Translator::TYPE_GETTEXT;

        // Page strings only: gettext strings are not tied to pages.
        if ($latwaitt_is_gettext || !in_array($latwaitt_placement, array(LATWAITT_String_Translator::PLACEMENT_PAGE, LATWAITT_String_Translator::PLACEMENT_SHARED, LATWAITT_String_Translator::PLACEMENT_IMAGES), true)) {
            $latwaitt_placement = '';
        }
        if ($latwaitt_is_gettext) {
            $latwaitt_show_noise = false;
        }
        $latwaitt_st_active         = LATWAITT_String_Translator::is_st_active();
        $latwaitt_domains           = ($latwaitt_st_active && $latwaitt_is_gettext) ? LATWAITT_String_Translator::get_domains() : array();
        $latwaitt_source_languages  = $latwaitt_st_active ? array(LATWAITT_String_Translator::get_source_language($latwaitt_string_type)) : array();
        $latwaitt_string_langs      = LATWAITT_String_Translator::get_target_languages($latwaitt_string_type, (array) $latwaitt_target_languages);

        if ($latwaitt_language !== '' && !in_array($latwaitt_language, $latwaitt_string_langs, true)) {
            $latwaitt_language = '';
        }

        $latwaitt_strings_data = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => 1,
            'per_page'     => $latwaitt_per_page,
        );

        // Only the rows the self-refresh asks about, when it does: string ids
        // of the kind on screen, as original ids.
        $latwaitt_only_ids = array();
        foreach (self::requested_rows() as $latwaitt_row_id) {
            $latwaitt_parsed = LATWAITT_String_Translator::parse_id($latwaitt_row_id);
            if ($latwaitt_parsed !== null && $latwaitt_parsed[0] === $latwaitt_string_type) {
                $latwaitt_only_ids[] = $latwaitt_parsed[1];
            }
        }

        if ($latwaitt_st_active) {
            $latwaitt_strings_data = LATWAITT_String_Translator::get_strings(array(
                'type'         => $latwaitt_string_type,
                'domain'       => $latwaitt_domain,
                'source_lang'  => $latwaitt_source_lang,
                'language'     => $latwaitt_language,
                'status'       => $latwaitt_status_filter,
                'search'       => $latwaitt_search,
                'placement'    => $latwaitt_placement,
                'show_noise'   => $latwaitt_show_noise,
                'target_langs' => $latwaitt_target_languages,
                'ids'          => $latwaitt_only_ids,
                'orderby'      => $latwaitt_orderby,
                'order'        => $latwaitt_order,
                'page'         => $latwaitt_paged,
                'per_page'     => $latwaitt_per_page,
            ));
        }

        $latwaitt_queue_data           = LATWAITT()->queue->get_queue_items($latwaitt_queue_paged, 20);
        $latwaitt_queue_items          = $latwaitt_queue_data['items'];
        $latwaitt_string_queue_status  = $this->get_string_queue_status($latwaitt_is_gettext ? 'trp_gettext_job' : 'trp_string_job');

        $latwaitt_base_url       = admin_url('admin.php?page=latwaitt-string-translations');
        $latwaitt_queue_base_url = add_query_arg(array(
            'string_type'   => $latwaitt_string_type,
            'domain'        => $latwaitt_domain,
            'language'      => $latwaitt_language,
            'status_filter' => $latwaitt_status_filter,
            's'             => $latwaitt_search,
            'placement'     => $latwaitt_placement,
            'show_noise'    => $latwaitt_show_noise ? '1' : '',
            'orderby'       => $latwaitt_orderby,
            'order'         => $latwaitt_orderby !== '' ? $latwaitt_order : '',
            'paged'         => $latwaitt_paged,
        ), $latwaitt_base_url);

        include LATWAITT_PLUGIN_DIR . 'admin/views/string-translations.php';
    }

    /**
     * The rows a screen's self-refresh asks about (admin.js,
     * latwaittFetchScreen): the ids in ?latwaitt_rows, comma-separated, as
     * the rows carry them ('r12' on String Translation, a number elsewhere).
     *
     * Asked for when a row being translated has dropped out of a filtered
     * list, so its new state can still be shown without a reload. Display
     * only, like the screens' other filters; at most 200 ids.
     *
     * @return string[]
     */
    private static function requested_rows() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only filter
        if (!isset($_GET['latwaitt_rows']) || !is_scalar($_GET['latwaitt_rows'])) {
            return array();
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only filter
        $raw = sanitize_text_field(wp_unslash($_GET['latwaitt_rows']));
        $ids = array();

        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            if (preg_match('/^[a-z]?[0-9]+$/', $token)) {
                $ids[$token] = true;
            }
        }

        return array_slice(array_keys($ids), 0, 200);
    }

    /**
     * requested_rows() as positive integers (terms, attachments).
     *
     * @return int[]
     */
    private static function requested_row_numbers() {
        return array_values(array_filter(array_map('absint', self::requested_rows())));
    }

    /* ------------------------------------------------------------------
     * Taxonomy Translation screen
     * ------------------------------------------------------------------ */

    /**
     * Query, filter, order and paginate terms for the Taxonomy Translation screen.
     *
     * @param string   $taxonomy
     * @param string[] $target_languages
     * @param array    $active_languages
     * @param string   $status_filter    '', 'untranslated_any', or 'translated_all'.
     * @param string   $search
     * @param int      $page
     * @param int      $per_page
     * @param bool     $is_hierarchical
     * @param int[]    $only_ids         Only these terms; empty for all.
     * @return array{items:array,total:int,total_pages:int,current_page:int,per_page:int}
     */
    public function get_taxonomy_terms_page($taxonomy, array $target_languages, array $active_languages, $status_filter = '', $search = '', $page = 1, $per_page = 20, $is_hierarchical = false, array $only_ids = array()) {
        $page     = max(1, (int) $page);
        $per_page = max(1, (int) $per_page);

        $empty = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => $page,
            'per_page'     => $per_page,
        );

        if ($taxonomy === '' || !taxonomy_exists($taxonomy)) {
            return $empty;
        }

        $query_args = array(
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        );
        if ($search !== '') {
            $query_args['search'] = $search;
        }
        if (!empty($only_ids)) {
            $query_args['include'] = array_map('absint', $only_ids);
        }

        $raw_terms = get_terms($query_args);
        if (is_wp_error($raw_terms) || empty($raw_terms)) {
            return $empty;
        }

        $ordered = LATWAITT_Term_Strings::order_terms_hierarchically($raw_terms, $is_hierarchical);

        // When filtering by translation status, evaluate statuses across all
        // matching terms first so pagination totals are accurate. Otherwise
        // compute statuses only for the visible slice.
        if ($status_filter !== '' && !empty($target_languages)) {
            $all_terms = wp_list_pluck($ordered, 'term');
            $statuses  = LATWAITT_Term_Strings::get_terms_language_statuses($all_terms, $target_languages);

            $ordered = array_values(array_filter($ordered, function ($entry) use ($statuses, $target_languages, $status_filter) {
                $tid = (int) $entry['term']->term_id;
                $all_done = true;
                $any_missing = false;

                foreach ($target_languages as $lang) {
                    $st = isset($statuses[$tid][$lang]['state']) ? $statuses[$tid][$lang]['state'] : 'unseen';
                    if ($st !== 'translated') {
                        $all_done    = false;
                        $any_missing = true;
                    }
                }

                if ($status_filter === 'translated_all') {
                    return $all_done;
                }
                if ($status_filter === 'untranslated_any') {
                    return $any_missing;
                }
                return true;
            }));
        } else {
            $statuses = null;
        }

        $total       = count($ordered);
        $total_pages = $total > 0 ? (int) ceil($total / $per_page) : 0;
        $page        = $total_pages > 0 ? min($page, $total_pages) : 1;
        $slice       = array_slice($ordered, ($page - 1) * $per_page, $per_page);

        if (empty($slice)) {
            return array(
                'items'        => array(),
                'total'        => $total,
                'total_pages'  => $total_pages,
                'current_page' => $page,
                'per_page'     => $per_page,
            );
        }

        $slice_terms = wp_list_pluck($slice, 'term');
        if ($statuses === null && !empty($target_languages)) {
            $statuses = LATWAITT_Term_Strings::get_terms_language_statuses($slice_terms, $target_languages);
        }

        $term_ids    = array_map(function ($t) { return (int) $t->term_id; }, $slice_terms);
        $active_jobs = LATWAITT()->queue->get_active_jobs_for('trp_term_job', $term_ids);

        $items = array();
        foreach ($slice as $entry) {
            $term  = $entry['term'];
            $tid   = (int) $term->term_id;
            $langs = array();

            foreach ($target_languages as $lang) {
                $st_info      = isset($statuses[$tid][$lang]) ? $statuses[$tid][$lang] : array('state' => 'unseen', 'untranslated' => 0);
                $queue_status = isset($active_jobs[$tid][$lang]) ? (string) $active_jobs[$tid][$lang] : '';
                $label        = isset($active_languages[$lang]['display_name']) ? (string) $active_languages[$lang]['display_name'] : $lang;

                $langs[] = array(
                    'code'         => $lang,
                    'label'        => $label,
                    'state'        => $st_info['state'],
                    'queue_status' => $queue_status,
                    'untranslated' => (int) $st_info['untranslated'],
                );
            }

            $items[] = array(
                'term'         => $term,
                'depth'        => $entry['depth'],
                'ancestor_ids' => $entry['ancestor_ids'],
                'has_children' => $entry['has_children'],
                'langs'        => $langs,
            );
        }

        return array(
            'items'        => $items,
            'total'        => $total,
            'total_pages'  => $total_pages,
            'current_page' => $page,
            'per_page'     => $per_page,
        );
    }

    /**
     * Matching term IDs for "Select all N terms that match the filters".
     *
     * @param string   $taxonomy
     * @param string[] $target_languages
     * @param string   $status_filter
     * @param string   $search
     * @param int      $limit
     * @return array{ids:int[],total:int,capped:bool}
     */
    public function get_matching_term_ids($taxonomy, array $target_languages, $status_filter = '', $search = '', $limit = 1000) {
        $taxonomies = LATWAITT_Term_Strings::get_translatable_taxonomies();
        if (!isset($taxonomies[$taxonomy])) {
            return array('ids' => array(), 'total' => 0, 'capped' => false);
        }

        $query_args = array(
            'taxonomy'   => $taxonomy,
            'hide_empty' => false,
            'orderby'    => 'name',
            'order'      => 'ASC',
        );
        if ($search !== '') {
            $query_args['search'] = $search;
        }

        $raw_terms = get_terms($query_args);
        if (is_wp_error($raw_terms) || empty($raw_terms)) {
            return array('ids' => array(), 'total' => 0, 'capped' => false);
        }

        $ordered = LATWAITT_Term_Strings::order_terms_hierarchically($raw_terms, !empty($taxonomies[$taxonomy]['hierarchical']));
        $terms   = wp_list_pluck($ordered, 'term');

        if ($status_filter !== '' && !empty($target_languages)) {
            $statuses = LATWAITT_Term_Strings::get_terms_language_statuses($terms, $target_languages);
            $terms    = array_values(array_filter($terms, function ($term) use ($statuses, $target_languages, $status_filter) {
                $tid         = (int) $term->term_id;
                $all_done    = true;
                $any_missing = false;
                foreach ($target_languages as $lang) {
                    $st = isset($statuses[$tid][$lang]['state']) ? $statuses[$tid][$lang]['state'] : 'unseen';
                    if ($st !== 'translated') {
                        $all_done    = false;
                        $any_missing = true;
                    }
                }
                if ($status_filter === 'translated_all') {
                    return $all_done;
                }
                if ($status_filter === 'untranslated_any') {
                    return $any_missing;
                }
                return true;
            }));
        }

        $ids   = array_map(function ($t) { return (int) $t->term_id; }, $terms);
        $total = count($ids);
        $limit = max(1, (int) $limit);

        return array(
            'ids'    => array_slice($ids, 0, $limit),
            'total'  => $total,
            'capped' => $total > $limit,
        );
    }

    public function render_taxonomy_translation() {
        // Advance history backfill when the screen offering "keep LATW" opens.
        LATWAITT_String_Registry::backfill_step();

        $latwaitt_trp_active       = LATWAITT_TRP_Service::is_trp_active();
        $latwaitt_target_languages = get_option('latwaitt_target_languages', array());
        $latwaitt_active_languages = LATWAITT_TRP_Service::get_active_languages();
        $latwaitt_taxonomies       = LATWAITT_Term_Strings::get_translatable_taxonomies();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only filters
        $latwaitt_current_tax   = isset($_GET['taxonomy']) ? sanitize_key(wp_unslash($_GET['taxonomy'])) : '';
        $latwaitt_status_filter = isset($_GET['status_filter']) ? sanitize_key(wp_unslash($_GET['status_filter'])) : '';
        $latwaitt_search        = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $latwaitt_paged         = max(1, isset($_GET['paged']) ? absint($_GET['paged']) : 1);
        $latwaitt_per_page_raw  = isset($_GET['per_page']) ? intval(wp_unslash($_GET['per_page'])) : 20;
        $latwaitt_per_page      = in_array($latwaitt_per_page_raw, array(20, 50, 100, 200), true) ? $latwaitt_per_page_raw : 20;
        $latwaitt_queue_paged   = max(1, isset($_GET['queue_paged']) ? absint($_GET['queue_paged']) : 1);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (!isset($latwaitt_taxonomies[$latwaitt_current_tax])) {
            $latwaitt_current_tax = LATWAITT_Term_Strings::default_taxonomy($latwaitt_taxonomies);
        }

        if (!in_array($latwaitt_status_filter, array('', 'untranslated_any', 'translated_all'), true)) {
            $latwaitt_status_filter = '';
        }

        $latwaitt_current_tax_info = isset($latwaitt_taxonomies[$latwaitt_current_tax]) ? $latwaitt_taxonomies[$latwaitt_current_tax] : array();

        $latwaitt_terms_data = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => 1,
            'per_page'     => $latwaitt_per_page,
        );

        if ($latwaitt_trp_active && !empty($latwaitt_target_languages) && $latwaitt_current_tax !== '') {
            $latwaitt_terms_data = $this->get_taxonomy_terms_page(
                $latwaitt_current_tax,
                (array) $latwaitt_target_languages,
                $latwaitt_active_languages,
                $latwaitt_status_filter,
                $latwaitt_search,
                $latwaitt_paged,
                $latwaitt_per_page,
                !empty($latwaitt_current_tax_info['hierarchical']),
                self::requested_row_numbers()
            );
            $latwaitt_paged = (int) $latwaitt_terms_data['current_page'];
        }

        $latwaitt_queue_data     = LATWAITT()->queue->get_queue_items($latwaitt_queue_paged, 20);
        $latwaitt_queue_items    = $latwaitt_queue_data['items'];
        $latwaitt_base_url       = admin_url('admin.php?page=latwaitt-taxonomy-translation');
        $latwaitt_queue_base_url = add_query_arg(array(
            'taxonomy'      => $latwaitt_current_tax,
            'status_filter' => $latwaitt_status_filter,
            's'             => $latwaitt_search,
            'per_page'      => $latwaitt_per_page,
            'paged'         => $latwaitt_paged,
        ), $latwaitt_base_url);

        include LATWAITT_PLUGIN_DIR . 'admin/views/taxonomy-translation.php';
    }

    /* ------------------------------------------------------------------
     * Media screen
     * ------------------------------------------------------------------ */

    public function render_media_translation() {
        // Advance history backfill when the screen offering "keep LATW" opens.
        LATWAITT_String_Registry::backfill_step();

        $latwaitt_trp_active       = LATWAITT_TRP_Service::is_trp_active();
        $latwaitt_active_languages = LATWAITT_TRP_Service::get_active_languages();
        $latwaitt_target_languages = $latwaitt_trp_active && LATWAITT_Media_Translation::is_available() ? LATWAITT_Media_Translation::target_languages() : array();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only filters
        $latwaitt_args = LATWAITT_Media_Translation::normalize_args(array(
            'used'     => isset($_GET['used']) ? wp_unslash($_GET['used']) : '',
            'status'   => isset($_GET['status_filter']) ? wp_unslash($_GET['status_filter']) : '',
            'language' => isset($_GET['language']) ? wp_unslash($_GET['language']) : '',
            's'        => isset($_GET['s']) ? wp_unslash($_GET['s']) : '',
            'sort'     => isset($_GET['sort']) ? wp_unslash($_GET['sort']) : 'newest',
            'paged'    => isset($_GET['paged']) ? absint($_GET['paged']) : 1,
            'per_page' => isset($_GET['per_page']) ? intval(wp_unslash($_GET['per_page'])) : 20,
            'ids'      => self::requested_row_numbers(),
        ), $latwaitt_target_languages);
        $latwaitt_queue_paged = max(1, isset($_GET['queue_paged']) ? absint($_GET['queue_paged']) : 1);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $latwaitt_media_data = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => 1,
            'per_page'     => $latwaitt_args['per_page'],
        );

        if (!empty($latwaitt_target_languages)) {
            $latwaitt_media_data = LATWAITT_Media_Translation::get_page($latwaitt_args, $latwaitt_target_languages, $latwaitt_active_languages);
            $latwaitt_args['paged'] = (int) $latwaitt_media_data['current_page'];
        }

        $latwaitt_queue_data     = LATWAITT()->queue->get_queue_items($latwaitt_queue_paged, 20);
        $latwaitt_queue_items    = $latwaitt_queue_data['items'];
        $latwaitt_base_url       = admin_url('admin.php?page=latwaitt-media-translation');
        $latwaitt_queue_base_url = add_query_arg(array(
            'used'          => $latwaitt_args['used'],
            'status_filter' => $latwaitt_args['status'],
            'language'      => $latwaitt_args['language'],
            's'             => $latwaitt_args['s'],
            'sort'          => $latwaitt_args['sort'],
            'per_page'      => $latwaitt_args['per_page'],
            'paged'         => $latwaitt_args['paged'],
        ), $latwaitt_base_url);

        include LATWAITT_PLUGIN_DIR . 'admin/views/media-translation.php';
    }

    /* ------------------------------------------------------------------
     * Remaining screens
     * ------------------------------------------------------------------ */

    public function render_dashboard() {
        $latwaitt_stats        = LATWAITT_Database::get_stats(30);
        $latwaitt_queue_status = LATWAITT()->queue->get_queue_status();
        $latwaitt_monthly_cost = LATWAITT_Database::get_monthly_costs();
        $latwaitt_cron_health  = LATWAITT_Response_Checker::get_cron_health();

        include LATWAITT_PLUGIN_DIR . 'admin/views/dashboard.php';
    }

    public function render_settings() {
        LATWAITT()->settings->render();
    }

    /**
     * Old Logs screen: send it to the Logs tab of Settings.
     */
    public function redirect_logs() {
        wp_safe_redirect(admin_url('admin.php?page=latwaitt-settings&tab=logs'));
        exit;
    }

    /**
     * Logs tab of Settings — no form, only the end of the log file.
     */
    public static function render_logs_tab() {
        $latwaitt_logger = LATWAITT()->logger;
        $latwaitt_logs   = $latwaitt_logger->get_recent_logs(200);

        include LATWAITT_PLUGIN_DIR . 'admin/views/logs.php';
    }

    public function render_history() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only page
        $latwaitt_current_page = isset($_GET['paged']) ? absint($_GET['paged']) : 1;
        $latwaitt_history      = LATWAITT_Database::get_history($latwaitt_current_page, 20);

        include LATWAITT_PLUGIN_DIR . 'admin/views/history.php';
    }
}
