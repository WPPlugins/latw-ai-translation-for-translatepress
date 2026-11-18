<?php
/**
 * HMAC signature of requests between this site and LATW Cloud.
 *
 * Both directions use the same scheme and the site's secret:
 *
 *   signature = hex(HMAC-SHA256(secret, "POST\n" . PATH . "\n" . TIMESTAMP . "\n" . NONCE . "\n" . hex(SHA-256(body))))
 *
 * PATH is relative to the API base of the receiving side — "/content" under this
 * plugin's REST base, "/jobs" under the panel's /api/v1/cloud — so permalink
 * settings, subdirectory installs and proxies cannot change it.
 *
 * No WordPress functions: kept pure so it can be checked against the panel's
 * test vectors from the command line.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Signer {

    /** Seconds a signed request stays valid either side of "now". */
    const WINDOW = 300;

    /**
     * @param string $secret
     * @param string $path      Relative to the receiver's API base, e.g. "/content".
     * @param string $timestamp Unix seconds.
     * @param string $nonce
     * @param string $body      Raw request body.
     * @return string Hex signature.
     */
    public static function signature($secret, $path, $timestamp, $nonce, $body) {
        $canonical = implode("\n", array('POST', (string) $path, (string) $timestamp, (string) $nonce, hash('sha256', (string) $body)));

        return hash_hmac('sha256', $canonical, (string) $secret);
    }

    /**
     * Headers for a signed request from this site.
     *
     * @param string $key_id
     * @param string $secret
     * @param string $path
     * @param string $body
     * @param int    $contract_version
     * @return array<string,string>
     */
    public static function headers($key_id, $secret, $path, $body, $contract_version) {
        $timestamp = (string) time();
        $nonce     = self::nonce();

        return array(
            'X-LATW-Key'       => (string) $key_id,
            'X-LATW-Timestamp' => $timestamp,
            'X-LATW-Nonce'     => $nonce,
            'X-LATW-Signature' => self::signature($secret, $path, $timestamp, $nonce, $body),
            'X-LATW-Contract'  => (string) $contract_version,
        );
    }

    /**
     * Check an incoming request. Nonce uniqueness is the caller's job.
     *
     * @param string $secret
     * @param string $path
     * @param string $timestamp
     * @param string $nonce
     * @param string $signature
     * @param string $body
     * @param int    $now
     * @return string 'ok' | 'expired' | 'invalid'
     */
    public static function verify($secret, $path, $timestamp, $nonce, $signature, $body, $now) {
        if (!preg_match('/^\d{1,12}$/', (string) $timestamp) || abs((int) $now - (int) $timestamp) > self::WINDOW) {
            return 'expired';
        }
        if ((string) $nonce === '' || (string) $signature === '') {
            return 'invalid';
        }

        return hash_equals(self::signature($secret, $path, $timestamp, $nonce, $body), strtolower((string) $signature)) ? 'ok' : 'invalid';
    }

    /**
     * Proof that this site holds the secret, returned by /ping.
     *
     * @param string $secret
     * @param string $nonce The X-LATW-Nonce of the ping.
     * @return string
     */
    public static function ping_proof($secret, $nonce) {
        return hash_hmac('sha256', "pong\n" . $nonce, (string) $secret);
    }

    /** Random base64url string, 16 bytes of entropy. */
    public static function nonce() {
        return self::base64url(random_bytes(16));
    }

    /**
     * PKCE pair for pairing: a verifier kept on this server and its S256 challenge.
     *
     * @return array{verifier:string, challenge:string}
     */
    public static function pkce_pair() {
        $verifier = self::base64url(random_bytes(32));

        return array(
            'verifier'  => $verifier,
            'challenge' => self::base64url(hash('sha256', $verifier, true)),
        );
    }

    /**
     * @param string $bytes
     * @return string
     */
    public static function base64url($bytes) {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
