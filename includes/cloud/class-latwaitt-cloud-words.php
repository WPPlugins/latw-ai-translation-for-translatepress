<?php
/**
 * Source words as LATW Cloud counts and bills them.
 *
 * The same rule as the worker (latw-cloud-worker src/domain/words.ts): the
 * worker recounts what /content sends and never translates an item that grew
 * beyond the words /estimate gave for it, so both sides must count alike.
 * tests/cloud/word-count-cases.json holds the cases both test suites check;
 * change the rule in both places and in that file together.
 *
 * Plain PHP on purpose (no WordPress functions), so it runs in the tests.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Words {

    /** Languages written without spaces: 1 "word" = 2 characters. */
    const NO_SPACE_LANGUAGES = array('zh', 'ja', 'th');

    const CHARS_PER_WORD_WITHOUT_SPACES = 2;

    /**
     * Words of one item: the sum over its fields, each counted on its own.
     *
     * @param string[] $fields
     * @param string   $source_locale Language the item is written in.
     * @return int
     */
    public static function count_item(array $fields, $source_locale) {
        $words = 0;
        foreach ($fields as $field) {
            $words += self::count((string) $field, $source_locale);
        }

        return $words;
    }

    /**
     * Words of one field after removing HTML, block comments, shortcodes and entities.
     *
     * @param string $text
     * @param string $source_locale
     * @return int
     */
    public static function count($text, $source_locale) {
        $text = trim(self::strip_markup((string) $text));
        if ($text === '') {
            return 0;
        }

        if (in_array(self::language_of($source_locale), self::NO_SPACE_LANGUAGES, true)) {
            $characters = mb_strlen((string) preg_replace('/\s+/u', '', $text), 'UTF-8');

            return (int) ceil($characters / self::CHARS_PER_WORD_WITHOUT_SPACES);
        }

        return count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
    }

    /**
     * Plain text of a field. Any [shortcode] is removed, registered or not.
     *
     * @param string $text
     * @return string
     */
    public static function strip_markup($text) {
        $patterns = array(
            '/<!--.*?-->/su',
            '/<(script|style).*?<\/\1>/siu',
            '/<[^>]+>/u',
            '/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/u',
            '/&[a-zA-Z#0-9]+;/u',
        );

        return (string) preg_replace($patterns, ' ', $text);
    }

    /** "pt_BR", "zh-hans" -> "pt", "zh". */
    public static function language_of($locale) {
        $parts = preg_split('/[-_]/', strtolower((string) $locale));

        return (string) $parts[0];
    }
}
