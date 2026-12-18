<?php
/**
 * Plugin Name: LATW AI Translation for TranslatePress – Automatic Translation with OpenAI & Gemini
 * Plugin URI: https://latw.ai/
 * Description: AI translation for TranslatePress — OpenAI, Gemini, Google Translate and MyMemory for your site's strings, as a TranslatePress engine and as a batch queue.
 * Version: 1.4.3
 * Author: Szymon Zawadzki
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: latw-ai-translation-for-translatepress
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('LATWAITT_VERSION', '1.4.3');
define('LATWAITT_PLUGIN_FILE', __FILE__);
define('LATWAITT_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('LATWAITT_PLUGIN_URL', plugin_dir_url(__FILE__));
define('LATWAITT_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('LATWAITT_MIN_PHP_VERSION', '7.4');
define('LATWAITT_MIN_WP_VERSION', '6.2');
define('LATWAITT_MIN_TRP_VERSION', '3.0');

if (file_exists(LATWAITT_PLUGIN_DIR . 'vendor/autoload.php')) {
    require_once LATWAITT_PLUGIN_DIR . 'vendor/autoload.php';
}

/*
 * TranslatePress engine registration — at file scope on purpose.
 *
 * TranslatePress resolves its active machine-translation engine on
 * plugins_loaded @2, long before this plugin's own bootstrap on @10, so these
 * have to be in place when the file loads. The callbacks reference no
 * TranslatePress class at load time; the engine class, which extends
 * TRP_Machine_Translator, is required inside latwaitt_register_engine_class().
 */
require_once LATWAITT_PLUGIN_DIR . 'includes/trp-engine-hooks.php';

add_filter('trp_automatic_translation_engines_classes', 'latwaitt_register_engine_class');
add_filter('trp_machine_translation_engines', 'latwaitt_register_engine_option');
add_action('trp_machine_translation_extra_settings_middle', 'latwaitt_render_engine_settings');
add_filter('trp_machine_translation_sanitize_settings', 'latwaitt_sanitize_engine_settings', 10, 2);

/**
 * Main plugin class.
 */
final class LATW_AI_Translation_For_TranslatePress {

    /**
     * @var self|null
     */
    private static $instance = null;

