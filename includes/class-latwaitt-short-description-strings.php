<?php
/**
 * WooCommerce short descriptions: the strings TranslatePress collected from
 * a product's short description (`post_excerpt`).
 *
 * TranslatePress links a string to a post only inside the
 * <trp-post-container> it adds to the title and the content. A product's
 * short description is rendered outside it, so its strings exist in
 * TranslatePress's tables but no page job carries them.
 *
 * This class finds them without changing what TranslatePress collects or how
 * it renders: it renders the short description the way WooCommerce does,
 * cuts it into strings with TranslatePress's own HTML parser and trim
 * function — the ones TranslatePress uses on the page — and looks those up
 * among the originals TranslatePress already has. Only an exact match counts.
 *
 * Read-only throughout: nothing here writes to TranslatePress's tables or
 * changes a page's output.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Short_Description_Strings {

    /**
     * Per-request cache of self::originals_for_post().
     *
     * @var array<int,array<int,string>>
     */
    private static $post_cache = array();

    /**
     * The strings of a product's short description that TranslatePress has
     * collected, in the order they appear.
     *
     * @param int $post_id
     * @return array<int,string> original id => text; empty for anything but
     *         a product with a short description.
     */
    public static function originals_for_post($post_id) {
        $post_id = (int) $post_id;

        if (isset(self::$post_cache[$post_id])) {
            return self::$post_cache[$post_id];
        }

        $texts = self::texts_for_post($post_id);

        self::$post_cache[$post_id] = empty($texts) ? array() : LATWAITT_Image_Strings::lookup_originals($texts);

        return self::$post_cache[$post_id];
    }

    /**
     * The short description cut into strings as TranslatePress cuts a page.
     *
     * Rendered through `woocommerce_short_description` — the filter a
     * classic product page prints it with — and also as stored and through
     * wpautop() alone, which is close to what the block theme's product
     * summary prints. Each version's text nodes are trimmed with
     * TranslatePress's trp_full_trim(). The variants only add candidates: a
     * text TranslatePress never collected matches nothing.
     *
     * @param int $post_id
     * @return string[]
     */
    private static function texts_for_post($post_id) {
        $post = get_post($post_id);

        if (!$post instanceof WP_Post || $post->post_type !== 'product' || trim((string) $post->post_excerpt) === '') {
            return array();
        }

        // TranslatePress's parser and trim, loaded with TranslatePress.
        if (!function_exists('TranslatePress\str_get_html') || !function_exists('trp_full_trim')) {
            return array();
        }

        $excerpt = (string) $post->post_excerpt;
        $renders = array($excerpt, wpautop($excerpt));

        // Shortcodes and filters in the short description may read the
        // global post, as they would on the product page.
        $previous        = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        /** This filter is documented in woocommerce/templates/single-product/short-description.php */
        $renders[] = (string) apply_filters('woocommerce_short_description', $excerpt); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as WooCommerce applies it.

        $GLOBALS['post'] = $previous;
        if ($previous instanceof WP_Post) {
            setup_postdata($previous);
        }

        $texts = array();
        foreach (array_unique($renders) as $markup) {
            foreach (self::text_nodes($markup) as $text) {
                $texts[$text] = true;
            }
        }

        return array_keys($texts);
    }

    /**
     * Trimmed text nodes of an HTML fragment, read with TranslatePress's
     * parser, leaving out script and style.
     *
     * @param string $markup
     * @return string[]
     */
    private static function text_nodes($markup) {
        if (trim($markup) === '') {
            return array();
        }

        $html = \TranslatePress\str_get_html($markup, true, true, TRP_DEFAULT_TARGET_CHARSET, false, TRP_DEFAULT_BR_TEXT, TRP_DEFAULT_SPAN_TEXT);
        if (!$html) {
            return array();
        }

        $texts = array();
        foreach ($html->find('trptext') as $node) {
            $parent = $node->parent();
            if ($parent && in_array($parent->tag, array('script', 'style'), true)) {
                continue;
            }

            $text = trp_full_trim($node->outertext);
            if ($text !== '') {
                $texts[] = $text;
            }
        }

        $html->clear();

        return $texts;
    }
}
