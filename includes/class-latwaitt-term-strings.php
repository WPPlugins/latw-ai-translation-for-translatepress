<?php
/**
 * Taxonomy term strings: the strings TranslatePress collected from a term's
 * name, description, theme extra content (such as Flatsome's upper/lower
 * category blocks), category images and rendered archive <head> SEO metadata.
 *
 * TranslatePress never links dictionary strings to taxonomy terms (it only
 * writes `post_parent_id` for singular posts). Without this class, category
 * names and descriptions sit unlinked among tens of thousands of shared
 * strings.
 *
 * This class discovers a term's own strings without pulling in product-grid
 * cards, sidebars or navigation: it renders the term's own fields through
 * WordPress/shortcodes and TranslatePress's HTML parser, looks up exact
 * matches in `trp_original_strings`, and — when TranslatePress has not seen
 * the archive yet — opens the archive once in the target language so
 * TranslatePress collects them through its own pipeline.
 *
 * Read-only towards TranslatePress: nothing here writes to TranslatePress's
 * tables directly.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Term_Strings {

    /** Dirty flag set when a term or its extra description meta is edited. */
    const DIRTY_META = '_latwaitt_term_dirty';

    /**
     * Common term meta keys used by WooCommerce themes and plugins for extra
     * (usually lower) category descriptions.
     */
    const EXTRA_TERM_META_KEYS = array(
        'product_cat_bottom_description',
        'bottom_description',
        'seconddesc',
        'second_desc',
        '_category_bottom_description',
        'whb_extra_description',
        'extra_description',
    );

    /**
     * Per-request cache of self::originals_for_term().
     *
     * @var array<int,array<int,string>>
     */
    private static $term_cache = array();

    /**
     * Register hooks to mark a term dirty when its description or theme meta
     * is updated so the next job refreshes TranslatePress's dictionary.
     */
    public static function init_hooks() {
        add_action('edited_term', array(__CLASS__, 'on_edited_term'), 20, 1);
        add_action('added_term_meta', array(__CLASS__, 'on_term_meta_changed'), 20, 3);
        add_action('updated_term_meta', array(__CLASS__, 'on_term_meta_changed'), 20, 3);
    }

    /**
     * Reset per-request caches.
     */
    public static function flush_runtime_cache() {
        self::$term_cache = array();
    }

    /**
     * Mark a term dirty when edited.
     *
     * @param int $term_id
     */
    public static function on_edited_term($term_id) {
        $term_id = (int) $term_id;
        if ($term_id > 0) {
            update_term_meta($term_id, self::DIRTY_META, '1');
            unset(self::$term_cache[$term_id]);
        }
    }

    /**
     * Mark a term dirty when theme extra content meta changes (Flatsome
     * `cat_meta` or common bottom-description keys).
     *
     * @param int|int[] $meta_id
     * @param int       $object_id
     * @param string    $meta_key
     */
    public static function on_term_meta_changed($meta_id, $object_id, $meta_key) {
        $meta_key = (string) $meta_key;
        if ($meta_key === 'cat_meta' || in_array($meta_key, self::EXTRA_TERM_META_KEYS, true)) {
            self::on_edited_term((int) $object_id);
        }
    }

    /**
     * Public taxonomies and WooCommerce product attributes offered on the
     * Taxonomy Translation screen.
     *
     * Ordered with WooCommerce categories & tags and core categories & tags
     * first, then other public taxonomies alphabetically, then WooCommerce
     * attributes alphabetically.
     *
     * @return array<string,array{name:string,label:string,singular:string,hierarchical:bool,is_attribute:bool}>
     */
    public static function get_translatable_taxonomies() {
        $taxonomies = array();

        foreach (get_taxonomies(array('public' => true), 'objects') as $name => $tax) {
            if ($name === 'post_format') {
                continue;
            }
            $taxonomies[$name] = array(
                'name'         => (string) $name,
                'label'        => !empty($tax->labels->name) ? (string) $tax->labels->name : (string) $name,
                'singular'     => !empty($tax->labels->singular_name) ? (string) $tax->labels->singular_name : (string) $name,
                'hierarchical' => !empty($tax->hierarchical),
                'is_attribute' => false,
            );
        }

        // WooCommerce product attributes (`pa_*`) are registered with public=false
        // unless archives are enabled, so include them explicitly like WPML/Polylang.
        if (function_exists('wc_get_attribute_taxonomies')) {
            foreach ((array) wc_get_attribute_taxonomies() as $attr) {
                if (empty($attr->attribute_name)) {
                    continue;
                }
                $tax_name = function_exists('wc_attribute_taxonomy_name')
                    ? wc_attribute_taxonomy_name($attr->attribute_name)
                    : 'pa_' . $attr->attribute_name;

                if (!taxonomy_exists($tax_name)) {
                    continue;
                }

                $label = !empty($attr->attribute_label) ? (string) $attr->attribute_label : (string) $attr->attribute_name;
                $taxonomies[$tax_name] = array(
                    'name'         => (string) $tax_name,
                    'label'        => $label,
                    'singular'     => $label,
                    'hierarchical' => false,
                    'is_attribute' => true,
                );
            }
        }

        $priority = array(
            'product_cat' => 1,
            'product_tag' => 2,
            'category'    => 3,
            'post_tag'    => 4,
        );

        uasort($taxonomies, function ($a, $b) use ($priority) {
            $pa = isset($priority[$a['name']]) ? $priority[$a['name']] : ($a['is_attribute'] ? 20 : 10);
            $pb = isset($priority[$b['name']]) ? $priority[$b['name']] : ($b['is_attribute'] ? 20 : 10);
            if ($pa !== $pb) {
                return $pa - $pb;
            }
            return strcasecmp($a['label'], $b['label']);
        });

        /**
         * Taxonomies offered on the Taxonomy Translation screen.
         *
         * @param array<string,array> $taxonomies
         */
        if (function_exists('apply_filters')) {
            $taxonomies = (array) apply_filters('latwaitt_translatable_taxonomies', $taxonomies);
        }

        return $taxonomies;
    }

    /**
     * Default taxonomy selected when the Taxonomy Translation screen opens
     * with no `taxonomy` parameter.
     *
     * @param array<string,array>|null $taxonomies
     * @return string
     */
    public static function default_taxonomy($taxonomies = null) {
        if ($taxonomies === null) {
            $taxonomies = self::get_translatable_taxonomies();
        }

        if (isset($taxonomies['product_cat'])) {
            return 'product_cat';
        }
        if (isset($taxonomies['category'])) {
            return 'category';
        }

        $keys = array_keys($taxonomies);
        return !empty($keys) ? (string) $keys[0] : '';
    }

    /**
     * All TranslatePress originals belonging to a single term: its name,
     * description, theme extra content (Flatsome upper/lower descriptions,
     * etc.), category image texts (when enabled) and cached archive `<head>`
     * SEO texts (when enabled & SEO Pack active).
     *
     * @param WP_Term $term
     * @return array<int,string> original id => text, in reading order.
     */
    public static function originals_for_term(WP_Term $term) {
        $term_id = (int) $term->term_id;

        if (isset(self::$term_cache[$term_id])) {
            return self::$term_cache[$term_id];
        }

        $texts     = self::texts_for_term($term);
        $originals = empty($texts) ? array() : LATWAITT_Image_Strings::lookup_originals($texts);

        if (class_exists('LATWAITT_SEO_Strings') && LATWAITT_SEO_Strings::translate_with_pages()) {
            $originals += LATWAITT_SEO_Strings::originals_for_term($term_id);
        }

        self::$term_cache[$term_id] = $originals;

        return $originals;
    }

    /**
     * Candidate texts of a term cut into strings the way TranslatePress cuts
     * rendered HTML. Only exact matches in `trp_original_strings` ever count.
     *
     * @param WP_Term $term
     * @return string[]
     */
    public static function texts_for_term(WP_Term $term) {
        $texts = array();

        // 1. Term name (raw, wptexturized, entity-decoded).
        self::add_plain_candidates($texts, (string) $term->name);

        // 2. Term description (standard upper archive description).
        $desc = (string) $term->description;
        if (trim($desc) !== '') {
            self::add_html_candidates($texts, self::render_variants($desc, $term, true));
        }

        // 3. Theme extra term content (Flatsome upper/lower content, common
        //    bottom-description meta keys, and custom sources via filter).
        $extra_fragments = self::extra_content_fragments($term);
        foreach ($extra_fragments as $fragment) {
            if (trim($fragment) !== '') {
                self::add_html_candidates($texts, self::render_variants($fragment, $term, false));
            }
        }

        // 4. Term image texts (WooCommerce category thumbnail + images inside
        //    descriptions / extra blocks) when Image Texts is enabled.
        if (class_exists('LATWAITT_Image_Strings') && LATWAITT_Image_Strings::translate_with_pages()) {
            $attachment_ids = self::attachment_ids_for_term($term, $extra_fragments);
            if (!empty($attachment_ids)) {
                foreach (LATWAITT_Image_Strings::texts_for_attachments($attachment_ids) as $img_text) {
                    if ($img_text !== '') {
                        $texts[$img_text] = true;
                    }
                }
            }
        }

        return array_keys($texts);
    }

    /**
     * Theme-provided extra content fragments for a term (e.g. Flatsome
     * `cat_header` / `cat_footer` in `cat_meta` termmeta or legacy
     * `tax_meta_{id}` option, plus common WooCommerce bottom-description keys).
     *
     * @param WP_Term $term
     * @return string[]
     */
    public static function extra_content_fragments(WP_Term $term) {
        $fragments = array();
        $term_id   = (int) $term->term_id;

        // Flatsome stores category top/bottom content in `cat_meta` term meta
        // (and older Flatsome installs used `tax_meta_{term_id}` in wp_options).
        $flatsome_sources = array(
            get_term_meta($term_id, 'cat_meta', true),
            get_option('tax_meta_' . $term_id, array()),
        );
        foreach ($flatsome_sources as $cat_meta) {
            if (!is_array($cat_meta)) {
                continue;
            }
            foreach (array('cat_header', 'cat_footer') as $key) {
                if (!empty($cat_meta[$key]) && is_string($cat_meta[$key])) {
                    $fragments[] = $cat_meta[$key];
                }
            }
        }

        // Common WooCommerce theme / plugin bottom-description term meta keys.
        foreach (self::EXTRA_TERM_META_KEYS as $meta_key) {
            $value = get_term_meta($term_id, $meta_key, true);
            if (is_string($value) && trim($value) !== '') {
                $fragments[] = $value;
            }
        }

        /**
         * Additional HTML or text fragments belonging to a taxonomy term
         * (for custom theme fields, ACF term fields, or page-builder blocks).
         *
         * @param string[] $fragments
         * @param WP_Term  $term
         */
        if (function_exists('apply_filters')) {
            $fragments = (array) apply_filters('latwaitt_term_content_sources', $fragments, $term);
        }

        return array_values(array_unique(array_filter(array_map('strval', $fragments), function ($v) {
            return trim($v) !== '';
        })));
    }

    /**
     * Make sure TranslatePress has collected a term's strings by opening its
     * archive URL once in the target language when unseen or edited.
     *
     * @param WP_Term $term
     * @param string  $target_lang
     * @return true|WP_Error
     */
    public static function ensure_term_seen(WP_Term $term, $target_lang) {
        $term_id  = (int) $term->term_id;
        $is_dirty = get_term_meta($term_id, self::DIRTY_META, true) === '1';

        unset(self::$term_cache[$term_id]);
        $existing = self::originals_for_term($term);

        if (!empty($existing) && !$is_dirty) {
            LATWAITT_SEO_Strings::refresh_term_seo($term, $target_lang);
            unset(self::$term_cache[$term_id]);
            return true;
        }

        $url = get_term_link($term);
        if (is_wp_error($url) || !is_string($url) || $url === '') {
            if (!empty($existing)) {
                delete_term_meta($term_id, self::DIRTY_META);
                return true;
            }
            return new WP_Error(
                'term_not_readable',
                __('This term has no public archive URL, so TranslatePress cannot read its text automatically. Open a page showing this term in a translated language, then try again.', 'latw-ai-translation-for-translatepress')
            );
        }

        $trp       = LATWAITT_TRP_Service::trp();
        $converter = $trp ? $trp->get_component('url_converter') : null;
        $fetch_url = (is_object($converter) && method_exists($converter, 'get_url_for_language'))
            ? $converter->get_url_for_language($target_lang, $url, '')
            : '';

        if ($fetch_url === '') {
            if (!empty($existing)) {
                delete_term_meta($term_id, self::DIRTY_META);
                return true;
            }
            return new WP_Error(
                'term_not_readable',
                __('TranslatePress could not build the translated URL for this term.', 'latw-ai-translation-for-translatepress')
            );
        }

        $response = wp_remote_get($fetch_url, array(
            'timeout'     => 30,
            'redirection' => 3,
            'user-agent'  => 'LATW-TranslatePress-Reader',
            /** This filter is documented in wp-includes/class-wp-http-streams.php */
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
        ));

        delete_term_meta($term_id, self::DIRTY_META);
        unset(self::$term_cache[$term_id]);

        // Refresh archive <head> SEO strings too when SEO Pack is active.
        LATWAITT_SEO_Strings::refresh_term_seo($term, $target_lang);
        unset(self::$term_cache[$term_id]);

        $after = self::originals_for_term($term);
        if (!empty($after)) {
            return true;
        }

        $reason = is_wp_error($response)
            ? $response->get_error_message()
            : sprintf('HTTP %d', (int) wp_remote_retrieve_response_code($response));

        return new WP_Error(
            'term_not_readable',
            sprintf(
                /* translators: %s: why the archive page could not be fetched, e.g. "HTTP 403" */
                __('TranslatePress could not read this term archive (%s). Open it once on your site in a translated language, then try again.', 'latw-ai-translation-for-translatepress'),
                $reason
            )
        );
    }

    /**
     * Batch-compute per-term, per-language translation states for a page of
     * terms on the Taxonomy Translation screen (one lookup query for originals
     * plus one query per target language — never N+1).
     *
     * States match `admin/views/partials/language-cell.php`:
     *   'unseen'     — TranslatePress has not collected any strings for this term yet.
     *   'missing'    — strings exist, 0 translated in this language.
     *   'outdated'   — some translated, some untranslated.
     *   'translated' — all collected strings translated in this language.
     *
     * @param WP_Term[] $terms
     * @param string[]  $target_langs
     * @return array<int,array<string,array{state:string,total:int,translated:int,untranslated:int}>>
     */
    public static function get_terms_language_statuses(array $terms, array $target_langs) {
        global $wpdb;

        $out = array();
        if (empty($terms) || empty($target_langs)) {
            return $out;
        }

        // 1. Gather candidate texts across all terms in one batch.
        $seo_on        = class_exists('LATWAITT_SEO_Strings') && LATWAITT_SEO_Strings::translate_with_pages();
        $term_texts    = array();
        $all_texts_set = array();

        foreach ($terms as $term) {
            if (!$term instanceof WP_Term) {
                continue;
            }
            $tid   = (int) $term->term_id;
            $texts = self::texts_for_term($term);
            if ($seo_on) {
                $texts = array_values(array_unique(array_merge($texts, LATWAITT_SEO_Strings::get_cached_texts('term', $tid))));
            }
            $term_texts[$tid] = $texts;
            foreach ($texts as $t) {
                $all_texts_set[$t] = true;
            }
        }

        // 2. Single batched lookup against trp_original_strings.
        $text_to_orig = array();
        if (!empty($all_texts_set)) {
            $orig_map = LATWAITT_Image_Strings::lookup_originals(array_keys($all_texts_set));
            foreach ($orig_map as $oid => $orig_text) {
                $text_to_orig[$orig_text] = (int) $oid;
            }
        }

        $term_orig_ids = array();
        $all_orig_ids  = array();
        foreach ($term_texts as $tid => $texts) {
            $ids = array();
            foreach ($texts as $t) {
                if (isset($text_to_orig[$t])) {
                    $oid            = $text_to_orig[$t];
                    $ids[$oid]      = true;
                    $all_orig_ids[$oid] = true;
                }
            }
            $term_orig_ids[$tid] = array_keys($ids);
        }

        $all_orig_id_list = array_keys($all_orig_ids);

        // 3. One query per target language to see which original_ids are translated.
        $query                = LATWAITT_TRP_Service::query();
        $translated_by_lang   = array();
        $not_translated_const = LATWAITT_TRP_Service::status_not_translated();

        if ($query && !empty($all_orig_id_list)) {
            foreach ($target_langs as $lang) {
                $translated_by_lang[$lang] = array();
                $table = LATWAITT_TRP_Service::dictionary_table($lang);
                if ($table === '' || !LATWAITT_TRP_Service::table_exists($table)) {
                    continue;
                }

                foreach (array_chunk($all_orig_id_list, 500) as $chunk) {
                    $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                    $sql = "SELECT DISTINCT original_id FROM %i
                            WHERE original_id IN ({$placeholders})
                              AND block_type <> 2
                              AND status <> %d
                              AND translated <> ''";
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
                    $rows = (array) $wpdb->get_col($wpdb->prepare(
                        $sql,
                        array_merge(array($table), $chunk, array($not_translated_const))
                    ));
                    foreach ($rows as $oid) {
                        $translated_by_lang[$lang][(int) $oid] = true;
                    }
                }
            }
        }

        // 4. Assemble per-term × per-language state.
        foreach ($term_orig_ids as $tid => $oids) {
            $total = count($oids);
            foreach ($target_langs as $lang) {
                if ($total === 0) {
                    $out[$tid][$lang] = array(
                        'state'        => 'unseen',
                        'total'        => 0,
                        'translated'   => 0,
                        'untranslated' => 0,
                    );
                    continue;
                }

                $done = 0;
                foreach ($oids as $oid) {
                    if (!empty($translated_by_lang[$lang][$oid])) {
                        $done++;
                    }
                }
                $left = max(0, $total - $done);

                if ($done === 0) {
                    $state = 'missing';
                } elseif ($left > 0) {
                    $state = 'outdated';
                } else {
                    $state = 'translated';
                }

                $out[$tid][$lang] = array(
                    'state'        => $state,
                    'total'        => $total,
                    'translated'   => $done,
                    'untranslated' => $left,
                );
            }
        }

        return $out;
    }

    /**
     * Order terms in depth-first parent → child order with `depth` and
     * `ancestor_ids` metadata when the taxonomy is hierarchical.
     *
     * Terms whose parent is not in the given list (for example during a search
     * or status filter) are placed at depth 0 so no matching term is dropped.
     *
     * @param WP_Term[] $terms
     * @param bool      $is_hierarchical
     * @return array<int,array{term:WP_Term,depth:int,ancestor_ids:int[],has_children:bool}>
     */
    public static function order_terms_hierarchically(array $terms, $is_hierarchical) {
        if (!$is_hierarchical || empty($terms)) {
            $flat = array();
            foreach ($terms as $term) {
                $flat[] = array(
                    'term'         => $term,
                    'depth'        => 0,
                    'ancestor_ids' => array(),
                    'has_children' => false,
                );
            }
            return $flat;
        }

        $by_id       = array();
        $children_of = array();
        foreach ($terms as $term) {
            $by_id[(int) $term->term_id] = $term;
        }

        foreach ($terms as $term) {
            $parent_id = (int) $term->parent;
            if ($parent_id > 0 && isset($by_id[$parent_id]) && $parent_id !== (int) $term->term_id) {
                $children_of[$parent_id][] = $term;
            } else {
                $children_of[0][] = $term;
            }
        }

        $ordered = array();
        $visited = array();

        $walk = function ($parent_id, $depth, $ancestors) use (&$walk, &$ordered, &$visited, $children_of) {
            if (empty($children_of[$parent_id])) {
                return;
            }
            foreach ($children_of[$parent_id] as $child) {
                $cid = (int) $child->term_id;
                if (isset($visited[$cid])) {
                    continue;
                }
                $visited[$cid] = true;
                $has_children  = !empty($children_of[$cid]);
                $ordered[]     = array(
                    'term'         => $child,
                    'depth'        => $depth,
                    'ancestor_ids' => $ancestors,
                    'has_children' => $has_children,
                );
                if ($has_children) {
                    $walk($cid, $depth + 1, array_merge($ancestors, array($cid)));
                }
            }
        };

        $walk(0, 0, array());

        // Safety net for any cyclical parent pointers in corrupt DBs.
        foreach ($terms as $term) {
            $cid = (int) $term->term_id;
            if (!isset($visited[$cid])) {
                $ordered[] = array(
                    'term'         => $term,
                    'depth'        => 0,
                    'ancestor_ids' => array(),
                    'has_children' => false,
                );
            }
        }

        return $ordered;
    }

    /**
     * Add plain-text candidates (raw, wptexturized, entity-decoded) for a
     * short label such as `$term->name`.
     *
     * @param array<string,bool> $texts
     * @param string             $value
     */
    private static function add_plain_candidates(array &$texts, $value) {
        $variants = array($value);
        if (function_exists('wptexturize')) {
            $variants[] = wptexturize($value);
        }

        foreach (array_unique($variants) as $v) {
            $trimmed = function_exists('trp_full_trim') ? trp_full_trim($v) : trim($v);
            if ($trimmed !== '') {
                $texts[$trimmed] = true;
                $decoded = html_entity_decode($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded = function_exists('trp_full_trim') ? trp_full_trim($decoded) : trim($decoded);
                if ($decoded !== '') {
                    $texts[$decoded] = true;
                }
            }
        }
    }

    /**
     * Produce rendered HTML variants of a term description or extra block
     * (raw, wpautop, do_shortcode, and `term_description` filter).
     *
     * @param string  $markup
     * @param WP_Term $term
     * @param bool    $is_description
     * @return string[]
     */
    private static function render_variants($markup, WP_Term $term, $is_description) {
        $variants = array($markup);

        if (function_exists('wpautop')) {
            $variants[] = wpautop($markup);
        }

        if (function_exists('do_shortcode') && strpos($markup, '[') !== false) {
            $expanded   = do_shortcode($markup);
            $variants[] = $expanded;
            if (function_exists('wpautop')) {
                $variants[] = wpautop($expanded);
            }
        }

        if ($is_description && function_exists('apply_filters')) {
            /** This filter is documented in wp-includes/category-template.php */
            $filtered   = (string) apply_filters('term_description', $markup, $term->term_id, $term->taxonomy); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
            $variants[] = $filtered;
            if (function_exists('do_shortcode') && strpos($filtered, '[') !== false) {
                $variants[] = do_shortcode($filtered);
            }
        }

        return array_values(array_unique(array_filter($variants, function ($v) {
            return trim((string) $v) !== '';
        })));
    }

    /**
     * Cut HTML variants into trimmed text nodes using TranslatePress's HTML
     * parser (`\TranslatePress\str_get_html` + `trp_full_trim`), matching
     * `LATWAITT_Short_Description_Strings::text_nodes()`.
     *
     * @param array<string,bool> $texts
     * @param string[]           $renders
     */
    private static function add_html_candidates(array &$texts, array $renders) {
        foreach ($renders as $markup) {
            foreach (self::text_nodes($markup) as $node_text) {
                $texts[$node_text] = true;
                $decoded = html_entity_decode($node_text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded = function_exists('trp_full_trim') ? trp_full_trim($decoded) : trim($decoded);
                if ($decoded !== '') {
                    $texts[$decoded] = true;
                }
            }
        }
    }

    /**
     * Trimmed text nodes of an HTML fragment, read with TranslatePress's
     * parser when loaded (or a clean tag-splitting fallback in unit tests).
     *
     * @param string $markup
     * @return string[]
     */
    public static function text_nodes($markup) {
        if (trim($markup) === '') {
            return array();
        }

        if (function_exists('TranslatePress\str_get_html') && function_exists('trp_full_trim')) {
            $html = \TranslatePress\str_get_html(
                $markup,
                true,
                true,
                defined('TRP_DEFAULT_TARGET_CHARSET') ? TRP_DEFAULT_TARGET_CHARSET : 'UTF-8',
                false,
                defined('TRP_DEFAULT_BR_TEXT') ? TRP_DEFAULT_BR_TEXT : "\r\n",
                defined('TRP_DEFAULT_SPAN_TEXT') ? TRP_DEFAULT_SPAN_TEXT : ' '
            );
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

        // Standalone fallback without TranslatePress loaded.
        $cleaned = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $markup);
        $parts   = preg_split('/<[^>]+>/', (string) $cleaned);
        $texts   = array();
        foreach ((array) $parts as $part) {
            $t = trim($part);
            if ($t !== '') {
                $texts[] = $t;
            }
        }
        return $texts;
    }

    /**
     * Media Library attachment IDs referenced by a term (WooCommerce category
     * thumbnail and images embedded in description or extra fragments).
     *
     * @param WP_Term  $term
     * @param string[] $extra_fragments
     * @return int[]
     */
    private static function attachment_ids_for_term(WP_Term $term, array $extra_fragments) {
        $ids = array();

        $thumb_id = (int) get_term_meta($term->term_id, 'thumbnail_id', true);
        if ($thumb_id > 0) {
            $ids[] = $thumb_id;
        }

        $markups = array_merge(array((string) $term->description), $extra_fragments);
        foreach ($markups as $markup) {
            if ($markup === '') {
                continue;
            }
            if (preg_match_all('/\bwp-image-(\d+)\b/', $markup, $m)) {
                $ids = array_merge($ids, array_map('intval', $m[1]));
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));

        return array_values(array_filter($ids, function ($id) {
            return get_post_type($id) === 'attachment';
        }));
    }
}
