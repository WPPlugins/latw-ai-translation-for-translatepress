<?php
/**
 * Media screen: the Media Library's images, seen from the image.
 *
 * Everything here reads. An image's texts (alt, caption, description, title)
 * come from WordPress, are looked up among the originals TranslatePress has
 * already collected (LATWAITT_Image_Strings) and are translated through the
 * ordinary string jobs (LATWAITT_String_Translator::dispatch_string_translation()),
 * so every status guard and every Translate Again width applies unchanged.
 * A text TranslatePress has no original for is reported as "not collected"
 * and is never sent: this plugin translates strings that exist, it does not
 * make TranslatePress collect more.
 *
 * Identical texts are one original however many images carry them, so a
 * translation of a hundred product photos with the same alt text sends that
 * text once.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Media_Translation {

    /** Page sizes the list offers. Anything else is 20. */
    const PAGE_SIZES = array(20, 50, 100);

    /** 'Used in' filter values ('' is every image). */
    const USED_FILTERS = array('', 'products', 'posts', 'pages', 'none');

    /** Status filter values ('' is every image). */
    const STATUS_FILTERS = array('', 'untranslated', 'translated', 'not_collected');

    /** Sort orders. */
    const SORTS = array('newest', 'oldest', 'id', 'file');

    /** Attachment post meta holding the path of the file, relative to uploads. */
    const FILE_META = '_wp_attached_file';

    /** Attachments primed into the caches per query. */
    const PRIME_CHUNK = 200;

    /**
     * Per-request cache of self::used_map().
     *
     * @var array<int,array<string,array<int,true>>>|null
     */
    private static $used_map = null;

    /**
     * Whether the screen can work: it needs TranslatePress's tables.
     *
     * @return bool
     */
    public static function is_available() {
        return LATWAITT_String_Translator::is_st_active();
    }

    /**
     * The target languages the screen shows a column for.
     *
     * @return string[]
     */
    public static function target_languages() {
        return LATWAITT_String_Translator::get_target_languages(
            LATWAITT_String_Translator::TYPE_REGULAR,
            (array) get_option('latwaitt_target_languages', array())
        );
    }

    /**
     * Raw filter input (from the address or from "select all that match")
     * reduced to values the screen knows.
     *
     * @param array $raw used, status, language, s, sort, paged, per_page, ids. Unslashed.
     * @param array $languages The target languages that exist.
     * @return array{used:string,status:string,language:string,s:string,sort:string,paged:int,per_page:int,ids:int[]}
     */
    public static function normalize_args(array $raw, array $languages) {
        // Anything but a scalar (an array in the address) counts as absent.
        $get = function ($key, $default) use ($raw) {
            return isset($raw[$key]) && is_scalar($raw[$key]) ? (string) $raw[$key] : $default;
        };

        $used     = sanitize_key($get('used', ''));
        $status   = sanitize_key($get('status', ''));
        $sort     = sanitize_key($get('sort', 'newest'));
        $language = sanitize_text_field($get('language', ''));
        $per_page = (int) $get('per_page', '20');

        return array(
            'used'     => in_array($used, self::USED_FILTERS, true) ? $used : '',
            'status'   => in_array($status, self::STATUS_FILTERS, true) ? $status : '',
            'language' => in_array($language, $languages, true) ? $language : '',
            's'        => sanitize_text_field($get('s', '')),
            'sort'     => in_array($sort, self::SORTS, true) ? $sort : 'newest',
            'paged'    => max(1, (int) $get('paged', '1')),
            'per_page' => in_array($per_page, self::PAGE_SIZES, true) ? $per_page : 20,
            // Only these images (the screen's self-refresh asking about rows
            // that left a filtered list); empty for all.
            'ids'      => isset($raw['ids']) && is_array($raw['ids'])
                ? array_slice(array_values(array_filter(array_map('absint', $raw['ids']))), 0, 200)
                : array(),
        );
    }

    /* ------------------------------------------------------------------
     * Where an image is used
     * ------------------------------------------------------------------ */

    /**
     * Where each image is used, for the whole site, in three queries.
     *
     * An image counts as used by an item when it is that item's featured
     * image, when it is in a WooCommerce product's gallery
     * (`_product_image_gallery`) or is a variation's image (counted for the
     * product), or when it is attached to the item (the attachment's
     * post_parent). Items are posts, pages and products that are not in the
     * trash.
     *
     * Images a page builder places outside the post content (Elementor and
     * the like keep them in their own data) are NOT counted: that would mean
     * reading every builder's format. The screen says so next to the column.
     *
     * Cached for the request; the result is read for the visible page's
     * counts and, the same map, for the "Used in" filter, so neither runs a
     * query per image.
     *
     * @return array<int,array<string,array<int,true>>> attachment id => 'products'|'posts'|'pages' => item id => true.
     */
    public static function used_map() {
        global $wpdb;

        if (self::$used_map !== null) {
            return self::$used_map;
        }

        $groups = array('post' => 'posts', 'page' => 'pages', 'product' => 'products');
        $map    = array();
        $hidden = array('trash', 'auto-draft');
        $in_h   = implode(', ', array_fill(0, count($hidden), '%s'));

        // Featured images, and variation images (the product is the item).
        $types = array('post', 'page', 'product', 'product_variation');
        $in_t  = implode(', ', array_fill(0, count($types), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT pm.meta_value AS aid, p.ID AS pid, p.post_type, p.post_parent
             FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type IN ({$in_t}) AND p.post_status NOT IN ({$in_h})",
            array_merge(array('_thumbnail_id'), $types, $hidden)
        ), ARRAY_A);

        foreach ($rows as $row) {
            $aid  = (int) $row['aid'];
            $type = (string) $row['post_type'];
            $pid  = (int) $row['pid'];

            if ($type === 'product_variation') {
                $type = 'product';
                $pid  = (int) $row['post_parent'];
            }

            if ($aid > 0 && $pid > 0 && isset($groups[$type])) {
                $map[$aid][$groups[$type]][$pid] = true;
            }
        }

        // Product galleries.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT p.ID AS pid, pm.meta_value AS gallery
             FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_type = %s AND p.post_status NOT IN ({$in_h})",
            array_merge(array('_product_image_gallery', 'product'), $hidden)
        ), ARRAY_A);

        foreach ($rows as $row) {
            foreach (explode(',', (string) $row['gallery']) as $aid) {
                $aid = (int) trim($aid);
                if ($aid > 0) {
                    $map[$aid]['products'][(int) $row['pid']] = true;
                }
            }
        }

        // Attached to an item.
        $attach_types = array('post', 'page', 'product');
        $in_a         = implode(', ', array_fill(0, count($attach_types), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT a.ID AS aid, p.ID AS pid, p.post_type
             FROM {$wpdb->posts} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent
             WHERE a.post_type = %s AND a.post_parent > 0 AND p.post_type IN ({$in_a}) AND p.post_status NOT IN ({$in_h})",
            array_merge(array('attachment'), $attach_types, $hidden)
        ), ARRAY_A);

        foreach ($rows as $row) {
            $map[(int) $row['aid']][$groups[(string) $row['post_type']]][(int) $row['pid']] = true;
        }

        self::$used_map = $map;

        return self::$used_map;
    }

    /**
     * Ids of the images used in a group, or in any group.
     *
     * @param string $group 'products', 'posts', 'pages' or '' for any.
     * @return int[]
     */
    private static function used_ids($group) {
        $ids = array();

        foreach (self::used_map() as $aid => $by_group) {
            if ($group === '' ? !empty($by_group) : !empty($by_group[$group])) {
                $ids[] = (int) $aid;
            }
        }

        return $ids;
    }

    /* ------------------------------------------------------------------
     * The list
     * ------------------------------------------------------------------ */

    /**
     * FROM, WHERE and the values to bind, for the images the filters match.
     *
     * Status filter: in SQL, as the String Translation screen does it. A
     * derived table `x` holds, for every image, how many of its distinct
     * texts TranslatePress has collected (`n_c`, from
     * LATWAITT_Image_Strings::attachment_originals_sql()) and, per chosen
     * language, how many of those have a translation (`n_t{i}`: the highest
     * status among the original's non-retired dictionary rows is not "not
     * translated" — the String Translation screen's rule). Untranslated is
     * "n_c > n_t in some chosen language", translated is "n_c > 0 and
     * n_c = n_t in all of them", not collected is "no collected text although
     * the image has text". The derived table is built once per query over
     * the whole Media Library — the trade-off for filtering without loading
     * attachments into PHP — and only when a status is chosen.
     *
     * @param array    $args      From self::normalize_args().
     * @param string[] $languages The target languages that exist.
     * @return array{from:string,where:string,join_params:array,where_params:array}
     */
    private static function build(array $args, array $languages) {
        global $wpdb;

        $join        = '';
        $join_params = array();
        $where       = array("a.post_type = 'attachment'", "a.post_status <> 'trash'", 'a.post_mime_type LIKE %s');
        $params      = array('image/%');

        if (!empty($args['ids'])) {
            $where[] = 'a.ID IN (' . implode(',', array_map('intval', $args['ids'])) . ')';
        }

        if ($args['s'] !== '') {
            $like    = '%' . $wpdb->esc_like($args['s']) . '%';
            $where[] = "(a.post_title LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} sm WHERE sm.post_id = a.ID AND sm.meta_key IN (%s, %s) AND sm.meta_value LIKE %s))";
            $params  = array_merge($params, array($like, self::FILE_META, LATWAITT_Image_Strings::ALT_META, $like));
        }

        if ($args['used'] !== '') {
            $ids = self::used_ids($args['used'] === 'none' ? '' : $args['used']);
            $csv = implode(',', array_map('intval', $ids));

            if ($args['used'] === 'none') {
                if ($csv !== '') {
                    $where[] = "a.ID NOT IN ({$csv})";
                }
            } else {
                $where[] = $csv !== '' ? "a.ID IN ({$csv})" : '1 = 0';
            }
        }

        if ($args['status'] !== '') {
            $has_text = "(TRIM(a.post_excerpt) <> '' OR TRIM(a.post_content) <> ''"
                . " OR (TRIM(a.post_title) <> '' AND (a.post_title REGEXP '[[:space:]]' OR a.post_title NOT REGEXP '[-0-9_]'))"
                . " OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} hm WHERE hm.post_id = a.ID AND hm.meta_key = %s AND TRIM(hm.meta_value) <> ''))";

            $collected = LATWAITT_Image_Strings::attachment_originals_sql();

            if ($collected === null) {
                // No originals table: nothing is collected.
                $where[] = $args['status'] === 'not_collected' ? $has_text : '1 = 0';
                if ($args['status'] === 'not_collected') {
                    $params[] = LATWAITT_Image_Strings::ALT_META;
                }
            } else {
                $chosen  = $args['language'] !== '' ? array($args['language']) : array_values($languages);
                $select  = 'm.aid, COUNT(*) AS n_c';
                $joins   = '';
                $jparams = array();
                $retired = LATWAITT_TRP_Service::block_type_deprecated();
                $none    = LATWAITT_TRP_Service::status_not_translated();

                foreach ($chosen as $i => $lang) {
                    $table = LATWAITT_TRP_Service::dictionary_table($lang);

                    if ($table === '' || !LATWAITT_TRP_Service::table_exists($table)) {
                        $select .= ", 0 AS n_t{$i}";
                        continue;
                    }

                    $select   .= ", SUM(s{$i}.st IS NOT NULL AND s{$i}.st <> {$none}) AS n_t{$i}";
                    $joins    .= " LEFT JOIN (SELECT original_id, MAX(status) AS st FROM %i WHERE block_type <> {$retired} GROUP BY original_id) s{$i} ON s{$i}.original_id = m.oid";
                    $jparams[] = $table;
                }

                $join = " LEFT JOIN (SELECT {$select} FROM ({$collected['sql']}) m{$joins} GROUP BY m.aid) x ON x.aid = a.ID";
                // Placeholders in the join come in the order the text has them.
                $join_params = array_merge($collected['params'], $jparams);

                $cmp = array();
                foreach (array_keys($chosen) as $i) {
                    $cmp[] = $args['status'] === 'untranslated' ? "x.n_c > x.n_t{$i}" : "x.n_c = x.n_t{$i}";
                }

                if ($args['status'] === 'not_collected') {
                    $where[]  = 'x.aid IS NULL AND ' . $has_text;
                    $params[] = LATWAITT_Image_Strings::ALT_META;
                } elseif (empty($cmp)) {
                    $where[] = '1 = 0';
                } elseif ($args['status'] === 'untranslated') {
                    $where[] = '(x.aid IS NOT NULL AND (' . implode(' OR ', $cmp) . '))';
                } else {
                    $where[] = '(x.aid IS NOT NULL AND ' . implode(' AND ', $cmp) . ')';
                }
            }
        }

        return array(
            'from'         => "FROM {$wpdb->posts} a{$join}",
            'where'        => 'WHERE ' . implode(' AND ', $where),
            'join_params'  => $join_params,
            'where_params' => $params,
        );
    }

    /**
     * How many images the filters match.
     *
     * @param array    $args
     * @param string[] $languages
     * @return int
     */
    public static function count_matching(array $args, array $languages) {
        global $wpdb;

        $q = self::build($args, $languages);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) {$q['from']} {$q['where']}",
            array_merge($q['join_params'], $q['where_params'])
        ));
    }

    /**
     * Ids of the images the filters match, in the chosen order.
     *
     * @param array    $args
     * @param string[] $languages
     * @param int      $limit
     * @param int      $offset
     * @return int[]
     */
    public static function matching_ids(array $args, array $languages, $limit, $offset = 0) {
        global $wpdb;

        $q      = self::build($args, $languages);
        $params = array_merge($q['join_params'], $q['where_params']);

        switch ($args['sort']) {
            case 'oldest':
                $order = 'a.post_date ASC, a.ID ASC';
                break;
            case 'id':
                $order = 'a.ID ASC';
                break;
            case 'file':
                $order    = "(SELECT SUBSTRING_INDEX(fm.meta_value, '/', -1) FROM {$wpdb->postmeta} fm WHERE fm.post_id = a.ID AND fm.meta_key = %s LIMIT 1) ASC, a.ID ASC";
                $params[] = self::FILE_META;
                break;
            default:
                $order = 'a.post_date DESC, a.ID DESC';
        }

        $params[] = max(1, (int) $limit);
        $params[] = max(0, (int) $offset);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT a.ID {$q['from']} {$q['where']} ORDER BY {$order} LIMIT %d OFFSET %d",
            $params
        ));

        return array_map('intval', (array) $ids);
    }

    /**
     * One page of the list with everything the screen shows for it.
     *
     * Queries for a page, whatever its size: the count and the id page (2);
     * the posts and their meta, primed once (2); where the images are used
     * (3, once per request); the originals of all the page's texts (1 per 200
     * texts); one dictionary read per language (1 each); and the strings in
     * flight (1). Nothing runs per image.
     *
     * @param array    $args
     * @param string[] $languages
     * @param array    $active_languages LATWAITT_TRP_Service::get_active_languages().
     * @return array{items:array,total:int,total_pages:int,current_page:int,per_page:int}
     */
    public static function get_page(array $args, array $languages, array $active_languages) {
        $per_page    = (int) $args['per_page'];
        $total       = self::count_matching($args, $languages);
        $total_pages = $total > 0 ? (int) ceil($total / $per_page) : 0;
        $page        = $total_pages > 0 ? min((int) $args['paged'], $total_pages) : 1;

        $result = array(
            'items'        => array(),
            'total'        => $total,
            'total_pages'  => $total_pages,
            'current_page' => $page,
            'per_page'     => $per_page,
        );

        if ($total === 0) {
            return $result;
        }

        $ids = self::matching_ids($args, $languages, $per_page, ($page - 1) * $per_page);
        self::prime($ids);

        $used   = self::used_map();
        $fields = array();
        $texts  = array();

        foreach ($ids as $id) {
            $fields[$id] = LATWAITT_Image_Strings::fields_for_attachment($id);
            foreach ($fields[$id] as $text) {
                if ($text !== '') {
                    $texts[$text] = true;
                }
            }
        }

        // text => original id, for the texts TranslatePress has collected.
        $original_of = empty($texts) ? array() : array_flip(LATWAITT_Image_Strings::lookup_originals(array_keys($texts)));

        $originals = array();
        foreach ($ids as $id) {
            $originals[$id] = array();
            foreach ($fields[$id] as $text) {
                if ($text !== '') {
                    $originals[$id][$text] = isset($original_of[$text]) ? (int) $original_of[$text] : 0;
                }
            }
        }

        $all_originals = array_values(array_unique(array_filter(array_values($original_of))));
        $translated    = array();
        foreach ($languages as $lang) {
            $translated[$lang] = self::translated_originals($lang, $all_originals);
        }

        $active = LATWAITT_String_Translator::get_active_refs('trp_string_job');

        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post instanceof WP_Post) {
                continue;
            }

            $oids      = array_values(array_unique(array_filter(array_values($originals[$id]))));
            $has_texts = !empty($originals[$id]);
            $by_lang   = array();

            foreach ($languages as $lang) {
                $done  = 0;
                $queue = '';

                foreach ($oids as $oid) {
                    if (isset($translated[$lang][$oid])) {
                        $done++;
                    }

                    $ref = LATWAITT_String_Translator::make_id(LATWAITT_String_Translator::TYPE_REGULAR, $oid);
                    if (isset($active[$ref][$lang])) {
                        $status = (string) $active[$ref][$lang];
                        if ($queue === '' || $status === 'in_progress' || $status === 'cloud') {
                            $queue = $status;
                        }
                    }
                }

                if (!$has_texts) {
                    $state = 'none';
                } elseif (empty($oids)) {
                    $state = 'uncollected';
                } elseif ($done === count($oids)) {
                    $state = 'translated';
                } elseif ($done === 0) {
                    $state = 'missing';
                } else {
                    $state = 'outdated';
                }

                $by_lang[] = array(
                    'code'         => $lang,
                    'label'        => isset($active_languages[$lang]['display_name']) ? (string) $active_languages[$lang]['display_name'] : $lang,
                    'state'        => $state,
                    'queue_status' => $queue,
                    'collected'    => count($oids),
                    'translated'   => $done,
                );
            }

            $counts = array();
            foreach (array('products', 'posts', 'pages') as $group) {
                $counts[$group] = isset($used[$id][$group]) ? count($used[$id][$group]) : 0;
            }

            $file = (string) get_post_meta($id, self::FILE_META, true);

            $result['items'][] = array(
                'id'        => $id,
                'title'     => (string) $post->post_title,
                'file'      => $file !== '' ? wp_basename($file) : '',
                'edit_url'  => (string) get_edit_post_link($id, 'raw'),
                'thumbnail' => (string) wp_get_attachment_image($id, 'thumbnail'),
                'alt'       => $fields[$id]['alt'],
                'caption'   => $fields[$id]['caption'],
                'used'      => $counts,
                'langs'     => $by_lang,
            );
        }

        return $result;
    }

    /* ------------------------------------------------------------------
     * Translating
     * ------------------------------------------------------------------ */

    /**
     * Load the posts and the meta of these attachments into the caches with
     * two queries, so reading each one afterwards costs nothing.
     *
     * @param int[] $ids
     */
    public static function prime(array $ids) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        foreach (array_chunk($ids, self::PRIME_CHUNK) as $chunk) {
            get_posts(array(
                'post_type'              => 'attachment',
                'post_status'            => array('inherit', 'publish', 'private', 'draft'),
                'post__in'               => $chunk,
                'posts_per_page'         => count($chunk),
                'orderby'                => 'post__in',
                'no_found_rows'          => true,
                'suppress_filters'       => true,
                'update_post_meta_cache' => true,
                'update_post_term_cache' => false,
            ));
        }
    }

    /**
     * Of these ids, the ones that are images in the Media Library. The ids a
     * request names are checked here, not trusted.
     *
     * @param int[] $ids
     * @return int[]
     */
    public static function image_ids(array $ids) {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $out = array();

        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $rows = $wpdb->get_col($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type LIKE %s AND ID IN ({$in})",
                array_merge(array('image/%'), $chunk)
            ));

            $out = array_merge($out, array_map('intval', (array) $rows));
        }

        return $out;
    }

    /**
     * The TranslatePress originals behind these images' texts.
     *
     * Texts are looked up as a set, so a text shared by many images is one
     * original here: the deduplication Translate does not have to repeat.
     * A text TranslatePress has not collected has no original and is absent.
     *
     * @param int[] $attachment_ids
     * @return array<int,string> original id => text
     */
    public static function originals_for_attachments(array $attachment_ids) {
        self::prime($attachment_ids);

        $texts = LATWAITT_Image_Strings::texts_for_attachments($attachment_ids);

        return empty($texts) ? array() : LATWAITT_Image_Strings::lookup_originals($texts);
    }

    /* ------------------------------------------------------------------
     * Reading translations
     * ------------------------------------------------------------------ */

    /**
     * Which of these originals have a translation in a language: the String
     * Translation screen's rule, that the highest status among the
     * original's non-retired dictionary rows is not "not translated".
     *
     * @param string $lang
     * @param int[]  $original_ids
     * @return array<int,true> original id => true
     */
    private static function translated_originals($lang, array $original_ids) {
        global $wpdb;

        $table = LATWAITT_TRP_Service::dictionary_table($lang);
        if ($table === '' || empty($original_ids) || !LATWAITT_TRP_Service::table_exists($table)) {
            return array();
        }

        $out = array();

        foreach (array_chunk($original_ids, 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only; TranslatePress table, read for an admin screen
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                "SELECT original_id, MAX(status) AS st FROM %i WHERE original_id IN ({$in}) AND block_type <> %d GROUP BY original_id",
                array_merge(array($table), $chunk, array(LATWAITT_TRP_Service::block_type_deprecated()))
            ), ARRAY_A);

            foreach ($rows as $row) {
                if ((int) $row['st'] !== LATWAITT_TRP_Service::status_not_translated()) {
                    $out[(int) $row['original_id']] = true;
                }
            }
        }

        return $out;
    }

    /**
     * The current translation of originals in one language, and who made it.
     *
     * Chosen as the strings preview chooses: a hand correction first, then a
     * machine translation (LATW's when the registry says so), else none.
     *
     * @param string $lang
     * @param int[]  $original_ids
     * @return array<int,array{translation:string,status:string}> original id => ...;
     *         status 'missing', 'machine', 'latw' or 'manual'.
     */
    private static function translations_for_originals($lang, array $original_ids) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        $table = LATWAITT_TRP_Service::dictionary_table($lang);
        $out   = array();

        foreach ($original_ids as $oid) {
            $out[(int) $oid] = array('translation' => '', 'status' => 'missing');
        }

        if (!$query || $table === '' || empty($original_ids) || !LATWAITT_TRP_Service::table_exists($table)) {
            return $out;
        }

        $human = (int) $query->get_constant_human_reviewed();
        $none  = LATWAITT_TRP_Service::status_not_translated();
        $in    = implode(', ', array_fill(0, count($original_ids), '%d'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only; TranslatePress table, read for an admin preview
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT id, original_id, translated, status FROM %i WHERE original_id IN ({$in}) AND block_type <> %d AND status <> %d AND translated <> '' ORDER BY id ASC",
            array_merge(array($table), array_map('intval', $original_ids), array(LATWAITT_TRP_Service::block_type_deprecated(), $none))
        ), ARRAY_A);

        $machine = array();
        foreach ($rows as $row) {
            $oid = (int) $row['original_id'];

            if ((int) $row['status'] === $human) {
                $out[$oid] = array('translation' => (string) $row['translated'], 'status' => 'manual');
            } elseif (!isset($machine[$oid])) {
                $machine[$oid] = $row;
            }
        }

        $latw = empty($machine)
            ? array()
            : LATWAITT_String_Registry::latw_rows(LATWAITT_String_Registry::KIND_REGULAR, $lang, array_map(function ($row) {
                return (int) $row['id'];
            }, $machine));

        foreach ($machine as $oid => $row) {
            if ($out[$oid]['status'] === 'manual') {
                continue;
            }
            $out[$oid] = array(
                'translation' => (string) $row['translated'],
                'status'      => isset($latw[(int) $row['id']]) ? 'latw' : 'machine',
            );
        }

        return $out;
    }

    /**
     * Everything the read-only preview window shows for one image: each of
     * its texts with whether TranslatePress collected it, and in every
     * language the current translation and its status.
     *
     * @param int      $attachment_id
     * @param string[] $languages
     * @param array    $active_languages
     * @return array{title:string,fields:array,langs:array}|null null when it is not an image.
     */
    public static function preview($attachment_id, array $languages, array $active_languages) {
        $ids = self::image_ids(array($attachment_id));
        if (empty($ids)) {
            return null;
        }

        $attachment_id = (int) $ids[0];
        self::prime(array($attachment_id));

        $raw   = LATWAITT_Image_Strings::fields_for_attachment($attachment_id, true);
        $texts = array();
        foreach ($raw as $field => $text) {
            if ($text !== '' && !($field === 'title' && LATWAITT_Image_Strings::is_file_name($text))) {
                $texts[$text] = true;
            }
        }

        $original_of = empty($texts) ? array() : array_flip(LATWAITT_Image_Strings::lookup_originals(array_keys($texts)));
        $oids        = array_values(array_unique(array_map('intval', array_values($original_of))));

        $translations = array();
        foreach ($languages as $lang) {
            $translations[$lang] = self::translations_for_originals($lang, $oids);
        }

        $fields = array();
        foreach ($raw as $field => $text) {
            $skipped = $field === 'title' && $text !== '' && LATWAITT_Image_Strings::is_file_name($text);
            $oid     = ($text !== '' && !$skipped && isset($original_of[$text])) ? (int) $original_of[$text] : 0;

            $by_lang = array();
            foreach ($languages as $lang) {
                $by_lang[$lang] = $oid > 0 ? $translations[$lang][$oid] : array('translation' => '', 'status' => 'missing');
            }

            $fields[] = array(
                'field'        => (string) $field,
                'text'         => $text,
                'file_name'    => $skipped,
                'collected'    => $oid > 0,
                'translations' => $by_lang,
            );
        }

        $langs = array();
        foreach ($languages as $lang) {
            $langs[] = array(
                'code'  => $lang,
                'label' => isset($active_languages[$lang]['display_name']) ? (string) $active_languages[$lang]['display_name'] : $lang,
            );
        }

        $post  = get_post($attachment_id);
        $title = $post instanceof WP_Post && trim((string) $post->post_title) !== '' ? (string) $post->post_title : wp_basename((string) get_post_meta($attachment_id, self::FILE_META, true));

        return array(
            'title'  => $title,
            'fields' => $fields,
            'langs'  => $langs,
        );
    }
}
