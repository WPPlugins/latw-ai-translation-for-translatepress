<?php
/**
 * Post excerpts as lists show them: the strings TranslatePress collected
 * from a post's excerpt on a blog page, a category archive or search results.
 *
 * TranslatePress links a string to a post only on the post's own page,
 * inside the <trp-post-container> it adds to the title and the content. An
 * excerpt is printed on other pages, and an automatic one is a new text
 * besides: the start of the content, its paragraphs run together and cut off
 * with "[…]". It is stored as a string of its own, linked to nothing, so no
 * page job carried it and lists kept showing the original language after the
 * post itself was translated.
 *
 * This class finds those strings without changing what TranslatePress
 * collects or how it renders, as LATWAITT_Short_Description_Strings does for
 * WooCommerce short descriptions:
 *
 * - a manual excerpt is rendered the way the_excerpt() prints it and cut into
 *   strings with TranslatePress's parser; only an exact match counts;
 * - an excerpt cut from the text (automatic, or a manual one a theme
 *   shortens) is looked up by the first words of the text on the index on
 *   `original`, then kept only when the string, without its "[…]", is the
 *   start of this post's text. Comparing that way does not depend on the
 *   theme's excerpt length or "more" marker, which differ from theme to theme
 *   (Flatsome sets its own).
 *
 * A string exists only once TranslatePress has seen it: a list nobody has
 * opened in that language yet has nothing to find.
 *
 * Read-only throughout: nothing here writes to TranslatePress's tables or
 * changes a page's output.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Excerpt_Strings {

    /** At most this many words of the text are used to look strings up. */
    const PREFIX_WORDS = 8;

    /** A shorter start matches too much to be worth a lookup. */
    const MIN_PREFIX_LENGTH = 12;

    /** Strings read per lookup. */
    const MAX_CANDIDATES = 50;

    /**
     * Post types whose excerpt is something else: a product's is its short
     * description (LATWAITT_Short_Description_Strings), an attachment's is
     * its caption (LATWAITT_Image_Strings).
     */
    const SKIP_POST_TYPES = array('product', 'product_variation', 'attachment');

    /**
     * Per-request cache of self::originals_for_post().
     *
     * @var array<int,array<int,string>>
     */
    private static $post_cache = array();

    /**
     * The excerpt strings of a post that TranslatePress has collected.
     *
     * @param int $post_id
     * @return array<int,string> original id => text.
     */
    public static function originals_for_post($post_id) {
        $post_id = (int) $post_id;

        if (isset(self::$post_cache[$post_id])) {
            return self::$post_cache[$post_id];
        }

        $originals = array();
        $post      = $post_id > 0 ? get_post($post_id) : null;

        if ($post instanceof WP_Post && !in_array($post->post_type, self::SKIP_POST_TYPES, true) && (string) $post->post_password === '') {
            $manual = trim((string) $post->post_excerpt);

            if ($manual !== '') {
                $texts = self::manual_texts($post);
                if (!empty($texts)) {
                    $originals += LATWAITT_Image_Strings::lookup_originals($texts);
                }
            }

            // A manual excerpt may be shortened by the theme as well; an
            // automatic one always is.
            $source = $manual !== '' ? $manual : (string) $post->post_content;
            $originals += self::cut_originals($source);
        }

        self::$post_cache[$post_id] = $originals;

        return $originals;
    }

    /**
     * A manual excerpt cut into strings: as stored, as wptexturize() and
     * wpautop() render it, and through the `the_excerpt` filter, which is
     * what the_excerpt() prints. The variants only add candidates: a text
     * TranslatePress never collected matches nothing.
     *
     * @param WP_Post $post
     * @return string[]
     */
    private static function manual_texts(WP_Post $post) {
        $excerpt = (string) $post->post_excerpt;
        $renders = array($excerpt, wpautop(wptexturize($excerpt)));

        // Filters on the excerpt may read the global post, as they would in a list.
        $previous        = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
        $GLOBALS['post'] = $post;
        setup_postdata($post);

        /** This filter is documented in wp-includes/post-template.php */
        $renders[] = (string) apply_filters('the_excerpt', $excerpt); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, applied as the_excerpt() applies it.

        $GLOBALS['post'] = $previous;
        if ($previous instanceof WP_Post) {
            setup_postdata($previous);
        }

        $texts = array();
        foreach (array_unique($renders) as $markup) {
            foreach (LATWAITT_Term_Strings::text_nodes($markup) as $text) {
                $texts[$text] = true;
            }
        }

        return array_map('strval', array_keys($texts));
    }

    /**
     * Strings that are the start of this text cut off: looked up by its
     * first words, kept when the string without its "more" marker is where
     * the text begins.
     *
     * @param string $source Post content or manual excerpt, as stored.
     * @return array<int,string> original id => text.
     */
    private static function cut_originals($source) {
        global $wpdb;

        $plains = self::plain_texts($source);
        if (empty($plains)) {
            return array();
        }

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return array();
        }

        $table = $query->get_table_name_for_original_strings();
        if (!LATWAITT_TRP_Service::valid_table_name($table) || !LATWAITT_TRP_Service::table_exists($table)) {
            return array();
        }

        $starts = array();
        foreach ($plains as $plain) {
            $start = self::lookup_prefix($plain);
            if ($start !== '') {
                $starts[$start] = self::normalize($plain);
            }
        }

        $out = array();
        foreach ($starts as $start => $normalized_source) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress's table, read on its index on `original`
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                'SELECT id, original FROM %i WHERE original LIKE %s ORDER BY id ASC LIMIT %d',
                $table,
                $wpdb->esc_like($start) . '%',
                self::MAX_CANDIDATES
            ), ARRAY_A);

            $min = strlen(self::normalize($start));

            foreach ($rows as $row) {
                $core = self::strip_more(self::normalize((string) $row['original']));

                if (strlen($core) >= $min && strpos($normalized_source, $core) === 0) {
                    $out[(int) $row['id']] = (string) $row['original'];
                }
            }
        }

        return $out;
    }

    /**
     * The text an excerpt is cut from, as wp_trim_excerpt() sees it: blocks
     * and shortcodes left out, tags stripped, runs of whitespace as one space.
     * A second version keeps what is inside shortcodes, for content built
     * with a page builder's shortcodes, whose theme lets them through.
     *
     * The `the_content` filters are not run: on a list screen this is done
     * for every post shown, and the start of the text is all that is needed.
     *
     * @param string $source
     * @return string[] Distinct, non-empty.
     */
    private static function plain_texts($source) {
        $source = (string) $source;
        if (trim($source) === '') {
            return array();
        }

        if (function_exists('excerpt_remove_blocks')) {
            $source = excerpt_remove_blocks($source);
        }

        $variants = array(
            strip_shortcodes($source),
            (string) preg_replace('/\[\/?[A-Za-z][^\[\]]*\]/', ' ', $source),
        );

        $out = array();
        foreach ($variants as $text) {
            // A tag between two words separates them, as the browser shows it.
            $text = wp_strip_all_tags((string) preg_replace('/</', ' <', $text));
            $text = trim((string) preg_replace('/[\n\r\t ]+/', ' ', $text));
            if ($text !== '') {
                $out[$text] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * The first words of a text, for a LIKE lookup: only as far as the text
     * reads the same in TranslatePress's table, so it stops before anything
     * wptexturize() or HTML escaping would change (quotes, dashes, dots,
     * "x" between digits, &, <, >) and before a non-breaking space.
     *
     * @param string $plain
     * @return string '' when the start is too short to be worth a lookup.
     */
    private static function lookup_prefix($plain) {
        $words = explode(' ', $plain);
        $taken = array();

        foreach ($words as $word) {
            if (count($taken) >= self::PREFIX_WORDS || $word === '' || $word === '-') {
                break;
            }
            if (preg_match('/[\'"`&<>\x{00A0}\x{2018}-\x{201F}\x{2013}\x{2014}\x{2026}\x{00D7}]|\.\.|--|\d[xX]\d|\((?:c|r|tm)\)/iu', $word)) {
                break;
            }
            $taken[] = $word;
        }

        $prefix = implode(' ', $taken);

        return strlen($prefix) >= self::MIN_PREFIX_LENGTH ? $prefix : '';
    }

    /**
     * A text reduced for comparing: entities decoded, typographic quotes,
     * dashes and dots as plain ones, lower case, no whitespace at all. Without
     * whitespace a paragraph break the excerpt turned into a space, or did
     * not, compares the same.
     *
     * @param string $text
     * @return string
     */
    private static function normalize($text) {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = wp_strip_all_tags($text);
        $text = strtr($text, array(
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{2032}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00D7}" => 'x',
        ));
        $text = (string) preg_replace('/[\s\x{00A0}]+/u', '', $text);

        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }

    /**
     * A normalized excerpt without the "more" marker a theme puts after it:
     * "[…]", "…", "[...]" or "...", repeated or bracketed.
     *
     * @param string $normalized
     * @return string
     */
    private static function strip_more($normalized) {
        return (string) preg_replace('/(?:\[(?:\.\.\.)?\]|\.\.\.)+$/', '', $normalized);
    }
}
