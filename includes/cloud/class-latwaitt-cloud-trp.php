<?php
/**
 * What LATW Cloud's endpoints read and write, on top of TranslatePress.
 *
 * TranslatePress translates strings, not posts: it renders a page, collects
 * the text from the finished HTML and keeps one row per string per language.
 * LATW Cloud sees three kinds of resource (docs/PLUGIN_CONTRACT.md §0.1):
 *
 * - **A page** (`type` = its post type, `id` = the post, `kind: document`) —
 *   the strings TranslatePress collected on it (`wp_trp_original_meta`,
 *   `post_parent_id`). /content sends the ones still untranslated in one
 *   prompt, keyed by their dictionary row id, exactly as a local engine would
 *   get them (LATWAITT_TRP_Service::get_row_payload()); the write-back is the
 *   local one, so only rows still at `status = 0` are written.
 * - **A string batch** (`type: string_batch`, `id` = queue row,
 *   `kind: document`) — strings sent from the String Translation screen. Only
 *   ever prepared on this site.
 * - **A gettext text domain** (`type: string_domain`, `kind: strings`) —
 *   LATWAITT_Cloud_Strings.
 *
 * A TranslatePress page never goes stale the way a post does elsewhere: every
 * string is a row of its own, and an edit adds new rows instead of changing
 * the ones a job holds. A string translated meanwhile (by hand, or by
 * TranslatePress's own engine) is simply not written over.
 *
 * "Translate again" (`force`) works as on the Pages screen's Translate Again:
 * every string of the item is read, estimated and replaced, machine
 * translations, hand corrections (status 2) and, for a text domain,
 * language-file translations (status 4) alike. A page carries it in its queue
 * row (LATWAITT_TRP_Service::MODE_AGAIN), a text domain in its source_hash
 * (LATWAITT_Cloud_Strings::AGAIN_HASH). Without `force` only what has no
 * translation yet is sent.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_TRP {

    const MISSING    = 'missing';
    const OUTDATED   = 'outdated';
    const TRANSLATED = 'translated';

    /** Items of one /content request (contract §4.3). */
    const CONTENT_BATCH = 20;

    const MAX_PER_PAGE = 100;

    /** Items of one /prepare request (contract §4.3a). */
    const MAX_PREPARED = 50000;

    /** Items of one /translations request (contract §4.4). */
    const TRANSLATIONS_BATCH = 20;

    /** Items of one /release request (contract §4.4a). */
    const RELEASE_BATCH = 500;

    /** `translation_type` of a row /prepare recorded: waits for LATW Cloud, no strings read yet. */
    const PLANNED = 'cloud-planned';

    /** /stats is cached this long. */
    const STATS_TTL = 300;

    const STRING_BATCH = 'string_batch';

    /**
     * Post statuses a page is listed with. TranslatePress collects strings
     * only from what was rendered, so whatever has strings is listed, whoever
     * could see it.
     */
    const READ_STATUSES = array('publish', 'draft', 'pending', 'private', 'future');

    /** @var LATWAITT_Cloud_Strings */
    private $strings;

    public function __construct() {
        $this->strings = new LATWAITT_Cloud_Strings();
    }

    /* ------------------------------------------------------------------
     * What this site offers
     * ------------------------------------------------------------------ */

    /** @return string[] Post types whose pages TranslatePress may have collected. */
    public function resource_types() {
        $types = array();
        foreach (get_post_types(array('public' => true)) as $type) {
            if ($type !== 'attachment' && LATWAITT_TRP_Service::is_translated_post_type($type)) {
                $types[] = (string) $type;
            }
        }

        return $types;
    }

    /** @return string[] Every resource type of this site, for /ping. */
    public function offered_types() {
        $types = $this->resource_types();
        if (LATWAITT_Cloud_Strings::is_available()) {
            $types[] = LATWAITT_Cloud_Strings::TYPE;
        }

        return $types;
    }

    /** @return string[] TranslatePress's languages, as WordPress locales. */
    public function locales() {
        return array_values(array_map('strval', array_keys(LATWAITT_TRP_Service::get_active_languages())));
    }

    /** @return string[] Languages a page is translated into: all but the default one. */
    private function page_targets() {
        return LATWAITT_TRP_Service::get_translation_languages();
    }

    /* ------------------------------------------------------------------
     * /resource-types and /resources — the Content tab
     * ------------------------------------------------------------------ */

    /**
     * How LATW Cloud's Content tab groups this site's content: every post type
     * a tab of its own, as the Pages screen filters them, and the gettext text
     * domains under "Strings", as on the String Translation screen.
     *
     * @return array<int,array{key:string, label:string, kind:string, source:string, types:string[]}>
     *         `source` ('pages' or 'strings') stays on this site.
     */
    public function groups() {
        $groups = array();
        foreach ($this->resource_types() as $type) {
            $groups[] = array(
                'key'    => $type,
                'label'  => self::type_label($type),
                'kind'   => 'document',
                'source' => 'pages',
                'types'  => array($type),
            );
        }
        if (LATWAITT_Cloud_Strings::is_available()) {
            $groups[] = array('key' => 'strings', 'label' => __('Strings', 'latw-ai-translation-for-translatepress'), 'kind' => 'strings', 'source' => 'strings', 'types' => array(LATWAITT_Cloud_Strings::TYPE));
        }

        return $groups;
    }

    /** @return array|null The group of groups() with this key. */
    private function group($key) {
        foreach ($this->groups() as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    /** Plural name of a type, as WordPress registers it. */
    private static function type_label($type) {
        if ($type === LATWAITT_Cloud_Strings::TYPE) {
            return __('Strings', 'latw-ai-translation-for-translatepress');
        }
        $object = get_post_type_object($type);

        return $object && !empty($object->labels->name) ? (string) $object->labels->name : $type;
    }

    /**
     * The Content tab's first request: the groups (tabs), each with its types
     * and the number of pages TranslatePress collected strings from.
     *
     * @return array{groups:array}
     */
    public function list_resource_types() {
        global $wpdb;

        $counts = array();
        $types  = $this->resource_types();
        $base   = $this->pages_query($types);
        if ($base) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fragments built from hardcoded strings, every value bound through prepare()
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT p.post_type AS type, COUNT(*) AS n {$base['from']} {$base['where']} GROUP BY p.post_type", $base['params']), ARRAY_A);
            foreach ($rows as $row) {
                $counts[(string) $row['type']] = (int) $row['n'];
            }
        }
        if (LATWAITT_Cloud_Strings::is_available()) {
            $counts[LATWAITT_Cloud_Strings::TYPE] = $this->strings->count_groups();
        }

        $groups = array();
        foreach ($this->groups() as $group) {
            $listed = array();
            foreach ($group['types'] as $type) {
                $listed[] = array(
                    'type'  => $type,
                    'label' => self::type_label($type),
                    'total' => isset($counts[$type]) ? $counts[$type] : 0,
                );
            }
            $groups[] = array(
                'key'   => $group['key'],
                'label' => $group['label'],
                'kind'  => $group['kind'],
                'total' => array_sum(array_column($listed, 'total')),
                'types' => $listed,
            );
        }

        return array('groups' => $groups);
    }

    /**
     * One page of one group — or of one type in it — cut by the database.
     *
     * @param array $filter group, type, locale, status, modified_after, search, page (from 1), per_page
     * @return array{items:array, total:int}|WP_Error
     */
    public function list_resources(array $filter) {
        global $wpdb;

        $key   = isset($filter['group']) && is_string($filter['group']) ? $filter['group'] : '';
        $group = $this->group($key);
        if (!$group) {
            return new WP_Error('unknown_group', sprintf('"%s" is not a group of content on this site', $key), array('status' => 400));
        }
        $type = isset($filter['type']) && is_string($filter['type']) ? $filter['type'] : '';
        if ($type !== '' && !in_array($type, $group['types'], true)) {
            return new WP_Error('unsupported_type', sprintf('"%s" is not a type of the group "%s"', $type, $key), array('status' => 400));
        }
        if ($group['source'] === 'strings') {
            return $this->strings->page($filter);
        }

        $types    = $type !== '' ? array($type) : $group['types'];
        $locale   = isset($filter['locale']) && is_string($filter['locale']) ? $filter['locale'] : '';
        $status   = isset($filter['status']) && in_array($filter['status'], array(self::MISSING, self::OUTDATED, self::TRANSLATED), true) ? $filter['status'] : '';
        $page     = max(1, isset($filter['page']) ? (int) $filter['page'] : 1);
        $per_page = min(self::MAX_PER_PAGE, max(1, isset($filter['per_page']) ? (int) $filter['per_page'] : 25));

        $targets = $this->page_targets();
        if ($locale !== '' && !in_array($locale, $targets, true)) {
            return array('items' => array(), 'total' => 0);
        }
        $languages = $locale !== '' ? array($locale) : $targets;

        $base = $this->pages_query($types, array(
            'search'         => isset($filter['search']) && is_string($filter['search']) ? $filter['search'] : '',
            'modified_after' => isset($filter['modified_after']) && is_string($filter['modified_after']) ? $filter['modified_after'] : '',
        ));
        if (!$base) {
            return array('items' => array(), 'total' => 0);
        }
        $where  = $base['where'];
        $params = $base['params'];
        if ($status !== '') {
            $state = $this->state_condition($status, $languages);
            if ($state === null) {
                return array('items' => array(), 'total' => 0);
            }
            $where  .= ' AND ' . $state['sql'];
            $params  = array_merge($params, $state['params']);
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fragments built from hardcoded strings, every value bound through prepare()
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base['from']} {$where}", $params));
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
        $rows  = $total === 0 ? array() : (array) $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID AS id, p.post_type AS type, p.post_title AS title, p.post_modified_gmt AS modified {$base['from']} {$where} ORDER BY p.post_modified_gmt DESC, p.ID ASC LIMIT %d OFFSET %d",
            array_merge($params, array($per_page, ($page - 1) * $per_page))
        ), ARRAY_A);
        // phpcs:enable

        $states = $this->page_states(array_map('intval', array_column($rows, 'id')), $targets);
        $source = LATWAITT_TRP_Service::get_default_language();

        $items = array();
        foreach ($rows as $row) {
            $id      = (int) $row['id'];
            $items[] = array(
                'type'          => (string) $row['type'],
                'id'            => (string) $id,
                'title'         => (string) $row['title'] !== '' ? wp_specialchars_decode((string) $row['title'], ENT_QUOTES) : sprintf('#%d', $id),
                'edit_url'      => admin_url('post.php?post=' . $id . '&action=edit'),
                'modified_at'   => self::iso_time((string) $row['modified']),
                'source_locale' => $source,
                'locales'       => (object) (isset($states[$id]) ? $states[$id] : array()),
            );
        }

        return array('items' => $items, 'total' => $total);
    }

    /**
     * What is inside one item: the strings of a text domain, or the strings
     * TranslatePress collected on a page — each with its state and translation
     * in every target language. A page is translated whole, so its strings are
     * only shown; they are keyed `o{original id}` because a page string has a
     * different row id in every language (/content keys by that row id).
     *
     * @param array $filter type, id, locale, status, search, page (from 1), per_page
     * @return array{items:array, total:int, words?:object}|WP_Error
     */
    public function list_segments(array $filter) {
        $type = isset($filter['type']) && is_string($filter['type']) ? $filter['type'] : '';
        if ($type === LATWAITT_Cloud_Strings::TYPE && LATWAITT_Cloud_Strings::is_available()) {
            return $this->strings->segments($filter);
        }
        if (!in_array($type, $this->resource_types(), true)) {
            return new WP_Error('unsupported_type', sprintf('"%s" is not a content type this site translates', $type), array('status' => 400));
        }

        $id   = isset($filter['id']) ? (int) $filter['id'] : 0;
        $post = $id > 0 ? get_post($id) : null;
        if (!$post || $post->post_type !== $type) {
            return new WP_Error('not_found', __('This page is not on the site any more.', 'latw-ai-translation-for-translatepress'), array('status' => 404));
        }

        $targets  = $this->page_targets();
        $locale   = isset($filter['locale']) && in_array($filter['locale'], $targets, true) ? (string) $filter['locale'] : '';
        $status   = isset($filter['status']) && in_array($filter['status'], array(self::MISSING, self::TRANSLATED), true) ? (string) $filter['status'] : '';
        $search   = isset($filter['search']) && is_string($filter['search']) ? trim($filter['search']) : '';
        $page     = max(1, isset($filter['page']) ? (int) $filter['page'] : 1);
        $per_page = min(self::MAX_PER_PAGE, max(1, isset($filter['per_page']) ? (int) $filter['per_page'] : 25));
        $source   = LATWAITT_TRP_Service::get_default_language();

        $originals = $this->page_originals($id);
        $known     = array();
        foreach ($targets as $target) {
            $known[$target] = $this->translations_of(array_keys($originals), $target);
        }

        $label  = __('Text', 'latw-ai-translation-for-translatepress');
        $fields = array();
        foreach ($originals as $original_id => $text) {
            if ($search !== '' && stripos($text, $search) === false) {
                continue;
            }
            $locales      = array();
            $translations = array();
            foreach ($targets as $target) {
                $translated       = isset($known[$target][$original_id]) ? $known[$target][$original_id] : null;
                $locales[$target] = $translated === null ? self::MISSING : self::TRANSLATED;
                if ($translated !== null && $translated !== '') {
                    $translations[$target] = $translated;
                }
            }
            if ($status !== '' && !self::has_state($locales, $locale !== '' ? array($locale) : $targets, $status)) {
                continue;
            }
            $fields[] = array(
                'key'          => 'o' . $original_id,
                'label'        => $label,
                'text'         => $text,
                'context'      => null,
                'derived'      => false,
                'words'        => LATWAITT_Cloud_Words::count($text, $source),
                'locales'      => (object) $locales,
                'translations' => (object) $translations,
            );
        }

        $estimate = $this->estimate(array(array('type' => $type, 'id' => (string) $id)), $targets, false);

        return array(
            'items' => array_slice($fields, ($page - 1) * $per_page, $per_page),
            'total' => count($fields),
            'words' => $estimate['per_locale'],
        );
    }

    /** Whether a string is in `$status` in one of the asked languages. */
    private static function has_state(array $locales, array $asked, $status) {
        foreach ($asked as $language) {
            if (isset($locales[$language]) && $locales[$language] === $status) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------
     * /content — what the worker translates
     * ------------------------------------------------------------------ */

    /**
     * The content of up to CONTENT_BATCH (resource, language) pairs.
     *
     * A pair with a row prepared here (Translate on the Pages or String
     * Translation screen) is answered from that row, narrowed to the strings
     * still untranslated now. A page LATW Cloud started itself (its Content
     * tab) is prepared now, the way the Pages screen's Translate does. A pair
     * with nothing left to translate is left out — not an error.
     *
     * With `force` a page LATW Cloud started is prepared as Translate Again,
     * and a text domain sends every string; a row prepared here keeps what it
     * was prepared as.
     *
     * @param array $items [{type, id, locale, keys?}]
     * @param bool  $force Translate again (see the class docblock).
     * @return array|WP_Error
     */
    public function content(array $items, $force) {
        $force = (bool) $force;
        if (count($items) > self::CONTENT_BATCH) {
            return new WP_Error('bad_request', sprintf('Send at most %d items', self::CONTENT_BATCH), array('status' => 400));
        }

        $result = array();
        foreach ($items as $item) {
            $type   = is_array($item) && isset($item['type']) ? (string) $item['type'] : '';
            $id     = is_array($item) && isset($item['id']) ? (string) $item['id'] : '';
            $locale = is_array($item) && isset($item['locale']) ? (string) $item['locale'] : '';

            if ($type === LATWAITT_Cloud_Strings::TYPE) {
                if (!LATWAITT_Cloud_Strings::is_available()) {
                    return self::dependency_missing();
                }
                $entry = $this->strings->entry($id, $locale, LATWAITT_Cloud_Strings::chosen_keys(isset($item['keys']) ? $item['keys'] : null), $force);
                if ($entry) {
                    $result[] = $entry;
                }
                continue;
            }

            $row = $this->open_row($type, $id, $locale);
            if ($row && self::is_planned($row)) {
                // Recorded when LATW Cloud's job was created: the strings are
                // read now, from the page as TranslatePress has it now.
                LATWAITT_Database::delete_translation((int) $row['id']);
                $row = null;
            }
            if ($row) {
                $entry = $this->entry_from_row($row, $type, $id, $locale);
                if ($entry) {
                    $result[] = $entry;
                }
                continue;
            }

            // String batches are only ever prepared on this site: nothing open
            // means nothing to translate.
            if ($type === self::STRING_BATCH) {
                continue;
            }

            $entry = $this->prepare_page($type, $id, $locale, $force);
            if (is_wp_error($entry)) {
                return $entry;
            }
            if ($entry) {
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * Prepare a page LATW Cloud asked for and has no row here yet: the same
     * dispatch the Pages screen's Translate runs — or its Translate Again,
     * with $force — with the 'cloud' origin.
     *
     * @return array|null|WP_Error The /content entry, null when there is nothing to send.
     */
    private function prepare_page($type, $id, $locale, $force = false) {
        $post = (int) $id > 0 ? get_post((int) $id) : null;
        // Deleted meanwhile, or never a page of this type: nothing to translate.
        if (!$post || $post->post_type !== $type || !in_array($type, $this->resource_types(), true)) {
            return null;
        }
        $pair = array('type' => $type, 'id' => (string) $id, 'locale' => $locale);
        if (!in_array($locale, $this->page_targets(), true)) {
            return self::item_refused($pair, sprintf('"%s" is not a language this site translates pages into', $locale));
        }

        $queue_ids = LATWAITT_TRP_Service::dispatch_page_translation((int) $id, $locale, '', 'cloud', (bool) $force);
        if (is_wp_error($queue_ids)) {
            if ($queue_ids->get_error_code() === 'trp_missing') {
                return self::dependency_missing();
            }

            return self::item_refused($pair, $queue_ids->get_error_message());
        }
        if (empty($queue_ids)) {
            // Nothing left to translate on the page in this language.
            if (LATWAITT_TRP_Service::$last_up_to_date) {
                return null;
            }

            return self::item_refused($pair, __('No translation job was created for this page.', 'latw-ai-translation-for-translatepress'));
        }

        $row = LATWAITT_Database::get_translation((int) $queue_ids[0]);
        if (!$row) {
            return new WP_Error('internal_error', 'The queue row of the translation job is missing', array('status' => 500));
        }

        return $this->entry_from_row($row, $type, $id, $locale);
    }

    /**
     * What /content returns for a row, or null when there is nothing left to
     * translate (the row is then closed as completed).
     *
     * The row is first narrowed to the strings still untranslated: one a
     * person or TranslatePress's own engine translated while the row waited
     * is not paid for. The narrowed map is stored, so the hash LATW Cloud gets
     * now is the one the write-back checks.
     *
     * @return array|null
     */
    private function entry_from_row(array $row, $type, $id, $locale) {
        $row     = $this->narrow_row($row);
        $strings = LATWAITT_TRP_Service::get_row_payload($row);
        if (empty($strings)) {
            LATWAITT()->response_checker->complete_without_engine((int) $row['id']);

            return null;
        }

        // In delta-context mode the page's translated strings go along as
        // reference, as they would to a local engine. Keyed `ctx_`, never written.
        $reference = LATWAITT_TRP_Service::row_wants_context($row) ? LATWAITT_TRP_Service::get_row_carried_translations($row) : array();
        $batch     = LATWAITT_Queue::is_string_job((string) $row['element_type']);

        $segments = array();
        if ($batch) {
            $decoded = json_decode((string) $row['source_strings_json'], true);
            foreach (is_array($decoded) ? $decoded : array() as $key => $descriptor) {
                if (isset($strings[(string) $key]) && is_array($descriptor) && !empty($descriptor['hint'])) {
                    $segments[(string) $key] = array('context' => (string) $descriptor['hint']);
                }
            }
        }

        return array(
            'type'        => $type,
            'id'          => (string) $id,
            'locale'      => $locale,
            'title'       => self::row_title($row, $id, $strings),
            'source_hash' => self::source_hash($row, $strings),
            'strings'     => (object) $strings,
            'segments'    => empty($segments) ? null : (object) $segments,
            'reference'   => empty($reference) ? null : (object) $reference,
            'note'        => $batch
                ? 'Interface strings of the site, sent from its String Translation screen. Each one is independent.'
                : 'The texts of one web page, as TranslatePress collected them from the rendered page: headings, paragraphs, product descriptions, buttons, menu items, image alt texts. Inline HTML formatting (such as bold text or links) often splits continuous sentences into separate entries, so related values may form one sentence when rendered. Keep terminology and grammar consistent across fragments while translating each key as its own matching fragment.',
            'kind'        => 'document',
        );
    }

    /**
     * The row without the strings that are no longer untranslated, stored
     * when anything was dropped.
     *
     * @param array $row Queue row.
     * @return array
     */
    private function narrow_row(array $row) {
        $payload = LATWAITT_TRP_Service::get_row_payload($row);
        if (empty($payload)) {
            return $row;
        }
        $still = LATWAITT_TRP_Service::filter_still_pending($row, $payload);
        if (count($still) === count($payload)) {
            return $row;
        }

        $decoded = json_decode((string) $row['source_strings_json'], true);
        $kept    = array_intersect_key(is_array($decoded) ? $decoded : array(), $still);

        $row['source_strings_json'] = (string) wp_json_encode((object) $kept);
        LATWAITT_Database::update_translation((int) $row['id'], array('source_strings_json' => $row['source_strings_json']));

        return $row;
    }

    /* ------------------------------------------------------------------
     * /release — a cancelled or failed job hands back what was prepared for it
     * ------------------------------------------------------------------ */

    /**
     * The job of these items ended without translating them: their open rows
     * are closed, so nothing here waits for a translation that will not come.
     *
     * @param array  $items   [{type, id, locale, source_hash?, error?}]
     * @param string $status  'cancelled' (default) or 'failed'.
     * @param string $message Why the job failed; the rows' error unless the item has its own.
     * @return array{released:int}|WP_Error
     */
    public function release(array $items, $status = 'cancelled', $message = '') {
        if (count($items) > self::RELEASE_BATCH) {
            return new WP_Error('bad_request', sprintf('Send at most %d items', self::RELEASE_BATCH), array('status' => 400));
        }

        $failed   = $status === 'failed';
        $released = 0;
        foreach ($items as $item) {
            $type   = is_array($item) && isset($item['type']) ? (string) $item['type'] : '';
            $id     = is_array($item) && isset($item['id']) ? (string) $item['id'] : '';
            $locale = is_array($item) && isset($item['locale']) ? (string) $item['locale'] : '';
            $hash   = is_array($item) && isset($item['source_hash']) ? (string) $item['source_hash'] : '';

            // A text domain is read and written live: nothing waits for it here.
            if ($type === LATWAITT_Cloud_Strings::TYPE) {
                continue;
            }
            if (preg_match('/^q(\d+)\./', $hash, $match)) {
                $row = LATWAITT_Database::get_translation((int) $match[1]);
                $row = $row && $row['status'] === 'cloud' && LATWAITT_Response_Checker::is_cloud_row($row) && $this->row_matches($row, $type, $id, $locale) ? $row : null;
            } else {
                $row = $this->open_row($type, $id, $locale);
            }
            if ($row) {
                $error = is_array($item) && isset($item['error']) && is_string($item['error']) && $item['error'] !== '' ? $item['error'] : $message;
                if ($failed) {
                    $this->close_row($row, self::failure_reason($error), 'failed');
                } else {
                    $this->close_row($row, 'Cancelled in LATW Cloud');
                }
                $released++;
            }
        }

        return array('released' => $released);
    }

    /**
     * Every row still waiting for LATW Cloud is closed (the site was disconnected).
     *
     * @param string $reason Stored on the rows.
     * @return int Rows closed.
     */
    public function close_open_rows($reason) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE status = %s AND provider = %s',
            LATWAITT_Database::get_table_name(),
            'cloud',
            LATWAITT_Cloud::PROVIDER
        ), ARRAY_A);
        foreach ((array) $rows as $row) {
            $this->close_row($row, $reason);
        }

        return count((array) $rows);
    }

    /**
     * The (resource, language) pair LATW Cloud knows a queue row by — as the
     * outbox and /content name it — or null when it can no longer be named.
     *
     * @param array $row Queue row.
     * @return array{type:string, id:string, locale:string}|null
     */
    public static function pair_of_row(array $row) {
        $locale = (string) $row['target_lang'];
        if (LATWAITT_Queue::is_string_job((string) $row['element_type'])) {
            return array('type' => self::STRING_BATCH, 'id' => (string) (int) $row['id'], 'locale' => $locale);
        }
        $type = get_post_type((int) $row['source_post_id']);

        return $type ? array('type' => (string) $type, 'id' => (string) (int) $row['source_post_id'], 'locale' => $locale) : null;
    }

    /* ------------------------------------------------------------------
     * /prepare — a job started in the LATW Cloud panel
     * ------------------------------------------------------------------ */

    /**
     * LATW Cloud started a job in its panel: each page gets a row at once —
     * only the record that it waits for LATW Cloud, no strings yet — so this
     * site shows it as in LATW Cloud and does not send it again. The strings
     * are read when the worker reads the item (/content). A pair that already
     * has an open row keeps it; text domains are skipped (nothing to hold).
     *
     * @param array $items [{type, id, locale, source_locale?}]
     * @return array{prepared:int}|WP_Error
     */
    public function prepare(array $items) {
        if (count($items) > self::MAX_PREPARED) {
            return new WP_Error('bad_request', sprintf('Send at most %d items', self::MAX_PREPARED), array('status' => 400));
        }

        $types   = $this->resource_types();
        $targets = $this->page_targets();
        $wanted  = array();
        foreach ($items as $item) {
            $type   = is_array($item) && isset($item['type']) ? (string) $item['type'] : '';
            $id     = is_array($item) && isset($item['id']) ? (int) $item['id'] : 0;
            $locale = is_array($item) && isset($item['locale']) ? (string) $item['locale'] : '';
            if ($id <= 0 || !in_array($type, $types, true) || !in_array($locale, $targets, true)) {
                continue;
            }
            $wanted[$id . ':' . $locale] = array('id' => $id, 'locale' => $locale);
        }
        if (empty($wanted)) {
            return array('prepared' => 0);
        }

        $open   = $this->open_pairs(array_values(array_unique(array_column($wanted, 'id'))));
        $now    = current_time('mysql', true);
        $source = LATWAITT_TRP_Service::get_default_language();
        $rows   = array();
        foreach ($wanted as $key => $pair) {
            if (isset($open[$key])) {
                continue;
            }
            $rows[] = array(
                // TranslatePress translates a page in place: both ids are the page.
                'post_id'          => $pair['id'],
                'source_lang'      => $source,
                'target_lang'      => $pair['locale'],
                'source_post_id'   => $pair['id'],
                'status'           => 'cloud',
                'provider'         => LATWAITT_Cloud::PROVIDER,
                'translation_type' => self::PLANNED,
                'element_type'     => 'trp_page_job',
                'created_at'       => $now,
                'updated_at'       => $now,
            );
        }

        return array('prepared' => empty($rows) ? 0 : LATWAITT_Database::insert_rows($rows));
    }

    /** A row /prepare recorded: the page waits for LATW Cloud, its strings are not read yet. */
    public static function is_planned(array $row) {
        return isset($row['translation_type']) && $row['translation_type'] === self::PLANNED;
    }

    /**
     * "id:locale" of the pages' rows that wait for LATW Cloud.
     *
     * @param int[] $ids Post ids.
     * @return array<string,bool>
     */
    private function open_pairs(array $ids) {
        global $wpdb;

        $open = array();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
            $rows = $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
                "SELECT source_post_id, target_lang FROM %i WHERE status = %s AND provider = %s AND element_type = %s AND source_post_id IN ($in)",
                array_merge(array(LATWAITT_Database::get_table_name(), 'cloud', LATWAITT_Cloud::PROVIDER, 'trp_page_job'), $chunk)
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $open[(int) $row['source_post_id'] . ':' . (string) $row['target_lang']] = true;
            }
        }

        return $open;
    }

    /**
     * Whether a page in one language waits for LATW Cloud: a row prepared for
     * one of its jobs, here or in its panel.
     *
     * @param string $type Post type.
     * @param string $id
     * @param string $locale
     * @return bool
     */
    public function in_cloud($type, $id, $locale) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE status = %s AND provider = %s AND element_type = %s AND source_post_id = %d AND target_lang = %s LIMIT 1',
            LATWAITT_Database::get_table_name(),
            'cloud',
            LATWAITT_Cloud::PROVIDER,
            'trp_page_job',
            (int) $id,
            (string) $locale
        ));
    }

    /* ------------------------------------------------------------------
     * /translations — the items of one prompt
     * ------------------------------------------------------------------ */

    /**
     * Writes what LATW Cloud translated in one prompt: a page or a string
     * batch in one language, or the strings of several text domains. Each
     * item is written on its own and answered once, in order; one that cannot
     * be written never stops the rest.
     *
     * Only what stops every write fails the whole request: TranslatePress
     * inactive (checked before this runs, LATWAITT_Cloud_REST).
     *
     * @param array $items [{type, id, locale, source_hash, strings}]
     * @return array|WP_Error
     */
    public function save(array $items) {
        if (empty($items) || count($items) > self::TRANSLATIONS_BATCH) {
            return new WP_Error('bad_request', sprintf('Send 1 to %d items', self::TRANSLATIONS_BATCH), array('status' => 400));
        }
        foreach ($items as $item) {
            if (is_array($item) && isset($item['type']) && $item['type'] === LATWAITT_Cloud_Strings::TYPE && !LATWAITT_Cloud_Strings::is_available()) {
                return self::dependency_missing();
            }
        }

        $answers = array();
        foreach ($items as $item) {
            $item   = is_array($item) ? $item : array();
            $answer = array(
                'type'   => isset($item['type']) ? (string) $item['type'] : '',
                'id'     => isset($item['id']) ? (string) $item['id'] : '',
                'locale' => isset($item['locale']) ? (string) $item['locale'] : '',
            );
            try {
                $saved = $this->save_item($answer['type'], $answer['id'], $answer['locale'],
                    isset($item['source_hash']) ? (string) $item['source_hash'] : '',
                    isset($item['strings']) && is_array($item['strings']) ? $item['strings'] : array());
            } catch (\Throwable $e) {
                if (function_exists('LATWAITT') && LATWAITT()->logger) {
                    LATWAITT()->logger->error('LATW Cloud could not write a translation', array_merge($answer, array(
                        'error' => $e->getMessage(),
                        'where' => $e->getFile() . ':' . $e->getLine(),
                    )));
                }
                $saved = new WP_Error('translation_failed', $e->getMessage());
            }

            $answers[] = is_wp_error($saved)
                ? array_merge($answer, array('error' => array('code' => $saved->get_error_code(), 'message' => $saved->get_error_message())))
                : array_merge($answer, $saved);
        }

        return $answers;
    }

    /**
     * Writes one item of /translations.
     *
     * @param string $type
     * @param string $id
     * @param string $locale
     * @param string $hash    source_hash from /content: the row and a fingerprint of the strings read.
     * @param array  $strings key => translation
     * @return array|WP_Error {translation_id, written?}, or why it was not written.
     */
    private function save_item($type, $id, $locale, $hash, array $strings) {
        if ($type === LATWAITT_Cloud_Strings::TYPE) {
            $written = $this->strings->save($id, $locale, $strings, $hash);

            return is_wp_error($written) ? $written : array('translation_id' => null, 'written' => $written);
        }

        if (!preg_match('/^q(\d+)\.([a-f0-9]{12})$/', $hash, $match)) {
            return new WP_Error('bad_request', 'Invalid source_hash');
        }
        $row = LATWAITT_Database::get_translation((int) $match[1]);
        if (!$row || !LATWAITT_Response_Checker::is_cloud_row($row)) {
            return new WP_Error('not_found', __('The translation job of this item is no longer on the site.', 'latw-ai-translation-for-translatepress'));
        }
        // Before row_matches(), which no longer knows the type of a deleted post.
        if ($row['status'] === 'cloud' && $row['element_type'] === 'trp_page_job' && (int) $row['source_post_id'] === (int) $id
            && (string) $row['target_lang'] === $locale && !get_post((int) $id)) {
            return $this->refuse_row($row, 'not_found', __('The page was deleted after the translation started.', 'latw-ai-translation-for-translatepress'));
        }
        if (!$this->row_matches($row, $type, $id, $locale)) {
            return new WP_Error('not_found', __('The translation job of this item is no longer on the site.', 'latw-ai-translation-for-translatepress'));
        }

        $payload = LATWAITT_TRP_Service::get_row_payload($row);

        // Written already: LATW Cloud did not get the answer and sends it again.
        if ($row['status'] === 'completed' && self::source_hash($row, $payload) === $hash) {
            return array('translation_id' => self::translation_id($row));
        }
        if ($row['status'] !== 'cloud') {
            return new WP_Error('item_refused', __('The translation job of this item was closed on the site (cancelled or replaced) after the translation started.', 'latw-ai-translation-for-translatepress'));
        }
        // Read again since (LATW Cloud retried /content): the answer is for
        // strings this row no longer holds as they were.
        if (self::source_hash($row, $payload) !== $hash) {
            return $this->refuse_row($row, 'stale', __('The strings of this item changed after the translation started.', 'latw-ai-translation-for-translatepress'));
        }

        $translated = array();
        foreach ($strings as $key => $value) {
            if (is_scalar($value)) {
                $translated[(string) $key] = (string) $value;
            }
        }
        if (empty($translated)) {
            return new WP_Error('bad_request', 'No translated strings');
        }

        $result = LATWAITT()->response_checker->complete_cloud_translation((int) $row['id'], $translated);
        if (is_wp_error($result)) {
            return new WP_Error('translation_failed', $result->get_error_message());
        }

        return array('translation_id' => self::translation_id($row));
    }

    /** What this site calls a written item: the page, or nothing for a string batch. */
    private static function translation_id(array $row) {
        return $row['element_type'] === 'trp_page_job' && !empty($row['post_id']) ? (string) (int) $row['post_id'] : null;
    }

    /**
     * A row whose translation will not be written: closed as failed with the
     * reason, which is also the item's error for LATW Cloud.
     *
     * @return WP_Error
     */
    private function refuse_row(array $row, $code, $message) {
        $this->close_row($row, self::failure_reason($message), 'failed');

        return new WP_Error($code, $message);
    }

    /* ------------------------------------------------------------------
     * /estimate and /stats
     * ------------------------------------------------------------------ */

    /**
     * Words that would be sent for the chosen items, per language and per item
     * (resource × language): the page's strings still untranslated in that
     * language — every string with `force` — each distinct text once, what
     * /content would read now.
     *
     * @param array    $resources [{type, id, keys?}]
     * @param string[] $locales
     * @param bool     $force     Translate again: every string counts.
     * @return array{per_locale:object, per_item:array, items:int}
     */
    public function estimate(array $resources, array $locales, $force) {
        $force      = (bool) $force;
        $per_locale = array();
        foreach ($locales as $locale) {
            $per_locale[(string) $locale] = 0;
        }
        $per_item = array();
        $types    = $this->resource_types();
        $targets  = $this->page_targets();
        $source   = LATWAITT_TRP_Service::get_default_language();

        foreach ($resources as $resource) {
            $type = is_array($resource) && isset($resource['type']) ? (string) $resource['type'] : '';
            $id   = is_array($resource) && isset($resource['id']) ? (string) $resource['id'] : '';

            if ($type === LATWAITT_Cloud_Strings::TYPE) {
                if (!LATWAITT_Cloud_Strings::is_available()) {
                    continue;
                }
                $keys = LATWAITT_Cloud_Strings::chosen_keys(isset($resource['keys']) ? $resource['keys'] : null);
                foreach ($locales as $locale) {
                    $words = $this->strings->words($id, (string) $locale, $keys, $force);
                    if ($words > 0) {
                        $per_locale[(string) $locale] += $words;
                        $per_item[] = array('type' => $type, 'id' => $id, 'locale' => (string) $locale, 'words' => $words);
                    }
                }
                continue;
            }

            // Items that cannot be translated cost nothing; /content says why.
            $post = (int) $id > 0 ? get_post((int) $id) : null;
            if (!$post || $post->post_type !== $type || !in_array($type, $types, true)) {
                continue;
            }
            foreach ($locales as $locale) {
                $locale = (string) $locale;
                if (!in_array($locale, $targets, true)) {
                    continue;
                }
                $texts = $force ? $this->all_texts((int) $id) : $this->untranslated_texts((int) $id, $locale);
                $words = LATWAITT_Cloud_Words::count_item($texts, $source);
                if ($words <= 0) {
                    continue;
                }
                $per_locale[$locale] += $words;
                $per_item[]           = array('type' => $type, 'id' => (string) (int) $id, 'locale' => $locale, 'words' => $words);
            }
        }

        return array('per_locale' => (object) $per_locale, 'per_item' => $per_item, 'items' => count($per_item));
    }

    /**
     * Coverage per language of every page TranslatePress collected strings
     * from, counted by the database. Kept for STATS_TTL.
     *
     * @return array{total:int, locales:object}
     */
    public function stats() {
        $targets = $this->page_targets();
        $types   = $this->resource_types();
        $key     = 'latwaitt_cloud_stats_' . md5((string) wp_json_encode(array($targets, $types)));

        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        $stats = $this->count_coverage($targets, $types);
        set_transient($key, $stats, self::STATS_TTL);

        return $stats;
    }

    /**
     * @param string[] $targets
     * @param string[] $types
     * @return array{total:int, locales:object}
     */
    private function count_coverage(array $targets, array $types) {
        global $wpdb;

        $base = $this->pages_query($types);
        if (!$base) {
            return array('total' => 0, 'locales' => (object) array());
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fragments built from hardcoded strings, every value bound through prepare()
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
        $total   = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base['from']} {$base['where']}", $base['params']));
        $locales = array();
        foreach ($targets as $locale) {
            $left     = $this->state_condition('left', array($locale));
            $outdated = $this->state_condition(self::OUTDATED, array($locale));
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
            $open     = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base['from']} {$base['where']} AND {$left['sql']}", array_merge($base['params'], $left['params'])));
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
            $started  = $outdated === null ? 0 : (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base['from']} {$base['where']} AND {$outdated['sql']}", array_merge($base['params'], $outdated['params'])));

            $locales[$locale] = array(
                'translated' => max(0, $total - $open),
                'outdated'   => $started,
                'missing'    => max(0, $open - $started),
            );
        }
        // phpcs:enable

        return array('total' => $total, 'locales' => (object) $locales);
    }

    /* ------------------------------------------------------------------
     * Pages and their strings, in TranslatePress's tables
     * ------------------------------------------------------------------ */

    /**
     * FROM/WHERE of the pages TranslatePress collected strings from, of the
     * given post types: the distinct `post_parent_id` values of its original
     * meta, joined to wp_posts. Null when TranslatePress's tables are missing.
     *
     * @param string[] $types
     * @param array    $filters search, modified_after
     * @return array{from:string, where:string, params:array}|null
     */
    private function pages_query(array $types, array $filters = array()) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query || empty($types)) {
            return null;
        }
        $meta = $query->get_table_name_for_original_meta();
        if (!LATWAITT_TRP_Service::valid_table_name($meta) || !LATWAITT_TRP_Service::table_exists($meta)) {
            return null;
        }

        $from   = "FROM {$wpdb->posts} p INNER JOIN (SELECT DISTINCT CAST(meta_value AS UNSIGNED) AS post_id FROM %i WHERE meta_key = %s) seen ON seen.post_id = p.ID";
        $params = array($meta, $query->get_meta_key_for_post_parent_id());

        $where  = 'WHERE p.post_type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')'
                . ' AND p.post_status IN (' . implode(', ', array_fill(0, count(self::READ_STATUSES), '%s')) . ')';
        $params = array_merge($params, $types, self::READ_STATUSES);

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $where   .= ' AND p.post_title LIKE %s';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }
        $after = isset($filters['modified_after']) ? strtotime((string) $filters['modified_after']) : false;
        if ($after) {
            $where   .= ' AND p.post_modified_gmt >= %s';
            $params[] = gmdate('Y-m-d H:i:s', $after);
        }

        return array('from' => $from, 'where' => $where, 'params' => $params);
    }

    /**
     * SQL that holds for a page in `$state` in any of `$languages`, the rule
     * of the Pages screen: `missing` — nothing translated yet; `outdated` —
     * translated once, with new text since; `translated` — nothing left.
     * 'left' (internal) — something untranslated, missing or outdated alike.
     *
     * @param string   $state
     * @param string[] $languages
     * @return array{sql:string, params:array}|null Null when no language can be in that state.
     */
    private function state_condition($state, array $languages) {
        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return null;
        }
        $meta = $query->get_table_name_for_original_meta();
        $key  = $query->get_meta_key_for_post_parent_id();
        $done = LATWAITT_TRP_Service::translated_originals_sql();

        $tests  = array();
        $params = array();
        foreach ($languages as $language) {
            $dict = LATWAITT_TRP_Service::dictionary_table($language);
            if ($dict === '') {
                continue;
            }
            $exists = LATWAITT_TRP_Service::table_exists($dict);

            // Untranslated text on the page. Without a table for the language yet, all of it is.
            $left        = $exists ? "p.ID IN (SELECT CAST(um.meta_value AS UNSIGNED) FROM %i um LEFT JOIN {$done} ut ON ut.original_id = um.original_id WHERE um.meta_key = %s AND ut.original_id IS NULL)" : '1 = 1';
            $left_params = $exists ? array($meta, $dict, $key) : array();
            // Translated text on the page.
            $some        = "p.ID IN (SELECT CAST(tm.meta_value AS UNSIGNED) FROM %i tm INNER JOIN {$done} tt ON tt.original_id = tm.original_id WHERE tm.meta_key = %s)";
            $some_params = array($meta, $dict, $key);

            switch ($state) {
                case 'left':
                    $tests[] = $left;
                    $params  = array_merge($params, $left_params);
                    break;
                case self::TRANSLATED:
                    $tests[] = 'NOT (' . $left . ')';
                    $params  = array_merge($params, $left_params);
                    break;
                case self::OUTDATED:
                    if ($exists) {
                        $tests[] = '(' . $left . ' AND ' . $some . ')';
                        $params  = array_merge($params, $left_params, $some_params);
                    }
                    break;
                case self::MISSING:
                    if ($exists) {
                        $tests[] = '(' . $left . ' AND NOT ' . $some . ')';
                        $params  = array_merge($params, $left_params, $some_params);
                    } else {
                        $tests[] = '1 = 1';
                    }
                    break;
            }
        }

        if (empty($tests)) {
            return null;
        }

        return array('sql' => '(' . implode(' OR ', $tests) . ')', 'params' => $params);
    }

    /**
     * State of each page in each language, from the counts the Pages screen uses.
     *
     * @param int[]    $post_ids
     * @param string[] $targets
     * @return array<int,array<string,string>>
     */
    private function page_states(array $post_ids, array $targets) {
        if (empty($post_ids)) {
            return array();
        }

        $states = array();
        foreach ($targets as $target) {
            $left = LATWAITT_TRP_Service::count_untranslated_for_posts($post_ids, $target);
            $done = LATWAITT_TRP_Service::count_translated_for_posts($post_ids, $target);
            foreach ($post_ids as $post_id) {
                if (empty($left[$post_id])) {
                    $states[$post_id][$target] = self::TRANSLATED;
                } elseif (!empty($done[$post_id])) {
                    $states[$post_id][$target] = self::OUTDATED;
                } else {
                    $states[$post_id][$target] = self::MISSING;
                }
            }
        }

        return $states;
    }

    /**
     * Every string TranslatePress collected on a page, as original id => text,
     * in the order it holds them, then the strings of the product's short
     * description and of the page's images
     * (LATWAITT_TRP_Service::extra_page_originals()). Empty texts are left out.
     *
     * @param int $post_id
     * @return array<int,string>
     */
    private function page_originals($post_id) {
        global $wpdb;

        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return array();
        }
        $meta      = $query->get_table_name_for_original_meta();
        $originals = $query->get_table_name_for_original_strings();
        if (!LATWAITT_TRP_Service::valid_table_name($meta) || !LATWAITT_TRP_Service::valid_table_name($originals)) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress tables, read for one item
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT DISTINCT o.id, o.original FROM %i m INNER JOIN %i o ON o.id = m.original_id WHERE m.meta_key = %s AND m.meta_value = %s ORDER BY o.id ASC',
            $meta,
            $originals,
            $query->get_meta_key_for_post_parent_id(),
            (string) (int) $post_id
        ), ARRAY_A);

        $out = array();
        foreach ($rows as $row) {
            if (trim((string) $row['original']) !== '') {
                $out[(int) $row['id']] = (string) $row['original'];
            }
        }

        // The short-description and image strings its job carries too
        // (LATWAITT_TRP_Service::extra_page_originals()).
        return $out + LATWAITT_TRP_Service::extra_page_originals($post_id);
    }

    /**
     * The translation each of these originals has in one language, '' for a
     * row retired as deprecated; originals without one are absent.
     *
     * @param int[]  $original_ids
     * @param string $lang
     * @return array<int,string>
     */
    private function translations_of(array $original_ids, $lang) {
        global $wpdb;

        $dict = LATWAITT_TRP_Service::dictionary_table($lang);
        if (empty($original_ids) || $dict === '' || !LATWAITT_TRP_Service::table_exists($dict)) {
            return array();
        }

        $out            = array();
        $not_translated = LATWAITT_TRP_Service::status_not_translated();
        foreach (array_chunk(array_values($original_ids), 1000) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
                "SELECT original_id, translated, status, block_type FROM %i WHERE original_id IN ($in) AND (status <> %d OR block_type = %d) ORDER BY status DESC",
                array_merge(array($dict), array_map('intval', $chunk), array($not_translated, LATWAITT_TRP_Service::block_type_deprecated()))
            ), ARRAY_A);
            foreach ($rows as $row) {
                $id = (int) $row['original_id'];
                if (!isset($out[$id])) {
                    $out[$id] = (int) $row['status'] !== $not_translated ? (string) $row['translated'] : '';
                }
            }
        }

        return $out;
    }

    /**
     * The distinct texts of a page still untranslated in one language — what
     * a job for it would send, read without writing anything.
     *
     * @param int    $post_id
     * @param string $lang
     * @return string[]
     */
    private function untranslated_texts($post_id, $lang) {
        $originals = $this->page_originals($post_id);
        if (empty($originals)) {
            return array();
        }
        $translated = $this->translations_of(array_keys($originals), $lang);

        return array_values(array_unique(array_diff_key($originals, $translated)));
    }

    /**
     * The distinct texts of a page, translated or not — what Translate Again
     * sends in any language.
     *
     * @param int $post_id
     * @return string[]
     */
    private function all_texts($post_id) {
        return array_values(array_unique($this->page_originals($post_id)));
    }

    /* ------------------------------------------------------------------
     * Rows
     * ------------------------------------------------------------------ */

    /**
     * The open row LATW Cloud should translate for this item, if the site prepared one.
     *
     * @return array|null Queue row.
     */
    private function open_row($type, $id, $locale) {
        global $wpdb;

        if ($type === self::STRING_BATCH) {
            $row = LATWAITT_Database::get_translation((int) $id);

            return $row && $row['status'] === 'cloud' && LATWAITT_Response_Checker::is_cloud_row($row) && $this->row_matches($row, $type, $id, $locale) ? $row : null;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE status = %s AND provider = %s AND element_type = %s AND source_post_id = %d AND target_lang = %s ORDER BY id DESC LIMIT 1',
            LATWAITT_Database::get_table_name(),
            'cloud',
            LATWAITT_Cloud::PROVIDER,
            'trp_page_job',
            (int) $id,
            (string) $locale
        ), ARRAY_A);

        return $row && $this->row_matches($row, $type, $id, $locale) ? $row : null;
    }

    /** Whether a queue row is the item LATW Cloud names. */
    private function row_matches(array $row, $type, $id, $locale) {
        if ((string) $row['target_lang'] !== (string) $locale) {
            return false;
        }
        if ($type === self::STRING_BATCH) {
            return LATWAITT_Queue::is_string_job((string) $row['element_type']) && (int) $row['id'] === (int) $id;
        }

        return $row['element_type'] === 'trp_page_job' && (int) $row['source_post_id'] === (int) $id && get_post_type((int) $id) === $type;
    }

    /** The error stored on a row of a job that failed in LATW Cloud. */
    private static function failure_reason($error) {
        $error = trim(wp_strip_all_tags((string) $error));

        return 'LATW Cloud: ' . ($error === '' ? 'the translation failed' : wp_html_excerpt($error, 500));
    }

    /**
     * A row LATW Cloud will not complete: it is cancelled, or failed with the reason.
     *
     * @param array  $row
     * @param string $reason Stored on the row.
     * @param string $status 'cancelled' or 'failed'.
     */
    private function close_row(array $row, $reason, $status = 'cancelled') {
        // A cancelled placeholder is not a translation: it just goes away. A failed one stays, so the error is seen.
        if ($status === 'cancelled' && self::is_planned($row)) {
            LATWAITT_Database::delete_translation((int) $row['id']);

            return;
        }
        LATWAITT_Database::update_translation((int) $row['id'], array(
            'status'        => $status,
            'error_message' => $reason,
        ));
    }

    /** What LATW Cloud shows for the item of a row. */
    private static function row_title(array $row, $id, array $strings) {
        if (LATWAITT_Queue::is_string_job((string) $row['element_type'])) {
            return count($strings) === 1 ? '1 string' : sprintf('%d strings', count($strings));
        }
        $title = (string) get_post_field('post_title', (int) $id);

        return $title !== '' ? wp_specialchars_decode($title, ENT_QUOTES) : sprintf('#%d', (int) $id);
    }

    /**
     * A prepared row as a job started here names it to LATW Cloud: its title,
     * the language it is written in and its words — counted from exactly the
     * text the worker will read (/content), by the rule the worker counts by.
     *
     * @param array|null $row Queue row.
     * @param string     $id  The item's id as LATW Cloud knows it.
     * @return array{title:string, source_locale:string, words:int}
     */
    public function describe_row($row, $id) {
        if (!is_array($row)) {
            return array('title' => '#' . $id, 'source_locale' => LATWAITT_TRP_Service::get_default_language(), 'words' => 0);
        }
        $strings = LATWAITT_TRP_Service::get_row_payload($row);

        return array(
            'title'         => self::row_title($row, $id, $strings),
            'source_locale' => (string) $row['source_lang'],
            'words'         => LATWAITT_Cloud_Words::count_item($strings, (string) $row['source_lang']),
        );
    }

    /**
     * Opaque to LATW Cloud: the queue row plus a fingerprint of the strings read.
     *
     * @param array $row     Queue row.
     * @param array $strings What was, or would now be, sent.
     * @return string
     */
    private static function source_hash(array $row, array $strings) {
        return 'q' . (int) $row['id'] . '.' . substr(md5((string) wp_json_encode($strings)), 0, 12);
    }

    /** A GMT mysql datetime as ISO 8601, or null. */
    private static function iso_time($mysql) {
        $time = $mysql !== '' && $mysql !== '0000-00-00 00:00:00' ? strtotime($mysql . ' UTC') : false;

        return $time ? gmdate('Y-m-d\TH:i:s\Z', $time) : null;
    }

    private static function dependency_missing() {
        return new WP_Error('dependency_missing', __('TranslatePress must be active to translate this site.', 'latw-ai-translation-for-translatepress'), array('status' => 412));
    }

    /** One item cannot be translated; `data.item` says which, so the rest can be asked for again. */
    private static function item_refused(array $pair, $message) {
        return new WP_Error('item_refused', $message, array(
            'status' => 422,
            'item'   => array('type' => $pair['type'], 'id' => (string) $pair['id'], 'locale' => $pair['locale']),
        ));
    }
}
