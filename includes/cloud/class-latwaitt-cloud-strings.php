<?php
/**
 * TranslatePress's gettext strings for LATW Cloud, one group per text domain
 * (`type: string_domain`, `kind: strings` — docs/PLUGIN_CONTRACT.md §0.1).
 *
 * A resource is one text domain (a theme or a plugin) in the language gettext
 * strings are written in — `trp_gettext_source_language`, normally en_US; its
 * id is "<language>:<domain>".
 *
 * TranslatePress keeps a gettext string once in its originals table and once
 * per language and plural form in that language's table, which it fills when a
 * page is shown in the language. Only those rows can be translated, and
 * normally only the ones still at `status = 0`. "Translate again" (`force`)
 * takes every row of the domain — machine translations, corrections made by
 * hand (2) and translations from a language file (4) alike — and its
 * source_hash starts with AGAIN_HASH, so /translations writes over them too.
 * The write is the local one, LATWAITT_TRP_Service::save_gettext_translations(),
 * with the same write-time guard.
 *
 * A string's key is `g<original id>.<version>`, plus `#<plural form>` for the
 * forms of a plural string above the first; the version is 8 characters of the
 * md5 of its text, so a string whose text changed is skipped on its own instead
 * of refusing the whole group.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Strings {

    const TYPE = 'string_domain';

    /** Statuses of a string batch row that still holds its strings. */
    const OPEN_STATUSES = array('pending', 'preparing', 'queued', 'in_progress', 'checking', 'cloud');

    /**
     * Prefix of the source_hash of a domain read for "Translate again":
     * /translations then writes over translated rows as well. Opaque to LATW
     * Cloud, which only sends the hash back.
     */
    const AGAIN_HASH = 'again.';

    /** Whether a source_hash from /content was read for "Translate again". */
    public static function is_again_hash($hash) {
        return strpos((string) $hash, self::AGAIN_HASH) === 0;
    }

    /** Whether gettext strings can be read and written, and are offered at all (`latwaitt_string_scope`). */
    public static function is_available() {
        return LATWAITT_String_Translator::is_st_active()
            && in_array(LATWAITT_String_Translator::TYPE_GETTEXT, LATWAITT_String_Translator::get_string_types(), true);
    }

    /* ------------------------------------------------------------------
     * Names
     * ------------------------------------------------------------------ */

    /** The language gettext strings are written in. */
    private static function source() {
        return LATWAITT_TRP_Service::get_gettext_source_language();
    }

    /** Languages a text domain is translated into. */
    private static function targets() {
        return LATWAITT_String_Translator::get_target_languages(
            LATWAITT_String_Translator::TYPE_GETTEXT,
            array_keys(LATWAITT_TRP_Service::get_active_languages())
        );
    }

    /** "<language>:<domain>" — a locale never contains ":". */
    public static function resource_id($language, $domain) {
        return $language . ':' . $domain;
    }

    /** @return array{language:string, domain:string}|null */
    public static function parse_resource_id($id) {
        $at = strpos((string) $id, ':');
        if ($at === false || $at === 0) {
            return null;
        }

        return array('language' => substr((string) $id, 0, $at), 'domain' => substr((string) $id, $at + 1));
    }

    /** Version of a string's text, as its key carries it. */
    private static function version($original, $plural) {
        return substr(md5((string) $original . "\0" . (string) $plural), 0, 8);
    }

    /** Key of one form of a string as LATW Cloud gets it. */
    public static function key($original_id, $original, $plural, $form = 0) {
        return 'g' . (int) $original_id . '.' . self::version($original, $plural) . ((int) $form > 0 ? '#' . (int) $form : '');
    }

    /** @return array{id:int, version:string, form:int}|null */
    public static function parse_key($key) {
        return preg_match('/^g(\d+)\.([a-f0-9]{8})(?:#(\d+))?$/', (string) $key, $match)
            ? array('id' => (int) $match[1], 'version' => $match[2], 'form' => isset($match[3]) ? (int) $match[3] : 0)
            : null;
    }

    /**
     * "<original id>#<form>" of the strings chosen one by one (keys from
     * /segments). The version is not checked: a string chosen is read as it
     * is now.
     *
     * @param mixed $keys
     * @return array<string,bool>|null Null = the whole group.
     */
    public static function chosen_keys($keys) {
        if (!is_array($keys)) {
            return null;
        }
        $chosen = array();
        foreach ($keys as $key) {
            $parsed = self::parse_key($key);
            if ($parsed) {
                $chosen[$parsed['id'] . '#' . $parsed['form']] = true;
            }
        }

        return $chosen;
    }

    /**
     * What helps the translator with one form: the gettext context, and which
     * plural form it is. TranslatePress stores "no context" as `trp_context`.
     */
    private static function context_of($context, $form, $plural) {
        $parts   = array();
        $context = (string) $context;
        if ($context !== '' && $context !== 'trp_context') {
            $parts[] = 'gettext context: ' . $context;
        }
        if ((string) $plural !== '') {
            $parts[] = (int) $form === 0
                ? 'Plural form 1 (the singular, used for n = 1 in most languages)'
                : sprintf('Plural form %d (a plural form of the target language)', (int) $form + 1);
        }

        return implode('; ', $parts);
    }

    /* ------------------------------------------------------------------
     * Tables
     * ------------------------------------------------------------------ */

    /** TranslatePress's gettext originals table, or ''. */
    private static function originals_table() {
        $query = LATWAITT_TRP_Service::query();
        if (!$query) {
            return '';
        }
        $table = $query->get_table_name_for_gettext_original_strings();

        return LATWAITT_TRP_Service::valid_table_name($table) && LATWAITT_TRP_Service::table_exists($table) ? $table : '';
    }

    /** One language's gettext table, or '' when it has none yet. */
    private static function language_table($locale) {
        $table = LATWAITT_TRP_Service::gettext_table($locale);

        return $table !== '' && LATWAITT_TRP_Service::table_exists($table) ? $table : '';
    }

    /* ------------------------------------------------------------------
     * Content tab
     * ------------------------------------------------------------------ */

    /** Number of text domains with strings, for /resource-types. */
    public function count_groups() {
        global $wpdb;

        $originals = self::originals_table();
        if ($originals === '') {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT domain) FROM %i WHERE domain <> \'\'', $originals));
    }

    /**
     * Every text domain with its number of strings and its state in every
     * target language: `missing` while a row of the language still waits for
     * a translation, `translated` otherwise. A string has no "outdated" state:
     * TranslatePress keys a translation by the text of its source, so a
     * changed source is a new string.
     *
     * @return array<string,array{id:string, language:string, domain:string, count:int, locales:array<string,string>}>
     */
    private function groups() {
        global $wpdb;

        $originals = self::originals_table();
        if ($originals === '') {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table
        $counts = (array) $wpdb->get_results($wpdb->prepare('SELECT domain, COUNT(*) AS n FROM %i WHERE domain <> \'\' GROUP BY domain', $originals), ARRAY_A);

        $waiting = array();
        $targets = self::targets();
        foreach ($targets as $target) {
            $table = self::language_table($target);
            if ($table === '') {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress tables, one aggregate per language
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                'SELECT o.domain, COUNT(*) AS n FROM %i t INNER JOIN %i o ON o.id = t.original_id WHERE t.status = %d AND o.domain <> \'\' GROUP BY o.domain',
                $table,
                $originals,
                LATWAITT_TRP_Service::status_not_translated()
            ), ARRAY_A);
            foreach ($rows as $row) {
                $waiting[$target][(string) $row['domain']] = (int) $row['n'];
            }
        }

        $source = self::source();
        $groups = array();
        foreach ($counts as $row) {
            $domain  = (string) $row['domain'];
            $locales = array();
            foreach ($targets as $target) {
                $locales[$target] = empty($waiting[$target][$domain]) ? LATWAITT_Cloud_TRP::TRANSLATED : LATWAITT_Cloud_TRP::MISSING;
            }
            $id          = self::resource_id($source, $domain);
            $groups[$id] = array(
                'id'       => $id,
                'language' => $source,
                'domain'   => $domain,
                'count'    => (int) $row['n'],
                'locales'  => $locales,
            );
        }

        return $groups;
    }

    /**
     * One page of text domains for the Content tab, sorted by name. A search
     * finds a domain by its name or by the strings in it (`matches` = how many).
     *
     * @param array $filter locale, status, search, page (from 1), per_page
     * @return array{items:array, total:int}
     */
    public function page(array $filter) {
        $locale   = isset($filter['locale']) && is_string($filter['locale']) ? $filter['locale'] : '';
        $status   = isset($filter['status']) && is_string($filter['status']) ? $filter['status'] : '';
        $search   = isset($filter['search']) && is_string($filter['search']) ? trim($filter['search']) : '';
        $page     = max(1, isset($filter['page']) ? (int) $filter['page'] : 1);
        $per_page = min(LATWAITT_Cloud_TRP::MAX_PER_PAGE, max(1, isset($filter['per_page']) ? (int) $filter['per_page'] : 25));

        $matches = $this->matches($search);
        $groups  = array_filter($this->groups(), static function ($group) use ($locale, $status, $search, $matches) {
            if ($search !== '' && stripos($group['domain'], $search) === false && empty($matches[$group['domain']])) {
                return false;
            }
            if ($status === '') {
                return true;
            }
            if ($locale !== '') {
                return isset($group['locales'][$locale]) && $group['locales'][$locale] === $status;
            }

            return in_array($status, $group['locales'], true);
        });
        uasort($groups, static function ($a, $b) {
            return strcasecmp($a['domain'], $b['domain']);
        });

        $items = array();
        foreach (array_slice(array_values($groups), ($page - 1) * $per_page, $per_page) as $group) {
            $items[] = array(
                'type'          => self::TYPE,
                'id'            => $group['id'],
                'title'         => $group['domain'],
                'edit_url'      => admin_url('admin.php?page=latwaitt-string-translations&string_type=gettext&domain=' . rawurlencode($group['domain'])),
                'modified_at'   => null,
                'count'         => $group['count'],
                'matches'       => $search === '' ? null : (isset($matches[$group['domain']]) ? $matches[$group['domain']] : 0),
                'source_locale' => $group['language'],
                'locales'       => (object) $group['locales'],
            );
        }

        return array('items' => $items, 'total' => count($groups));
    }

    /**
     * Strings whose text matches a search, counted per domain.
     *
     * @param string $search
     * @return array<string,int>
     */
    private function matches($search) {
        global $wpdb;

        $originals = self::originals_table();
        if ($search === '' || $originals === '') {
            return array();
        }

        $like = '%' . $wpdb->esc_like($search) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT domain, COUNT(*) AS n FROM %i WHERE domain <> \'\' AND (original LIKE %s OR original_plural LIKE %s) GROUP BY domain',
            $originals,
            $like,
            $like
        ), ARRAY_A);

        $out = array();
        foreach ($rows as $row) {
            $out[(string) $row['domain']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * One page of the strings of a domain (/segments): each form with its
     * context, its state in every target language that has a row for it, and
     * the translations it has, in the order /content sends them.
     *
     * @param array $filter id, locale, status, search, page (from 1), per_page
     * @return array{items:array, total:int}|WP_Error
     */
    public function segments(array $filter) {
        global $wpdb;

        $group = self::parse_resource_id(isset($filter['id']) ? (string) $filter['id'] : '');
        if (!$group) {
            return new WP_Error('bad_request', 'Invalid string group id', array('status' => 400));
        }
        $targets  = self::targets();
        $locale   = isset($filter['locale']) && in_array($filter['locale'], $targets, true) ? (string) $filter['locale'] : '';
        $status   = isset($filter['status']) && is_string($filter['status']) ? $filter['status'] : '';
        $search   = isset($filter['search']) && is_string($filter['search']) ? trim($filter['search']) : '';
        $page     = max(1, isset($filter['page']) ? (int) $filter['page'] : 1);
        $per_page = min(LATWAITT_Cloud_TRP::MAX_PER_PAGE, max(1, isset($filter['per_page']) ? (int) $filter['per_page'] : 25));
        $asked    = $locale !== '' ? array($locale) : $targets;

        $originals = self::originals_table();
        if ($originals === '' || $group['language'] !== self::source()) {
            return array('items' => array(), 'total' => 0);
        }

        $where  = 'domain = %s';
        $params = array($originals, $group['domain']);
        if ($search !== '') {
            $where   .= ' AND (original LIKE %s OR original_plural LIKE %s)';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        $strings = (array) $wpdb->get_results($wpdb->prepare("SELECT id, original, original_plural, context FROM %i WHERE {$where} ORDER BY id ASC", $params), ARRAY_A);

        // The rows each language has for these strings: "<original id>#<form>" => [status, translated].
        $rows = array();
        $ids  = array_map('intval', array_column($strings, 'id'));
        foreach ($targets as $target) {
            $rows[$target] = $this->language_rows($target, $ids);
        }

        $items = array();
        foreach ($strings as $string) {
            $id     = (int) $string['id'];
            $plural = (string) $string['original_plural'];
            $forms  = array(0 => true);
            foreach ($rows as $by_form) {
                foreach (array_keys($by_form) as $form_key) {
                    list($original_id, $form) = array_map('intval', explode('#', $form_key));
                    if ($original_id === $id) {
                        $forms[$form] = true;
                    }
                }
            }
            ksort($forms);

            foreach (array_keys($forms) as $form) {
                $locales      = array();
                $translations = array();
                foreach ($targets as $target) {
                    if (!isset($rows[$target][$id . '#' . $form])) {
                        continue;
                    }
                    $row              = $rows[$target][$id . '#' . $form];
                    $locales[$target] = $row['status'] === 0 ? LATWAITT_Cloud_TRP::MISSING : LATWAITT_Cloud_TRP::TRANSLATED;
                    if ($row['status'] !== 0 && $row['translated'] !== '') {
                        $translations[$target] = $row['translated'];
                    }
                }
                if ($status !== '' && !self::has_state($locales, $asked, $status)) {
                    continue;
                }
                $context = self::context_of($string['context'], $form, $plural);
                $items[] = array(
                    'key'          => self::key($id, $string['original'], $plural, $form),
                    'text'         => $form > 0 && $plural !== '' ? $plural : (string) $string['original'],
                    'context'      => $context === '' ? null : $context,
                    'locales'      => (object) $locales,
                    'translations' => (object) $translations,
                );
            }
        }

        return array('items' => array_slice($items, ($page - 1) * $per_page, $per_page), 'total' => count($items));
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

    /**
     * The rows one language has for these originals, one per form: the most
     * advanced status among duplicates.
     *
     * @param string $locale
     * @param int[]  $original_ids
     * @return array<string,array{status:int, translated:string}> "<original id>#<form>" => row.
     */
    private function language_rows($locale, array $original_ids) {
        global $wpdb;

        $table = self::language_table($locale);
        if ($table === '' || empty($original_ids)) {
            return array();
        }

        $out = array();
        foreach (array_chunk($original_ids, 1000) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
                "SELECT original_id, plural_form, status, translated FROM %i WHERE original_id IN ($in) ORDER BY status DESC",
                array_merge(array($table), $chunk)
            ), ARRAY_A);
            foreach ($rows as $row) {
                $key = (int) $row['original_id'] . '#' . (int) $row['plural_form'];
                if (!isset($out[$key])) {
                    $out[$key] = array('status' => (int) $row['status'], 'translated' => (string) $row['translated']);
                }
            }
        }

        return $out;
    }

    /* ------------------------------------------------------------------
     * /content, /estimate, /translations
     * ------------------------------------------------------------------ */

    /**
     * The forms of a domain still waiting for a translation in `locale` —
     * every form, whatever its translation, with $again — only the chosen
     * ones when there are any. Rows held by a string batch started on the
     * String Translation screen and still open for this language are left to
     * that batch.
     *
     * @param string                   $id
     * @param string                   $locale
     * @param array<string,bool>|null  $chosen chosen_keys(); null = the whole group.
     * @param bool                     $again  Translate again.
     * @return array<string,array{text:string, context:string, original:string, plural:string, original_id:int, form:int, rows:int[]}> Key => form.
     */
    private function strings_to_translate($id, $locale, $chosen = null, $again = false) {
        global $wpdb;

        $group = self::parse_resource_id($id);
        if (!$group || $group['language'] !== self::source() || $group['language'] === $locale || !in_array($locale, self::targets(), true)) {
            return array();
        }
        $originals = self::originals_table();
        $table     = self::language_table($locale);
        if ($originals === '' || $table === '') {
            return array();
        }

        $statuses = $again ? LATWAITT_TRP_Service::all_statuses() : array(LATWAITT_TRP_Service::status_not_translated());
        $in       = implode(', ', array_fill(0, count($statuses), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- TranslatePress tables, placeholders only
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
            "SELECT t.id, t.original_id, t.plural_form, o.original, o.original_plural, o.context
             FROM %i t INNER JOIN %i o ON o.id = t.original_id
             WHERE o.domain = %s AND t.status IN ($in)
             ORDER BY t.original_id ASC, t.plural_form ASC, t.id ASC",
            array_merge(array($table, $originals, $group['domain']), $statuses)
        ), ARRAY_A);

        $busy = self::open_batch_rows($locale);
        $out  = array();
        foreach ($rows as $row) {
            $original_id = (int) $row['original_id'];
            $form        = (int) $row['plural_form'];
            if (isset($busy[(int) $row['id']]) || ($chosen !== null && !isset($chosen[$original_id . '#' . $form]))) {
                continue;
            }
            $plural = (string) $row['original_plural'];
            $text   = $form > 0 && $plural !== '' ? $plural : (string) $row['original'];
            if (trim($text) === '') {
                continue;
            }
            $key = self::key($original_id, $row['original'], $plural, $form);
            if (!isset($out[$key])) {
                $out[$key] = array(
                    'text'        => $text,
                    'context'     => self::context_of($row['context'], $form, $plural),
                    'original'    => (string) $row['original'],
                    'plural'      => $plural,
                    'original_id' => $original_id,
                    'form'        => $form,
                    'rows'        => array(),
                );
            }
            $out[$key]['rows'][] = (int) $row['id'];
        }

        return $out;
    }

    /**
     * Gettext rows held by a string batch still open for one language.
     *
     * @param string $locale
     * @return array<int,bool>
     */
    private static function open_batch_rows($locale) {
        global $wpdb;

        $in = implode(', ', array_fill(0, count(self::OPEN_STATUSES), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
        $maps = (array) $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
            "SELECT source_strings_json FROM %i WHERE element_type = %s AND target_lang = %s AND status IN ($in)",
            array_merge(array(LATWAITT_Database::get_table_name(), 'trp_gettext_job', (string) $locale), self::OPEN_STATUSES)
        ));

        $ids = array();
        foreach ($maps as $json) {
            $decoded = json_decode((string) $json, true);
            foreach (array_keys(is_array($decoded) ? $decoded : array()) as $row_id) {
                $ids[(int) $row_id] = true;
            }
        }

        return $ids;
    }

    /**
     * What /content returns for a domain in one language, or null when it
     * has nothing to translate.
     *
     * @param string                  $id
     * @param string                  $locale
     * @param array<string,bool>|null $chosen
     * @param bool                    $again  Translate again: every form, and a source_hash that says so.
     * @return array|null
     */
    public function entry($id, $locale, $chosen = null, $again = false) {
        $forms = $this->strings_to_translate($id, $locale, $chosen, $again);
        if (empty($forms)) {
            return null;
        }
        $group = self::parse_resource_id($id);

        $strings  = array();
        $segments = array();
        foreach ($forms as $key => $form) {
            $strings[$key] = $form['text'];
            if ($form['context'] !== '') {
                $segments[$key] = array('context' => $form['context']);
            }
        }

        return array(
            'type'        => self::TYPE,
            'id'          => (string) $id,
            'locale'      => $locale,
            'title'       => $chosen === null ? $group['domain'] : sprintf('%s (%d %s)', $group['domain'], count($chosen), count($chosen) === 1 ? 'string' : 'strings'),
            'kind'        => 'strings',
            'source_hash' => ($again ? self::AGAIN_HASH : '') . substr(md5(implode(',', array_keys($strings))), 0, 12),
            'strings'     => (object) $strings,
            'segments'    => empty($segments) ? null : (object) $segments,
            'reference'   => null,
            'note'        => sprintf('Interface strings of the "%s" text domain (texts of a theme or a plugin, passed through gettext). Each one is independent.', $group['domain']),
        );
    }

    /**
     * Words /content would send for a domain in one language.
     *
     * @param string                  $id
     * @param string                  $locale
     * @param array<string,bool>|null $chosen
     * @param bool                    $again  Translate again.
     * @return int
     */
    public function words($id, $locale, $chosen = null, $again = false) {
        $texts = array_column($this->strings_to_translate($id, $locale, $chosen, $again), 'text');

        return LATWAITT_Cloud_Words::count_item($texts, self::source());
    }

    /**
     * Writes the translations of a domain: each form whose string still has
     * the text that was read (the version in its key) and a row still waiting
     * in this language — any row of the form, for a domain read for
     * "Translate again" — the rest is skipped.
     *
     * @param string $id
     * @param string $locale
     * @param array  $strings key => translation
     * @param string $hash    source_hash from /content.
     * @return int|WP_Error Rows written.
     */
    public function save($id, $locale, array $strings, $hash = '') {
        $group = self::parse_resource_id($id);
        if (!$group) {
            return new WP_Error('bad_request', 'Invalid string group id', array('status' => 400));
        }

        $again   = self::is_again_hash($hash);
        $waiting = $this->strings_to_translate($id, $locale, null, $again);
        if (empty($waiting)) {
            return 0;
        }

        $by_form = array();
        foreach ($waiting as $form) {
            $by_form[$form['original_id'] . '#' . $form['form']] = $form;
        }

        $rows = array();
        foreach ($strings as $key => $value) {
            $parsed = self::parse_key($key);
            if (!$parsed || !is_scalar($value) || trim((string) $value) === '' || !isset($by_form[$parsed['id'] . '#' . $parsed['form']])) {
                continue;
            }
            $form = $by_form[$parsed['id'] . '#' . $parsed['form']];
            if (self::version($form['original'], $form['plural']) !== $parsed['version']) {
                continue;
            }
            foreach ($form['rows'] as $row_id) {
                $rows[$row_id] = (string) $value;
            }
        }

        if (empty($rows)) {
            return 0;
        }

        return $again
            ? LATWAITT_TRP_Service::save_gettext_translations($locale, $rows, LATWAITT_TRP_Service::all_statuses(), true)
            : LATWAITT_TRP_Service::save_gettext_translations($locale, $rows);
    }
}
