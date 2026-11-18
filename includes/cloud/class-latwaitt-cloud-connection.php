<?php
/**
 * This site's connection to LATW Cloud: ids, the HMAC secret and the pairing in
 * progress.
 *
 * The secret is stored encrypted (secretbox, key derived from the site's auth
 * salt) in an option that is not autoloaded, so a database dump alone does not
 * reveal it. When the salts change — security plugins regenerate them — the
 * secret cannot be read any more and the site has to be connected again.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Connection {

    const OPTION = 'latwaitt_cloud_connection';

    /** Pairing started by one admin, kept for the lifetime of the request (15 min). */
    const PAIRING_TRANSIENT = 'latwaitt_cloud_pairing_';

    /**
     * Set when LATW Cloud answered that it no longer knows this site's key
     * (LATWAITT_Cloud::connection_gone()); the admin is told until they
     * connect again or dismiss it.
     */
    const LOST_OPTION = 'latwaitt_cloud_lost';

    /**
     * The stored connection, or null when this site is not connected.
     *
     * @return array{site_id:string, key_id:string, secret:string, panel_url:string, connected_at:string}|null
     *         `secret` is '' when it can no longer be decrypted.
     */
    public static function get() {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id']) || empty($stored['secret'])) {
            return null;
        }

        return array(
            'site_id'      => isset($stored['site_id']) ? (string) $stored['site_id'] : '',
            'key_id'       => (string) $stored['key_id'],
            'secret'       => self::decrypt((string) $stored['secret']),
            'panel_url'    => isset($stored['panel_url']) ? (string) $stored['panel_url'] : '',
            'connected_at' => isset($stored['connected_at']) ? (string) $stored['connected_at'] : '',
        );
    }

    /**
     * Whether a connection is stored, its secret readable or not. Cheap — no
     * decryption — because it is asked every time the engine is resolved.
     *
     * @return bool
     */
    public static function is_connected() {
        $stored = get_option(self::OPTION, array());

        return is_array($stored) && !empty($stored['key_id']) && !empty($stored['secret']);
    }

    /**
     * @param string $site_id
     * @param string $key_id
     * @param string $secret
     * @param string $panel_url Panel the site was paired with.
     */
    public static function save($site_id, $key_id, $secret, $panel_url) {
        update_option(self::OPTION, array(
            'site_id'      => (string) $site_id,
            'key_id'       => (string) $key_id,
            'secret'       => self::encrypt((string) $secret),
            'panel_url'    => (string) $panel_url,
            'connected_at' => gmdate('c'),
        ), false);
        self::clear_lost();
    }

    /**
     * Target languages as set in LATW Cloud, which owns them while the site is
     * connected (LATWAITT_Cloud::target_languages()).
     *
     * @return string[]|null null when not connected, or LATW Cloud has not sent them yet.
     */
    public static function target_locales() {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id']) || !isset($stored['target_locales']) || !is_array($stored['target_locales'])) {
            return null;
        }

        return array_values(array_map('strval', $stored['target_locales']));
    }

    /** @param string[] $locales */
    public static function save_target_locales(array $locales) {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id'])) {
            return;
        }
        $stored['target_locales'] = array_values($locales);
        update_option(self::OPTION, $stored, false);
    }

    /**
     * This plugin's settings as set in LATW Cloud (LATWAITT_Cloud::settings()).
     *
     * @return array<string,string>|null null when not connected, or LATW Cloud has not sent them yet.
     */
    public static function settings() {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id']) || !isset($stored['settings']) || !is_array($stored['settings'])) {
            return null;
        }

        return $stored['settings'];
    }

    /** @param array<string,string> $settings */
    public static function save_settings(array $settings) {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id'])) {
            return;
        }
        $stored['settings'] = $settings;
        update_option(self::OPTION, $stored, false);
    }

    /** "Rotate secret" from the panel: same site, new key. */
    public static function replace_key($key_id, $secret) {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || empty($stored['key_id'])) {
            return;
        }
        $stored['key_id'] = (string) $key_id;
        $stored['secret'] = self::encrypt((string) $secret);
        update_option(self::OPTION, $stored, false);
    }

    public static function clear() {
        delete_option(self::OPTION);
    }

    /**
     * Remembers that LATW Cloud no longer knows this site, and what it said.
     *
     * @param string $code    `unknown_key` or `site_disconnected`.
     * @param string $message LATW Cloud's message.
     */
    public static function mark_lost($code, $message) {
        // Autoloaded: the notice looks for it on every admin page.
        update_option(self::LOST_OPTION, array(
            'code'    => (string) $code,
            'message' => (string) $message,
            'at'      => gmdate('c'),
        ), true);
    }

    /**
     * @return array{code:string, message:string, at:string}|null null unless LATW Cloud dropped this site.
     */
    public static function lost() {
        $lost = get_option(self::LOST_OPTION);

        return is_array($lost) && !empty($lost['code']) ? $lost : null;
    }

    public static function clear_lost() {
        delete_option(self::LOST_OPTION);
    }

    /**
     * @param int $user_id
     * @return array{request_id:string, verifier:string, panel_url:string}|null
     */
    public static function get_pairing($user_id) {
        $pairing = get_transient(self::PAIRING_TRANSIENT . (int) $user_id);

        return is_array($pairing) && !empty($pairing['request_id']) ? $pairing : null;
    }

    public static function save_pairing($user_id, $request_id, $verifier, $panel_url) {
        set_transient(self::PAIRING_TRANSIENT . (int) $user_id, array(
            'request_id' => (string) $request_id,
            'verifier'   => (string) $verifier,
            'panel_url'  => (string) $panel_url,
        ), 15 * MINUTE_IN_SECONDS);
    }

    public static function clear_pairing($user_id) {
        delete_transient(self::PAIRING_TRANSIENT . (int) $user_id);
    }

    /** 32-byte key derived from the site's auth salt — never stored. */
    private static function key() {
        return hash_hmac('sha256', 'latwaitt_cloud_secret', wp_salt('auth'), true);
    }

    private static function encrypt($plain) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    /** '' when the value was encrypted with other salts or is damaged. */
    private static function decrypt($stored) {
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                self::key()
            );
        } catch (\Throwable $e) {
            return '';
        }

        return $plain === false ? '' : $plain;
    }
}
