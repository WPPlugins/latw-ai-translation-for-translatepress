<?php
/**
 * REST endpoints LATW Cloud calls on this site:
 * POST /wp-json/latw/v1/cloud/latw-ai-translation-for-translatepress/{endpoint}.
 *
 * Every request is signed with the site's secret (LATWAITT_Cloud_Signer);
 * anything unsigned, expired, replayed or signed with another key is refused
 * before an endpoint runs. Errors are WP_Errors, which WordPress sends as
 * `{code, message, data: {status, …}}` — the shape LATW Cloud reads.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_REST {

    const ENDPOINTS = array('ping', 'resource-types', 'resources', 'segments', 'content', 'prepare', 'translations', 'release', 'estimate', 'stats', 'settings', 'secret', 'disconnect');

    /** A nonce is remembered a little longer than a signature stays valid. */
    const NONCE_TTL = 600;

    /** @var LATWAITT_Cloud_TRP */
    private $site;

    public function __construct(LATWAITT_Cloud_TRP $site) {
        $this->site = $site;
    }

    public function register_routes() {
        foreach (self::ENDPOINTS as $endpoint) {
            register_rest_route(LATWAITT_Cloud::REST_NAMESPACE, LATWAITT_Cloud::REST_ROUTE . '/' . $endpoint, array(
                'methods'             => 'POST',
                'callback'            => array($this, 'handle'),
                'permission_callback' => array($this, 'authenticate'),
            ));
        }
    }

    /**
     * The signature covers the path relative to this plugin's REST base, taken
     * from the route rather than the URL, so pretty or plain permalinks, a
     * subdirectory install or a proxy in front cannot change it.
     *
     * @param WP_REST_Request $request
     * @return true|WP_Error
     */
    public function authenticate($request) {
        $connection = LATWAITT_Cloud_Connection::get();
        $key_id     = (string) $request->get_header('X-LATW-Key');

        if (!$connection || $connection['secret'] === '' || $key_id === '' || !hash_equals($connection['key_id'], $key_id)) {
            return new WP_Error('unknown_key', 'This site does not recognise the key - connect it to LATW Cloud again', array('status' => 401));
        }

        $nonce = (string) $request->get_header('X-LATW-Nonce');
        $check = LATWAITT_Cloud_Signer::verify(
            $connection['secret'],
            self::relative_path($request),
            (string) $request->get_header('X-LATW-Timestamp'),
            $nonce,
            (string) $request->get_header('X-LATW-Signature'),
            $request->get_body(),
            time()
        );

        if ($check === 'expired') {
            return new WP_Error('expired', 'Request expired - check the server clock', array('status' => 401, 'server_time' => time()));
        }
        if ($check !== 'ok') {
            return new WP_Error('invalid_signature', 'Invalid signature', array('status' => 401));
        }

        $seen = 'latwaitt_cloud_nonce_' . md5($nonce);
        if (get_transient($seen)) {
            return new WP_Error('replayed_request', 'Replayed request', array('status' => 401));
        }
        set_transient($seen, 1, self::NONCE_TTL);

        return true;
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public function handle($request) {
        $body = json_decode($request->get_body(), true);
        if (!is_array($body) || (array_values($body) === $body && !empty($body))) {
            return new WP_Error('bad_request', 'The body must be a JSON object', array('status' => 400));
        }

        try {
            $result = $this->dispatch(ltrim(self::relative_path($request), '/'), $body, $request);
        } catch (\Throwable $e) {
            if (function_exists('LATWAITT') && LATWAITT()->logger) {
                LATWAITT()->logger->error('LATW Cloud request failed', array(
                    'route' => $request->get_route(),
                    'error' => $e->getMessage(),
                    'where' => $e->getFile() . ':' . $e->getLine(),
                ));
            }

            return new WP_Error('internal_error', $e->getMessage(), array('status' => 500));
        }

        return is_wp_error($result) ? $result : new WP_REST_Response($result, 200);
    }

    /**
     * @param string          $endpoint
     * @param array           $body
     * @param WP_REST_Request $request
     * @return array|WP_Error
     */
    private function dispatch($endpoint, array $body, $request) {
        // Everything that reads or writes content needs TranslatePress. Without
        // it LATW Cloud pauses the job (contract §5.1) instead of failing it,
        // and picks it up once TranslatePress is back. The connection
        // endpoints keep working, so the site can still be managed.
        if (!in_array($endpoint, array('ping', 'settings', 'secret', 'disconnect'), true) && !LATWAITT_TRP_Service::is_trp_active()) {
            return new WP_Error('dependency_missing', 'TranslatePress is not active on this site', array('status' => 412));
        }

        switch ($endpoint) {
            case 'ping':
                return array(
                    'proof'            => LATWAITT_Cloud_Signer::ping_proof(LATWAITT_Cloud_Connection::get()['secret'], (string) $request->get_header('X-LATW-Nonce')),
                    'contract_version' => LATWAITT_Cloud::CONTRACT_VERSION,
                    'plugin_version'   => LATWAITT_VERSION,
                    'source_locale'    => LATWAITT_TRP_Service::get_default_language(),
                    'locales'          => $this->site->locales(),
                    'capabilities'     => array('resource_types' => $this->site->offered_types()),
                );

            case 'resource-types':
                return $this->site->list_resource_types();

            case 'resources':
                return $this->site->list_resources($body);

            case 'segments':
                return $this->site->list_segments($body);

            case 'content':
                $items = $this->site->content(self::list_of($body, 'items'), !empty($body['force']));

                return is_wp_error($items) ? $items : array('items' => $items);

            case 'prepare':
                return $this->site->prepare(self::list_of($body, 'items'));

            case 'translations':
                $items = $this->site->save(self::list_of($body, 'items'));

                return is_wp_error($items) ? $items : array('items' => $items);

            case 'release':
                return $this->site->release(
                    self::list_of($body, 'items'),
                    isset($body['status']) && $body['status'] === 'failed' ? 'failed' : 'cancelled',
                    isset($body['message']) && is_string($body['message']) ? sanitize_text_field($body['message']) : ''
                );

            case 'estimate':
                $locales = array_values(array_filter(self::list_of($body, 'locales'), 'is_string'));

                return $this->site->estimate(self::list_of($body, 'resources'), $locales, !empty($body['force']));

            case 'stats':
                return $this->site->stats();

            case 'settings':
                // Settings LATW Cloud owns and this site needs locally: the target languages and this plugin's own.
                $kept = LATWAITT_Cloud::store_from_cloud($body);
                if ($kept === null) {
                    return new WP_Error('bad_request', 'Send target_locales (a list of language codes) and/or settings (an object)', array('status' => 400));
                }

                return $kept;

            case 'secret':
                $key_id = isset($body['key_id']) ? (string) $body['key_id'] : '';
                $secret = isset($body['secret']) ? (string) $body['secret'] : '';
                if ($key_id === '' || $secret === '') {
                    return new WP_Error('bad_request', 'key_id and secret are required', array('status' => 400));
                }
                // Signed with the current secret (checked above) - only the panel can rotate it.
                LATWAITT_Cloud_Connection::replace_key($key_id, $secret);

                return array('ok' => true);

            case 'disconnect':
                LATWAITT_Cloud::disconnect_locally();

                return array('ok' => true);
        }

        return new WP_Error('rest_no_route', 'Unknown endpoint', array('status' => 404));
    }

    /**
     * "/content" for /latw/v1/cloud/latw-ai-translation-for-translatepress/content.
     *
     * @param WP_REST_Request $request
     * @return string
     */
    private static function relative_path($request) {
        $prefix = '/' . LATWAITT_Cloud::REST_NAMESPACE . LATWAITT_Cloud::REST_ROUTE;
        $route  = (string) $request->get_route();

        return strpos($route, $prefix) === 0 ? substr($route, strlen($prefix)) : $route;
    }

    /** @return array */
    private static function list_of(array $body, $key) {
        return isset($body[$key]) && is_array($body[$key]) ? array_values($body[$key]) : array();
    }
}
