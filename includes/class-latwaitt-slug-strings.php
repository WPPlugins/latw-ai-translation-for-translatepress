<?php
/**
 * Translated URL slugs, through TranslatePress SEO Pack.
 *
 * SEO Pack keeps translated slugs in its own tables and only ever makes one
 * while a visitor loads a page, and only when none exists. A batch job never
 * produced any. This class derives the slug from the title or name the job
 * has just translated and hands it to SEO Pack's own storage.
 *
 * The rule: jobs only FILL MISSING slugs (sync_post(), sync_term()). A slug
 * somebody may already have linked to or indexed is never changed by a
 * translation job, because nothing redirects the old translated URL to a new
 * one. Replacing existing slugs is an explicit act of the add-on, through the
 * SCOPE_MACHINE / SCOPE_ALL scopes of apply_posts() and apply_terms().
 *
 * Writes go through TRP_Slug_Query::insert_slugs() / update_slugs() only (held
 * by LATWAITT_TRP_Service::slug_query()), with TRP_Query's status constants.
 *
 * Public API for the Pro add-on: plan_posts(), plan_terms(), apply_posts(),
 * apply_terms(), derive_slug(), is_available(), is_enabled().
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Slug_Strings {

    /** Only add a slug where there is no translation. What jobs use. */
    const SCOPE_MISSING = 'missing';

    /** Add, and replace a machine translation (status 0 or 1). */
    const SCOPE_MACHINE = 'machine';

    /** Add, and replace any translation, a hand-made one (status 2) included. */
    const SCOPE_ALL = 'all';

    /**
     * '1' or '0': whether jobs give translated pages and terms a slug
     * (Settings → Translation → URL slugs). Absent = on.
     */
    const OPTION = 'latwaitt_translate_slugs';

    /** WordPress's column holds 200 characters. */
    const MAX_LENGTH = 200;

    /* ------------------------------------------------------------------
     * Availability
     * ------------------------------------------------------------------ */

    /**
     * Whether SEO Pack's slug storage can be written to.
     *
     * @return bool
     */
    public static function is_available() {
        return LATWAITT_TRP_Service::slug_query() !== null;
    }

    /**
     * Whether jobs should fill missing slugs: SEO Pack is usable and the
     * setting is not switched off. The setting is also enforced here, so a
     * checkbox that was disabled in the browser cannot be bypassed.
     *
     * @return bool
     */
    public static function is_enabled() {
        return self::is_available() && (string) get_option(self::OPTION, '1') !== '0';
    }

    /* ------------------------------------------------------------------
     * Deriving a slug
     * ------------------------------------------------------------------ */

    /**
     * A URL slug from a translated title or name.
     *
     * @param string $text
     * @return string '' when nothing usable is left, or the result is only
     *                digits (WordPress reads such a slug as an id).
     */
    public static function derive_slug($text) {
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = wp_strip_all_tags($text);
        $slug = sanitize_title($text);

        if (strlen($slug) > self::MAX_LENGTH) {
            $slug = substr($slug, 0, self::MAX_LENGTH);
            // Do not leave half of a %XX escape, or a trailing dash, behind.
            $slug = preg_replace('/%[0-9a-f]?$/i', '', $slug);
            $slug = rtrim((string) $slug, '-');
        }

        if ($slug === '' || ctype_digit($slug)) {
            return '';
        }

        return $slug;
    }

    /* ------------------------------------------------------------------
     * Planning (never writes)
     * ------------------------------------------------------------------ */

    /**
     * What a slug run would do to some posts.
     *
     * @param int[]  $post_ids
     * @param string $target_lang
     * @param string $scope       One of the SCOPE_* constants.
     * @return array[] One item per post id, in order. Keys: id, kind ('post'),
     *                 title, original_slug, current, current_status (int|null),
     *                 new_slug, action ('add'|'change'|'keep'|'skip'), reason,
     *                 message, old_url, new_url, row_id.
     */
    public static function plan_posts(array $post_ids, $target_lang, $scope = self::SCOPE_MISSING) {
        $subjects = array();

        foreach (self::ids($post_ids) as $post_id) {
            $post    = get_post($post_id);
            $subject = array('id' => $post_id, 'kind' => 'post', 'title' => '', 'slug' => '', 'texts' => array(), 'url' => '', 'skip' => '');

            if (!$post instanceof WP_Post) {
                $subject['skip'] = 'not_found';
            } else {
                $subject['title'] = html_entity_decode(wp_strip_all_tags((string) get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $subject['slug']  = (string) $post->post_name;
                $subject['texts'] = self::text_candidates((string) $post->post_title);

                if (!LATWAITT_TRP_Service::is_translated_post_type($post->post_type) || $post->post_status !== 'publish') {
                    $subject['skip'] = 'not_public';
                } elseif ((int) get_option('page_on_front') === $post_id && get_option('show_on_front') === 'page') {
                    $subject['skip'] = 'front_page';
                } elseif ($subject['slug'] === '') {
                    $subject['skip'] = 'no_slug';
                } else {
                    $link = get_permalink($post);
                    $subject['url'] = is_string($link) ? $link : '';
                }
            }

            $subjects[] = $subject;
        }

        return self::plan($subjects, $target_lang, $scope);
    }

    /**
     * What a slug run would do to some taxonomy terms. As plan_posts(), with
     * kind 'term'; ids are term ids.
     *
     * @param int[]  $term_ids
     * @param string $target_lang
     * @param string $scope
     * @return array[]
     */
    public static function plan_terms(array $term_ids, $target_lang, $scope = self::SCOPE_MISSING) {
        $subjects = array();

        foreach (self::ids($term_ids) as $term_id) {
            $term    = get_term($term_id);
            $subject = array('id' => $term_id, 'kind' => 'term', 'title' => '', 'slug' => '', 'texts' => array(), 'url' => '', 'skip' => '');

            if (!$term instanceof WP_Term) {
                $subject['skip'] = 'not_found';
            } else {
                $taxonomy         = get_taxonomy($term->taxonomy);
                $subject['title'] = html_entity_decode(wp_strip_all_tags((string) $term->name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $subject['slug']  = (string) $term->slug;
                $subject['texts'] = self::text_candidates((string) $term->name);

                if (!$taxonomy || empty($taxonomy->public) || !array_key_exists($term->taxonomy, LATWAITT_Term_Strings::get_translatable_taxonomies())) {
                    $subject['skip'] = 'not_public';
                } elseif ($subject['slug'] === '') {
                    $subject['skip'] = 'no_slug';
                } else {
                    $link = get_term_link($term);
                    $subject['url'] = is_string($link) ? $link : '';
                }
            }

            $subjects[] = $subject;
        }

        return self::plan($subjects, $target_lang, $scope);
    }

    /**
     * The shared planner: one item per subject.
     *
     * @param array[] $subjects
     * @param string  $target_lang
     * @param string  $scope
     * @return array[]
     */
    private static function plan(array $subjects, $target_lang, $scope) {
        $target_lang = (string) $target_lang;
        $scope       = in_array($scope, array(self::SCOPE_MISSING, self::SCOPE_MACHINE, self::SCOPE_ALL), true) ? $scope : self::SCOPE_MISSING;

        $general = '';
        if (!self::is_available()) {
            $general = 'unavailable';
        } elseif (!LATWAITT_TRP_Service::is_translation_language($target_lang) || $target_lang === LATWAITT_TRP_Service::get_default_language()) {
            $general = 'invalid_language';
        }

        $current = array();
        if ($general === '') {
            $originals = array();
            foreach ($subjects as $subject) {
                if ($subject['skip'] === '' && $subject['slug'] !== '') {
                    $originals[] = $subject['slug'];
                }
            }
            $current = LATWAITT_TRP_Service::get_slug_translations($originals, $target_lang);
        }

        $items = array();

        foreach ($subjects as $subject) {
            $key  = LATWAITT_TRP_Service::normalize_slug($subject['slug']);
            $row  = isset($current[$key]) ? $current[$key] : null;
            $has  = $row !== null && trim($row['translated']) !== '' && (int) $row['status'] !== LATWAITT_TRP_Service::status_not_translated();
            $item = array(
                'id'             => (int) $subject['id'],
                'kind'           => $subject['kind'],
                'title'          => $subject['title'],
                'original_slug'  => $subject['slug'],
                'current'        => $has ? $row['translated'] : '',
                'current_status' => $has ? (int) $row['status'] : null,
                'new_slug'       => '',
                'action'         => 'skip',
                'reason'         => '',
                'message'        => '',
                'old_url'        => '',
                'new_url'        => '',
                'row_id'         => $row !== null ? (int) $row['id'] : 0,
            );

            $reason = $general !== '' ? $general : $subject['skip'];

            if ($reason === '') {
                $translated = LATWAITT_TRP_Service::get_dictionary_translation($subject['texts'], $target_lang);

                if ($translated === null) {
                    $reason = 'title_not_translated';
                } else {
                    $item['new_slug'] = self::derive_slug($translated['translated']);
                    if ($item['new_slug'] === '') {
                        $reason = 'slug_empty';
                    }
                }
            }

            if ($reason !== '') {
                $item['reason'] = $reason;
            } elseif (!$has) {
                $item['action'] = 'add';
            } elseif (LATWAITT_TRP_Service::normalize_slug($item['new_slug']) === LATWAITT_TRP_Service::normalize_slug($item['current'])) {
                $item['action'] = 'keep';
                $item['reason'] = 'same';
            } elseif (self::scope_replaces($scope, (int) $item['current_status'])) {
                $item['action'] = 'change';
            } else {
                $item['action'] = 'keep';
                $item['reason'] = (int) $item['current_status'] === (int) LATWAITT_TRP_Service::query()->get_constant_machine_translated() ? 'machine_kept' : 'human';
            }

            $item['message'] = self::message($item);
            self::add_urls($item, $subject['url'], $target_lang);
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Whether a scope may replace a translation of this status.
     *
     * @param string $scope
     * @param int    $status
     * @return bool
     */
    private static function scope_replaces($scope, $status) {
        if ($scope === self::SCOPE_ALL) {
            return true;
        }

        return $scope === self::SCOPE_MACHINE && $status === (int) LATWAITT_TRP_Service::query()->get_constant_machine_translated();
    }

    /* ------------------------------------------------------------------
     * Applying
     * ------------------------------------------------------------------ */

    /**
     * Plan again, then write: the answer of plan_posts() with a 'result'
     * ('added'|'changed'|'kept'|'skipped'|'failed') and 'stored' (the slug now
     * stored, which may carry a -2 suffix SEO Pack added) on every item.
     *
     * The plan is always made here, fresh: a plan a client sent back may be
     * out of date, a translation made by hand in between included.
     *
     * @param int[]  $post_ids
     * @param string $target_lang
     * @param string $scope
     * @return array[]
     */
    public static function apply_posts(array $post_ids, $target_lang, $scope = self::SCOPE_MISSING) {
        return self::apply(self::plan_posts($post_ids, $target_lang, $scope), $target_lang);
    }

    /**
     * As apply_posts(), for terms.
     *
     * @param int[]  $term_ids
     * @param string $target_lang
     * @param string $scope
     * @return array[]
     */
    public static function apply_terms(array $term_ids, $target_lang, $scope = self::SCOPE_MISSING) {
        return self::apply(self::plan_terms($term_ids, $target_lang, $scope), $target_lang);
    }

    /**
     * Write the add and change items of a plan.
     *
     * @param array[] $items
     * @param string  $target_lang
     * @return array[]
     */
    private static function apply(array $items, $target_lang) {
        $slugs = LATWAITT_TRP_Service::slug_query();
        $query = LATWAITT_TRP_Service::query();

        foreach ($items as $i => $item) {
            $items[$i]['result'] = $item['action'] === 'keep' ? 'kept' : 'skipped';
            $items[$i]['stored'] = $item['current'];
        }

        if (!$slugs || !$query) {
            return $items;
        }

        $machine = (int) $query->get_constant_machine_translated();
        $inserts = array();
        $updates = array();

        foreach ($items as $i => $item) {
            if ($item['action'] === 'add' && $item['row_id'] <= 0) {
                $inserts[$i] = array(
                    'original'   => $item['original_slug'],
                    'translated' => $item['new_slug'],
                    'status'     => $machine,
                    'type'       => $item['kind'] === 'term' ? 'term' : 'post',
                );
            } elseif ($item['action'] === 'add' || $item['action'] === 'change') {
                // A row exists (empty, or not translated yet): an insert would
                // be ignored, so it is updated.
                $updates[$i] = array(
                    'id'         => $item['row_id'],
                    'translated' => $item['new_slug'],
                    'status'     => $machine,
                );
            }
        }

        // One call per object: SEO Pack makes slugs unique against what is
        // stored, so the second of two identical titles must see the first.
        foreach ($inserts as $i => $slug) {
            try {
                $slugs->insert_slugs(array($slug), (string) $target_lang);
            } catch (\Throwable $e) {
                self::log_failure($items[$i], $e->getMessage());
            }
        }

        foreach ($updates as $i => $slug) {
            try {
                $slugs->update_slugs(array($slug), (string) $target_lang);
            } catch (\Throwable $e) {
                self::log_failure($items[$i], $e->getMessage());
            }
        }

        $written = array_keys($inserts + $updates);
        if (empty($written)) {
            return $items;
        }

        $originals = array();
        foreach ($written as $i) {
            $originals[] = $items[$i]['original_slug'];
        }
        $stored = LATWAITT_TRP_Service::get_slug_translations($originals, (string) $target_lang);

        foreach ($written as $i) {
            $key = LATWAITT_TRP_Service::normalize_slug($items[$i]['original_slug']);
            $now = isset($stored[$key]) ? $stored[$key] : null;
            $ok  = $now !== null && trim($now['translated']) !== ''
                && (int) $now['status'] === $machine
                && ($items[$i]['action'] === 'add' || LATWAITT_TRP_Service::normalize_slug($now['translated']) !== LATWAITT_TRP_Service::normalize_slug($items[$i]['current']));

            if ($ok) {
                $items[$i]['result'] = $items[$i]['action'] === 'change' ? 'changed' : 'added';
                $items[$i]['stored'] = $now['translated'];
            } else {
                $items[$i]['result'] = 'failed';
                self::log_failure($items[$i], 'the slug was not stored');
            }
        }

        return $items;
    }

    /* ------------------------------------------------------------------
     * What jobs call
     * ------------------------------------------------------------------ */

    /**
     * After a page's title is translated: add the slug if it has none. Never
     * changes an existing one, never throws.
     *
     * @param int    $post_id
     * @param string $target_lang
     */
    public static function sync_post($post_id, $target_lang) {
        try {
            if (self::is_enabled()) {
                self::apply_posts(array((int) $post_id), (string) $target_lang, self::SCOPE_MISSING);
            }
        } catch (\Throwable $e) {
            LATWAITT_TRP_Service::log('slug sync failed', array('post_id' => (int) $post_id, 'target_lang' => (string) $target_lang, 'error' => $e->getMessage()), 'warning');
        }
    }

    /**
     * As sync_post(), for a taxonomy term.
     *
     * @param int    $term_id
     * @param string $target_lang
     */
    public static function sync_term($term_id, $target_lang) {
        try {
            if (self::is_enabled()) {
                self::apply_terms(array((int) $term_id), (string) $target_lang, self::SCOPE_MISSING);
            }
        } catch (\Throwable $e) {
            LATWAITT_TRP_Service::log('slug sync failed', array('term_id' => (int) $term_id, 'target_lang' => (string) $target_lang, 'error' => $e->getMessage()), 'warning');
        }
    }

    /**
     * What the strings preview says about one object's slug: a plan with the
     * missing scope, plus whether the setting is on. Read-only.
     *
     * @param string $kind        'post' or 'term'.
     * @param int    $id
     * @param string $target_lang
     * @return array The plan item, plus 'enabled' (bool) and a one-line 'summary'.
     */
    public static function preview($kind, $id, $target_lang) {
        $plan = $kind === 'term'
            ? self::plan_terms(array((int) $id), $target_lang, self::SCOPE_MISSING)
            : self::plan_posts(array((int) $id), $target_lang, self::SCOPE_MISSING);

        $item            = $plan[0];
        $item['enabled'] = self::is_enabled();

        if ($item['current'] !== '') {
            $current = rawurldecode($item['current']);
            $line = sprintf(
                /* translators: %s: the translated URL slug already in use */
                __('Current URL slug: %s. A translation never changes it.', 'latw-ai-translation-for-translatepress'),
                $current
            );
        } elseif (!$item['enabled'] && $item['action'] === 'add') {
            $line = __('No translated URL slug yet; the translated address uses the original slug. A translation will not add one because URL slugs are switched off under Settings → Translation.', 'latw-ai-translation-for-translatepress');
        } elseif ($item['action'] === 'add') {
            $line = sprintf(
                /* translators: %s: the URL slug a translation would add */
                __('No translated URL slug yet; the translated address uses the original slug. A translation will add: %s', 'latw-ai-translation-for-translatepress'),
                rawurldecode($item['new_slug'])
            );
        } else {
            $line = __('No translated URL slug yet; the translated address uses the original slug.', 'latw-ai-translation-for-translatepress');
            if ($item['message'] !== '') {
                $line .= ' ' . $item['message'];
            }
        }

        $item['summary'] = $line;

        return $item;
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * @param array $ids
     * @return int[]
     */
    private static function ids(array $ids) {
        return array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
    }

    /**
     * The spellings a title or name may be stored under in TranslatePress's
     * dictionary: as written, trimmed, as wptexturize() renders it, and with
     * the entities encoded or decoded (a stored "Audio &amp; Radio", a
     * rendered "&#8211;").
     *
     * @param string $text
     * @return string[]
     */
    private static function text_candidates($text) {
        $bases = array($text);
        if (function_exists('wptexturize')) {
            $bases[] = wptexturize($text);
        }

        $out = array();
        foreach ($bases as $base) {
            $decoded  = html_entity_decode($base, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $variants = array(
                $base,
                $decoded,
                htmlspecialchars($decoded, ENT_NOQUOTES, 'UTF-8', false),
                htmlspecialchars($decoded, ENT_QUOTES, 'UTF-8', false),
            );

            foreach ($variants as $variant) {
                $trimmed = function_exists('trp_full_trim') ? trp_full_trim($variant) : trim($variant);
                foreach (array($variant, $trimmed) as $candidate) {
                    if (is_string($candidate) && trim($candidate) !== '') {
                        $out[$candidate] = true;
                    }
                }
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * The human-readable line of an item.
     *
     * @param array $item
     * @return string
     */
    private static function message(array $item) {
        switch ($item['reason']) {
            case 'unavailable':
                return __('Requires TranslatePress SEO Pack.', 'latw-ai-translation-for-translatepress');
            case 'invalid_language':
                return __('This is not a translation language of TranslatePress.', 'latw-ai-translation-for-translatepress');
            case 'not_found':
                return __('Not found.', 'latw-ai-translation-for-translatepress');
            case 'not_public':
                return __('Not published, or not a public page or category.', 'latw-ai-translation-for-translatepress');
            case 'front_page':
                return __('The front page has no URL slug.', 'latw-ai-translation-for-translatepress');
            case 'no_slug':
                return __('It has no slug in the original language.', 'latw-ai-translation-for-translatepress');
            case 'title_not_translated':
                return $item['kind'] === 'term'
                    ? __('The name is not translated yet, so no slug can be made.', 'latw-ai-translation-for-translatepress')
                    : __('The title is not translated yet, so no slug can be made.', 'latw-ai-translation-for-translatepress');
            case 'slug_empty':
                return __('The translated title leaves no usable slug (empty, or only digits).', 'latw-ai-translation-for-translatepress');
            case 'same':
                return __('The slug is already what the translated title gives.', 'latw-ai-translation-for-translatepress');
            case 'human':
                return __('The existing slug was set by hand and is kept.', 'latw-ai-translation-for-translatepress');
            case 'machine_kept':
                return __('An existing translated slug is kept.', 'latw-ai-translation-for-translatepress');
        }

        return '';
    }

    /**
     * Best-effort old and new URL of an item: the page's URL in the language,
     * and the same with the slug swapped. Left empty when TranslatePress's URL
     * converter does not answer or the slug is not in the URL.
     *
     * @param array  $item        Edited in place.
     * @param string $source_url  The object's URL in the default language.
     * @param string $target_lang
     */
    private static function add_urls(array &$item, $source_url, $target_lang) {
        if ($source_url === '' || $item['new_slug'] === '' || !in_array($item['action'], array('add', 'change', 'keep'), true)) {
            return;
        }

        $old = LATWAITT_TRP_Service::url_for_language($source_url, $target_lang);
        if ($old === '') {
            return;
        }

        $item['old_url'] = $old;

        $segment = $item['current'] !== '' ? $item['current'] : $item['original_slug'];
        $needle  = '/' . trim($segment, '/') . '/';
        $pos     = strrpos($old, $needle);

        if ($pos !== false) {
            $item['new_url'] = substr($old, 0, $pos) . '/' . $item['new_slug'] . '/' . substr($old, $pos + strlen($needle));
        }
    }

    /**
     * @param array  $item
     * @param string $error
     */
    private static function log_failure(array $item, $error) {
        LATWAITT_TRP_Service::log('slug not written', array(
            'kind'  => $item['kind'],
            'id'    => $item['id'],
            'slug'  => $item['new_slug'],
            'error' => $error,
        ), 'warning');
    }
}
