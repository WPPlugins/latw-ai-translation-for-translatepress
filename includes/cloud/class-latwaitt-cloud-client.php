<?php
/**
 * Requests from this site to the LATW Cloud panel (/api/v1/cloud/*).
 *
 * Pairing (/connect, /connect/token) is unsigned — PKCE protects it. Everything
 * else is POSTed as JSON and signed with the site's secret. Errors come back as
 * `{code, message, data?}` and are returned as a WP_Error carrying the code,
 * the message and `status` / `data` in its data.
 *
 * Uses wp_remote_post() rather than wp_safe_remote_post(): the safe variant
 * refuses localhost, which is where the panel runs during development.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Client {

    const API_BASE = '/api/v1/cloud';

    /** Covers /connect/verify, where the panel calls this site back before answering. */
    const TIMEOUT = 30;

    /**
     * Step 1 of pairing.
     *
     * @param string $code_challenge
     * @param string $admin_email
     * @return array{request_id:string, authorize_url:string, expires_at:string}|WP_Error
     */
    public function start_pairing($code_challenge, $admin_email) {
        $languages = LATWAITT_TRP_Service::get_active_languages();

        return $this->post(LATWAITT_Cloud::panel_url(), '/connect', array(
            'site_url'            => home_url(),
            'api_base_url'        => LATWAITT_Cloud::api_base_url(),
            'platform'            => 'wordpress',
            'plugin'              => LATWAITT_Cloud::PLUGIN,
            'contract_version'    => LATWAITT_Cloud::CONTRACT_VERSION,
            'plugin_version'      => LATWAITT_VERSION,
            'admin_email'         => (string) $admin_email,
            'source_locale'       => LATWAITT_TRP_Service::get_default_language(),
            'locales'             => array_values(array_map('strval', array_keys($languages))),
            // where LATW Cloud's target languages start; from then on they are set there
            'target_locales'      => array_values(array_map('strval', (array) get_option('latwaitt_target_languages', array()))),
            // the same for the settings of this plugin LATW Cloud owns (LATWAITT_Cloud::settings())
            'settings'            => (object) LATWAITT_Cloud::local_settings(),
            // becomes the site's description in Cloud ({{website_context}}) unless it already has one
            'website_description' => (string) get_option('latwaitt_website_description', ''),
            'code_challenge'      => (string) $code_challenge,
        ), null);
    }

    /**
     * Step 3 of pairing: 'pending' until the user authorized, then the secret — exactly once.
     *
     * @return array|string|WP_Error 'pending', or {site_id, key_id, secret}.
     */
    public function exchange_token($panel_url, $request_id, $code_verifier) {
        $result = $this->post($panel_url, '/connect/token', array(
            'request_id'    => (string) $request_id,
            'code_verifier' => (string) $code_verifier,
        ), null);
        if (is_wp_error($result)) {
            return $result;
        }

        return isset($result['status']) && $result['status'] === 'pending' ? 'pending' : $result;
    }

    /**
     * Ask the panel to ping this site back; a valid proof verifies the connection.
     *
     * @return array{ok:bool, verified:bool, latency_ms:int, error:string|null}|WP_Error
     */
    public function verify() {
        return $this->signed('/connect/verify', array());
    }

    /**
     * This site disconnects itself. LATW Cloud refuses while the site has
     * active jobs (`jobs_active`, the message names them).
     *
     * @return array{ok:bool}|WP_Error
     */
    public function disconnect() {
        return $this->signed('/disconnect', array());
    }

    /**
     * Translations cancelled here: LATW Cloud stops their items in its jobs, so
     * it never asks for them again (a read would prepare them anew).
     *
     * @param array $items [{type, id, locale}]
     * @return array{cancelled:int}|WP_Error
     */
    public function cancel_items(array $items) {
        return $this->signed('/jobs/cancel-items', array('items' => array_values($items)));
    }

    /**
     * Plan, balance and the last jobs of this site.
     *
     * @return array|WP_Error
     */
    public function summary() {
        return $this->signed('/summary', array());
    }

    /**
     * @param string $path Relative to /api/v1/cloud.
     * @param array  $body
     * @return array|WP_Error
     */
    public function signed($path, array $body) {
        $connection = LATWAITT_Cloud_Connection::get();
        if (!$connection) {
            return new WP_Error('not_connected', __('This site is not connected to LATW Cloud.', 'latw-ai-translation-for-translatepress'));
        }
        if ($connection['secret'] === '') {
            return new WP_Error('secret_unreadable', __('The connection secret can no longer be read (the site keys changed). Connect the site again.', 'latw-ai-translation-for-translatepress'));
        }

        $result = $this->post($connection['panel_url'], $path, $body, $connection);
        // LATW Cloud no longer knows this key: the site goes back to its own
        // engine. This site's own Disconnect cleans up by itself.
        if (is_wp_error($result) && $path !== '/disconnect' && in_array($result->get_error_code(), LATWAITT_Cloud::DISCONNECTED_CODES, true)) {
            LATWAITT_Cloud::connection_gone($connection['key_id'], $result);
        }

        return $result;
    }

    /**
     * @param string     $panel_url
     * @param string     $path
     * @param array      $body
     * @param array|null $connection Signs the request when given.
     * @return array|WP_Error
     */
    private function post($panel_url, $path, array $body, $connection) {
        $payload = wp_json_encode((object) $body);
        $headers = array('Content-Type' => 'application/json', 'X-LATW-Contract' => (string) LATWAITT_Cloud::CONTRACT_VERSION);
        if ($connection) {
            $headers = array_merge($headers, LATWAITT_Cloud_Signer::headers(
                $connection['key_id'], $connection['secret'], $path, $payload, LATWAITT_Cloud::CONTRACT_VERSION
            ));
        }

        $response = wp_remote_post(untrailingslashit($panel_url) . self::API_BASE . $path, array(
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'headers'     => $headers,
            'body'        => $payload,
            'data_format' => 'body',
        ));

        if (is_wp_error($response)) {
            return new WP_Error('unreachable', sprintf(
                /* translators: %s: error returned by the HTTP request */
                __('LATW Cloud could not be reached: %s', 'latw-ai-translation-for-translatepress'),
                $response->get_error_message()
            ));
        }

        $status  = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($status >= 200 && $status < 300) {
            return is_array($decoded) ? $decoded : array();
        }

        $code    = is_array($decoded) && !empty($decoded['code']) ? (string) $decoded['code'] : 'http_' . $status;
        $message = is_array($decoded) && !empty($decoded['message']) ? (string) $decoded['message']
            /* translators: %d: HTTP status code */
            : sprintf(__('LATW Cloud answered with HTTP %d.', 'latw-ai-translation-for-translatepress'), $status);
        $data    = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : array();

        return new WP_Error($code, $message, array_merge($data, array('status' => $status)));
    }
}
