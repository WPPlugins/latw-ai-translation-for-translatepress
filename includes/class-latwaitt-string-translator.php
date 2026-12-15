<?php
/**
 * TranslatePress string-translation bridge.
 *
 * Keeps the public surface of the Polylang and WPML builds — same method
 * names, same argument order, same array shapes — so the String Translation
 * screen and its AJAX handlers work unchanged on top of TranslatePress.
 *
 * Two kinds of string, both TranslatePress's own:
 *
 *   regular  "dictionary" strings TranslatePress collected from rendered
 *            pages. Originals in trp_original_strings, one row per target
 *            language in trp_dictionary_{default}_{lang}.
 *   gettext  strings themes and plugins pass through __() and friends.
 *            Originals in trp_gettext_original_strings, rows per language in
 *            trp_gettext_{lang}; the "domain" is the text domain.
 *
 * A string is addressed by its original's id with a one-letter type prefix
 * — 'r123' for regular, 'g45' for gettext — because the two kinds number
 * their originals independently and the ids collide. The id is the same in
 * every language, which is what a row on the admin screen needs.
 *
 * Reads narrow on status the way TranslatePress defines it: 0 untranslated,
 * 1 machine, 2 corrected by a person, 4 translated by a language file.
 * Nothing here ever writes a row that is not status 0 — except a Translate
 * Again job, which carries its width in its translation_type and is written
 * through LATWAITT_TRP_Service::writable_statuses() like a page's.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_String_Translator {

    /**
     * Per-language states reported to the admin table. The first four are
     * TranslatePress's own status values; STATUS_COMPLETE is the "has a
     * translation" verdict the shared admin views compare against.
     */
    const STATUS_NOT_TRANSLATED = 0;
    const STATUS_MACHINE        = 1;
    const STATUS_HUMAN          = 2;
    const STATUS_LANGUAGE_FILE  = 4;
    const STATUS_COMPLETE       = 10;

    const TYPE_REGULAR = 'regular';
    const TYPE_GETTEXT = 'gettext';

    /**
     * Text domains left out of the gettext list: this plugin's and the
     * add-on's. TranslatePress collects whatever passes through gettext while
     * a page renders — the label of this plugin's own cron schedule among it —
     * but those strings are admin text no visitor reads, so offering them for
     * translation only adds cost and noise.
     */
    const OWN_TEXT_DOMAINS = array(
        'latw-ai-translation-for-translatepress',
        'latw-ai-translation-for-translatepress-pro',
    );

    /**
     * Status filters the screen offers, beyond the two aggregate ones.
     */
    const STATUS_FILTERS = array(
        'not_translated' => self::STATUS_NOT_TRANSLATED,
        'machine'        => self::STATUS_MACHINE,
        'human'          => self::STATUS_HUMAN,
    );

    /**
     * Where a page string appears, as the screen's "Appears in" filter asks.
     *
     * TranslatePress links a string to a post only when it renders inside
     * that post's <trp-post-container> — the title and the content. Text in
     * a sidebar, a widget, a menu, the header or the footer has no
     * post_parent_id row in trp_original_meta, so no page job ever carries
     * it. PLACEMENT_SHARED lists exactly those strings, less the image texts;
     * PLACEMENT_PAGE the linked ones. PLACEMENT_IMAGES lists the strings that
     * are an image's alt text, caption, title or description in the Media
     * Library (LATWAITT_Image_Strings), linked or not: TranslatePress never
     * links an attribute, so without it an alt text would be filed with the
     * footer. Gettext strings have no placement.
     */
    const PLACEMENT_PAGE   = 'page';
    const PLACEMENT_SHARED = 'shared';
    const PLACEMENT_IMAGES = 'images';

    /**
     * Most strings one "select all that match" request queues. The rest are
     * left for the next run: what is queued drops out of the selection then.
     */
    const BULK_LIMIT = 1000;

    /**
     * Most strings one queue row carries. A larger selection is split into
     * several jobs per language, so no single model request grows with it.
     */
    const JOB_SIZE = 100;

    /**
     * Queue statuses a string batch is in flight with: the same ones the
     * screen shows as queued or translating.
     */
    const ACTIVE_QUEUE_STATUSES = array('pending', 'preparing', 'in_progress', 'queued', 'cloud');

    private static function logger() {
        return LATWAITT()->logger;
    }

    /**
     * Whether string translation is usable.
     *
     * @return bool
     */
    public static function is_st_active() {
        return LATWAITT_TRP_Service::is_trp_active() && LATWAITT_TRP_Service::query() !== null;
    }

    /**
     * String kinds this plugin offers, in display order.
     *
     * @return string[]
     */
    public static function get_string_types() {
        /**
         * Which kinds of TranslatePress string the plugin offers to translate.
         *
         * 'regular' are the strings TranslatePress collects from pages,
         * 'gettext' the ones themes and plugins pass through gettext. Remove
         * one to hide it from the String Translation screen and from the
         * bulk action in TranslatePress's own String Translation editor.
         *
         * @param string[] $types
         */
        $types = (array) apply_filters('latwaitt_string_scope', array(self::TYPE_REGULAR, self::TYPE_GETTEXT));

        return array_values(array_intersect(array(self::TYPE_REGULAR, self::TYPE_GETTEXT), $types));
    }

    /**
     * Split a string id into its kind and original id.
     *
     * @param string $id
     * @return array{0:string,1:int}|null
     */
    public static function parse_id($id) {
        if (!preg_match('/^([rg])(\d+)$/', (string) $id, $m)) {
            return null;
        }

        return array($m[1] === 'g' ? self::TYPE_GETTEXT : self::TYPE_REGULAR, (int) $m[2]);
    }

    /**
     * String id for an original of a kind.
     *
     * @param string $type
     * @param int    $original_id
     * @return string
     */
    public static function make_id($type, $original_id) {
        return ($type === self::TYPE_GETTEXT ? 'g' : 'r') . (int) $original_id;
    }

    /**
     * Distinct gettext text domains. Regular strings have no domain.
     *
     * @return string[]
     */
    public static function get_domains() {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return array();
        }

        $table = $query->get_table_name_for_gettext_original_strings();
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !$query->table_exists($table)) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table, read for one screen render
        $domains = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT domain FROM %i WHERE domain <> \'\' ORDER BY domain ASC', $table));

        return array_values(array_diff(array_map('strval', (array) $domains), self::OWN_TEXT_DOMAINS));
    }

    /**
     * Languages strings are translated from: the site's default language for
     * regular strings, the gettext source language (normally en_US) for
     * gettext.
     *
     * @return string[]
     */
    public static function get_source_languages() {
        if (!self::is_st_active()) {
            return array();
        }

        return array_values(array_unique(array(
            LATWAITT_TRP_Service::get_default_language(),
            LATWAITT_TRP_Service::get_gettext_source_language(),
        )));
    }

    /**
     * Source language of one kind of string.
     *
     * @param string $type
     * @return string
     */
    public static function get_source_language($type) {
        return $type === self::TYPE_GETTEXT
            ? LATWAITT_TRP_Service::get_gettext_source_language()
            : LATWAITT_TRP_Service::get_default_language();
    }

    /**
     * Target languages that apply to a kind of string.
     *
     * Gettext is translated from en_US, so the site's default language is a
     * target too whenever it is not English — a Polish site needs its theme's
     * English strings in Polish. Regular strings are already in the default
     * language.
     *
     * @param string   $type
     * @param string[] $target_langs The site's chosen target languages.
     * @return string[]
     */
    public static function get_target_languages($type, array $target_langs) {
        $known  = array_keys(LATWAITT_TRP_Service::get_active_languages());
        $source = self::get_source_language($type);
        $langs  = array_map('strval', $target_langs);

        if ($type === self::TYPE_GETTEXT) {
            $langs[] = LATWAITT_TRP_Service::get_default_language();
        }

        return array_values(array_filter(array_unique($langs), function ($lang) use ($known, $source) {
            return $lang !== $source && in_array($lang, $known, true);
        }));
    }

    /**
     * Table holding one kind of string for one language, or ''.
     *
     * @param string $type
     * @param string $lang
     * @return string
     */
    private static function language_table($type, $lang) {
        return $type === self::TYPE_GETTEXT
            ? LATWAITT_TRP_Service::gettext_table($lang)
            : LATWAITT_TRP_Service::dictionary_table($lang);
    }

    /**
     * Current translation of a string, or '' when untranslated.
     *
     * @param string $source Source string.
     * @param string $lang   Target language (WordPress locale).
     * @param string $type   'regular' or 'gettext'.
     * @return string
     */
    public static function get_translation($source, $lang, $type = self::TYPE_REGULAR) {
        global $wpdb;

        $table = self::language_table($type, $lang);
        $query = LATWAITT_TRP_Service::query();

        if ($table === '' || !$query || !$query->table_exists($table)) {
            return '';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table, single lookup
        $translation = $wpdb->get_var($wpdb->prepare(
            'SELECT translated FROM %i WHERE original = %s AND status <> %d AND translated <> \'\' ORDER BY status DESC LIMIT 1',
            $table,
            (string) $source,
            LATWAITT_TRP_Service::status_not_translated()
        ));

        return is_string($translation) ? $translation : '';
    }

    /**
     * Write one translation, if the string is still untranslated.
     *
     * @param string $source      Source string.
     * @param string $lang        Target language.
     * @param string $translation Translated string.
     * @param string $string_id   String id ('r123' / 'g45'); resolves the row
     *                            when given, otherwise the source text does.
     * @return bool Whether a row was written.
     */
    public static function save_translation($source, $lang, $translation, $string_id = '') {
        $parsed = $string_id !== '' ? self::parse_id($string_id) : null;
        $type   = $parsed ? $parsed[0] : self::TYPE_REGULAR;

        $row_ids = $parsed
            ? self::get_row_ids($type, array($parsed[1]), $lang)
            : self::get_row_ids_by_text($type, (string) $source, $lang);

        if (empty($row_ids)) {
            return false;
        }

        $rows = array_fill_keys($row_ids, (string) $translation);

        $written = $type === self::TYPE_GETTEXT
            ? LATWAITT_TRP_Service::save_gettext_translations($lang, $rows)
            : LATWAITT_TRP_Service::save_dictionary_translations($lang, $rows);

        return !is_wp_error($written) && $written > 0;
    }

    /**
     * Untranslated row ids in a language for a set of originals.
     *
     * For regular strings, rows TranslatePress has not created yet (a page
     * never rendered in that language) are created first through its own
     * insert_strings(), so every original has a row to write to.
     *
     * @param string $type
     * @param int[]  $original_ids
     * @param string $lang
     * @return int[] row id list; row ids map back to originals in the job hints.
     */
    public static function get_row_ids($type, array $original_ids, $lang) {
        $map = self::get_row_map($type, $original_ids, $lang);

        return array_keys($map);
    }

    /**
     * Rows a job should carry in a language for a set of originals, as
     * row id => original id.
     *
     * Normally the untranslated rows only. Translate Again widens what is
     * collected exactly as it does for a page
     * (LATWAITT_TRP_Service::page_statuses()): MODE_AGAIN_MACHINE adds the
     * machine translations and, like a page job, leaves out a string whose
     * original carries a hand correction in another row — the save would skip
     * it, so it is not paid for; MODE_AGAIN_KEEP_LATW does the same and also
     * leaves out every row whose translation LATW wrote
     * (LATWAITT_String_Registry); MODE_AGAIN takes every row.
     *
     * @param string $type
     * @param int[]  $original_ids
     * @param string $lang
     * @param string $again_mode '', LATWAITT_TRP_Service::MODE_AGAIN, MODE_AGAIN_MACHINE
     *                           or MODE_AGAIN_KEEP_LATW.
     * @return array<int,int>
     */
    public static function get_row_map($type, array $original_ids, $lang, $again_mode = '') {
        global $wpdb;

        $query        = LATWAITT_TRP_Service::query();
        $original_ids = array_values(array_unique(array_filter(array_map('intval', $original_ids))));
        $table        = self::language_table($type, $lang);

        if (!$query || empty($original_ids) || $table === '') {
            return array();
        }

        if ($type === self::TYPE_REGULAR) {
            self::ensure_dictionary_rows($original_ids, $lang);
        }

        if (!$query->table_exists($table)) {
            return array();
        }

        $statuses = LATWAITT_TRP_Service::page_statuses($again_mode);

        $placeholders        = implode(', ', array_fill(0, count($original_ids), '%d'));
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%d'));
        $block_filter        = $type === self::TYPE_REGULAR ? 'AND d.block_type <> 2' : '';

        // Machine-only Translate Again keeps every hand correction: an
        // original that has one in some row is not collected at all.
        $keep_corrections = $type === self::TYPE_REGULAR && LATWAITT_TRP_Service::again_keeps_corrections($again_mode);
        $correction_join  = $keep_corrections
            ? 'LEFT JOIN (SELECT original_id FROM %i WHERE status = %d GROUP BY original_id) h ON h.original_id = d.original_id'
            : '';
        $correction_where = $keep_corrections ? 'AND h.original_id IS NULL' : '';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders and fixed fragments only
        $sql = "SELECT d.id, d.original_id FROM %i d
                {$correction_join}
                WHERE d.original_id IN ({$placeholders})
                  AND d.status IN ({$status_placeholders})
                  {$block_filter}
                  {$correction_where}
                ORDER BY d.id ASC";

        $params = array($table);
        if ($keep_corrections) {
            $params[] = $table;
            $params[] = (int) $query->get_constant_human_reviewed();
        }
        $params = array_merge($params, $original_ids, $statuses);

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        $map = array();
        foreach ((array) $rows as $row) {
            $map[(int) $row['id']] = (int) $row['original_id'];
        }

        if ($again_mode === LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW) {
            $map = LATWAITT_String_Registry::without_latw_rows(
                $type === self::TYPE_GETTEXT ? LATWAITT_String_Registry::KIND_GETTEXT : LATWAITT_String_Registry::KIND_REGULAR,
                $lang,
                $map
            );
        }

        return $map;
    }

    /**
     * Untranslated row ids whose original is exactly this text.
     *
     * @param string $type
     * @param string $source
     * @param string $lang
     * @return int[]
     */
    private static function get_row_ids_by_text($type, $source, $lang) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        $table = self::language_table($type, $lang);

        if (!$query || $table === '' || $source === '' || !$query->table_exists($table)) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table, single lookup
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE original = %s AND status = %d',
            $table,
            $source,
            (int) $query->get_constant_not_translated()
        ));

        return array_map('intval', (array) $ids);
    }

    /**
     * Create the target-language dictionary rows TranslatePress has not
     * created yet for these originals.
     *
     * Public for LATWAITT_TRP_Service::save_corrections(), which needs a row
     * to write a correction onto.
     *
     * @param int[]  $original_ids
     * @param string $lang
     */
    public static function ensure_dictionary_rows(array $original_ids, $lang) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        $table = LATWAITT_TRP_Service::dictionary_table($lang);

        if (!$query || $table === '' || empty($original_ids)) {
            return;
        }

        $query->check_table(LATWAITT_TRP_Service::get_default_language(), $lang);

        if (!$query->table_exists($table)) {
            return;
        }

        $originals    = $query->get_table_name_for_original_strings();
        $placeholders = implode(', ', array_fill(0, count($original_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT o.original
                FROM %i o
                LEFT JOIN (SELECT original_id FROM %i GROUP BY original_id) have ON have.original_id = o.id
                WHERE o.id IN ({$placeholders})
                  AND have.original_id IS NULL";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $missing = $wpdb->get_col($wpdb->prepare($sql, array_merge(array($originals, $table), $original_ids)));

        $missing = array_values(array_filter(array_map('strval', (array) $missing), function ($text) {
            return trim($text) !== '';
        }));

        if (!empty($missing)) {
            $query->insert_strings($missing, $lang);
        }
    }

    /**
     * Strings for a set of ids, preserving the requested order.
     *
     * @param string[] $ids
     * @return array<string,array{id:string,type:string,original_id:int,language:string,context:string,name:string,value:string}>
     */
    public static function get_strings_by_ids($ids) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return array();
        }

        $by_type = array(self::TYPE_REGULAR => array(), self::TYPE_GETTEXT => array());
        foreach ((array) $ids as $id) {
            $parsed = self::parse_id($id);
            if ($parsed) {
                $by_type[$parsed[0]][] = $parsed[1];
            }
        }

        $found = array();

        if (!empty($by_type[self::TYPE_REGULAR])) {
            $placeholders = implode(', ', array_fill(0, count($by_type[self::TYPE_REGULAR]), '%d'));

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $sql = "SELECT id, original FROM %i WHERE id IN ({$placeholders})";

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
            $rows   = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($query->get_table_name_for_original_strings()), $by_type[self::TYPE_REGULAR])), ARRAY_A);
            $titles = self::get_post_titles_for_originals(array_map('intval', wp_list_pluck((array) $rows, 'id')));

            foreach ((array) $rows as $row) {
                $sid         = self::make_id(self::TYPE_REGULAR, $row['id']);
                $found[$sid] = array(
                    'id'          => $sid,
                    'type'        => self::TYPE_REGULAR,
                    'original_id' => (int) $row['id'],
                    'language'    => self::get_source_language(self::TYPE_REGULAR),
                    'context'     => __('Page content', 'latw-ai-translation-for-translatepress'),
                    'name'        => isset($titles[(int) $row['id']]) ? $titles[(int) $row['id']] : '',
                    'value'       => (string) $row['original'],
                );
            }
        }

        if (!empty($by_type[self::TYPE_GETTEXT])) {
            $placeholders = implode(', ', array_fill(0, count($by_type[self::TYPE_GETTEXT]), '%d'));

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $sql = "SELECT id, original, domain, context FROM %i WHERE id IN ({$placeholders})";

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
            $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($query->get_table_name_for_gettext_original_strings()), $by_type[self::TYPE_GETTEXT])), ARRAY_A);

            foreach ((array) $rows as $row) {
                $sid         = self::make_id(self::TYPE_GETTEXT, $row['id']);
                $found[$sid] = array(
                    'id'          => $sid,
                    'type'        => self::TYPE_GETTEXT,
                    'original_id' => (int) $row['id'],
                    'language'    => self::get_source_language(self::TYPE_GETTEXT),
                    'context'     => (string) $row['domain'],
                    'name'        => self::gettext_context($row['context']),
                    'value'       => (string) $row['original'],
                );
            }
        }

        $ordered = array();
        foreach ((array) $ids as $id) {
            if (isset($found[(string) $id])) {
                $ordered[(string) $id] = $found[(string) $id];
            }
        }

        return $ordered;
    }

    /**
     * The first post each regular original was seen on, as a title — the
     * nearest thing a TranslatePress string has to a name.
     *
     * Every original linked to a post has an entry, its title '' when the
     * post has none; an original with no entry is not tied to any page
     * (self::PLACEMENT_SHARED).
     *
     * @param int[] $original_ids
     * @return array<int,string> original id => post title
     */
    private static function get_post_titles_for_originals(array $original_ids) {
        global $wpdb;

        $query        = LATWAITT_TRP_Service::query();
        $original_ids = array_values(array_unique(array_filter(array_map('intval', $original_ids))));

        if (!$query || empty($original_ids)) {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($original_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT original_id, MIN(CAST(meta_value AS UNSIGNED)) AS post_id
                FROM %i
                WHERE meta_key = %s AND original_id IN ({$placeholders})
                GROUP BY original_id";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(
            array($query->get_table_name_for_original_meta(), $query->get_meta_key_for_post_parent_id()),
            $original_ids
        )), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $out[(int) $row['original_id']] = (string) get_the_title((int) $row['post_id']);
        }

        return $out;
    }

    /**
     * Filtered, paginated string list for the admin table.
     *
     * @param array $args {
     *   @type string   $type         'regular' (default) or 'gettext'.
     *   @type string   $domain       Gettext text domain, '' for all.
     *   @type string   $source_lang  Kept for signature parity.
     *   @type string   $status       'untranslated_any' | 'translated_all' |
     *                                'not_translated' | 'machine' | 'human' | ''.
     *   @type string   $language     Narrow the status filter to one target
     *                                language; '' applies it to any.
     *   @type string   $search       Matches the original text.
     *   @type string   $placement    Regular strings only: self::PLACEMENT_PAGE,
     *                                self::PLACEMENT_SHARED, self::PLACEMENT_IMAGES
     *                                or '' for all.
     *   @type string[] $target_langs The site's target languages.
     *   @type int[]    $ids          Only these original ids; empty for all.
     *   @type string   $orderby      'string' (the original text), 'domain'
     *                                (gettext only) or '' (newest first).
     *   @type string   $order        'asc' or 'desc'; only with $orderby.
     *   @type int      $page
     *   @type int      $per_page
     * }
     * @return array{items:array,total:int,total_pages:int,current_page:int,per_page:int}
     */
    public static function get_strings($args = array()) {
        global $wpdb;

        $args     = self::list_args($args);
        $page     = max(1, (int) $args['page']);
        $per_page = max(1, (int) $args['per_page']);

        $empty = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => $page,
            'per_page'     => $per_page,
        );

        $list = self::list_query($args);
        if ($list === null) {
            return $empty;
        }

        $type  = $list['type'];
        $langs = $list['langs'];

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound below
        $count_sql = "SELECT COUNT(*) FROM ({$list['inner']}) x WHERE {$list['status_sql']}";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments above, values bound through prepare()
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $list['params']));

        if ($total === 0) {
            return $empty;
        }

        $order_sql = self::order_sql($args, $type);

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound below
        $list_sql = "SELECT * FROM ({$list['inner']}) x WHERE {$list['status_sql']} ORDER BY {$order_sql} LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments above, values bound through prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare($list_sql, array_merge($list['params'], array($per_page, ($page - 1) * $per_page))), ARRAY_A);

        $original_ids = array_map('intval', wp_list_pluck($rows, 'id'));
        $translations = array();
        foreach ($langs as $lang) {
            $translations[$lang] = self::get_translations_for_originals($type, $original_ids, $lang);
        }

        $titles = $type === self::TYPE_REGULAR ? self::get_post_titles_for_originals($original_ids) : array();
        $images = $type === self::TYPE_REGULAR ? LATWAITT_Image_Strings::attachment_titles_for_texts(wp_list_pluck($rows, 'original')) : array();
        $source = self::get_source_language($type);

        $items = array();
        foreach ($rows as $row) {
            $original_id = (int) $row['id'];
            $existing    = array();
            $completed   = 0;

            foreach ($langs as $lang) {
                if (!isset($translations[$lang][$original_id])) {
                    continue;
                }

                $completed++;
                $existing[$lang] = array(
                    'status'     => self::STATUS_COMPLETE,
                    'trp_status' => (int) $translations[$lang][$original_id]['status'],
                    'value'      => (string) $translations[$lang][$original_id]['translated'],
                );
            }

            $items[] = array(
                'id'                    => self::make_id($type, $original_id),
                'type'                  => $type,
                'original_id'           => $original_id,
                'language'              => $source,
                'context'               => $type === self::TYPE_GETTEXT ? (string) $row['domain'] : __('Page content', 'latw-ai-translation-for-translatepress'),
                'name'                  => $type === self::TYPE_GETTEXT ? self::gettext_context($row['context']) : (isset($titles[$original_id]) ? $titles[$original_id] : ''),
                // A page string TranslatePress never linked to a post: a
                // sidebar, a menu, the header, the footer.
                'shared'                => $type === self::TYPE_REGULAR && !isset($titles[$original_id]),
                // The Media Library image this is the alt text, caption, title
                // or description of; '' when it is none.
                'image'                 => isset($images[trim((string) $row['original'])]) ? $images[trim((string) $row['original'])] : '',
                'value'                 => (string) $row['original'],
                'multiline'             => strpos((string) $row['original'], "\n") !== false,
                'status'                => $completed > 0 ? self::STATUS_COMPLETE : self::STATUS_NOT_TRANSLATED,
                'existing_translations' => $existing,
            );
        }

        self::logger()->debug('String_Translator::get_strings result', array(
            'type'     => $type,
            'total'    => $total,
            'returned' => count($items),
            'page'     => $page,
        ));

        return array(
            'items'        => $items,
            'total'        => $total,
            'total_pages'  => (int) ceil($total / $per_page),
            'current_page' => $page,
            'per_page'     => $per_page,
        );
    }

    /**
     * Every string id that matches the same filters get_strings() takes,
     * newest first, for the screen's "select all that match".
     *
     * @param array $args  As get_strings(); page and per_page are ignored.
     * @param int   $limit Most ids returned.
     * @return string[] Typed ids ('r123' / 'g45').
     */
    public static function get_matching_ids($args, $limit) {
        global $wpdb;

        $list  = self::list_query(self::list_args($args));
        $limit = max(1, (int) $limit);

        if ($list === null) {
            return array();
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound below
        $sql = "SELECT x.id FROM ({$list['inner']}) x WHERE {$list['status_sql']} ORDER BY x.id DESC LIMIT %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments above, values bound through prepare()
        $ids = (array) $wpdb->get_col($wpdb->prepare($sql, array_merge($list['params'], array($limit))));

        $type = $list['type'];

        return array_map(function ($id) use ($type) {
            return self::make_id($type, (int) $id);
        }, $ids);
    }

    /**
     * The ORDER BY of get_strings(), picked from a fixed list and never built
     * from the request. The id keeps the order total, so a page never repeats
     * or skips a row.
     *
     * @param array  $args From list_args().
     * @param string $type self::TYPE_REGULAR or self::TYPE_GETTEXT.
     * @return string
     */
    private static function order_sql(array $args, $type) {
        $direction = strtolower((string) $args['order']) === 'asc' ? 'ASC' : 'DESC';

        if ($args['orderby'] === 'string') {
            return "x.original {$direction}, x.id {$direction}";
        }

        // Page strings have no domain to sort by.
        if ($args['orderby'] === 'domain' && $type === self::TYPE_GETTEXT) {
            return "x.domain {$direction}, x.id {$direction}";
        }

        return 'x.id DESC';
    }

    /**
     * get_strings() arguments with their defaults.
     *
     * @param array $args
     * @return array
     */
    private static function list_args($args) {
        return wp_parse_args($args, array(
            'type'         => self::TYPE_REGULAR,
            'domain'       => '',
            'source_lang'  => '',
            'status'       => '',
            'language'     => '',
            'search'       => '',
            'placement'    => '',
            'show_noise'   => false,
            'target_langs' => array(),
            'ids'          => array(), // Only these original ids, when not empty.
            'orderby'      => '',
            'order'        => 'desc',
            'page'         => 1,
            'per_page'     => 20,
        ));
    }

    /**
     * The filtered list as SQL, shared by get_strings() and
     * get_matching_ids(): one row per original with its highest status in
     * each target language (st_0, st_1, …) and the WHERE over those.
     *
     * @param array $args From list_args().
     * @return array{type:string,langs:string[],inner:string,params:array,status_sql:string}|null
     *         null when there is nothing to list.
     */
    private static function list_query(array $args) {
        global $wpdb;

        $type  = $args['type'] === self::TYPE_GETTEXT ? self::TYPE_GETTEXT : self::TYPE_REGULAR;
        $query = LATWAITT_TRP_Service::query();

        if (!self::is_st_active() || !in_array($type, self::get_string_types(), true)) {
            return null;
        }

        $langs = self::get_target_languages($type, (array) $args['target_langs']);

        if ($args['language'] !== '') {
            $langs = in_array($args['language'], $langs, true) ? array((string) $args['language']) : array();
        }

        $originals = $type === self::TYPE_GETTEXT
            ? $query->get_table_name_for_gettext_original_strings()
            : $query->get_table_name_for_original_strings();

        if (!preg_match('/^[A-Za-z0-9_]+$/', $originals) || !$query->table_exists($originals)) {
            return null;
        }

        // One aggregate per language — the highest status any row of the
        // original carries there. Joined as derived tables because the
        // language tables have no index on original_id (see
        // LATWAITT_TRP_Service::translated_originals_sql()).
        $joins   = '';
        $columns = '';
        $params  = array($originals);

        foreach (array_values($langs) as $i => $lang) {
            $table = self::language_table($type, $lang);

            if ($table === '' || !$query->table_exists($table)) {
                $columns .= ", NULL AS st_{$i}";
                continue;
            }

            $block_filter = $type === self::TYPE_REGULAR ? 'WHERE block_type <> 2' : '';
            $joins       .= " LEFT JOIN (SELECT original_id, MAX(status) AS st FROM %i {$block_filter} GROUP BY original_id) s{$i} ON s{$i}.original_id = o.id";
            $columns     .= ", s{$i}.st AS st_{$i}";
            $params[]     = $table;
        }

        $where = 'WHERE 1 = 1';

        if ($type === self::TYPE_GETTEXT) {
            $where .= ' AND o.domain NOT IN (' . implode(', ', array_fill(0, count(self::OWN_TEXT_DOMAINS), '%s')) . ')';
            $params = array_merge($params, self::OWN_TEXT_DOMAINS);
        }

        if ($type === self::TYPE_GETTEXT && $args['domain'] !== '') {
            $where   .= ' AND o.domain = %s';
            $params[] = (string) $args['domain'];
        }

        $only_ids = array_values(array_filter(array_map('absint', (array) $args['ids'])));
        if (!empty($only_ids)) {
            $where .= ' AND o.id IN (' . implode(', ', array_fill(0, count($only_ids), '%d')) . ')';
            $params = array_merge($params, $only_ids);
        }

        if ($args['search'] !== '') {
            $where   .= ' AND o.original LIKE %s';
            $params[] = '%' . $wpdb->esc_like((string) $args['search']) . '%';
        }

        // Transient / non-translatable noise (raw URLs, asset paths, generated
        // timestamps, pure numbers) is left out of page-string listings and
        // bulk selection by default; the screen offers a toggle to reveal them.
        if ($type === self::TYPE_REGULAR && empty($args['show_noise'])) {
            $noise  = LATWAITT_String_Filter::exclude_noise_sql('o.original');
            $where .= ' AND ' . $noise['sql'];
            $params = array_merge($params, $noise['params']);
        }

        // Linked to a page or not: whether TranslatePress recorded a
        // post_parent_id for the original (see self::PLACEMENT_SHARED).
        // trp_original_meta is indexed on original_id.
        $placement = (string) $args['placement'];

        // An image's text, or (for "shared") not one.
        if ($type === self::TYPE_REGULAR && in_array($placement, array(self::PLACEMENT_IMAGES, self::PLACEMENT_SHARED), true)) {
            $image_sql = LATWAITT_Image_Strings::originals_sql();

            if ($image_sql !== null) {
                $where .= ' AND o.id ' . ($placement === self::PLACEMENT_SHARED ? 'NOT ' : '') . 'IN (' . $image_sql['sql'] . ')';
                $params = array_merge($params, $image_sql['params']);
            } elseif ($placement === self::PLACEMENT_IMAGES) {
                $where .= ' AND 1 = 0';
            }
        }
        if ($type === self::TYPE_REGULAR && in_array($placement, array(self::PLACEMENT_PAGE, self::PLACEMENT_SHARED), true)) {
            $meta_table = $query->get_table_name_for_original_meta();

            if (preg_match('/^[A-Za-z0-9_]+$/', $meta_table) && $query->table_exists($meta_table)) {
                $where   .= ' AND ' . ($placement === self::PLACEMENT_SHARED ? 'NOT ' : '') . 'EXISTS (SELECT 1 FROM %i m WHERE m.original_id = o.id AND m.meta_key = %s)';
                $params[] = $meta_table;
                $params[] = $query->get_meta_key_for_post_parent_id();
            } elseif ($placement === self::PLACEMENT_PAGE) {
                // No meta table: nothing is linked to a page.
                $where .= ' AND 1 = 0';
            }
        }

        $select_extra = $type === self::TYPE_GETTEXT ? ', o.domain, o.context' : '';

        return array(
            'type'       => $type,
            'langs'      => $langs,
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound by the caller
            'inner'      => "SELECT o.id, o.original{$select_extra}{$columns} FROM %i o {$joins} {$where}",
            'params'     => $params,
            'status_sql' => self::status_condition((string) $args['status'], count($langs)),
        );
    }

    /**
     * A gettext context as people read it.
     *
     * TranslatePress stores "no context" as the literal 'trp_context', which
     * would otherwise show on the screen and travel to the model as a hint.
     *
     * @param string|null $context
     * @return string
     */
    private static function gettext_context($context) {
        $context = (string) $context;

        return $context === 'trp_context' ? '' : $context;
    }

    /**
     * WHERE fragment over the st_{i} columns get_strings() selects.
     *
     * A NULL status means the language has no row for the string at all,
     * which is as untranslated as a 0.
     *
     * @param string $status
     * @param int    $lang_count
     * @return string
     */
    private static function status_condition($status, $lang_count) {
        if ($lang_count === 0 || $status === '') {
            return '1 = 1';
        }

        $parts = array();

        for ($i = 0; $i < $lang_count; $i++) {
            switch ($status) {
                case 'untranslated_any':
                case 'not_translated':
                    $parts[] = "(x.st_{$i} IS NULL OR x.st_{$i} = 0)";
                    break;
                case 'translated_all':
                    $parts[] = "(x.st_{$i} IS NOT NULL AND x.st_{$i} <> 0)";
                    break;
                case 'machine':
                    $parts[] = "x.st_{$i} = " . self::STATUS_MACHINE;
                    break;
                case 'human':
                    $parts[] = "x.st_{$i} = " . self::STATUS_HUMAN;
                    break;
                default:
                    return '1 = 1';
            }
        }

        return '(' . implode($status === 'translated_all' ? ' AND ' : ' OR ', $parts) . ')';
    }

    /**
     * Existing translations of a page of originals in one language.
     *
     * @param string $type
     * @param int[]  $original_ids
     * @param string $lang
     * @return array<int,array{translated:string,status:int}> original id => best row
     */
    private static function get_translations_for_originals($type, array $original_ids, $lang) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        $table = self::language_table($type, $lang);

        if (!$query || empty($original_ids) || $table === '' || !$query->table_exists($table)) {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($original_ids), '%d'));

        // Plural gettext rows share an original; plural form 0 is the one shown.
        $order = $type === self::TYPE_GETTEXT ? 'plural_form ASC, status DESC' : 'status DESC';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders and a fixed ORDER BY only
        $sql = "SELECT original_id, translated, status FROM %i
                WHERE original_id IN ({$placeholders}) AND status <> %d AND translated <> ''
                ORDER BY {$order}";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table), $original_ids, array(LATWAITT_TRP_Service::status_not_translated()))), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $id = (int) $row['original_id'];
            if (!isset($out[$id])) {
                $out[$id] = array(
                    'translated' => (string) $row['translated'],
                    'status'     => (int) $row['status'],
                );
            }
        }

        return $out;
    }

    /**
     * Queue batch jobs per kind for the given strings in one language.
     *
     * The source language comes from the kind of string — the default
     * language for regular strings, the gettext source for gettext — so
     * $source_lang is only checked, never trusted.
     *
     * A string already in a job for this language (self::get_active_refs())
     * is left out: the String Translation screen disables its language box,
     * and this is the server-side half of that gate — "select all that
     * match" sends no boxes at all. More than self::JOB_SIZE strings of a
     * kind are split into several jobs, a string's plural forms always
     * staying together.
     *
     * @param string[] $string_ids
     * @param string   $source_lang
     * @param string   $target_lang
     * @param string   $again_mode  '' for the untranslated strings only, or
     *                              Translate Again: LATWAITT_TRP_Service::MODE_AGAIN_MACHINE
     *                              (machine translations, hand corrections kept),
     *                              MODE_AGAIN_KEEP_LATW (the same, LATW's own
     *                              translations kept too) or MODE_AGAIN
     *                              (everything).
     * @return int[]|WP_Error Queue row ids.
     */
    public static function dispatch_string_translation($string_ids, $source_lang, $target_lang, $again_mode = '') {
        if (!self::is_st_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        if (empty($target_lang)) {
            return new WP_Error('bad_langs', __('Source and target language must differ.', 'latw-ai-translation-for-translatepress'));
        }

        $again_mode = LATWAITT_TRP_Service::valid_again_mode($again_mode);

        $strings = self::get_strings_by_ids($string_ids);
        if (empty($strings)) {
            return new WP_Error('empty_batch', __('No strings selected.', 'latw-ai-translation-for-translatepress'));
        }

        $by_type = array();
        $meta    = array();
        foreach ($strings as $sid => $entry) {
            if (!in_array($entry['type'], self::get_string_types(), true)) {
                continue;
            }

            $by_type[$entry['type']][] = $entry['original_id'];
            $meta[$entry['type']][$entry['original_id']] = $entry;
        }

        $created = array();
        $errors  = array();
        $busy    = 0;

        foreach ($by_type as $type => $original_ids) {
            if ($target_lang === self::get_source_language($type)) {
                continue;
            }

            $active   = self::get_active_refs($type === self::TYPE_GETTEXT ? 'trp_gettext_job' : 'trp_string_job');
            $map      = self::get_row_map($type, $original_ids, $target_lang, $again_mode);
            $hints    = array();
            $grouped  = array();

            foreach ($map as $row_id => $original_id) {
                $ref = self::make_id($type, $original_id);

                if (isset($active[$ref][$target_lang])) {
                    $busy++;
                    continue;
                }

                $entry          = isset($meta[$type][$original_id]) ? $meta[$type][$original_id] : array();
                $hints[$row_id] = array(
                    'ref'  => $ref,
                    'hint' => trim((isset($entry['context']) ? $entry['context'] : '') . ' / ' . (isset($entry['name']) ? $entry['name'] : ''), ' /'),
                );
                $grouped[$original_id][] = $row_id;
            }

            foreach (array_chunk($grouped, self::JOB_SIZE) as $chunk) {
                $row_ids = array();
                foreach ($chunk as $original_rows) {
                    $row_ids = array_merge($row_ids, $original_rows);
                }

                $result = $type === self::TYPE_GETTEXT
                    ? LATWAITT_TRP_Service::dispatch_gettext_translation($row_ids, $target_lang, 'on-demand', $hints, $again_mode)
                    : LATWAITT_TRP_Service::dispatch_string_translation($row_ids, $target_lang, 'on-demand', $hints, $again_mode);

                if (is_wp_error($result)) {
                    $errors[] = $result;
                    continue;
                }

                $created = array_merge($created, $result);
            }
        }

        if (!empty($created)) {
            return $created;
        }

        if (!empty($errors)) {
            return $errors[0];
        }

        if ($busy > 0) {
            return new WP_Error('empty_batch', __('The selected strings are already queued or being translated in this language.', 'latw-ai-translation-for-translatepress'));
        }

        if ($again_mode === LATWAITT_TRP_Service::MODE_AGAIN_MACHINE) {
            return new WP_Error('empty_batch', __('None of the selected strings has a machine translation to replace in this language. Translations corrected by hand are kept.', 'latw-ai-translation-for-translatepress'));
        }

        if ($again_mode === LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW) {
            return new WP_Error('empty_batch', __('None of the selected strings has a machine translation to replace in this language: they were all translated with LATW or corrected by hand, and those are kept.', 'latw-ai-translation-for-translatepress'));
        }

        return new WP_Error('empty_batch', __('None of the selected strings is still untranslated in this language.', 'latw-ai-translation-for-translatepress'));
    }

    /**
     * Strings in an unfinished job, as string id => language => queue status.
     *
     * Read from the `ref` each queued string carries, so it covers the jobs
     * this screen (and the add-on's MCP tools, which go through
     * dispatch_string_translation()) started.
     *
     * @param string $element_type 'trp_string_job' or 'trp_gettext_job'.
     * @return array<string,array<string,string>>
     */
    public static function get_active_refs($element_type = 'trp_string_job') {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count(self::ACTIVE_QUEUE_STATUSES), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT source_strings_json, target_lang, status FROM %i
                WHERE element_type = %s
                  AND status IN ({$placeholders})";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- the plugin's own table, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(
            array(LATWAITT_Database::get_table_name(), LATWAITT_Queue::is_string_job($element_type) ? $element_type : 'trp_string_job'),
            self::ACTIVE_QUEUE_STATUSES
        )), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $decoded = empty($row['source_strings_json']) ? null : json_decode((string) $row['source_strings_json'], true);
            if (!is_array($decoded)) {
                continue;
            }

            foreach ($decoded as $descriptor) {
                if (!is_array($descriptor) || empty($descriptor['ref'])) {
                    continue;
                }
                $out[(string) $descriptor['ref']][(string) $row['target_lang']] = (string) $row['status'];
            }
        }

        return $out;
    }

    /**
     * Write a completed string batch back into TranslatePress.
     *
     * @param array $translation     Queue row.
     * @param array $translated_data Engine output keyed like the source map.
     * @return int|WP_Error Number of strings written.
     */
    public static function save_string_translation($translation, $translated_data) {
        return LATWAITT_TRP_Service::save_translation($translation, $translated_data);
    }
}
