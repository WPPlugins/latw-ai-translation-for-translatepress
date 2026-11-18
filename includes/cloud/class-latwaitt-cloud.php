<?php
/**
 * LATW Cloud — one of the engines (Settings → General → Engine), and this plugin
 * as one site ("connector") of the site owner's LATW Cloud account.
 *
 * Optional: nothing here runs until an administrator connects the site. While
 * it is connected LATW Cloud is the engine (LATWAITT_LLM_Factory::get_active_provider()),
 * whatever was selected before: every translation started on this site goes
 * through LATW Cloud (LATWAITT_Cloud_Outbox), and LATW Cloud can also start
 * translations of its own. The contract with the panel is
 * docs/PLUGIN_CONTRACT.md in the panel repository; every plugin is its own site
 * with its own secret and its own REST routes under /wp-json/latw/v1/cloud/<plugin>/.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud {

    /** Contract version this plugin speaks (X-LATW-Contract). */
    const CONTRACT_VERSION = 1;

    /** This plugin in LATW Cloud (the panel's PluginType). */
    const PLUGIN = 'latw-ai-translation-for-translatepress';

    /** Engine id (latwaitt_llm_provider), also stamped on the queue rows LATW Cloud translates. */
    const PROVIDER = 'latw-cloud';

    const REST_NAMESPACE = 'latw/v1';

    /** This plugin's routes under the namespace — the shared /cloud/ prefix is what a firewall allows. */
    const REST_ROUTE = '/cloud/latw-ai-translation-for-translatepress';

    const DEFAULT_PANEL_URL = 'https://app.latw.ai';

    /** LATW Cloud's answers meaning it no longer knows this site's key (contract §2). */
    const DISCONNECTED_CODES = array('unknown_key', 'site_disconnected');

    /** @var LATWAITT_Cloud_Client */
    public $client;

    public function __construct() {
        $this->client = new LATWAITT_Cloud_Client();

        $rest = new LATWAITT_Cloud_REST(new LATWAITT_Cloud_TRP());
        add_action('rest_api_init', array($rest, 'register_routes'));

        if (is_admin()) {
            new LATWAITT_Cloud_Admin($this->client);
        }

        add_filter('option_latwaitt_target_languages', array(__CLASS__, 'target_languages'));
        add_filter('default_option_latwaitt_target_languages', array(__CLASS__, 'target_languages'));

        foreach (self::settings() as $key => $setting) {
            $from_cloud = function ($value) use ($key) {
                return self::setting_value($key, $value);
            };
            add_filter('option_' . $setting['option'], $from_cloud);
            add_filter('default_option_' . $setting['option'], $from_cloud);
        }
    }

    /**
     * This plugin's settings that LATW Cloud owns while the site is connected
     * — set there per site, sent here (/settings, and with the token and the
     * summary) and locked on this site, whose own values come back after
     * disconnecting. Only the ones that change how this plugin works: the
     * model, the prompt or the glossary are applied by LATW Cloud itself.
     *
     * The core has none of its own; the Pro add-on adds Outdated
     * Translations (`outdated_mode`).
     *
     * @return array<string,array{option:string, values:string[]}> Key in LATW Cloud => local option and the values it takes.
     */
    public static function settings() {
        /**
         * Settings of an extension that LATW Cloud owns while connected. LATW
         * Cloud has to offer the same key for this plugin (plugin-settings.ts
         * in the panel).
         *
         * @param array<string,array{option:string, values:string[]}> $settings
         */
        $settings = apply_filters('latwaitt_cloud_settings', array());

        return is_array($settings) ? $settings : array();
    }

    /**
     * The value of a setting LATW Cloud owns: LATW Cloud's while connected (if
     * it sent an allowed one), the site's own otherwise.
     *
     * @param string $key
     * @param mixed  $value The site's own.
     * @return mixed
     */
    public static function setting_value($key, $value) {
        $cloud    = LATWAITT_Cloud_Connection::settings();
        $settings = self::settings();
        if ($cloud === null || !isset($cloud[$key], $settings[$key]) || !in_array($cloud[$key], (array) $settings[$key]['values'], true)) {
            return $value;
        }

        return $cloud[$key];
    }

    /**
     * Keep the settings LATW Cloud sent. Kept as sent — a key this site does
     * not know yet (the Pro add-on not installed) applies once it does, and
     * setting_value() checks the value on every read.
     *
     * @param mixed $settings
     * @return array<string,string>|null What was kept, or null when nothing usable was sent.
     */
    public static function store_settings($settings) {
        if (!is_array($settings)) {
            return null;
        }
        $kept = array();
        foreach ($settings as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $kept[sanitize_key($key)] = sanitize_text_field($value);
            }
        }
        LATWAITT_Cloud_Connection::save_settings($kept);

        return $kept;
    }

    /**
     * This site's own values of the settings LATW Cloud will own, sent when
     * connecting: a new site in LATW Cloud starts from them.
     *
     * @return array<string,string>
     */
    public static function local_settings() {
        $values = array();
        foreach (self::settings() as $key => $setting) {
            $value = get_option($setting['option'], null);
            if (is_string($value) && in_array($value, (array) $setting['values'], true)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * Keep what LATW Cloud sent for this site (/settings, the token, the
     * summary): its target languages and this plugin's settings.
     *
     * @param array $body
     * @return array|null What was kept, or null when nothing usable was sent.
     */
    public static function store_from_cloud(array $body) {
        $kept = array();
        if (isset($body['target_locales'])) {
            $locales = self::store_target_locales($body['target_locales']);
            if ($locales !== null) {
                $kept['target_locales'] = $locales;
            }
        }
        if (isset($body['settings'])) {
            $settings = self::store_settings($body['settings']);
            if ($settings !== null) {
                $kept['settings'] = (object) $settings;
            }
        }

        return empty($kept) ? null : $kept;
    }

    /**
     * A connected site's target languages are set in LATW Cloud: every read of
     * `latwaitt_target_languages` — the screens, the AJAX handlers, the Pro
     * add-on — gets LATW Cloud's list, and the site's own list is kept for
     * after disconnecting.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function target_languages($value) {
        $cloud = LATWAITT_Cloud_Connection::target_locales();

        return $cloud === null ? $value : $cloud;
    }

    /**
     * Keep the target languages LATW Cloud sent (/settings, or with the
     * connection and the summary), limited to the languages of TranslatePress.
     *
     * @param mixed $locales
     * @return string[]|null What was kept, or null when nothing usable was sent.
     */
    public static function store_target_locales($locales) {
        if (!is_array($locales)) {
            return null;
        }
        $locales = array_values(array_unique(array_map('sanitize_text_field', array_filter($locales, 'is_string'))));
        $active  = array_map('strval', array_keys(LATWAITT_TRP_Service::get_active_languages()));
        // TranslatePress not loaded (yet): nothing to check against, so taken as sent.
        $kept = empty($active) ? $locales : array_values(array_intersect($locales, $active));
        LATWAITT_Cloud_Connection::save_target_locales($kept);

        return $kept;
    }

    /**
     * This site stops using LATW Cloud (its own Disconnect, or LATW Cloud's
     * /disconnect): the connection is forgotten and the rows still waiting
     * for LATW Cloud are closed — nothing will complete them any more.
     */
    public static function disconnect_locally() {
        LATWAITT_Cloud_Connection::clear();
        (new LATWAITT_Cloud_TRP())->close_open_rows('LATW Cloud was disconnected');
    }

    /**
     * LATW Cloud answered that it no longer knows the key a request was
     * signed with: the site was disconnected in the panel, or connected again
     * from another copy of it, which replaced the key. The connection no
     * longer exists, so this site disconnects too — LATW Cloud translates
     * nothing for it any more — and the admin is told to connect it again.
     *
     * A connection made since the request was signed (another key) is kept.
     *
     * @param string   $key_id The key the refused request was signed with.
     * @param WP_Error $error  LATW Cloud's answer.
     */
    public static function connection_gone($key_id, WP_Error $error) {
        $connection = LATWAITT_Cloud_Connection::get();
        if (!$connection || $connection['key_id'] !== (string) $key_id) {
            return;
        }

        self::disconnect_locally();
        LATWAITT_Cloud_Connection::mark_lost($error->get_error_code(), $error->get_error_message());

        if (function_exists('LATWAITT') && LATWAITT()->logger) {
            LATWAITT()->logger->warning('LATW Cloud no longer knows this site; disconnected locally', array(
                'code'  => $error->get_error_code(),
                'error' => $error->get_error_message(),
            ));
        }
    }

    /** LATW Cloud is the selected engine. */
    public static function is_engine() {
        return LATWAITT_LLM_Factory::get_active_provider() === self::PROVIDER;
    }

    /**
     * The LATW panel this site pairs with. Development and tests point it
     * elsewhere with `define('LATWAITT_CLOUD_URL', 'http://localhost:3000');`
     * in wp-config.php. `LATWAITR_CLOUD_URL` (LATW for WPML) and
     * `LATWAITP_CLOUD_URL` (LATW for Polylang) are honoured too, in that
     * order, so one line in wp-config.php points every LATW plugin
     * of a development site at the same panel; this plugin's own wins.
     *
     * @return string Without a trailing slash.
     */
    public static function panel_url() {
        if (defined('LATWAITT_CLOUD_URL')) {
            $url = (string) LATWAITT_CLOUD_URL;
        } elseif (defined('LATWAITR_CLOUD_URL')) {
            $url = (string) LATWAITR_CLOUD_URL;
        } elseif (defined('LATWAITP_CLOUD_URL')) {
            $url = (string) LATWAITP_CLOUD_URL;
        } else {
            $url = self::DEFAULT_PANEL_URL;
        }

        /**
         * The LATW panel this site pairs with.
         *
         * @param string $url
         */
        return untrailingslashit((string) apply_filters('latwaitt_cloud_url', $url));
    }

    /** Base of this plugin's REST endpoints, as LATW Cloud calls them. */
    public static function api_base_url() {
        return rest_url(self::REST_NAMESPACE . self::REST_ROUTE);
    }

    /**
     * This site's page in the LATW panel it is connected to.
     *
     * @param string $path Below the site's page, e.g. 'settings'.
     * @return string '' when the site is not connected.
     */
    public static function site_url($path = '') {
        $connection = LATWAITT_Cloud_Connection::get();
        if (!$connection || $connection['site_id'] === '' || $connection['panel_url'] === '') {
            return '';
        }

        return untrailingslashit($connection['panel_url']) . '/cloud/sites/' . rawurlencode($connection['site_id']) . ($path !== '' ? '/' . $path : '');
    }

    /**
     * Notice put in place of a setting that LATW Cloud owns while the site is
     * connected, so it is clear where to change it instead. The Pro add-on
     * uses it too.
     *
     * @param string $message Plain text.
     * @param string $path    Page of the site in LATW Cloud to link to (site_url()).
     * @return string HTML.
     */
    public static function managed_notice_html($message, $path = 'settings') {
        $url  = self::site_url($path);
        $link = $url === '' ? '' : sprintf(
            ' <a href="%s" target="_blank" rel="noopener noreferrer">%s ↗</a>',
            esc_url($url),
            esc_html__('Open in LATW Cloud', 'latw-ai-translation-for-translatepress')
        );

        return '<div class="notice notice-info inline latwaitt-cloud-managed"><p>' . esc_html($message) . $link . '</p></div>';
    }
}
