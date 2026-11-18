<?php
/**
 * Security handler for LATWAITT
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * API key helpers, shared with the add-on through LATWAITT()->security.
 *
 * Admin screens need no headers of their own: WordPress already sends
 * X-Frame-Options: SAMEORIGIN for wp-admin.
 */
class LATWAITT_Security {

    public function sanitize_api_key($key) {
        $key = trim((string) $key);
        if ($key === '') {
            return '';
        }
        return preg_replace('/[^A-Za-z0-9_\-]/', '', $key);
    }

    public function mask_api_key($key) {
        if (empty($key)) {
            return '';
        }

        $length = strlen($key);
        if ($length <= 8) {
            return str_repeat('*', $length);
        }

        return substr($key, 0, 4) . str_repeat('*', $length - 8) . substr($key, -4);
    }
}