    /** @var LATWAITT_Admin */
    public $admin;
    /** @var LATWAITT_Settings */
    public $settings;
    /** @var LATWAITT_LLM_API */
    public $llm;
    /** @var LATWAITT_Queue */
    public $queue;
    /** @var LATWAITT_Logger */
    public $logger;
    /** @var LATWAITT_Security */
    public $security;
    /** @var LATWAITT_Response_Checker */
    public $response_checker;
    /** @var LATWAITT_Freemium */
    public $freemium;
    /** @var LATWAITT_Review_Notice */
    public $review_notice;
    /** @var LATWAITT_TRP_Editor */
    public $trp_editor;
    /** @var LATWAITT_Cloud */
    public $cloud;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->check_requirements();
        $this->init_hooks();
    }

    /**
     * Surface anything the plugin needs but the site is missing. Notices only —
     * the plugin still loads so its settings screens remain reachable.
     */
    private function check_requirements() {
        if (version_compare(PHP_VERSION, LATWAITT_MIN_PHP_VERSION, '<')) {
            add_action('admin_notices', array($this, 'php_version_notice'));
            return false;
        }

        if (version_compare(get_bloginfo('version'), LATWAITT_MIN_WP_VERSION, '<')) {
            add_action('admin_notices', array($this, 'wp_version_notice'));
            return false;
        }

        // TranslatePress defines TRP_PLUGIN_VERSION while booting on
        // plugins_loaded @1, so defer the check until after that.
        add_action('plugins_loaded', array($this, 'check_translatepress'), 20);

        return true;
    }

    /**
     * Whether TranslatePress is loaded. A soft dependency: without it the
     * plugin still loads, shows a notice and keeps its screens reachable.
     *
     * @return bool
     */
    public static function is_translatepress_active() {
        return defined('TRP_PLUGIN_VERSION') && class_exists('TRP_Translate_Press');
    }

    /**
     * Warn when TranslatePress is missing, too old, or has no second language.
     */
    public function check_translatepress() {
        if (!self::is_translatepress_active()) {
            add_action('admin_notices', array($this, 'translatepress_missing_notice'));
            return;
        }

        if (version_compare(TRP_PLUGIN_VERSION, LATWAITT_MIN_TRP_VERSION, '<')) {
            add_action('admin_notices', array($this, 'translatepress_version_notice'));
            return;
        }

        if (count(self::get_trp_translation_languages()) < 2) {
            add_action('admin_notices', array($this, 'translatepress_languages_notice'));
        }
    }

    /**
     * TranslatePress's configured languages, default language first, as WP
     * locales. Read from the option so it works before TranslatePress boots.
     *
     * @return string[]
     */
    private static function get_trp_translation_languages() {
        $settings = get_option('trp_settings');
        if (!is_array($settings) || empty($settings['translation-languages'])) {
            return array();
        }
        return array_values(array_filter((array) $settings['translation-languages'], 'is_string'));
    }

    private function init_hooks() {
        register_activation_hook(LATWAITT_PLUGIN_FILE, array($this, 'activate'));
        register_deactivation_hook(LATWAITT_PLUGIN_FILE, array($this, 'deactivate'));

        add_action('plugins_loaded', array($this, 'init'), 10);
        add_action('init', array($this, 'load_modules'), 20);
        add_action('init', array($this, 'maybe_upgrade_db'), 30);
        // Moves a saved retired model onto its successor.
        add_action('init', array($this, 'maybe_migrate_models'), 31);

        // Deliberately a method on this class, not on LATWAITT_Response_Checker.
        // This filter is registered at file scope, while the checker's class file
        // is not required until plugins_loaded @10. Anything calling
        // wp_get_schedules() in that window would hit a callback whose class does
        // not exist yet; the call returns null, null replaces the schedules array,
        // and every wp_schedule_event() after that fails with invalid_schedule —
        // leaving the queue permanently unprocessed.
        add_filter('cron_schedules', array($this, 'add_cron_schedules'));
    }

    public function init() {
        do_action('latwaitt_before_init');

        $this->load_dependencies();

        do_action('latwaitt_after_init');
    }

    private function load_dependencies() {
        $includes = array(
            // Utilities
            'class-latwaitt-database',
            'class-latwaitt-string-registry',
            'class-latwaitt-logger',
            'class-latwaitt-security',
            'class-latwaitt-cost-estimator',
            // Core
            'class-latwaitt-llm-provider',
            'class-latwaitt-llm-api',
            'class-latwaitt-llm-gemini',
            'class-latwaitt-mt-provider',
            'class-latwaitt-mt-google',
            'class-latwaitt-mt-mymemory',
            'class-latwaitt-llm-factory',
            'class-latwaitt-trp-service',
            'class-latwaitt-string-filter',
            'class-latwaitt-image-strings',
            'class-latwaitt-short-description-strings',
            'class-latwaitt-excerpt-strings',
            'class-latwaitt-seo-strings',
            'class-latwaitt-term-strings',
            'class-latwaitt-slug-strings',
            'class-latwaitt-string-translator',
            'class-latwaitt-media-translation',
            'class-latwaitt-trp-editor',
            'class-latwaitt-queue',
            'class-latwaitt-request-queue',
            'class-latwaitt-response-checker',
            // Tier
            'class-latwaitt-freemium',
            'class-latwaitt-review-notice',
            // AJAX
            'class-latwaitt-ajax-handler',
            // LATW Cloud — an engine, and the REST API it reads and writes
            // through. Inert until the site is connected.
            'cloud/class-latwaitt-cloud',
            'cloud/class-latwaitt-cloud-signer',
            'cloud/class-latwaitt-cloud-connection',
            'cloud/class-latwaitt-cloud-client',
            'cloud/class-latwaitt-cloud-engine',
            'cloud/class-latwaitt-cloud-outbox',
            'cloud/class-latwaitt-cloud-words',
            'cloud/class-latwaitt-cloud-strings',
            'cloud/class-latwaitt-cloud-trp',
            'cloud/class-latwaitt-cloud-rest',
        );

        foreach ($includes as $file) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/' . $file . '.php';
        }

        // Loaded on every request, not only in wp-admin: it holds the model
        // catalogue (get_models()), which the engines consult when they run —
        // on the cron, and on the front end when TranslatePress calls our
        // engine while a page renders. Only its constructor is admin-only.
        require_once LATWAITT_PLUGIN_DIR . 'admin/class-latwaitt-settings.php';

        if (is_admin()) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/cloud/class-latwaitt-cloud-admin.php';
            require_once LATWAITT_PLUGIN_DIR . 'admin/class-latwaitt-admin.php';
        }
    }

    public function load_modules() {
        // Logger first — everything else logs through it.
        $this->logger   = new LATWAITT_Logger();
        $this->security = new LATWAITT_Security();

        $this->llm              = LATWAITT_LLM_Factory::create();
        $this->queue            = new LATWAITT_Queue();
        $this->response_checker = new LATWAITT_Response_Checker();
        // TranslatePress's editors: the Translate with AI button and the
        // String Translation bulk action. Its hooks are TranslatePress's, so
        // it registers harmlessly when TranslatePress is not there.
        $this->trp_editor = new LATWAITT_TRP_Editor();
        $this->freemium   = new LATWAITT_Freemium();

        if (is_admin()) {
            $this->settings = new LATWAITT_Settings();
            $this->admin    = new LATWAITT_Admin();
        }

        $this->review_notice = new LATWAITT_Review_Notice();

        $this->cloud = new LATWAITT_Cloud();

        LATWAITT_SEO_Strings::init_hooks();
        LATWAITT_Term_Strings::init_hooks();

        new LATWAITT_AJAX_Handler();

        do_action('latwaitt_modules_loaded');
    }

    public function activate() {
        if (!class_exists('LATWAITT_Database')) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-database.php';
        }
        if (!class_exists('LATWAITT_String_Registry')) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-string-registry.php';
        }

        LATWAITT_Database::create_tables();

        // Start the review-notice milestone clock. Existing installs pick this
        // up lazily on their first admin request, so nobody lands straight in
        // the day-65 "last time I ask" notice.
        if (!class_exists('LATWAITT_Review_Notice')) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-review-notice.php';
        }
        LATWAITT_Review_Notice::install();

        // set_default_options() seeds the model option from the OpenAI
        // engine's own default. Activation runs in a request where
        // plugins_loaded has already fired, so load_dependencies() never ran
        // and nothing here may assume a loaded class. LATWAITT_LLM_API
        // extends LATWAITT_LLM_Provider, so the parent is required first.
        if (!class_exists('LATWAITT_LLM_API')) {
            require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-llm-provider.php';
            require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-llm-api.php';
        }

        $this->set_default_options();

        flush_rewrite_rules();

        do_action('latwaitt_activated');
    }

    /**
     * Deactivation is deliberately non-destructive: tables, options and logs
     * survive a deactivate/reactivate cycle. Everything is removed in
     * uninstall.php when the plugin is deleted.
     */
    public function deactivate() {
        wp_clear_scheduled_hook('latwaitt_daily_maintenance');
        wp_clear_scheduled_hook('latwaitt_check_response_statuses');
        wp_clear_scheduled_hook('latwaitt_prepare_requested');
        // Look at the queue afresh on reactivation, so work left behind is not skipped.
        delete_option('latwaitt_cron_idle');

        flush_rewrite_rules();

        do_action('latwaitt_deactivated');
    }

    /**
     * Seed options on first activation. Target languages default to every
     * TranslatePress language except the default one (WP locales).
     */
    private function set_default_options() {
        $trp_settings     = get_option('trp_settings');
        $default_language = is_array($trp_settings) && isset($trp_settings['default-language'])
            ? (string) $trp_settings['default-language']
            : '';

        $default_target_languages = array_values(array_diff(
            self::get_trp_translation_languages(),
            array($default_language)
        ));

        $defaults = array(
            'latwaitt_openai_api_key'          => '',
            'latwaitt_openai_model'            => LATWAITT_LLM_API::DEFAULT_MODEL,
            'latwaitt_reasoning_effort'        => 'low',
            'latwaitt_target_languages'        => $default_target_languages,
            'latwaitt_engine_model'            => '',
            'latwaitt_editor_button_enabled'   => 'yes',
            'latwaitt_debug_mode'              => 'no',
        );

        foreach ($defaults as $key => $value) {
            if (get_option($key) === false) {
                add_option($key, $value);
            }
        }
    }

    /**
     * Register the one-minute schedule the response checker runs on.
     *
     * @param array $schedules
     * @return array
     */
    public function add_cron_schedules($schedules) {
        if (!is_array($schedules)) {
            $schedules = array();
        }

        $schedules['every_minute'] = array(
            'interval' => 60,
            'display'  => __('Every Minute', 'latw-ai-translation-for-translatepress'),
        );

        return $schedules;
    }

    public function maybe_migrate_models() {
        if (class_exists('LATWAITT_Settings')) {
            LATWAITT_Settings::migrate_stored_models();
        }
    }

    public function maybe_upgrade_db() {
        if (class_exists('LATWAITT_Database')) {
            LATWAITT_Database::maybe_upgrade();
        }
    }

    /* ------------------------------------------------------------------
     * Admin notices
     * ------------------------------------------------------------------ */

    public function php_version_notice() {
        $message = sprintf(
            /* translators: 1: Required PHP version, 2: Current PHP version */
            __('LATW AI Translation for TranslatePress requires PHP version %1$s or higher. You are running version %2$s.', 'latw-ai-translation-for-translatepress'),
            LATWAITT_MIN_PHP_VERSION,
            PHP_VERSION
        );
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    }

    public function wp_version_notice() {
        $message = sprintf(
            /* translators: 1: Required WordPress version, 2: Current WordPress version */
            __('LATW AI Translation for TranslatePress requires WordPress version %1$s or higher. You are running version %2$s.', 'latw-ai-translation-for-translatepress'),
            LATWAITT_MIN_WP_VERSION,
            get_bloginfo('version')
        );
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    }

    public function translatepress_missing_notice() {
        $message = __('LATW AI Translation for TranslatePress requires the TranslatePress plugin to be installed and activated.', 'latw-ai-translation-for-translatepress');
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    }

    public function translatepress_version_notice() {
        $message = sprintf(
            /* translators: 1: Required TranslatePress version, 2: Current TranslatePress version */
            __('LATW AI Translation for TranslatePress requires TranslatePress %1$s or higher. You are running version %2$s.', 'latw-ai-translation-for-translatepress'),
            LATWAITT_MIN_TRP_VERSION,
            TRP_PLUGIN_VERSION
        );
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
    }

    public function translatepress_languages_notice() {
        $message = __('LATW AI Translation for TranslatePress needs at least two languages set up in TranslatePress before it can translate anything.', 'latw-ai-translation-for-translatepress');
        printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html($message));
    }
}

/**
 * Plugin instance accessor.
 *
 * @return LATW_AI_Translation_For_TranslatePress
 */
function LATWAITT() {
    return LATW_AI_Translation_For_TranslatePress::instance();
}

LATWAITT();
