<?php
/**
 * Image texts: the strings TranslatePress collected that are an image's alt
 * text, caption, title or description.
 *
 * TranslatePress links a string to a post only when it is a text node inside
 * that post's <trp-post-container>. An image's alt and title are attributes,
 * which it never links, and a WooCommerce gallery or a featured image sits
 * outside the container altogether. So the strings exist in its tables, but
 * no page job carries them and the String Translation screen files them with
 * sidebars and footers.
 *
 * This class finds them without changing what TranslatePress collects or how
 * it renders: it reads a post's images from WordPress (featured image,
 * WooCommerce gallery and variation images, images in the content), reads
 * their texts from the Media Library, and looks those texts up among the
 * originals TranslatePress already has. Only an exact match counts, so a text
 * TranslatePress never collected is never sent — this plugin translates
 * strings that exist, it does not create them.
 *
 * Read-only throughout: nothing here writes to TranslatePress's tables.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Image_Strings {

    /** Attachment post meta holding the alt text. */
    const ALT_META = '_wp_attachment_image_alt';

    /** Originals looked up per query. */
    const LOOKUP_CHUNK = 200;

    /**
     * 'yes' (the default) or 'no': whether a page's image texts travel with
     * it (Settings → Translation → Image Texts).
     */
    const OPTION_WITH_PAGES = 'latwaitt_translate_image_texts';

    /**
     * Per-request cache of self::originals_for_post().
     *
     * @var array<int,array<int,string>>
     */
    private static $post_cache = array();

    /**
     * Per-request cache of the originals column's charset and collation.
     *
     * @var array{0:string,1:string}|null
     */
    private static $collation = null;

    /**
     * Whether page jobs carry the page's image texts.
     *
     * Off, they are neither queued nor counted with the page — a site whose
     * images are about to change translates its descriptions first and the
     * images later, on the String Translation screen ("Appears in: Images").
     * An image text TranslatePress itself counts as page content (a caption
     * inside the content) stays part of the page either way.
     *
     * @return bool
     */
    public static function translate_with_pages() {
        return get_option(self::OPTION_WITH_PAGES, 'yes') !== 'no';
    }

    /**
     * The image texts of a post that TranslatePress has collected, in the
     * order of the post's images.
     *
     * @param int $post_id
     * @return array<int,string> original id => text
     */
    public static function originals_for_post($post_id) {
        $post_id = (int) $post_id;

        if (isset(self::$post_cache[$post_id])) {
            return self::$post_cache[$post_id];
        }

        $texts = self::texts_for_attachments(self::attachment_ids_for_post($post_id));

        self::$post_cache[$post_id] = empty($texts) ? array() : self::lookup_originals($texts);

        return self::$post_cache[$post_id];
    }

    /**
     * The images a post shows: its featured image, a WooCommerce product's
     * gallery and variation images, and the images placed in its content and
     * excerpt (block editor blocks and the classic editor's wp-image-N class).
     *
     * Images a page builder keeps outside post content are not found.
     *
     * @param int $post_id
     * @return int[] Attachment ids, in that order, without duplicates.
     */
    public static function attachment_ids_for_post($post_id) {
        $post = get_post((int) $post_id);

        if (!$post instanceof WP_Post) {
            return array();
        }

        $ids = array((int) get_post_thumbnail_id($post));

        $gallery = (string) get_post_meta($post->ID, '_product_image_gallery', true);
        if ($gallery !== '') {
            $ids = array_merge($ids, array_map('intval', explode(',', $gallery)));
        }

        if ($post->post_type === 'product') {
            $variations = get_posts(array(
                'post_type'        => 'product_variation',
                'post_parent'      => $post->ID,
                'post_status'      => array('publish', 'private'),
                'fields'           => 'ids',
                'posts_per_page'   => -1,
                'suppress_filters' => true,
            ));

            foreach ((array) $variations as $variation_id) {
                $ids[] = (int) get_post_thumbnail_id((int) $variation_id);
            }
        }

        foreach (array((string) $post->post_content, (string) $post->post_excerpt) as $markup) {
            if ($markup === '') {
                continue;
            }

            if (function_exists('parse_blocks') && strpos($markup, '<!-- wp:') !== false) {
                $ids = array_merge($ids, self::block_attachment_ids(parse_blocks($markup)));
            }

            if (preg_match_all('/\bwp-image-(\d+)\b/', $markup, $matches)) {
                $ids = array_merge($ids, array_map('intval', $matches[1]));
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));

        return array_values(array_filter($ids, function ($id) {
            return get_post_type($id) === 'attachment';
        }));
    }

    /**
     * Attachment ids referenced by image, gallery, media & text and cover
     * blocks, nested blocks included.
     *
     * @param array $blocks parse_blocks() output.
     * @return int[]
     */
    private static function block_attachment_ids(array $blocks) {
        $ids = array();

        foreach ($blocks as $block) {
            $attrs = isset($block['attrs']) && is_array($block['attrs']) ? $block['attrs'] : array();

            switch (isset($block['blockName']) ? (string) $block['blockName'] : '') {
                case 'core/image':
                case 'core/cover':
                    if (!empty($attrs['id'])) {
                        $ids[] = (int) $attrs['id'];
                    }
                    break;
                case 'core/gallery':
                    if (!empty($attrs['ids']) && is_array($attrs['ids'])) {
                        $ids = array_merge($ids, array_map('intval', $attrs['ids']));
                    }
                    break;
                case 'core/media-text':
                    if (!empty($attrs['mediaId'])) {
                        $ids[] = (int) $attrs['mediaId'];
                    }
                    break;
            }

            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $ids = array_merge($ids, self::block_attachment_ids($block['innerBlocks']));
            }
        }

        return $ids;
    }

    /**
     * The texts the Media Library holds for these attachments: alt text,
     * caption, description and title. A title that is only a file name
     * ("IMG_2034") is left out — it is not text anybody reads.
     *
     * @param int[] $attachment_ids
     * @return string[] Distinct, trimmed, non-empty.
     */
    public static function texts_for_attachments(array $attachment_ids) {
        $texts = array();

        foreach ($attachment_ids as $attachment_id) {
            foreach (self::fields_for_attachment($attachment_id) as $text) {
                if ($text !== '') {
                    $texts[$text] = true;
                }
            }
        }

        return array_keys($texts);
    }

    /**
     * One image's texts by field, trimmed: 'alt', 'caption', 'description'
     * and 'title', in the order texts_for_attachments() reads them. A field
     * with nothing in it is ''. A title that is only a file name is '' too,
     * unless $keep_file_name asks for it as it is (the Media screen shows it
     * as "not translated" rather than hiding it).
     *
     * Reads through the post and meta caches: a caller that lists many images
     * primes them once (LATWAITT_Media_Translation::prime()) and this adds no
     * query per image.
     *
     * @param int  $attachment_id
     * @param bool $keep_file_name
     * @return array<string,string>
     */
    public static function fields_for_attachment($attachment_id, $keep_file_name = false) {
        $attachment = get_post((int) $attachment_id);
        if (!$attachment instanceof WP_Post) {
            return array();
        }

        $title = trim((string) $attachment->post_title);

        return array(
            'alt'         => trim((string) get_post_meta($attachment->ID, self::ALT_META, true)),
            'caption'     => trim((string) $attachment->post_excerpt),
            'description' => trim((string) $attachment->post_content),
            'title'       => (!$keep_file_name && self::is_file_name($title)) ? '' : $title,
        );
    }

    /**
     * Whether a title is a file name rather than words: no whitespace, and a
     * digit, underscore or hyphen in it. The SQL in self::originals_sql()
     * applies the same rule.
     *
     * @param string $title
     * @return bool
     */
    public static function is_file_name($title) {
        return !preg_match('/\s/u', $title) && preg_match('/[0-9_\-]/', $title);
    }

    /**
     * TranslatePress originals with exactly these texts.
     *
     * Compared as TranslatePress compares them itself
     * (TRP_Query::get_original_string_ids()): byte for byte, through the
     * index on `original`. Shared with LATWAITT_Short_Description_Strings.
     *
     * @param string[] $texts
     * @return array<int,string> original id => text, in the order of $texts.
     */
    public static function lookup_originals(array $texts) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return array();
        }

        $table = $query->get_table_name_for_original_strings();
        if (!LATWAITT_TRP_Service::valid_table_name($table) || !LATWAITT_TRP_Service::table_exists($table)) {
            return array();
        }

        $found = array();
        foreach (array_chunk(array_values($texts), self::LOOKUP_CHUNK) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), 'BINARY %s'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                "SELECT id, original FROM %i WHERE original IN ({$in})",
                array_merge(array($table), $chunk)
            ), ARRAY_A);

            foreach ($rows as $row) {
                $found[(string) $row['original']] = (int) $row['id'];
            }
        }

        $out = array();
        foreach ($texts as $text) {
            if (isset($found[$text])) {
                $out[$found[$text]] = $text;
            }
        }

        return $out;
    }

    /**
     * SQL selecting the id of every TranslatePress original that is the text
     * of some image in the Media Library — the String Translation screen's
     * "Images" filter. Built from the attachment side, so each Media Library
     * text is one lookup on the index on `original`.
     *
     * The Media Library texts are converted to the originals column's own
     * collation: wp_posts, wp_postmeta and TranslatePress's tables can have
     * been created with different ones, and comparing two columns of
     * different collations is an error in MySQL. That comparison finds the
     * candidates through the index; the BINARY one then keeps only exact
     * matches, as self::lookup_originals() does — a case-insensitive
     * collation would otherwise take the alt "Logo collection" for the
     * product title "Logo Collection".
     *
     * @return array{sql:string,params:array}|null null when TranslatePress's
     *         originals table is not there.
     */
    public static function originals_sql() {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return null;
        }

        $table = $query->get_table_name_for_original_strings();
        if (!LATWAITT_TRP_Service::valid_table_name($table) || !LATWAITT_TRP_Service::table_exists($table)) {
            return null;
        }

        list($charset, $collation) = self::original_collation($table);

        $as_original = function ($column) use ($charset, $collation) {
            return $collation !== ''
                ? "CONVERT(TRIM({$column}) USING {$charset}) COLLATE {$collation}"
                : "TRIM({$column})";
        };

        $alt     = $as_original('pm.meta_value');
        $caption = $as_original('ap.post_excerpt');
        $desc    = $as_original('ap.post_content');
        $title   = $as_original('ap.post_title');

        // Same file-name rule as self::is_file_name().
        $sql = "SELECT img_o.id FROM %i img_o INNER JOIN (
                    SELECT {$alt} AS txt FROM {$wpdb->postmeta} pm
                        WHERE pm.meta_key = %s AND pm.meta_value <> ''
                    UNION SELECT {$caption} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_excerpt <> ''
                    UNION SELECT {$desc} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_content <> ''
                    UNION SELECT {$title} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_title <> ''
                          AND (ap.post_title REGEXP '[[:space:]]' OR ap.post_title NOT REGEXP '[-0-9_]')
                ) img_t ON img_o.original = img_t.txt AND BINARY img_o.original = BINARY img_t.txt";

        return array(
            'sql'    => $sql,
            'params' => array($table, self::ALT_META),
        );
    }

    /**
     * SQL selecting (attachment id, original id) for every text of a Media
     * Library image that TranslatePress has collected: the Media screen's
     * status filter and counts are built on it.
     *
     * The same matching as self::originals_sql() — texts converted to the
     * originals column's collation to use the index, then an exact BINARY
     * match — and the same file-name rule as self::is_file_name(); a change
     * to one has to be made in the other. Blank texts never match.
     *
     * @return array{sql:string,params:array}|null null when TranslatePress's
     *         originals table is not there.
     */
    public static function attachment_originals_sql() {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return null;
        }

        $table = $query->get_table_name_for_original_strings();
        if (!LATWAITT_TRP_Service::valid_table_name($table) || !LATWAITT_TRP_Service::table_exists($table)) {
            return null;
        }

        list($charset, $collation) = self::original_collation($table);

        $as_original = function ($column) use ($charset, $collation) {
            return $collation !== ''
                ? "CONVERT(TRIM({$column}) USING {$charset}) COLLATE {$collation}"
                : "TRIM({$column})";
        };

        $alt     = $as_original('pm.meta_value');
        $caption = $as_original('ap.post_excerpt');
        $desc    = $as_original('ap.post_content');
        $title   = $as_original('ap.post_title');

        $sql = "SELECT DISTINCT img_t.aid AS aid, img_o.id AS oid FROM %i img_o INNER JOIN (
                    SELECT pm.post_id AS aid, {$alt} AS txt FROM {$wpdb->postmeta} pm
                        INNER JOIN {$wpdb->posts} ap ON ap.ID = pm.post_id AND ap.post_type = 'attachment'
                        WHERE pm.meta_key = %s AND pm.meta_value <> ''
                    UNION SELECT ap.ID, {$caption} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_excerpt <> ''
                    UNION SELECT ap.ID, {$desc} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_content <> ''
                    UNION SELECT ap.ID, {$title} FROM {$wpdb->posts} ap
                        WHERE ap.post_type = 'attachment' AND ap.post_title <> ''
                          AND (ap.post_title REGEXP '[[:space:]]' OR ap.post_title NOT REGEXP '[-0-9_]')
                ) img_t ON img_o.original = img_t.txt AND BINARY img_o.original = BINARY img_t.txt
                    AND img_t.txt <> ''";

        return array(
            'sql'    => $sql,
            'params' => array($table, self::ALT_META),
        );
    }

    /**
     * The charset and collation of TranslatePress's `original` column,
     * ('', '') when they cannot be read.
     *
     * @param string $table
     * @return array{0:string,1:string}
     */
    private static function original_collation($table) {
        global $wpdb;

        if (self::$collation !== null) {
            return self::$collation;
        }

        self::$collation = array('', '');

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema read, once per request
        $column    = $wpdb->get_row($wpdb->prepare('SHOW FULL COLUMNS FROM %i LIKE %s', $table, 'original'), ARRAY_A);
        $collation = is_array($column) && isset($column['Collation']) ? (string) $column['Collation'] : '';

        if (preg_match('/^([a-z0-9]+)_[a-z0-9_]+$/', $collation, $m)) {
            self::$collation = array($m[1], $collation);
        }

        return self::$collation;
    }

    /**
     * For each text, the title of the first Media Library image it belongs
     * to — the name the String Translation screen shows next to an image
     * text.
     *
     * @param string[] $texts
     * @return array<string,string> text => attachment title; texts of no image are absent.
     */
    public static function attachment_titles_for_texts(array $texts) {
        global $wpdb;

        $texts = array_values(array_unique(array_filter(array_map('strval', $texts), function ($text) {
            return trim($text) !== '';
        })));

        if (empty($texts)) {
            return array();
        }

        $in      = implode(', ', array_fill(0, count($texts), '%s'));
        $matches = array();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
        $alt = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT post_id AS id, meta_value AS txt FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ({$in}) ORDER BY post_id ASC",
            array_merge(array(self::ALT_META), $texts)
        ), ARRAY_A);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
        $fields = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT ID AS id, post_title, post_excerpt, post_content FROM {$wpdb->posts}
             WHERE post_type = 'attachment' AND (post_excerpt IN ({$in}) OR post_content IN ({$in}) OR post_title IN ({$in}))
             ORDER BY ID ASC",
            array_merge($texts, $texts, $texts)
        ), ARRAY_A);

        foreach ($alt as $row) {
            $matches[] = array((int) $row['id'], trim((string) $row['txt']));
        }

        foreach ($fields as $row) {
            foreach (array('post_excerpt', 'post_content', 'post_title') as $field) {
                $matches[] = array((int) $row['id'], trim((string) $row[$field]));
            }
        }

        $wanted = array_flip($texts);
        $out    = array();
        foreach ($matches as $match) {
            list($id, $text) = $match;
            if (isset($wanted[$text]) && !isset($out[$text])) {
                $title      = trim((string) get_the_title($id));
                $out[$text] = $title !== '' ? $title : wp_basename((string) get_attached_file($id));
            }
        }

        return $out;
    }
}
