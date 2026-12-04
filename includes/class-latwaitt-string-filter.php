<?php
/**
 * Identifies transient and non-translatable noise strings collected by
 * TranslatePress — raw URLs, relative asset paths, timestamps, numeric dates,
 * and strings containing no letters at all.
 *
 * Used by the String Translation screen (and its "Select all matching" bulk
 * selection) to keep generated timestamps and raw image URLs out of bulk text
 * translation by default, while allowing the site owner to reveal them with a
 * filter when needed.
 *
 * Read-only throughout: nothing here writes to TranslatePress's tables.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_String_Filter {

    /**
     * POSIX-safe MySQL REGEXP patterns matching noise originals.
     *
     * Every pattern is pure ASCII so MySQL 5.7, MySQL 8.0 and MariaDB handle
     * them identically without ever falsely matching non-ASCII letters (German
     * umlauts, Polish diacritics, Cyrillic, CJK, etc.).
     *
     * @return string[]
     */
    public static function noise_sql_patterns() {
        return array(
            // Full URLs, protocol-relative URLs, mailto/tel/data URIs (no whitespace).
            '^(https?://|//|mailto:|tel:|data:)[^[:space:]]+$',
            // Relative media / static asset paths (no whitespace).
            '^/[^[:space:]]+\\.(jpe?g|png|gif|webp|avif|svg|ico|pdf|mp4|webm|woff2?|css|js)(\\?[^[:space:]]*)?$',
            // ISO 8601 / SQL dates and timestamps (e.g. 2026-12-04, 2026-12-04 02:48:15, 2026-12-04T02:48:15+01:00).
            '^[0-9]{4}-[0-9]{2}-[0-9]{2}([T ][0-9]{2}:[0-9]{2}(:[0-9]{2})?([.,][0-9]+)?(Z|[+-][0-9]{2}:?[0-9]{2})?)?$',
            // Numeric dates and optional times (e.g. 04.12.2026, 04/12/2026 02:48:15).
            '^[0-9]{1,2}[./-][0-9]{1,2}[./-][0-9]{2,4}([[:space:]]+[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?)?$',
            // Standalone times with optional timezone / AM-PM (e.g. 02:48:15, 02:48 CET).
            '^[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?([[:space:]]*(AM|PM|am|pm|UTC|GMT|CET|CEST))?$',
            // RFC 2822 / HTTP dates (e.g. Fri, 04 Dec 2026 09:53:51 +0100).
            '^(Mon|Tue|Wed|Thu|Fri|Sat|Sun),?[[:space:]]+[0-9]{1,2}[[:space:]]+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[[:space:]]+[0-9]{4}[[:space:]]+[0-9]{2}:[0-9]{2}(:[0-9]{2})?([[:space:]]*([+-][0-9]{4}|GMT|UTC|CET|CEST))?$',
            // Pure ASCII digits, whitespace and punctuation (no letters in any script).
            '^[0-9[:space:].,:;+\\-/()%#$@*_~=|]+$',
        );
    }

    /**
     * SQL condition excluding noise rows on alias `o` (column `o.original`).
     *
     * @param string $column Qualified column expression, default 'o.original'.
     * @return array{sql:string,params:string[]}
     */
    public static function exclude_noise_sql($column = 'o.original') {
        $patterns = self::noise_sql_patterns();
        $clauses  = array();
        $params   = array();

        foreach ($patterns as $pattern) {
            $clauses[] = "TRIM({$column}) NOT REGEXP %s";
            $params[]  = $pattern;
        }

        return array(
            'sql'    => '(' . implode(' AND ', $clauses) . ')',
            'params' => $params,
        );
    }

    /**
     * Whether a single string is transient / non-translatable noise (raw URL,
     * asset path, timestamp, pure number/punctuation).
     *
     * @param string $text
     * @return bool
     */
    public static function is_noise($text) {
        $trimmed = trim((string) $text);
        if ($trimmed === '') {
            return true;
        }

        $is_noise = false;

        // Raw URLs / URIs with no whitespace.
        if (preg_match('/^(?:https?:\/\/|\/\/|mailto:|tel:|data:)\S+$/i', $trimmed)) {
            $is_noise = true;
        }

        // Relative asset / image path.
        if (!$is_noise && preg_match('/^\/\S+\.(?:jpe?g|png|gif|webp|avif|svg|ico|pdf|mp4|webm|woff2?|css|js)(?:\?\S*)?$/i', $trimmed)) {
            $is_noise = true;
        }

        // ISO 8601 / SQL date & timestamp.
        if (!$is_noise && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:[.,]\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $trimmed)) {
            $is_noise = true;
        }

        // Numeric date (+ optional time).
        if (!$is_noise && preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}(?:\s+\d{1,2}:\d{2}(?::\d{2})?)?$/', $trimmed)) {
            $is_noise = true;
        }

        // Time (+ optional AM/PM or timezone).
        if (!$is_noise && preg_match('/^\d{1,2}:\d{2}(?::\d{2})?(?:\s*(?:AM|PM|UTC|GMT|CET|CEST))?$/i', $trimmed)) {
            $is_noise = true;
        }

        // RFC 2822 / HTTP timestamp.
        if (!$is_noise && preg_match('/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun),?\s+\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+\d{4}\s+\d{2}:\d{2}(?::\d{2})?(?:\s*(?:[+-]\d{4}|GMT|UTC|CET|CEST))?$/i', $trimmed)) {
            $is_noise = true;
        }

        // Zero Unicode letters at all (pure digits, prices, symbols, punctuation).
        if (!$is_noise && !preg_match('/\p{L}/u', $trimmed)) {
            $is_noise = true;
        }

        /**
         * Whether a string is treated as transient / non-translatable noise
         * (raw URLs, generated timestamps, pure numbers).
         *
         * @param bool   $is_noise
         * @param string $trimmed
         */
        if (function_exists('apply_filters')) {
            return (bool) apply_filters('latwaitt_is_transient_string', $is_noise, $trimmed);
        }

        return $is_noise;
    }
}
