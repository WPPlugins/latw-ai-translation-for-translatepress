<?php
/**
 * SEO metadata strings: the <title> and <meta> texts (meta description,
 * Open Graph, Twitter cards) that TranslatePress SEO Pack collects from a
 * page's or taxonomy archive's <head>.
 *
 * TranslatePress does not translate raw SEO plugin meta templates
 * (`rank_math_title`, `_yoast_wpseo_title`, `%title%`, `%%sep%%`). Instead,
 * TranslatePress SEO Pack hooks `trp_node_accessors` and captures the final
 * rendered text inside `<head>` into `trp_original_strings` without linking it
 * to any post or term. Without SEO Pack, TranslatePress Free neither collects
 * nor serves `<head>` translations.
 *
 * This class reads the rendered `<head>` of a page or taxonomy archive in the
 * site's default language, extracts the text tags matching SEO Pack's
 * `page_title` and `meta_desc` accessors (skipping media URLs such as
 * `og:image`), caches them in post/term meta, and looks them up against
 * `trp_original_strings` by exact match — so Rank Math, Yoast SEO, AIOSEO,
 * SEOPress and default WordPress titles all work automatically for both pages
 * and taxonomies.
 *
 * Read-only towards TranslatePress: nothing here writes to TranslatePress's
 * tables directly.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_SEO_Strings {

    /**
     * 'yes' (the default when SEO Pack is active) or 'no': whether page and
     * taxonomy jobs carry SEO metadata (Settings → Translation → SEO Metadata).
     */
    const OPTION_WITH_PAGES = 'latwaitt_translate_seo_meta';

    /** Cached rendered <head> texts on a post or term. */
    const CACHE_META = '_latwaitt_seo_texts';

    /** Dirty flag set when a post, term or its SEO meta is edited. */
    const DIRTY_META = '_latwaitt_seo_dirty';

    /**
     * Post/term meta prefixes belonging to supported SEO plugins whose updates
     * should invalidate the cached <head> texts.
     */
    const SEO_META_PREFIXES = array(
        'rank_math_',
        '_yoast_wpseo_',
        '_aioseo_',
        '_seopress_',
    );

    /**
     * Per-request cache of originals_for_post() and originals_for_term().
     *
     * @var array<int,array<int,string>>
     */
    private static $post_cache = array();

    /**
     * @var array<int,array<int,string>>
     */
    private static $term_cache = array();

    /**
     * Per-request cache of is_seo_pack_active().
     *
     * @var bool|null
     */
    private static $seo_pack_active = null;

    /**
     * Register WordPress hooks that mark cached <head> texts dirty when a
     * post, term or SEO meta value changes.
     */
    public static function init_hooks() {
        add_action('save_post', array(__CLASS__, 'on_save_post'), 20, 2);
        add_action('edited_term', array(__CLASS__, 'on_edited_term'), 20, 1);

        add_action('added_post_meta', array(__CLASS__, 'on_post_meta_changed'), 20, 3);
        add_action('updated_post_meta', array(__CLASS__, 'on_post_meta_changed'), 20, 3);
        add_action('deleted_post_meta', array(__CLASS__, 'on_post_meta_changed'), 20, 3);

        add_action('added_term_meta', array(__CLASS__, 'on_term_meta_changed'), 20, 3);
        add_action('updated_term_meta', array(__CLASS__, 'on_term_meta_changed'), 20, 3);
        add_action('deleted_term_meta', array(__CLASS__, 'on_term_meta_changed'), 20, 3);

        // Yoast SEO stores taxonomy SEO meta in a single option keyed by taxonomy → term_id.
        add_action('update_option_wpseo_taxonomy_meta', array(__CLASS__, 'on_wpseo_taxonomy_meta_updated'), 20, 2);
    }

    /**
     * Reset in-memory caches (used after loopback refreshes and in tests).
     */
    public static function flush_runtime_cache() {
        self::$post_cache      = array();
        self::$term_cache      = array();
        self::$seo_pack_active = null;
    }

    /**
     * Whether TranslatePress SEO Pack is active and exposing `<head>` SEO node
     * accessors (`page_title` or `meta_desc`).
     *
     * Without SEO Pack, TranslatePress Free does not translate `<title>` or
     * `<meta>` tags on the frontend.
     *
     * @return bool
     */
    public static function is_seo_pack_active() {
        if (self::$seo_pack_active !== null) {
            return self::$seo_pack_active;
        }

        $active = class_exists('TRP_IN_Seo_Pack') || class_exists('TRP_Seo_Pack');

        if (!$active && class_exists('LATWAITT_TRP_Service') && LATWAITT_TRP_Service::is_trp_active()) {
            $accessors = self::get_trp_seo_accessors();
            $active    = !empty($accessors);
        }

        /**
         * Override detection of TranslatePress SEO Pack.
         *
         * @param bool $active
         */
        if (function_exists('apply_filters')) {
            $active = (bool) apply_filters('latwaitt_seo_pack_active', $active);
        }

        self::$seo_pack_active = $active;

        return $active;
    }

    /**
     * Whether page and taxonomy jobs should include SEO metadata.
     *
     * Defaults to on when TranslatePress SEO Pack is active; always off when
     * SEO Pack is absent (server-side gate matching the Settings control).
     *
     * @return bool
     */
    public static function translate_with_pages() {
        if (!self::is_seo_pack_active()) {
            return false;
        }

        return get_option(self::OPTION_WITH_PAGES, 'yes') !== 'no';
    }

    /**
     * Mark a post's cached SEO texts dirty on post save.
     *
     * @param int     $post_id
     * @param WP_Post $post
     */
    public static function on_save_post($post_id, $post = null) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        if ($post instanceof WP_Post && $post->post_status === 'auto-draft') {
            return;
        }

        self::mark_post_dirty((int) $post_id);
    }

    /**
     * Mark a term's cached SEO texts dirty on term edit.
     *
     * @param int $term_id
     */
    public static function on_edited_term($term_id) {
        self::mark_term_dirty((int) $term_id);
    }

    /**
     * Mark a post dirty when one of its SEO meta keys changes.
     *
     * @param int|int[] $meta_id
     * @param int       $object_id
     * @param string    $meta_key
     */
    public static function on_post_meta_changed($meta_id, $object_id, $meta_key) {
        if (self::is_seo_meta_key((string) $meta_key)) {
            self::mark_post_dirty((int) $object_id);
        }
    }

    /**
     * Mark a term dirty when one of its SEO meta keys changes.
     *
     * @param int|int[] $meta_id
     * @param int       $object_id
     * @param string    $meta_key
     */
    public static function on_term_meta_changed($meta_id, $object_id, $meta_key) {
        if (self::is_seo_meta_key((string) $meta_key)) {
            self::mark_term_dirty((int) $object_id);
        }
    }

    /**
     * Mark terms dirty when Yoast's `wpseo_taxonomy_meta` option changes.
     *
     * @param mixed $old_value
     * @param mixed $value
     */
    public static function on_wpseo_taxonomy_meta_updated($old_value, $value) {
        $old = is_array($old_value) ? $old_value : array();
        $new = is_array($value) ? $value : array();

        $taxonomies = array_unique(array_merge(array_keys($old), array_keys($new)));
        foreach ($taxonomies as $tax) {
            $old_terms = isset($old[$tax]) && is_array($old[$tax]) ? $old[$tax] : array();
            $new_terms = isset($new[$tax]) && is_array($new[$tax]) ? $new[$tax] : array();
            $term_ids  = array_unique(array_merge(array_keys($old_terms), array_keys($new_terms)));

            foreach ($term_ids as $tid) {
                $before = isset($old_terms[$tid]) ? $old_terms[$tid] : null;
                $after  = isset($new_terms[$tid]) ? $new_terms[$tid] : null;
                if ($before !== $after) {
                    self::mark_term_dirty((int) $tid);
                }
            }
        }
    }

    /**
     * Whether a meta key belongs to a supported SEO plugin.
     *
     * @param string $meta_key
     * @return bool
     */
    public static function is_seo_meta_key($meta_key) {
        foreach (self::SEO_META_PREFIXES as $prefix) {
            if (strpos($meta_key, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mark a post's SEO cache dirty so the next dispatch refreshes `<head>`.
     *
     * @param int $post_id
     */
    public static function mark_post_dirty($post_id) {
        $post_id = (int) $post_id;
        if ($post_id > 0) {
            update_post_meta($post_id, self::DIRTY_META, '1');
            unset(self::$post_cache[$post_id]);
        }
    }

    /**
     * Mark a term's SEO cache dirty so the next dispatch refreshes `<head>`.
     *
     * @param int $term_id
     */
    public static function mark_term_dirty($term_id) {
        $term_id = (int) $term_id;
        if ($term_id > 0) {
            update_term_meta($term_id, self::DIRTY_META, '1');
            unset(self::$term_cache[$term_id]);
        }
    }

    /**
     * Cached SEO originals of a post that exist in TranslatePress's
     * `trp_original_strings` table. Never makes an HTTP request.
     *
     * @param int $post_id
     * @return array<int,string> original id => text
     */
    public static function originals_for_post($post_id) {
        $post_id = (int) $post_id;

        if (!self::translate_with_pages() || $post_id <= 0) {
            return array();
        }

        if (isset(self::$post_cache[$post_id])) {
            return self::$post_cache[$post_id];
        }

        $texts = self::get_cached_texts('post', $post_id);

        self::$post_cache[$post_id] = empty($texts) ? array() : LATWAITT_Image_Strings::lookup_originals($texts);

        return self::$post_cache[$post_id];
    }

    /**
     * Cached SEO originals of a term that exist in TranslatePress's
     * `trp_original_strings` table. Never makes an HTTP request.
     *
     * @param int $term_id
     * @return array<int,string> original id => text
     */
    public static function originals_for_term($term_id) {
        $term_id = (int) $term_id;

        if (!self::translate_with_pages() || $term_id <= 0) {
            return array();
        }

        if (isset(self::$term_cache[$term_id])) {
            return self::$term_cache[$term_id];
        }

        $texts = self::get_cached_texts('term', $term_id);

        self::$term_cache[$term_id] = empty($texts) ? array() : LATWAITT_Image_Strings::lookup_originals($texts);

        return self::$term_cache[$term_id];
    }

    /**
     * Cached SEO texts for a post or term (without querying TranslatePress).
     *
     * @param string $kind 'post' or 'term'.
     * @param int    $object_id
     * @return string[]
     */
    public static function get_cached_texts($kind, $object_id) {
        $object_id = (int) $object_id;
        if ($object_id <= 0) {
            return array();
        }

        $raw = $kind === 'term'
            ? get_term_meta($object_id, self::CACHE_META, true)
            : get_post_meta($object_id, self::CACHE_META, true);

        if (!is_array($raw) || empty($raw['texts']) || !is_array($raw['texts'])) {
            return array();
        }

        return array_values(array_unique(array_filter(array_map('strval', $raw['texts']), function ($text) {
            return trim($text) !== '';
        })));
    }

    /**
     * Ensure a post's `<head>` SEO texts are cached and indexed by
     * TranslatePress before a page job collects rows.
     *
     * @param int    $post_id
     * @param string $target_lang
     */
    public static function refresh_post_seo($post_id, $target_lang) {
        if (!self::translate_with_pages()) {
            return;
        }

        $post = get_post((int) $post_id);
        if (!$post instanceof WP_Post || $post->post_status !== 'publish') {
            return;
        }

        $url = get_permalink($post);
        if (!is_string($url) || $url === '') {
            return;
        }

        self::refresh_object_seo('post', (int) $post->ID, $url, (string) $target_lang);
    }

    /**
     * Ensure a term archive's `<head>` SEO texts are cached and indexed by
     * TranslatePress before a taxonomy job collects rows.
     *
     * @param WP_Term $term
     * @param string  $target_lang
     */
    public static function refresh_term_seo($term, $target_lang) {
        if (!self::translate_with_pages() || !$term instanceof WP_Term) {
            return;
        }

        $url = get_term_link($term);
        if (is_wp_error($url) || !is_string($url) || $url === '') {
            return;
        }

        self::refresh_object_seo('term', (int) $term->term_id, $url, (string) $target_lang);
    }

    /**
     * Fetch default-language `<head>` when the cache is absent or dirty, then
     * ensure TranslatePress has indexed those strings by fetching the
     * target-language URL once if any extracted text is missing from
     * `trp_original_strings`.
     *
     * @param string $kind        'post' or 'term'.
     * @param int    $object_id
     * @param string $default_url Source-language URL of the post or archive.
     * @param string $target_lang Target WordPress locale.
     */
    private static function refresh_object_seo($kind, $object_id, $default_url, $target_lang) {
        $is_dirty = ($kind === 'term'
            ? get_term_meta($object_id, self::DIRTY_META, true)
            : get_post_meta($object_id, self::DIRTY_META, true)) === '1';

        $cached = $kind === 'term'
            ? get_term_meta($object_id, self::CACHE_META, true)
            : get_post_meta($object_id, self::CACHE_META, true);

        $texts = is_array($cached) && isset($cached['texts']) && is_array($cached['texts'])
            ? $cached['texts']
            : null;

        // 1. Refresh rendered source-language <head> when missing or dirty.
        if ($texts === null || $is_dirty) {
            $body = self::loopback_get($default_url);
            if ($body === '') {
                return;
            }

            $texts = self::extract_head_texts($body);
            $store = array(
                'texts'   => $texts,
                'updated' => time(),
            );

            if ($kind === 'term') {
                update_term_meta($object_id, self::CACHE_META, $store);
                delete_term_meta($object_id, self::DIRTY_META);
                unset(self::$term_cache[$object_id]);
            } else {
                update_post_meta($object_id, self::CACHE_META, $store);
                delete_post_meta($object_id, self::DIRTY_META);
                unset(self::$post_cache[$object_id]);
            }
        }

        if (empty($texts)) {
            return;
        }

        // 2. If any extracted <head> text is not yet in trp_original_strings,
        //    open the target-language URL once so TranslatePress + SEO Pack
        //    captures it.
        $found = LATWAITT_Image_Strings::lookup_originals($texts);
        if (count($found) > 0 && count($found) >= count(self::primary_texts($texts))) {
            return;
        }

        $trp       = LATWAITT_TRP_Service::trp();
        $converter = $trp ? $trp->get_component('url_converter') : null;
        if (!is_object($converter) || !method_exists($converter, 'get_url_for_language')) {
            return;
        }

        $target_url = $converter->get_url_for_language($target_lang, $default_url, '');
        if (!is_string($target_url) || $target_url === '') {
            return;
        }

        self::loopback_get($target_url);

        if ($kind === 'term') {
            unset(self::$term_cache[$object_id]);
        } else {
            unset(self::$post_cache[$object_id]);
        }
    }

    /**
     * Extract translatable SEO text strings from a full HTML document's
     * `<head>` block, matching TranslatePress SEO Pack's `page_title` and
     * `meta_desc` accessors while ignoring media URLs and non-translatable
     * noise.
     *
     * @param string $html Full HTML page or `<head>` markup.
     * @return string[] Deduplicated candidate strings in document order.
     */
    public static function extract_head_texts($html) {
        $html = (string) $html;
        if ($html === '') {
            return array();
        }

        $head = $html;
        if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $m)) {
            $head = $m[1];
        }

        if (trim($head) === '') {
            return array();
        }

        $raw_values = array();

        if (function_exists('TranslatePress\str_get_html')) {
            $dom = \TranslatePress\str_get_html(
                $head,
                true,
                true,
                defined('TRP_DEFAULT_TARGET_CHARSET') ? TRP_DEFAULT_TARGET_CHARSET : 'UTF-8',
                false,
                defined('TRP_DEFAULT_BR_TEXT') ? TRP_DEFAULT_BR_TEXT : "\r\n",
                defined('TRP_DEFAULT_SPAN_TEXT') ? TRP_DEFAULT_SPAN_TEXT : ' '
            );

            if ($dom) {
                foreach (self::head_selectors() as $spec) {
                    $selector = $spec['selector'];
                    $accessor = $spec['accessor'];
                    foreach ($dom->find($selector) as $node) {
                        $val = isset($node->$accessor) ? (string) $node->$accessor : '';
                        if ($val !== '') {
                            $raw_values[] = $val;
                        }
                    }
                }
                $dom->clear();
            }
        } else {
            // Standalone fallback (e.g. unit tests without TranslatePress loaded).
            if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $head, $tm)) {
                $raw_values[] = $tm[1];
            }
            if (preg_match_all('/<meta\b[^>]*>/i', $head, $metas)) {
                $allowed_names = array(
                    'description',
                    'twitter:title',
                    'twitter:description',
                    'twitter:image:alt',
                    'dc.title',
                    'dc.description',
                );
                $allowed_props = array(
                    'og:title',
                    'og:description',
                    'og:site_name',
                    'og:image:alt',
                );
                foreach ($metas[0] as $tag) {
                    $name    = self::extract_attr($tag, 'name');
                    $prop    = self::extract_attr($tag, 'property');
                    $content = self::extract_attr($tag, 'content');
                    if ($content === '') {
                        continue;
                    }
                    if (
                        ($name !== '' && in_array(strtolower($name), $allowed_names, true)) ||
                        ($prop !== '' && in_array(strtolower($prop), $allowed_props, true))
                    ) {
                        $raw_values[] = $content;
                    }
                }
            }
        }

        $out = array();
        foreach ($raw_values as $raw) {
            $trimmed = function_exists('trp_full_trim') ? trp_full_trim($raw) : trim($raw);
            if ($trimmed === '') {
                continue;
            }

            $decoded = html_entity_decode($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $decoded = function_exists('trp_full_trim') ? trp_full_trim($decoded) : trim($decoded);

            // Never send raw URLs, image paths or pure numbers as SEO text.
            if (class_exists('LATWAITT_String_Filter') && LATWAITT_String_Filter::is_noise($decoded)) {
                continue;
            }

            if ($decoded !== '') {
                $out[$decoded] = true;
            }
            if ($trimmed !== '' && $trimmed !== $decoded && (!class_exists('LATWAITT_String_Filter') || !LATWAITT_String_Filter::is_noise($trimmed))) {
                $out[$trimmed] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Selectors for `<head>` SEO texts, reading TranslatePress SEO Pack's own
     * `page_title` and `meta_desc` accessors when available and falling back
     * to the standard SEO Pack selectors.
     *
     * Media URL node types (`meta_desc_img`, `og:image`, `twitter:image`) are
     * deliberately excluded.
     *
     * @return array<int,array{selector:string,accessor:string}>
     */
    private static function head_selectors() {
        $trp_accessors = self::get_trp_seo_accessors();
        if (!empty($trp_accessors)) {
            return $trp_accessors;
        }

        return array(
            array('selector' => 'title', 'accessor' => 'innertext'),
            array('selector' => 'meta[name="description"]', 'accessor' => 'content'),
            array('selector' => 'meta[property="og:title"]', 'accessor' => 'content'),
            array('selector' => 'meta[property="og:description"]', 'accessor' => 'content'),
            array('selector' => 'meta[property="og:site_name"]', 'accessor' => 'content'),
            array('selector' => 'meta[property="og:image:alt"]', 'accessor' => 'content'),
            array('selector' => 'meta[name="twitter:title"]', 'accessor' => 'content'),
            array('selector' => 'meta[name="twitter:description"]', 'accessor' => 'content'),
            array('selector' => 'meta[name="twitter:image:alt"]', 'accessor' => 'content'),
            array('selector' => 'meta[name="DC.Title"]', 'accessor' => 'content'),
            array('selector' => 'meta[name="DC.Description"]', 'accessor' => 'content'),
        );
    }

    /**
     * Read `page_title` and `meta_desc` accessors from TranslatePress's active
     * `trp_node_accessors` list.
     *
     * @return array<int,array{selector:string,accessor:string}>
     */
    private static function get_trp_seo_accessors() {
        if (!class_exists('LATWAITT_TRP_Service') || !LATWAITT_TRP_Service::is_trp_active()) {
            return array();
        }

        $trp    = LATWAITT_TRP_Service::trp();
        $render = $trp ? $trp->get_component('translation_render') : null;

        if (!is_object($render) || !method_exists($render, 'get_node_accessors')) {
            return array();
        }

        $all = (array) $render->get_node_accessors();
        $out = array();

        foreach (array('page_title', 'meta_desc') as $key) {
            if (isset($all[$key]['selector'], $all[$key]['accessor'])) {
                $out[] = array(
                    'selector' => (string) $all[$key]['selector'],
                    'accessor' => (string) $all[$key]['accessor'],
                );
            }
        }

        return $out;
    }

    /**
     * Collapse raw/decoded pairs to distinct decoded texts when checking
     * whether TranslatePress already indexed all extracted strings.
     *
     * @param string[] $texts
     * @return string[]
     */
    private static function primary_texts(array $texts) {
        $seen = array();
        foreach ($texts as $text) {
            $decoded        = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $seen[$decoded] = true;
        }
        return array_keys($seen);
    }

    /**
     * Read a single HTML attribute value from a tag string (fallback parser).
     *
     * @param string $tag
     * @param string $attr
     * @return string
     */
    private static function extract_attr($tag, $attr) {
        if (preg_match('/\b' . preg_quote($attr, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m)) {
            return isset($m[1]) && $m[1] !== '' ? $m[1] : (isset($m[2]) ? $m[2] : '');
        }
        return '';
    }

    /**
     * Loopback GET request matching `LATWAITT_TRP_Service::ensure_post_seen()`.
     *
     * @param string $url
     * @return string Response body, or '' on error / non-2xx.
     */
    private static function loopback_get($url) {
        $response = wp_remote_get($url, array(
            'timeout'     => 25,
            'redirection' => 3,
            'user-agent'  => 'LATW-TranslatePress-Reader',
            /** This filter is documented in wp-includes/class-wp-http-streams.php */
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
        ));

        if (is_wp_error($response)) {
            return '';
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return '';
        }

        return (string) wp_remote_retrieve_body($response);
    }
}
