<?php
/**
 * LATW Cloud in Settings → General: shown with the other engines, where the
 * site is connected to a LATW account.
 *
 * Pairing ("Connect with LATW"):
 *   1. connect  — start a pairing request in the panel with a PKCE challenge;
 *                 the verifier stays in a transient on this server.
 *   2. the browser shows the panel's authorize page in a popup;
 *   3. poll     — exchange the request for the secret (once the user
 *                 authorized), store it, and ask the panel to verify the site.
 * The secret never passes through the browser.
 *
 * The rows are rendered by the General tab (render_engine_row()) and shown by
 * its engine switch like any other engine's fields.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Admin {

    const NONCE = 'latwaitt_cloud';

    /** @var LATWAITT_Cloud_Client */
    private $client;

    public function __construct(LATWAITT_Cloud_Client $client) {
        $this->client = $client;

        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));

        add_action('wp_ajax_latwaitt_cloud_connect', array($this, 'ajax_connect'));
        add_action('wp_ajax_latwaitt_cloud_poll', array($this, 'ajax_poll'));
        add_action('wp_ajax_latwaitt_cloud_test', array($this, 'ajax_test'));
        add_action('wp_ajax_latwaitt_cloud_summary', array($this, 'ajax_summary'));
        add_action('wp_ajax_latwaitt_cloud_disconnect', array($this, 'ajax_disconnect'));

        add_action('admin_notices', array($this, 'lost_notice'));
        add_action('admin_post_latwaitt_cloud_dismiss_lost', array($this, 'dismiss_lost'));
    }

    /**
     * Told on every admin page once LATW Cloud dropped this site
     * (LATWAITT_Cloud::connection_gone()): new translations now use the
     * engine selected on this site, not LATW Cloud. Until the site is
     * connected again or the notice is dismissed.
     */
    public function lost_notice() {
        // Only on this plugin's own screens, like the missing-key notice.
        $screen = get_current_screen();
        if (!$screen || strpos($screen->id, 'latwaitt') === false) {
            return;
        }

        $lost = LATWAITT_Cloud_Connection::lost();
        if (!$lost || !current_user_can('manage_options') || LATWAITT_Cloud_Connection::is_connected()) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p><strong>%1$s</strong></p><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a></p></div>',
            esc_html__('LATW AI Translation for TranslatePress: LATW Cloud no longer recognises this site.', 'latw-ai-translation-for-translatepress'),
            esc_html(sprintf(
                /* translators: %s: message from LATW Cloud */
                __('It was disconnected in the LATW panel, or connected again from another copy of this site, which replaced its key (LATW Cloud said: %s). It is disconnected here too: translations waiting for LATW Cloud were cancelled, and new ones use the engine selected in the settings. Connect it again to translate with LATW Cloud.', 'latw-ai-translation-for-translatepress'),
                $lost['message']
            )),
            esc_url(admin_url('admin.php?page=latwaitt-settings&tab=general')),
            esc_html__('Connect again', 'latw-ai-translation-for-translatepress'),
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=latwaitt_cloud_dismiss_lost'), 'latwaitt_cloud_dismiss_lost')),
            esc_html__('Dismiss', 'latw-ai-translation-for-translatepress')
        );
    }

    public function dismiss_lost() {
        check_admin_referer('latwaitt_cloud_dismiss_lost');
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Permission denied', 'latw-ai-translation-for-translatepress'), 403);
        }
        LATWAITT_Cloud_Connection::clear_lost();

        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url());
        exit;
    }

    /** The engine's rows in the General tab's form table. */
    public static function render_engine_row() {
        include LATWAITT_PLUGIN_DIR . 'admin/views/partials/cloud-engine.php';
    }

    public function enqueue_scripts($hook) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display parameter only
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'general';
        if (strpos((string) $hook, 'latwaitt-settings') === false || $tab !== 'general') {
            return;
        }

        LATWAITT_Admin::enqueue_confirm();

        wp_enqueue_script(
            'latwaitt-cloud-js',
            LATWAITT_PLUGIN_URL . 'admin/js/cloud.js',
            array('jquery', 'latwaitt-confirm'),
            LATWAITT_VERSION,
            true
        );

        wp_localize_script('latwaitt-cloud-js', 'latwaittCloud', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(self::NONCE),
            'i18n'    => array(
                'starting'        => __('Opening LATW…', 'latw-ai-translation-for-translatepress'),
                'waiting'         => __('Waiting for you to authorize this site in the LATW window…', 'latw-ai-translation-for-translatepress'),
                'popupBlocked'    => __('Your browser blocked the LATW window. Open it here:', 'latw-ai-translation-for-translatepress'),
                'openLatw'        => __('Authorize in LATW', 'latw-ai-translation-for-translatepress'),
                'connected'       => __('Connected to LATW Cloud.', 'latw-ai-translation-for-translatepress'),
                'connectedNotVerified' => __('Connected, but LATW Cloud cannot reach this site yet:', 'latw-ai-translation-for-translatepress'),
                'expired'         => __('The request expired. Click Connect with LATW again.', 'latw-ai-translation-for-translatepress'),
                'testing'         => __('Testing…', 'latw-ai-translation-for-translatepress'),
                'reachable'       => __('LATW Cloud reached this site.', 'latw-ai-translation-for-translatepress'),
                'disconnectConfirm' => __('Disconnect this site from LATW Cloud? Translations already made stay on the site, and new ones use the engine selected before this site was connected. Translations still waiting for LATW Cloud are cancelled, and LATW Cloud can no longer reach this site.', 'latw-ai-translation-for-translatepress'),
                'disconnected'    => __('This site is disconnected from LATW Cloud.', 'latw-ai-translation-for-translatepress'),
                'creditsLabel'    => __('LATW Credits', 'latw-ai-translation-for-translatepress'),
                'ownKeyLabel'     => __('your own API key', 'latw-ai-translation-for-translatepress'),
                'error'           => __('Something went wrong:', 'latw-ai-translation-for-translatepress'),
                'payAsYouGo'      => __('Pay as you go', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: a number of LATW Credits, for example 61.7 */
                'credits'         => __('%s Credits', 'latw-ai-translation-for-translatepress'),
                /* translators: %s: the number 1 */
                'creditOne'       => __('%s Credit', 'latw-ai-translation-for-translatepress'),
            ),
        ));
    }

    /** Step 1: pairing request in the panel. */
    public function ajax_connect() {
        $this->guard();

        $pkce   = LATWAITT_Cloud_Signer::pkce_pair();
        $user   = wp_get_current_user();
        $result = $this->client->start_pairing($pkce['challenge'], $user ? $user->user_email : '');

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        if (empty($result['request_id']) || empty($result['authorize_url'])) {
            wp_send_json_error(array('message' => __('LATW Cloud returned an unexpected answer.', 'latw-ai-translation-for-translatepress')));
        }

        LATWAITT_Cloud_Connection::save_pairing(get_current_user_id(), $result['request_id'], $pkce['verifier'], LATWAITT_Cloud::panel_url());

        wp_send_json_success(array('authorize_url' => esc_url_raw($result['authorize_url'])));
    }

    /** Step 3: pending until the user authorized; then store the secret and verify. */
    public function ajax_poll() {
        $this->guard();

        $user_id = get_current_user_id();
        $pairing = LATWAITT_Cloud_Connection::get_pairing($user_id);
        if (!$pairing) {
            wp_send_json_success(array('status' => 'failed', 'message' => __('The request expired. Click Connect with LATW again.', 'latw-ai-translation-for-translatepress')));
        }

        $result = $this->client->exchange_token($pairing['panel_url'], $pairing['request_id'], $pairing['verifier']);

        if ($result === 'pending') {
            wp_send_json_success(array('status' => 'pending'));
        }
        if (is_wp_error($result)) {
            LATWAITT_Cloud_Connection::clear_pairing($user_id);
            wp_send_json_success(array('status' => 'failed', 'message' => $result->get_error_message()));
        }
        if (empty($result['key_id']) || empty($result['secret'])) {
            LATWAITT_Cloud_Connection::clear_pairing($user_id);
            wp_send_json_success(array('status' => 'failed', 'message' => __('LATW Cloud did not connect the site.', 'latw-ai-translation-for-translatepress')));
        }

        LATWAITT_Cloud_Connection::save((string) $result['site_id'], (string) $result['key_id'], (string) $result['secret'], $pairing['panel_url']);
        LATWAITT_Cloud_Connection::clear_pairing($user_id);
        LATWAITT_Cloud::store_from_cloud($result);

        // No need to select LATW Cloud as the engine: a connected site always
        // translates through it (LATWAITT_LLM_Factory::get_active_provider()).

        $verify = $this->client->verify();
        wp_send_json_success(array(
            'status'   => 'connected',
            'verified' => !is_wp_error($verify) && !empty($verify['verified']),
            'error'    => is_wp_error($verify) ? $verify->get_error_message() : (isset($verify['error']) ? (string) $verify['error'] : ''),
        ));
    }

    /** "Test connection": the panel pings this site back. */
    public function ajax_test() {
        $this->guard();

        $result = $this->client->verify();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array(
            'ok'         => !empty($result['ok']),
            'latency_ms' => isset($result['latency_ms']) ? (int) $result['latency_ms'] : 0,
            'error'      => isset($result['error']) ? (string) $result['error'] : '',
        ));
    }

    /** Plan, balance and recent jobs for the tab. */
    public function ajax_summary() {
        $this->guard();

        $result = $this->client->summary();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message(), 'code' => $result->get_error_code()));
        }
        // Catches up when LATW Cloud's /settings did not reach this site.
        LATWAITT_Cloud::store_from_cloud($result);

        wp_send_json_success($result);
    }

    /**
     * Disconnect this site. LATW Cloud is told first, but only as a courtesy:
     * it may be down, fail, or refuse while the site has active jobs, and none
     * of that may keep a site owner from cutting it off. The connection — the
     * key LATW Cloud signs with — is forgotten here whatever it answered, so
     * LATW Cloud can no longer read or write this site; a site it still lists
     * can be removed there later. When it was not told, the answer says so.
     */
    public function ajax_disconnect() {
        $this->guard();

        $result = $this->client->disconnect();

        LATWAITT_Cloud::disconnect_locally();
        LATWAITT_Cloud_Connection::clear_lost();

        // Codes that mean LATW Cloud already forgot this site (or this site
        // could no longer sign): nothing is left there to clean up.
        if (is_wp_error($result) && !in_array($result->get_error_code(), array('not_connected', 'secret_unreadable', 'unknown_key', 'site_disconnected', 'http_404'), true)) {
            if (function_exists('LATWAITT') && LATWAITT()->logger) {
                LATWAITT()->logger->warning('Disconnected from LATW Cloud locally; LATW Cloud was not told', array(
                    'code'  => $result->get_error_code(),
                    'error' => $result->get_error_message(),
                ));
            }

            wp_send_json_success(array('warning' => sprintf(
                /* translators: %s: reason LATW Cloud could not be told */
                __('This site is disconnected and LATW Cloud can no longer reach it, but LATW Cloud could not be told (%s). If the site is still listed in LATW Cloud, disconnect it there too.', 'latw-ai-translation-for-translatepress'),
                $result->get_error_message()
            )));
        }

        wp_send_json_success();
    }

    private function guard() {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(array('message' => __('Security check failed', 'latw-ai-translation-for-translatepress')), 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Permission denied', 'latw-ai-translation-for-translatepress')), 403);
        }
    }
}
