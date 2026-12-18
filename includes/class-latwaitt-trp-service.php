<?php
/**
 * TranslatePress bridge.
 *
 * The counterpart of the WPML build's TS_Service and the Polylang build's
 * PLL_Service, and it exposes the same public surface under the same names —
 * the rest of the plugin calls it by class name, there is no interface.
 *
 * The mechanics are TranslatePress's own. There is nothing to extract: TP
 * collects every string itself from the rendered HTML and keeps it in
 *
 *   {prefix}trp_original_strings          one row per distinct original
 *   {prefix}trp_original_meta             original_id → post_parent_id
 *   {prefix}trp_dictionary_{def}_{lang}   one row per original per language
 *   {prefix}trp_gettext_{lang}            gettext strings per language
 *
 * so a "page job" is simply the untranslated dictionary rows whose original
 * TranslatePress saw on that post, and the write-back is TranslatePress's own
 * TRP_Query::update_strings() with status MACHINE_TRANSLATED.
 *
 * Two rules hold everywhere in this class:
 *
 *   - Only rows with status NOT_TRANSLATED (0) are collected. A row a person
 *     corrected in the TranslatePress editor (HUMAN_REVIEWED, 2) and a gettext
 *     row translated by a language file (4) are never read into a job.
 *   - Only status MACHINE_TRANSLATED (1) is written, and only onto a row that
 *     is still untranslated at the moment of writing — the row is read back
 *     from the database right before the save, because update_strings() is an
 *     upsert that would happily overwrite a correction made in the meantime.
 *
 * Two exceptions widen them, each on someone's explicit request: Translate
 * Again replaces the rows of a page that already have a translation — the
 * machine translations only (MODE_AGAIN_MACHINE), the machine translations
 * this plugin did not write (MODE_AGAIN_KEEP_LATW), or every row, hand
 * corrections included (MODE_AGAIN) — and save_corrections() writes
 * HUMAN_REVIEWED (2) onto the individual strings it is given.
 *
 * Every table name comes from TranslatePress's API, never glued together here.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_TRP_Service {

    /**
     * Our engine's key in TranslatePress's engine list and settings.
     */
    const ENGINE_ID = 'latwaitt_ai';

    /** Dictionary-string lock context, as TRP_Machine_Translator::translate() names it. */
    const LOCK_CONTEXT_REGULAR = 'regular';

    /** Gettext-string lock context. */
    const LOCK_CONTEXT_GETTEXT = 'gettext';

    /** Translate every untranslated string of the page. */
    const MODE_FULL = 'full';

    /**
     * Same as full. TranslatePress already keeps a row per string, so only
     * what is untranslated is ever sent — "delta" is how this build always
     * works. The value is accepted so the add-on's setting keeps its meaning.
     */
    const MODE_DELTA = 'delta';

    /** As delta, and send the page's translated strings along as reference. */
    const MODE_DELTA_CONTEXT = 'delta-context';

    /**
     * "Translate Again": every string of the page, whatever it holds now —
     * machine translations, hand corrections (status 2) and, for gettext,
     * language-file translations (status 4) are all replaced. Not an
     * outdated mode: it is never asked of `latwaitt_outdated_mode`. A row
     * carries it as the `-again` suffix of its translation_type, which is
     * what widens writable_statuses() for that row and nothing else.
     */
    const MODE_AGAIN = 'again';

    /**
     * "Translate Again", machine translations only: every string of the page
     * that is untranslated (0) or machine translated (1) is collected and
     * replaced; a hand correction (2) and a language-file translation (4)
     * stay, exactly as they do for a normal job — the hand-correction guards
     * on collecting and on saving all still apply. Carried as the
     * `-again-machine` suffix of a row's translation_type, which
     * is_again_row() deliberately does not match.
     */
    const MODE_AGAIN_MACHINE = 'again-machine';

    /**
     * "Translate Again", keeping LATW's translations: as MODE_AGAIN_MACHINE,
     * less every string whose current translation this plugin wrote
     * (LATWAITT_String_Registry). Replaces the machine translations of other
     * engines and the strings still untranslated; what a LATW job translated
     * — on this page or on any other that shares the string — stays.
     *
     * The registry is read three times: when the job is queued, right before
     * it is sent (a job of the same batch may have translated a shared string
     * meanwhile) and when its answer is saved (one may have done so while it
     * was out). Carried as the `-again-keep-latw` suffix, which neither
     * is_again_row() nor is_again_machine_row() matches: every guard that
     * protects a hand correction applies.
     */
    const MODE_AGAIN_KEEP_LATW = 'again-keep-latw';

    /**
     * How many already-translated strings of a page go to the model as
     * reference in delta-context mode. The reference is a style guide, not
     * work, so it is capped rather than growing with the page.
     */
    const CONTEXT_LIMIT = 60;

    /** Maximum number of cleaned text blocks scanned from a post for ordering and source context. */
    const SOURCE_CONTEXT_SCAN_LIMIT = 200;

    /** Maximum number of original paragraphs attached as SOURCE CONTEXT in one prompt. */
    const SOURCE_CONTEXT_BLOCK_LIMIT = 40;

    /** Maximum total characters of SOURCE CONTEXT paragraphs attached to one prompt. */
    const SOURCE_CONTEXT_CHAR_LIMIT = 6000;

    /**
     * Whether the last dispatch_page_translation() call found nothing left to
     * translate and queued nothing. Read by callers to tell "up to date" apart
     * from a failure; mirrors PLL_Service::$last_up_to_date.
     *
     * @var bool
     */
    public static $last_up_to_date = false;

    /* ------------------------------------------------------------------
     * TranslatePress environment
     * ------------------------------------------------------------------ */

    /**
     * Whether TranslatePress is loaded and usable.
     *
     * @return bool
     */
    public static function is_trp_active() {
        return defined('TRP_PLUGIN_VERSION')
            && class_exists('TRP_Translate_Press')
            && method_exists('TRP_Translate_Press', 'get_trp_instance');
    }

    /**
     * The TranslatePress instance, or null before it has booted.
     *
     * @return TRP_Translate_Press|null
     */
    public static function trp() {
        if (!self::is_trp_active()) {
            return null;
        }

        $trp = TRP_Translate_Press::get_trp_instance();

        return is_object($trp) ? $trp : null;
    }

    /**
     * TRP_Query, or null.
     *
     * @return TRP_Query|null
     */
    public static function query() {
        $trp = self::trp();
        if (!$trp) {
            return null;
        }

        $query = $trp->get_component('query');

        return is_object($query) ? $query : null;
    }

    /**
     * TranslatePress settings (trp_settings plus its sub-options).
     *
     * @return array
     */
    public static function settings() {
        $trp = self::trp();

        if ($trp) {
            $component = $trp->get_component('settings');
            if (is_object($component) && method_exists($component, 'get_settings')) {
                $settings = $component->get_settings();
                if (is_array($settings)) {
                    return $settings;
                }
            }
        }

        // Before TranslatePress boots, or without it: the stored option.
        $settings = get_option('trp_settings');

        return is_array($settings) ? $settings : array();
    }

    /**
     * The site's default language, as a WordPress locale (e.g. 'en_US').
     *
     * @return string
     */
    public static function get_default_language() {
        $settings = self::settings();

        return !empty($settings['default-language']) ? (string) $settings['default-language'] : 'en_US';
    }

    /**
     * Language gettext originals are written in.
     *
     * Not the site's default language: themes and plugins ship English
     * source strings whatever the site speaks, so TranslatePress translates
     * gettext from en_US — through a filter we consult too, so both agree.
     *
     * @param string $target_lang
     * @return string
     */
    public static function get_gettext_source_language($target_lang = '') {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter, not declaring one of ours
        $source = apply_filters('trp_gettext_source_language', 'en_US', (string) $target_lang, array(), array());

        return is_string($source) && $source !== '' ? $source : 'en_US';
    }

    /**
     * Every TranslatePress language, keyed by locale, default language first.
     *
     * The array carries `display_name`, `native_name` and `translated_name`
     * for the same language so the admin views can read whichever they
     * expect — the same shape the other LATW builds return.
     *
     * @return array<string,array{code:string,display_name:string,native_name:string,translated_name:string,english_name:string,default_locale:string,iso:string,country_flag_url:string}>
     */
    public static function get_active_languages() {
        $settings = self::settings();
        $codes    = !empty($settings['translation-languages']) ? array_values(array_filter((array) $settings['translation-languages'], 'is_string')) : array();

        if (empty($codes)) {
            return array();
        }

        $trp       = self::trp();
        $languages = $trp ? $trp->get_component('languages') : null;

        $english = array();
        $native  = array();
        $shown   = array();
        $iso     = array();

        if (is_object($languages)) {
            $english = (array) $languages->get_language_names($codes, 'english_name');
            $native  = (array) $languages->get_language_names($codes, 'native_name');
            $shown   = (array) $languages->get_language_names($codes);
            $iso     = (array) $languages->get_iso_codes($codes);
        }

        $flags_url = defined('TRP_PLUGIN_URL') ? TRP_PLUGIN_URL . 'assets/images/flags/' : '';

        $out = array();
        foreach ($codes as $code) {
            $display = isset($shown[$code]) ? (string) $shown[$code] : $code;

            $out[$code] = array(
                'code'             => $code,
                'display_name'     => $display,
                'native_name'      => isset($native[$code]) ? (string) $native[$code] : $display,
                'translated_name'  => $display,
                'english_name'     => isset($english[$code]) ? (string) $english[$code] : $display,
                'default_locale'   => $code,
                'iso'              => isset($iso[$code]) ? (string) $iso[$code] : strtolower(strtok($code, '_')),
                'country_flag_url' => $flags_url !== '' ? $flags_url . $code . '.png' : '',
            );
        }

        return $out;
    }

    /**
     * Languages a dictionary string can be translated into: every
     * TranslatePress language except the default one.
     *
     * @return string[]
     */
    public static function get_translation_languages() {
        $default = self::get_default_language();

        return array_values(array_filter(array_keys(self::get_active_languages()), function ($code) use ($default) {
            return $code !== $default;
        }));
    }

    /**
     * Human-readable language name for the model prompt.
     *
     * English on purpose: "Polish" is what a model is instructed in most
     * reliably, whatever the site shows its visitors. Works for locales that
     * are not configured in TranslatePress too — en_US, the gettext source,
     * usually is not.
     *
     * @param string $code WordPress locale.
     * @return string
     */
    public static function get_language_name($code) {
        $code      = (string) $code;
        $languages = self::get_active_languages();

        if (isset($languages[$code]['english_name']) && $languages[$code]['english_name'] !== '') {
            return $languages[$code]['english_name'];
        }

        $trp       = self::trp();
        $component = $trp ? $trp->get_component('languages') : null;

        if (is_object($component)) {
            $all = (array) $component->get_languages('english_name');
            if (!empty($all[$code])) {
                return (string) $all[$code];
            }
        }

        return $code;
    }

    /**
     * Short ISO code for a locale ('pl_PL' → 'pl'), as TranslatePress maps it.
     *
     * @param string $code
     * @return string
     */
    public static function get_iso_code($code) {
        $trp       = self::trp();
        $component = $trp ? $trp->get_component('languages') : null;

        if (is_object($component)) {
            $iso = (array) $component->get_iso_codes(array((string) $code));
            if (!empty($iso[$code])) {
                return (string) $iso[$code];
            }
        }

        return strtolower((string) strtok((string) $code, '_'));
    }

    /**
     * Whether a locale is a TranslatePress language dictionary strings can
     * be translated into.
     *
     * @param string $code
     * @return bool
     */
    public static function is_translation_language($code) {
        return in_array((string) $code, self::get_translation_languages(), true);
    }

    /**
     * Dictionary table for one target language, or '' when unknown.
     *
     * @param string $target_lang
     * @return string
     */
    public static function dictionary_table($target_lang) {
        $query = self::query();
        if (!$query) {
            return '';
        }

        $table = (string) $query->get_table_name((string) $target_lang, self::get_default_language());

        return self::valid_table_name($table) ? $table : '';
    }

    /* ------------------------------------------------------------------
     * TranslatePress SEO Pack: URL slugs
     * ------------------------------------------------------------------ */

    /**
     * SEO Pack's slug storage object, or null.
     *
     * Null when TranslatePress is inactive or SEO Pack does not have the
     * class (the legacy SEO Pack keeps slugs elsewhere and has no such API).
     * The only place that names TRP_Slug_Query. Slug translations are written
     * through insert_slugs() and update_slugs() of this object and nowhere
     * else; reading them may use its table names.
     *
     * @return object|null A TRP_Slug_Query.
     */
    public static function slug_query() {
        static $instance = null;

        if (!self::is_trp_active() || !class_exists('TRP_Slug_Query')) {
            return null;
        }

        if ($instance === null) {
            try {
                $instance = new TRP_Slug_Query();
            } catch (\Throwable $e) {
                self::log('could not create the slug storage', array('error' => $e->getMessage()), 'warning');
                return null;
            }
        }

        foreach (array('insert_slugs', 'update_slugs', 'get_original_table_name', 'get_translation_table_name') as $method) {
            if (!method_exists($instance, $method)) {
                return null;
            }
        }

        return $instance;
    }

    /**
     * Slug storage's current translation of each original slug in one
     * language, as SEO Pack stores them: lowercase and URL-encoded.
     *
     * @param string[] $originals Original slugs (post_name / term slug).
     * @param string   $lang
     * @return array<string,array{id:int,translated:string,status:int}> Keyed by the
     *         stored form of the original slug. An original with no row, or whose
     *         row is missing, is absent; a row with an empty translation is present
     *         with 'translated' => ''.
     */
    public static function get_slug_translations(array $originals, $lang) {
        global $wpdb;

        $slugs = self::slug_query();
        if (!$slugs || (string) $lang === '') {
            return array();
        }

        $originals = array_values(array_unique(array_filter(array_map(array(__CLASS__, 'normalize_slug'), $originals), 'strlen')));
        if (empty($originals)) {
            return array();
        }

        $original_table    = $slugs->get_original_table_name();
        $translation_table = $slugs->get_translation_table_name();

        if (!self::valid_table_name($original_table) || !self::valid_table_name($translation_table)) {
            return array();
        }

        $out = array();

        foreach (array_chunk($originals, 200) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%s'));

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SEO Pack's tables, read fresh right before a write; placeholders only
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT o.original, t.id, t.translated, t.status
                 FROM %i o
                 INNER JOIN %i t ON t.original_id = o.id AND t.language = %s
                 WHERE o.original IN ({$in})",
                array_merge(array($original_table, $translation_table, (string) $lang), $chunk)
            ), ARRAY_A);

            foreach ((array) $rows as $row) {
                $out[(string) $row['original']] = array(
                    'id'         => (int) $row['id'],
                    'translated' => (string) $row['translated'],
                    'status'     => (int) $row['status'],
                );
            }
        }

        return $out;
    }

    /**
     * A slug the way SEO Pack stores it: decoded, then URL-encoded, lowercase.
     *
     * @param string $slug
     * @return string
     */
    public static function normalize_slug($slug) {
        return strtolower(urlencode(urldecode(trim((string) $slug, "/\\ \t\n\r"))));
    }

    /**
     * The current dictionary translation of a short text (a post title, a term
     * name) in one language.
     *
     * Only a finished translation counts — a machine one or one made by hand,
     * not an empty row and not a language-file row. A hand correction wins.
     * TranslatePress keeps its originals as the page rendered them, so the
     * caller passes every spelling the text may be stored under.
     *
     * @param string[] $candidates Spellings of the original text.
     * @param string   $target_lang
     * @return array{translated:string,status:int}|null
     */
    public static function get_dictionary_translation(array $candidates, $target_lang) {
        global $wpdb;

        $query = self::query();
        $table = self::dictionary_table($target_lang);

        $candidates = array_values(array_unique(array_filter(array_map('strval', $candidates), function ($text) {
            return trim($text) !== '';
        })));

        if (!$query || empty($candidates) || $table === '' || !self::table_exists($table)) {
            return null;
        }

        $machine = (int) $query->get_constant_machine_translated();
        $human   = (int) $query->get_constant_human_reviewed();
        $in      = implode(', ', array_fill(0, count($candidates), 'BINARY %s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- TranslatePress table; placeholders only
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT translated, status
             FROM %i
             WHERE original IN ({$in})
               AND status IN (%d, %d)
               AND translated <> ''
               AND block_type <> %d
             ORDER BY (status = %d) DESC, id ASC
             LIMIT 1",
            array_merge(array($table), $candidates, array($machine, $human, self::block_type_deprecated(), $human))
        ), ARRAY_A);

        if (!is_array($row)) {
            return null;
        }

        return array(
            'translated' => (string) $row['translated'],
            'status'     => (int) $row['status'],
        );
    }

    /**
     * A URL in one language, through TranslatePress's URL converter, or ''.
     *
     * @param string $url
     * @param string $lang
     * @return string
     */
    public static function url_for_language($url, $lang) {
        $trp = self::trp();
        if (!$trp || (string) $url === '') {
            return '';
        }

        try {
            $converter = $trp->get_component('url_converter');
            if (is_object($converter) && method_exists($converter, 'get_url_for_language')) {
                return (string) $converter->get_url_for_language((string) $lang, (string) $url);
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * Gettext table for one language, or '' when unknown.
     *
     * @param string $lang
     * @return string
     */
    public static function gettext_table($lang) {
        $query = self::query();
        if (!$query) {
            return '';
        }

        $table = (string) $query->get_gettext_table_name((string) $lang);

        return self::valid_table_name($table) ? $table : '';
    }

    /**
     * TranslatePress returns a sentinel instead of a table name for an
     * invalid language code; anything that is not a plain identifier is
     * refused before it reaches SQL.
     *
     * @param string $table
     * @return bool
     */
    public static function valid_table_name($table) {
        return $table !== '' && $table !== 'trp_language_code_is_invalid_error' && (bool) preg_match('/^[A-Za-z0-9_]+$/', $table);
    }

    /**
     * Whether a table exists, asked through TranslatePress's own cache.
     *
     * @param string $table
     * @return bool
     */
    public static function table_exists($table) {
        $query = self::query();

        return $query && $table !== '' && $query->table_exists($table);
    }

    /**
     * Whether this plugin is TranslatePress's active machine-translation
     * engine — the "on the fly" mode, where TranslatePress itself calls us
     * while a page renders.
     *
     * @return bool
     */
    public static function is_engine_active() {
        $settings = self::settings();
        $mt       = isset($settings['trp_machine_translation_settings']) && is_array($settings['trp_machine_translation_settings'])
            ? $settings['trp_machine_translation_settings']
            : get_option('trp_machine_translation_settings', array());

        return is_array($mt)
            && isset($mt['machine-translation'], $mt['translation-engine'])
            && $mt['machine-translation'] === 'yes'
            && $mt['translation-engine'] === self::ENGINE_ID;
    }

    /**
     * TranslatePress's automatic translation state and its own character
     * counter, for the dashboard.
     *
     * Read, never written: the counter and the daily limit belong to
     * TranslatePress, which counts every engine's characters — ours included
     * when it translates on the fly — and stops at its limit.
     *
     * @return array{enabled:bool,engine:string,is_ours:bool,today:int|null,limit:int,limit_enabled:bool,month:int}
     */
    public static function get_machine_translation_status() {
        $settings = self::settings();
        $mt       = isset($settings['trp_machine_translation_settings']) && is_array($settings['trp_machine_translation_settings'])
            ? $settings['trp_machine_translation_settings']
            : get_option('trp_machine_translation_settings', array());
        $mt       = is_array($mt) ? $mt : array();

        $today = null;
        $trp   = self::trp();
        if ($trp) {
            $logger = $trp->get_component('machine_translator_logger');
            if (is_object($logger) && method_exists($logger, 'get_todays_character_count')) {
                $today = (int) $logger->get_todays_character_count();
            }
        }

        // Keyed 'MM-YYYY' by TranslatePress (TRP_Machine_Translator_Logger::count_machine_translated_characters()).
        $monthly = get_option('trp_machine_translated_characters', array());
        $month   = is_array($monthly) && isset($monthly[gmdate('m-Y')]) ? (int) $monthly[gmdate('m-Y')] : 0;

        return array(
            'enabled'       => isset($mt['machine-translation']) && $mt['machine-translation'] === 'yes',
            'engine'        => isset($mt['translation-engine']) ? (string) $mt['translation-engine'] : '',
            'is_ours'       => self::is_engine_active(),
            'today'         => $today,
            'limit'         => isset($mt['machine_translation_limit']) ? (int) $mt['machine_translation_limit'] : 1000000,
            'limit_enabled' => isset($mt['machine_translation_limit_enabled']) && $mt['machine_translation_limit_enabled'] === 'yes',
            'month'         => $month,
        );
    }

    /**
     * TranslatePress's Automatic Translation settings tab.
     *
     * @return string
     */
    public static function machine_translation_settings_url() {
        return admin_url('admin.php?page=trp_machine_translation');
    }

    /**
     * The engine the on-the-fly mode and the editor button translate with.
     *
     * The option `latwaitt_engine_model` holds "provider:model"; '' means the
     * engine and model configured for the batch queue. An engine nobody
     * offers any more falls back to that too.
     *
     * None while the site is connected to LATW Cloud: everything it
     * translates goes through LATW Cloud, which works in jobs, not while a
     * page renders — so the on-the-fly mode and the editor button stand down
     * rather than translate with this site's own key. TranslatePress then
     * leaves new strings untranslated until a job reaches them.
     *
     * @return LATWAITT_LLM_Provider|null
     */
    public static function create_engine_provider() {
        if (!class_exists('LATWAITT_LLM_Factory') || self::is_cloud_connected()) {
            return null;
        }

        list($provider_id, $model) = self::get_engine_choice();

        if ($provider_id === LATWAITT_LLM_Factory::PROVIDER_CLOUD) {
            return null;
        }

        if ($provider_id === '' || !array_key_exists($provider_id, LATWAITT_LLM_Factory::get_providers())) {
            return LATWAITT_LLM_Factory::create();
        }

        $provider = LATWAITT_LLM_Factory::create($provider_id);

        if ($model !== '') {
            $provider->set_model_override($model);
        }

        return $provider;
    }

    /**
     * Whether the site is connected to LATW Cloud. Safe to ask before the
     * plugin's classes are loaded — TranslatePress builds its engine early.
     *
     * @return bool
     */
    public static function is_cloud_connected() {
        return class_exists('LATWAITT_Cloud_Connection') && LATWAITT_Cloud_Connection::is_connected();
    }

    /**
     * Why the on-the-fly engine translates nothing while the site is
     * connected to LATW Cloud — on TranslatePress's settings and in its
     * credentials test.
     *
     * @return string
     */
    public static function cloud_engine_message() {
        return __('This site is connected to LATW Cloud, which translates in jobs rather than while a page loads, so automatic translation by this engine is paused. New text stays untranslated until you translate the page from AI Translation → Pages or from LATW Cloud. Disconnect LATW Cloud under AI Translation → Settings to use this engine again.', 'latw-ai-translation-for-translatepress');
    }

    /**
     * The configured engine choice, split into provider and model.
     *
     * @return array{0:string,1:string}
     */
    public static function get_engine_choice() {
        $choice = (string) get_option('latwaitt_engine_model', '');

        /**
         * The engine and model TranslatePress's on-the-fly mode uses.
         *
         * "provider:model", e.g. "openai:gpt-6-luna", or "google_translate:"
         * for an engine without models. '' uses the engine and model set for
         * the batch queue. Also used by the Translate with AI button in the
         * TranslatePress editor.
         *
         * @param string $choice
         */
        $choice = (string) apply_filters('latwaitt_engine_model', $choice);

        if ($choice === '' || strpos($choice, ':') === false) {
            return array('', '');
        }

        list($provider_id, $model) = explode(':', $choice, 2);

        return array(sanitize_key($provider_id), (string) $model);
    }

    /**
     * Whether posts of this type show up in the Pages list.
     *
     * TranslatePress translates whatever is rendered, so there is no
     * per-type switch to consult — every public type qualifies. Kept for
     * parity with the other builds, whose callers ask this.
     *
     * @param string $post_type
     * @return bool
     */
    public static function is_translated_post_type($post_type) {
        $object = get_post_type_object((string) $post_type);

        return $object && !empty($object->public);
    }

    /* ------------------------------------------------------------------
     * Counting untranslated strings per page
     * ------------------------------------------------------------------ */

    /**
     * Untranslated strings TranslatePress has seen on one post.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @return int
     */
    public static function count_untranslated_for_post($post_id, $target_lang) {
        $counts = self::count_untranslated_for_posts(array((int) $post_id), $target_lang);

        return isset($counts[(int) $post_id]) ? (int) $counts[(int) $post_id] : 0;
    }

    /**
     * Untranslated strings per post, for many posts in one query.
     *
     * A string counts as untranslated when no row for it in the target
     * dictionary carries a translation. That includes strings with no row at
     * all: TranslatePress creates a language's row the first time the page is
     * rendered in that language, so a page nobody has opened in German yet
     * has originals and no German rows.
     *
     * The post's short-description and image strings TranslatePress did not
     * link to it are counted too (self::count_extra_strings()), as its page
     * job carries them.
     *
     * @param int[]  $post_ids
     * @param string $target_lang
     * @return array<int,int> post id => count; posts with nothing left are absent.
     */
    public static function count_untranslated_for_posts(array $post_ids, $target_lang) {
        global $wpdb;

        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));
        $query    = self::query();

        if (empty($post_ids) || !$query) {
            return array();
        }

        $meta_table = $query->get_table_name_for_original_meta();
        $dict_table = self::dictionary_table($target_lang);
        if (!self::valid_table_name($meta_table) || $dict_table === '') {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($post_ids), '%s'));
        $params       = array($meta_table);

        // Without a table for this language yet, nothing is translated and
        // every string the post has counts.
        $join  = '';
        $where = '';
        if (self::table_exists($dict_table)) {
            $join     = 'LEFT JOIN ' . self::translated_originals_sql() . ' tr ON tr.original_id = m.original_id';
            $where    = 'AND tr.original_id IS NULL';
            $params[] = $dict_table;
        }

        $params = array_merge(
            $params,
            array($query->get_meta_key_for_post_parent_id()),
            array_map('strval', $post_ids)
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders and fixed fragments only, every value bound below
        $sql = "SELECT m.meta_value AS post_id, COUNT(DISTINCT m.original_id) AS untranslated
                FROM %i m
                {$join}
                WHERE m.meta_key = %s
                  AND m.meta_value IN ({$placeholders})
                  {$where}
                GROUP BY m.meta_value";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built from fixed fragments above, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $out[(int) $row['post_id']] = (int) $row['untranslated'];
        }

        foreach (self::count_extra_strings($post_ids, $target_lang) as $post_id => $image) {
            if ($image['untranslated'] > 0) {
                $out[$post_id] = (isset($out[$post_id]) ? $out[$post_id] : 0) + $image['untranslated'];
            }
        }

        return $out;
    }

    /**
     * Strings per post that already have a translation, machine or human.
     *
     * Together with the untranslated count this tells a page that was never
     * translated from one that was and has had new text added since — the
     * second is what the Pages screen marks as outdated. Short-description
     * and image strings count as in self::count_untranslated_for_posts().
     *
     * @param int[]  $post_ids
     * @param string $target_lang
     * @return array<int,int> post id => count; posts with none are absent.
     */
    public static function count_translated_for_posts(array $post_ids, $target_lang) {
        global $wpdb;

        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));
        $query    = self::query();

        if (empty($post_ids) || !$query) {
            return array();
        }

        $meta_table = $query->get_table_name_for_original_meta();
        $dict_table = self::dictionary_table($target_lang);
        if (!self::valid_table_name($meta_table) || $dict_table === '' || !self::table_exists($dict_table)) {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($post_ids), '%s'));
        $params       = array_merge(
            array($meta_table, $dict_table, $query->get_meta_key_for_post_parent_id()),
            array_map('strval', $post_ids)
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders and fixed fragments only, every value bound below
        $sql = 'SELECT m.meta_value AS post_id, COUNT(DISTINCT m.original_id) AS translated
                FROM %i m
                INNER JOIN ' . self::translated_originals_sql() . " tr ON tr.original_id = m.original_id
                WHERE m.meta_key = %s
                  AND m.meta_value IN ({$placeholders})
                GROUP BY m.meta_value";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built from fixed fragments above, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $out[(int) $row['post_id']] = (int) $row['translated'];
        }

        foreach (self::count_extra_strings($post_ids, $target_lang) as $post_id => $image) {
            if ($image['translated'] > 0) {
                $out[$post_id] = (isset($out[$post_id]) ? $out[$post_id] : 0) + $image['translated'];
            }
        }

        return $out;
    }

    /**
     * Strings of a post that TranslatePress collected but does not link to
     * it, and that its page job carries all the same: the product's short
     * description (LATWAITT_Short_Description_Strings), the post's excerpt as
     * lists show it (LATWAITT_Excerpt_Strings), then the texts of its images
     * (LATWAITT_Image_Strings) and its SEO texts (LATWAITT_SEO_Strings). All
     * are found by reading WordPress and matching TranslatePress's originals;
     * nothing changes in what TranslatePress collects or renders.
     *
     * Some may be linked to the post as well (an image caption inside the
     * content); callers that count leave those out
     * (self::unlinked_extra_originals()).
     *
     * @param int $post_id
     * @return array<int,string> original id => text, short description first.
     */
    public static function extra_page_originals($post_id) {
        $originals = LATWAITT_Short_Description_Strings::originals_for_post($post_id);

        // Lists (blog page, archives, search) print the excerpt, not the post.
        $originals += LATWAITT_Excerpt_Strings::originals_for_post($post_id);

        // Settings → Translation → Image Texts.
        if (LATWAITT_Image_Strings::translate_with_pages()) {
            $originals += LATWAITT_Image_Strings::originals_for_post($post_id);
        }

        // Settings → Translation → SEO Metadata (requires TranslatePress SEO Pack).
        if (LATWAITT_SEO_Strings::translate_with_pages()) {
            $originals += LATWAITT_SEO_Strings::originals_for_post($post_id);
        }

        return $originals;
    }

    /**
     * Each post's extra originals (self::extra_page_originals()) that
     * TranslatePress did not link to that post itself, for posts
     * TranslatePress has collected text from.
     *
     * What the per-page counts add on top of TranslatePress's own links: a
     * string already linked to the post (a caption inside the content, say)
     * is counted there once and left out here, and a post TranslatePress has
     * never rendered stays unseen.
     *
     * @param int[] $post_ids
     * @return array<int,int[]> post id => original ids; posts with none are absent.
     */
    private static function unlinked_extra_originals(array $post_ids) {
        global $wpdb;

        $query    = self::query();
        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));

        if (!$query || empty($post_ids)) {
            return array();
        }

        $meta_table = $query->get_table_name_for_original_meta();
        if (!self::valid_table_name($meta_table) || !self::table_exists($meta_table)) {
            return array();
        }

        $per_post = array();
        $all_ids  = array();
        foreach ($post_ids as $post_id) {
            $ids = array_keys(self::extra_page_originals($post_id));
            if (!empty($ids)) {
                $per_post[$post_id] = $ids;
                $all_ids            = array_merge($all_ids, $ids);
            }
        }

        if (empty($per_post)) {
            return array();
        }

        $meta_key = $query->get_meta_key_for_post_parent_id();
        $posts    = array_map('strval', array_keys($per_post));

        // Posts TranslatePress has collected text from at all.
        $in = implode(', ', array_fill(0, count($posts), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
        $seen = (array) $wpdb->get_col($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            "SELECT DISTINCT meta_value FROM %i WHERE meta_key = %s AND meta_value IN ({$in})",
            array_merge(array($meta_table, $meta_key), $posts)
        ));
        $seen = array_flip(array_map('intval', $seen));

        // Which of the image originals TranslatePress linked to which post.
        // trp_original_meta is indexed on original_id.
        $linked  = array();
        $all_ids = array_values(array_unique($all_ids));
        foreach (array_chunk($all_ids, 1000) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                "SELECT original_id, meta_value FROM %i WHERE meta_key = %s AND original_id IN ({$in})",
                array_merge(array($meta_table, $meta_key), $chunk)
            ), ARRAY_A);

            foreach ($rows as $row) {
                $linked[(int) $row['meta_value'] . ':' . (int) $row['original_id']] = true;
            }
        }

        $out = array();
        foreach ($per_post as $post_id => $ids) {
            if (!isset($seen[$post_id])) {
                continue;
            }

            $extra = array_values(array_filter($ids, function ($id) use ($linked, $post_id) {
                return !isset($linked[$post_id . ':' . $id]);
            }));

            if (!empty($extra)) {
                $out[$post_id] = $extra;
            }
        }

        return $out;
    }

    /**
     * Per post, its short-description and image strings that TranslatePress
     * did not link to it (self::unlinked_extra_originals()), split into
     * untranslated and translated by the same rule as the counts above. A
     * language without a dictionary table yet has every one untranslated.
     *
     * Translation status is read fresh on every call, so a count taken right
     * after a save is right; which texts belong to which post is cached per
     * request in LATWAITT_Short_Description_Strings and LATWAITT_Image_Strings.
     *
     * @param int[]  $post_ids
     * @param string $target_lang
     * @return array<int,array{untranslated:int,translated:int}>
     */
    private static function count_extra_strings(array $post_ids, $target_lang) {
        global $wpdb;

        $extra = self::unlinked_extra_originals($post_ids);
        $out   = array();

        if (empty($extra)) {
            return $out;
        }

        $dict       = self::dictionary_table($target_lang);
        $translated = array();

        if ($dict !== '' && self::table_exists($dict)) {
            $all_ids = array_values(array_unique(call_user_func_array('array_merge', array_values($extra))));

            foreach (array_chunk($all_ids, 1000) as $chunk) {
                $in = implode(', ', array_fill(0, count($chunk), '%d'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only
                $ids = (array) $wpdb->get_col($wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                    "SELECT DISTINCT original_id FROM %i WHERE original_id IN ({$in}) AND (status <> %d OR block_type = %d)",
                    array_merge(array($dict), $chunk, array(self::status_not_translated(), self::block_type_deprecated()))
                ));

                foreach ($ids as $id) {
                    $translated[(int) $id] = true;
                }
            }
        }

        foreach ($extra as $post_id => $ids) {
            $done = count(array_filter($ids, function ($id) use ($translated) {
                return isset($translated[$id]);
            }));

            $out[$post_id] = array(
                'untranslated' => count($ids) - $done,
                'translated'   => $done,
            );
        }

        return $out;
    }

    /**
     * Derived table of the originals a dictionary already has a translation
     * for (or retired as a deprecated translation block). Takes the
     * dictionary table as its one %i.
     *
     * Built as one aggregate rather than a correlated NOT EXISTS because
     * TranslatePress's dictionary tables carry no index on original_id: a
     * correlated subquery would scan the whole table once per string, this
     * scans it once.
     *
     * Public so LATW Cloud's listings (LATWAITT_Cloud_TRP) count a page's
     * state by the same rule as the Pages screen.
     *
     * @return string
     */
    public static function translated_originals_sql() {
        // Both values are TRP_Query constants cast to int, so they go into the
        // fragment as they are and every caller keeps its one %i.
        return '(SELECT original_id FROM %i WHERE status <> ' . self::status_not_translated()
            . ' OR block_type = ' . self::block_type_deprecated() . ' GROUP BY original_id)';
    }

    /**
     * One page of posts TranslatePress has collected strings from, each with
     * its untranslated count per target language.
     *
     * The post list is what TranslatePress recorded in its original meta
     * (`post_parent_id`), joined to wp_posts for title, type and status. A
     * post nobody has visited since TranslatePress was installed has no
     * strings yet, so it is not listed unless `include_unseen` is set, which
     * lists every published post; an unseen one reports `seen` false and zero
     * counts, and its strings are collected when it is first queued
     * (see self::ensure_post_seen()).
     *
     * @param string[] $target_langs
     * @param array    $filters {
     *     @type string $post_type         '' for any public type.
     *     @type string $search            Matches the post title.
     *     @type string $status            'publish', 'draft' or '' for both.
     *     @type int    $author            Post author, 0 for any.
     *     @type int    $category          Category term id, 0 for any.
     *     @type int    $tag               Tag term id, 0 for any.
     *     @type bool   $untranslated_only Only posts with something left to translate.
     *     @type bool   $translated_only   Only posts with nothing left to translate.
     *     @type bool   $include_unseen    Also list published posts TranslatePress
     *                                     has not collected strings from. Ignored
     *                                     together with the three filters below,
     *                                     which all need strings to compare.
     *     @type bool   $changed_only      Only posts that, in some target
     *                                     language, have both translated and
     *                                     untranslated strings — translated
     *                                     once, with new text since.
     *     @type bool   $has_translation   Only posts with at least one
     *                                     translated string in some target
     *                                     language — what Translate Again lists.
     *     @type bool   $ids_only          Return each item as its id only,
     *                                     without counting its strings — the
     *                                     Translate Again modal's "select all
     *                                     that match".
     *     @type string $language          Only posts that still need this target
     *                                     language (see $state); '' for any of
     *                                     the target languages.
     *     @type string $state             'missing' (nothing translated there
     *                                     yet, or the page not read yet),
     *                                     'outdated' (translated once, new text
     *                                     since) or '' for either. Unlike the
     *                                     filters above it keeps unread posts
     *                                     in the list: they need translating.
     *     @type string $orderby           'title', 'date' or '' (newest first).
     *     @type string $order             'asc' or 'desc'; only with $orderby.
     * }
     * @param int      $paged
     * @param int      $per_page
     * @return array{items:array<int,array>,total:int,total_pages:int,current_page:int,per_page:int}
     *         Each item's `translated` holds the per-language count of strings
     *         that already have a translation, next to `untranslated`.
     */
    public static function get_pages_with_untranslated(array $target_langs, $filters = array(), $paged = 1, $per_page = 20) {
        global $wpdb;

        $filters = wp_parse_args($filters, array(
            'post_type'         => '',
            'search'            => '',
            'status'            => '',
            'author'            => 0,
            'category'          => 0,
            'tag'               => 0,
            'untranslated_only' => false,
            'translated_only'   => false,
            'changed_only'      => false,
            'has_translation'   => false,
            'include_unseen'    => false,
            'ids_only'          => false,
            'language'          => '',
            'state'             => '',
            'orderby'           => '',
            'order'             => 'desc',
        ));

        $paged    = max(1, (int) $paged);
        $per_page = max(1, (int) $per_page);

        $empty = array(
            'items'        => array(),
            'total'        => 0,
            'total_pages'  => 0,
            'current_page' => $paged,
            'per_page'     => $per_page,
        );

        $query        = self::query();
        $target_langs = array_values(array_filter(array_map('strval', $target_langs), array(__CLASS__, 'is_translation_language')));

        if (!$query || empty($target_langs)) {
            return $empty;
        }

        $meta_table = $query->get_table_name_for_original_meta();
        if (!self::valid_table_name($meta_table) || !self::table_exists($meta_table)) {
            return $empty;
        }

        $statuses = in_array($filters['status'], array('publish', 'draft'), true)
            ? array($filters['status'])
            : array('publish', 'draft');

        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));

        // The distinct post ids TranslatePress knows about, as a derived table
        // so the posts join stays a plain equality on an integer.
        $unseen = !empty($filters['include_unseen'])
            && !$filters['untranslated_only'] && !$filters['translated_only'] && !$filters['changed_only'] && !$filters['has_translation'];

        $from   = "FROM {$wpdb->posts} p
                   " . ($unseen ? 'LEFT' : 'INNER') . " JOIN (
                       SELECT DISTINCT CAST(meta_value AS UNSIGNED) AS post_id
                       FROM %i
                       WHERE meta_key = %s
                   ) seen ON seen.post_id = p.ID";
        $params = array($meta_table, $query->get_meta_key_for_post_parent_id());

        foreach (array('category' => 'category', 'tag' => 'post_tag') as $filter => $taxonomy) {
            if (empty($filters[$filter])) {
                continue;
            }

            $from    .= " INNER JOIN {$wpdb->term_relationships} {$filter}_tr ON {$filter}_tr.object_id = p.ID
                         INNER JOIN {$wpdb->term_taxonomy} {$filter}_tt
                             ON {$filter}_tt.term_taxonomy_id = {$filter}_tr.term_taxonomy_id
                             AND {$filter}_tt.taxonomy = %s
                             AND {$filter}_tt.term_id = %d";
            $params[] = $taxonomy;
            $params[] = (int) $filters[$filter];
        }

        $where  = "WHERE p.post_status IN ({$status_placeholders})";
        $params = array_merge($params, $statuses);

        // A post nobody has opened can only be read by fetching its public
        // page, so only a published one is listed before TranslatePress has
        // seen it.
        if ($unseen) {
            $where .= " AND (seen.post_id IS NOT NULL OR p.post_status = 'publish')";
        }

        if ($filters['post_type'] !== '') {
            $where   .= ' AND p.post_type = %s';
            $params[] = (string) $filters['post_type'];
        } else {
            $types = array_values(get_post_types(array('public' => true)));
            if (empty($types)) {
                return $empty;
            }
            $where  .= ' AND p.post_type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')';
            $params  = array_merge($params, $types);
        }

        if ($filters['search'] !== '') {
            $where   .= ' AND p.post_title LIKE %s';
            $params[] = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
        }

        if (!empty($filters['author'])) {
            $where   .= ' AND p.post_author = %d';
            $params[] = (int) $filters['author'];
        }

        // "Something left in any target language" is one uncorrelated IN per
        // language, OR-ed; "nothing left" is the negation of the same test.
        if ($filters['untranslated_only'] || $filters['translated_only']) {
            $tests = array();

            foreach ($target_langs as $lang) {
                $dict = self::dictionary_table($lang);
                if ($dict === '') {
                    continue;
                }

                if (!self::table_exists($dict)) {
                    // No table yet: every string the post has is untranslated,
                    // and the join to seen posts above already says it has some.
                    $tests[] = '1 = 1';
                    continue;
                }

                $tests[]  = 'p.ID IN (
                    SELECT CAST(um.meta_value AS UNSIGNED)
                    FROM %i um
                    LEFT JOIN ' . self::translated_originals_sql() . ' ut ON ut.original_id = um.original_id
                    WHERE um.meta_key = %s
                      AND ut.original_id IS NULL
                )';
                $params[] = $meta_table;
                $params[] = $dict;
                $params[] = $query->get_meta_key_for_post_parent_id();
            }

            if (!empty($tests)) {
                $any    = '(' . implode(' OR ', $tests) . ')';
                $where .= $filters['untranslated_only'] ? ' AND ' . $any : ' AND NOT ' . $any;
            }
        }

        // "Changed": in at least one language the post has a translated
        // string and an untranslated one. A language without a table yet has
        // nothing translated, so it can never qualify.
        if ($filters['changed_only']) {
            $tests = array();

            foreach ($target_langs as $lang) {
                $dict = self::dictionary_table($lang);
                if ($dict === '' || !self::table_exists($dict)) {
                    continue;
                }

                $tests[]  = '(p.ID IN (
                    SELECT CAST(cu.meta_value AS UNSIGNED)
                    FROM %i cu
                    LEFT JOIN ' . self::translated_originals_sql() . ' cut ON cut.original_id = cu.original_id
                    WHERE cu.meta_key = %s
                      AND cut.original_id IS NULL
                ) AND p.ID IN (
                    SELECT CAST(ct.meta_value AS UNSIGNED)
                    FROM %i ct
                    INNER JOIN ' . self::translated_originals_sql() . ' ctt ON ctt.original_id = ct.original_id
                    WHERE ct.meta_key = %s
                ))';
                $params[] = $meta_table;
                $params[] = $dict;
                $params[] = $query->get_meta_key_for_post_parent_id();
                $params[] = $meta_table;
                $params[] = $dict;
                $params[] = $query->get_meta_key_for_post_parent_id();
            }

            if (empty($tests)) {
                return $empty;
            }

            $where .= ' AND (' . implode(' OR ', $tests) . ')';
        }

        // "Has a translation": in at least one language the post has a
        // translated string, whatever is still left. A language without a
        // table yet has nothing translated.
        if ($filters['has_translation']) {
            $tests = array();

            foreach ($target_langs as $lang) {
                $dict = self::dictionary_table($lang);
                if ($dict === '' || !self::table_exists($dict)) {
                    continue;
                }

                $tests[]  = 'p.ID IN (
                    SELECT CAST(ht.meta_value AS UNSIGNED)
                    FROM %i ht
                    INNER JOIN ' . self::translated_originals_sql() . ' htt ON htt.original_id = ht.original_id
                    WHERE ht.meta_key = %s
                )';
                $params[] = $meta_table;
                $params[] = $dict;
                $params[] = $query->get_meta_key_for_post_parent_id();
            }

            if (empty($tests)) {
                return $empty;
            }

            $where .= ' AND (' . implode(' OR ', $tests) . ')';
        }

        // "Still needs a language": in the chosen language, or in any target
        // language when none is chosen. An unread post needs every language,
        // so it matches whatever the state; the state then says what kind of
        // work is left on a post that has been read.
        if ($filters['language'] !== '' || $filters['state'] !== '') {
            $needs_langs = $filters['language'] !== '' ? array((string) $filters['language']) : $target_langs;
            $needs_state = in_array($filters['state'], array('missing', 'outdated'), true) ? $filters['state'] : '';
            $tests       = array();

            foreach ($needs_langs as $lang) {
                if (!in_array($lang, $target_langs, true)) {
                    continue;
                }

                $test = self::needs_language_sql($lang, $needs_state, $meta_table, $query, $params);

                if ($test !== '') {
                    $tests[] = $test;
                }
            }

            if (empty($tests)) {
                return $empty;
            }

            $where .= ' AND (' . implode(' OR ', $tests) . ')';
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound below
        $count_sql = "SELECT COUNT(*) {$from} {$where}";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments above, values bound through prepare()
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $params));

        if ($total === 0) {
            return $empty;
        }

        // The ORDER BY is picked from this list and never built from the
        // request. Neither column is unique, so the ID keeps the order total
        // and LIMIT/OFFSET never repeats or skips a row between pages.
        $direction = strtolower((string) $filters['order']) === 'asc' ? 'ASC' : 'DESC';
        switch ($filters['orderby']) {
            case 'title':
                $order_sql = "p.post_title {$direction}, p.ID {$direction}";
                break;
            case 'date':
                $order_sql = "p.post_modified {$direction}, p.ID {$direction}";
                break;
            default:
                $order_sql = 'p.post_modified DESC, p.ID DESC';
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed fragments, values bound below
        $list_sql = "SELECT p.ID AS id, p.post_title AS title, p.post_status AS status,
                            p.post_modified AS modified, p.post_type AS post_type
                     {$from} {$where}
                     ORDER BY {$order_sql}
                     LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments above, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($list_sql, array_merge($params, array($per_page, ($paged - 1) * $per_page))), ARRAY_A);

        $post_ids = array_map(function ($row) {
            return (int) $row['id'];
        }, (array) $rows);

        if (!empty($filters['ids_only'])) {
            $items = array();
            foreach ($post_ids as $post_id) {
                $items[$post_id] = array('id' => $post_id);
            }

            return array(
                'items'        => $items,
                'total'        => $total,
                'total_pages'  => (int) ceil($total / $per_page),
                'current_page' => $paged,
                'per_page'     => $per_page,
            );
        }

        $counts = array();
        $done   = array();
        foreach ($target_langs as $lang) {
            $counts[$lang] = self::count_untranslated_for_posts($post_ids, $lang);
            $done[$lang]   = self::count_translated_for_posts($post_ids, $lang);
        }

        $items = array();
        foreach ((array) $rows as $row) {
            $post_id      = (int) $row['id'];
            $untranslated = array();
            $translated   = array();

            foreach ($target_langs as $lang) {
                $untranslated[$lang] = isset($counts[$lang][$post_id]) ? (int) $counts[$lang][$post_id] : 0;
                $translated[$lang]   = isset($done[$lang][$post_id]) ? (int) $done[$lang][$post_id] : 0;
            }

            $items[$post_id] = array(
                'id'           => $post_id,
                'title'        => (string) $row['title'],
                'status'       => (string) $row['status'],
                'modified'     => (string) $row['modified'],
                'post_type'    => (string) $row['post_type'],
                'untranslated' => $untranslated,
                'translated'   => $translated,
                // A post with a string has at least one count above zero in
                // some language; one with none was never seen.
                'seen'         => array_sum($untranslated) + array_sum($translated) > 0,
            );
        }

        return array(
            'items'        => $items,
            'total'        => $total,
            'total_pages'  => (int) ceil($total / $per_page),
            'current_page' => $paged,
            'per_page'     => $per_page,
        );
    }

    /**
     * One language's share of the "still needs translating" filter of
     * get_pages_with_untranslated(), as a SQL condition over `p` and `seen`.
     *
     * The same three facts the screen's per-language state is built from: a
     * post has strings with no translation in the language (U), has strings
     * with one (H), or has not been read by TranslatePress yet (no `seen`
     * row). missing = U and not H, outdated = U and H, either = U; an unread
     * post counts as missing. A language whose table does not exist yet has
     * nothing translated: every string is untranslated, none is outdated.
     *
     * Appends the placeholders' values to $params in the order they appear.
     *
     * @param string $lang       Target language.
     * @param string $state      'missing', 'outdated' or '' for either.
     * @param string $meta_table TranslatePress's original meta table.
     * @param object $query      TRP_Query.
     * @param array  $params     The statement's values so far, by reference.
     * @return string The condition, or '' when nothing can match.
     */
    private static function needs_language_sql($lang, $state, $meta_table, $query, array &$params) {
        $dict = self::dictionary_table($lang);
        if ($dict === '') {
            return '';
        }

        $key = $query->get_meta_key_for_post_parent_id();

        if (!self::table_exists($dict)) {
            return $state === 'outdated' ? '' : '1 = 1';
        }

        $untranslated = 'p.ID IN (
                SELECT CAST(nu.meta_value AS UNSIGNED)
                FROM %i nu
                LEFT JOIN ' . self::translated_originals_sql() . ' nut ON nut.original_id = nu.original_id
                WHERE nu.meta_key = %s
                  AND nut.original_id IS NULL
            )';
        $translated   = 'p.ID IN (
                SELECT CAST(nh.meta_value AS UNSIGNED)
                FROM %i nh
                INNER JOIN ' . self::translated_originals_sql() . ' nht ON nht.original_id = nh.original_id
                WHERE nh.meta_key = %s
            )';

        if ($state === 'outdated') {
            $params = array_merge($params, array($meta_table, $dict, $key, $meta_table, $dict, $key));

            return "({$untranslated} AND {$translated})";
        }

        if ($state === 'missing') {
            $params = array_merge($params, array($meta_table, $dict, $key, $meta_table, $dict, $key));

            return "(seen.post_id IS NULL OR ({$untranslated} AND NOT {$translated}))";
        }

        $params = array_merge($params, array($meta_table, $dict, $key));

        return "(seen.post_id IS NULL OR {$untranslated})";
    }

    /* ------------------------------------------------------------------
     * Dispatch — building a job
     * ------------------------------------------------------------------ */

    /**
     * Whether TranslatePress has collected any string from a post.
     *
     * @param int $post_id
     * @return bool
     */
    public static function post_has_strings($post_id) {
        global $wpdb;

        $query = self::query();
        if (!$query) {
            return false;
        }

        $meta_table = $query->get_table_name_for_original_meta();
        if (!self::valid_table_name($meta_table) || !self::table_exists($meta_table)) {
            return false;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress table, read right before it is used
        return (bool) $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 1',
            $meta_table,
            $query->get_meta_key_for_post_parent_id(),
            (string) (int) $post_id
        ));
    }

    /**
     * Make sure TranslatePress has collected a post's strings, opening the
     * page once in the target language if it has not.
     *
     * TranslatePress learns a page's text only while rendering it, so a post
     * nobody has opened since the plugin was installed has nothing to send.
     * The request is the one a visitor would make — it writes the strings
     * through TranslatePress's own code, never through ours. Only published
     * posts can be fetched this way. A page TranslatePress has already read
     * is never fetched again.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @return true|WP_Error
     */
    private static function ensure_post_seen($post_id, $target_lang) {
        if (self::post_has_strings($post_id)) {
            return true;
        }

        $post = get_post($post_id);
        $url  = ($post instanceof WP_Post && $post->post_status === 'publish') ? get_permalink($post) : '';

        $trp       = self::trp();
        $converter = $trp ? $trp->get_component('url_converter') : null;

        if ($url !== '' && is_object($converter) && method_exists($converter, 'get_url_for_language')) {
            $url = $converter->get_url_for_language($target_lang, $url, '');
        }

        if ($url === '' || !is_object($converter)) {
            return new WP_Error(
                'page_not_readable',
                __('This page is not published, so TranslatePress cannot read its text yet. Publish it or open its preview in a translated language, then try again.', 'latw-ai-translation-for-translatepress')
            );
        }

        $response = wp_remote_get($url, array(
            'timeout'     => 30,
            'redirection' => 3,
            'user-agent'  => 'LATW-TranslatePress-Reader',
            /** This filter is documented in wp-includes/class-wp-http-streams.php */
            // Deliberately a WordPress core hook (same one core uses for loopback requests), not ours.
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
        ));

        if (self::post_has_strings($post_id)) {
            return true;
        }

        $reason = is_wp_error($response)
            ? $response->get_error_message()
            : sprintf('HTTP %d', (int) wp_remote_retrieve_response_code($response));

        self::log('could not read an unseen page', array(
            'post_id'     => (int) $post_id,
            'target_lang' => $target_lang,
            'url'         => $url,
            'reason'      => $reason,
        ), 'warning');

        return new WP_Error(
            'page_not_readable',
            sprintf(
                /* translators: %s: why the page could not be fetched, e.g. "HTTP 403" */
                __('TranslatePress could not read this page (%s). Open it once on your site in a translated language, then try again.', 'latw-ai-translation-for-translatepress'),
                $reason
            )
        );
    }

    /**
     * Queue the untranslated strings of one post for one language.
     *
     * The job's source map is `{dictionary row id: original}`, keyed by the
     * row in the target language's dictionary, so the write-back knows
     * exactly which row each answer belongs to.
     *
     * A post with nothing left to translate is not an error: nothing is
     * queued, an empty array comes back and self::$last_up_to_date says why.
     *
     * With LATW Cloud as the engine the row is written with status 'cloud'
     * instead of 'pending' — the local queue never picks it up — and LATW
     * Cloud is told about it (LATWAITT_Cloud_Outbox), unless LATW Cloud asked
     * for it itself ('cloud' origin).
     *
     * @param int    $post_id
     * @param string $target_lang      WordPress locale.
     * @param string $source_lang      Kept for parity; dictionary strings are
     *                                 always in the default language.
     * @param string $translation_type 'on-demand' (a person pressed Translate),
     *                                 'auto' (scheduled by an extension) or
     *                                 'cloud' (asked for by LATW Cloud).
     * @param bool   $force_full       "Translate Again": every string of the
     *                                 page is collected and replaced, hand
     *                                 corrections included (self::MODE_AGAIN).
     *                                 Otherwise only strings with no
     *                                 translation yet are sent.
     * @param bool   $keep_corrections With $force_full: replace only the
     *                                 machine translations and leave hand
     *                                 corrections (self::MODE_AGAIN_MACHINE).
     *                                 Ignored without $force_full.
     * @param bool   $keep_latw        With $force_full and $keep_corrections:
     *                                 leave the strings LATW translated too
     *                                 (self::MODE_AGAIN_KEEP_LATW). Ignored
     *                                 otherwise. Added in 1.2.4 at the end of
     *                                 the list, so the add-on's calls keep
     *                                 their meaning.
     * @return int[]|WP_Error Queue row ids that were created.
     */
    public static function dispatch_page_translation($post_id, $target_lang, $source_lang = '', $translation_type = 'on-demand', $force_full = false, $keep_corrections = false, $keep_latw = false) {
        self::$last_up_to_date = false;

        // Asked for by LATW Cloud, or started here with LATW Cloud as the engine.
        $to_cloud = $translation_type === 'cloud' || LATWAITT_Cloud::is_engine();

        if (!self::is_trp_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $post_id     = (int) $post_id;
        $target_lang = (string) $target_lang;
        $post        = get_post($post_id);

        if (!$post instanceof WP_Post) {
            return new WP_Error('post_missing', __('Post not found.', 'latw-ai-translation-for-translatepress'));
        }

        $default = self::get_default_language();

        if ($target_lang === $default) {
            return new WP_Error('same_language', __('Source and target language are the same.', 'latw-ai-translation-for-translatepress'));
        }

        if (!self::is_translation_language($target_lang)) {
            return new WP_Error(
                'language_not_configured',
                sprintf(
                    /* translators: %s: language code */
                    __('Language "%s" is not set up in TranslatePress.', 'latw-ai-translation-for-translatepress'),
                    $target_lang
                )
            );
        }

        /**
         * Whether this post should be queued for this language at all.
         *
         * The chokepoint every dispatch goes through, and therefore the place
         * to refuse work: an add-on returns false (or a WP_Error to explain
         * itself) to skip a post.
         *
         * @param bool|WP_Error $dispatch
         * @param int           $post_id
         * @param string        $target_lang
         */
        $pre_dispatch = apply_filters('latwaitt_pre_dispatch', true, $post_id, $target_lang);

        if (is_wp_error($pre_dispatch)) {
            return $pre_dispatch;
        }

        if (!$pre_dispatch) {
            return new WP_Error('dispatch_skipped', __('This translation was skipped.', 'latw-ai-translation-for-translatepress'));
        }

        // A page nobody has opened has no strings yet; open it once here.
        $seen = self::ensure_post_seen($post_id, $target_lang);

        if (is_wp_error($seen)) {
            return $seen;
        }

        // Refresh cached <head> SEO strings (Rank Math, Yoast, etc.) when
        // TranslatePress SEO Pack is active and the option is enabled.
        LATWAITT_SEO_Strings::refresh_post_seo($post_id, $target_lang);

        // '' for a normal job, else which Translate Again this is.
        $again_mode = '';
        if ($force_full) {
            $again_mode = !$keep_corrections ? self::MODE_AGAIN : ($keep_latw ? self::MODE_AGAIN_KEEP_LATW : self::MODE_AGAIN_MACHINE);
        }

        $rows = self::collect_page_rows($post_id, $target_lang, $again_mode);

        if (is_wp_error($rows)) {
            return $rows;
        }

        $source_strings = array();
        foreach ($rows as $row) {
            $source_strings[(int) $row['id']] = (string) $row['original'];
        }

        // What LATW translated stays, here and on every page sharing the string.
        if ($again_mode === self::MODE_AGAIN_KEEP_LATW) {
            $source_strings = LATWAITT_String_Registry::without_latw_rows(LATWAITT_String_Registry::KIND_REGULAR, $target_lang, $source_strings);
        }

        if (empty($source_strings)) {
            self::$last_up_to_date = true;

            self::log('page already fully translated, nothing queued', array(
                'post_id'     => $post_id,
                'target_lang' => $target_lang,
                'again'       => $again_mode,
            ));

            // The title is translated, the URL slug may still be missing.
            LATWAITT_Slug_Strings::sync_post($post_id, $target_lang);

            return array();
        }

        // Order page strings in document reading order (post title, short
        // description, body) so sentence fragments split around inline HTML
        // sit adjacent to each other instead of being scattered by dictionary
        // row id. Keys remain the exact dictionary row ids.
        $prepared       = self::prepare_page_payload($post_id, $source_strings, false);
        $source_strings = $prepared['payload'];

        $origin = in_array($translation_type, array('auto', 'cloud'), true) ? $translation_type : 'on-demand';
        // A job from LATW Cloud was started by a person too, in its panel —
        // the outdated mode is asked about it as such, so
        // `latwaitt_outdated_mode` keeps seeing only the origins it documents.
        // Translate Again replaces the page's translations: no outdated mode
        // applies, and none of them is carried along as reference.
        $mode   = $again_mode !== '' ? $again_mode : self::get_outdated_mode($post_id, $target_lang, $origin === 'auto' ? 'auto' : 'on-demand');

        $context = $mode === self::MODE_DELTA_CONTEXT
            ? self::get_carried_translations($post_id, $target_lang, $source_strings)
            : array();

        if (is_wp_error($context)) {
            self::log('dispatch refused by the published-translations filter', array(
                'post_id'     => $post_id,
                'target_lang' => $target_lang,
                'reason'      => $context->get_error_code(),
            ), 'warning');

            return $context;
        }

        if (empty($context) && $mode === self::MODE_DELTA_CONTEXT) {
            $mode = self::MODE_DELTA;
        }

        $type = $mode === self::MODE_FULL ? $origin : $origin . '-' . $mode;

        $result = LATWAITT_Database::log_translation(array(
            'post_id'              => $post_id,
            'source_lang'          => $default,
            'target_lang'          => $target_lang,
            'source_post_id'       => $post_id,
            // Not 'pending': the local queue only ever picks up 'pending' rows.
            'status'               => $to_cloud ? 'cloud' : 'pending',
            'provider'             => $to_cloud ? LATWAITT_Cloud::PROVIDER : null,
            // 'on-demand', 'auto' or 'cloud', optionally with '-delta' / '-delta-context'.
            'translation_type'     => $type,
            'element_type'         => 'trp_page_job',
            'source_strings_json'  => wp_json_encode($source_strings),
            'context_strings_json' => empty($context) ? null : wp_json_encode($context),
        ));

        if (empty($result['success']) || empty($result['id'])) {
            return new WP_Error(
                'enqueue_failed',
                !empty($result['error']) ? $result['error'] : __('Could not add the translation to the queue.', 'latw-ai-translation-for-translatepress')
            );
        }

        // Started here: LATW Cloud has to be told. A row LATW Cloud asked for
        // itself is already known to it.
        if ($to_cloud && $origin !== 'cloud') {
            LATWAITT_Cloud_Outbox::add($post->post_type, (string) $post_id, $target_lang, (int) $result['id']);
        }

        self::log('enqueued page job', array(
            'queue_id'       => (int) $result['id'],
            'post_id'        => $post_id,
            'target_lang'    => $target_lang,
            'mode'           => $mode,
            'strings'        => count($source_strings),
            'context'        => count($context),
        ));

        return array((int) $result['id']);
    }

    /**
     * Queue the dictionary strings of one taxonomy term (name, description,
     * theme extra content, category image texts and archive <head> SEO tags)
     * for one target language.
     *
     * Mirrors dispatch_page_translation(): supports normal missing-only mode
     * and all three Translate Again widths (MODE_AGAIN_MACHINE,
     * MODE_AGAIN_KEEP_LATW, MODE_AGAIN), writing through the same
     * save_dictionary_translations() and LATWAITT_String_Registry pipeline.
     *
     * @param int    $term_id
     * @param string $taxonomy
     * @param string $target_lang
     * @param string $translation_type 'on-demand' or 'auto'.
     * @param bool   $force_full       Translate Again.
     * @param bool   $keep_corrections With $force_full: keep hand corrections.
     * @param bool   $keep_latw        With $force_full & $keep_corrections: keep LATW translations too.
     * @return int[]|WP_Error Queue row ids.
     */
    public static function dispatch_term_translation($term_id, $taxonomy, $target_lang, $translation_type = 'on-demand', $force_full = false, $keep_corrections = false, $keep_latw = false) {
        self::$last_up_to_date = false;

        if (!self::is_trp_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $term_id     = (int) $term_id;
        $taxonomy    = (string) $taxonomy;
        $target_lang = (string) $target_lang;
        $term        = get_term($term_id, $taxonomy);

        if (!$term instanceof WP_Term) {
            return new WP_Error('term_missing', __('Term not found.', 'latw-ai-translation-for-translatepress'));
        }

        $default = self::get_default_language();

        if ($target_lang === $default) {
            return new WP_Error('same_language', __('Source and target language are the same.', 'latw-ai-translation-for-translatepress'));
        }

        if (!self::is_translation_language($target_lang)) {
            return new WP_Error(
                'language_not_configured',
                sprintf(
                    /* translators: %s: language code */
                    __('Language "%s" is not set up in TranslatePress.', 'latw-ai-translation-for-translatepress'),
                    $target_lang
                )
            );
        }

        // Open the term archive once when TranslatePress has not seen it yet
        // (or after edits), and refresh cached <head> SEO strings when enabled.
        $seen = LATWAITT_Term_Strings::ensure_term_seen($term, $target_lang);
        if (is_wp_error($seen)) {
            return $seen;
        }

        $again_mode = '';
        if ($force_full) {
            $again_mode = !$keep_corrections ? self::MODE_AGAIN : ($keep_latw ? self::MODE_AGAIN_KEEP_LATW : self::MODE_AGAIN_MACHINE);
        }

        $rows = self::collect_term_rows($term, $target_lang, $again_mode);
        if (is_wp_error($rows)) {
            return $rows;
        }

        $source_strings = array();
        foreach ($rows as $row) {
            $source_strings[(int) $row['id']] = (string) $row['original'];
        }

        if ($again_mode === self::MODE_AGAIN_KEEP_LATW) {
            $source_strings = LATWAITT_String_Registry::without_latw_rows(LATWAITT_String_Registry::KIND_REGULAR, $target_lang, $source_strings);
        }

        if (empty($source_strings)) {
            self::$last_up_to_date = true;

            self::log('term already fully translated, nothing queued', array(
                'term_id'     => $term_id,
                'taxonomy'    => $taxonomy,
                'target_lang' => $target_lang,
                'again'       => $again_mode,
            ));

            // The name is translated, the URL slug may still be missing.
            LATWAITT_Slug_Strings::sync_term($term_id, $target_lang);

            return array();
        }

        $origin = $translation_type === 'auto' ? 'auto' : 'on-demand';
        $type   = $again_mode !== '' ? $origin . '-' . $again_mode : $origin;

        $meta = array(
            'taxonomy'  => $term->taxonomy,
            'term_name' => $term->name,
        );

        $result = LATWAITT_Database::log_translation(array(
            'post_id'             => $term_id,
            'source_lang'         => $default,
            'target_lang'         => $target_lang,
            'source_post_id'      => $term_id,
            'status'              => 'pending',
            'translation_type'    => $type,
            'element_type'        => 'trp_term_job',
            'fields_translated'   => $meta,
            'source_strings_json' => wp_json_encode($source_strings),
        ));

        if (empty($result['success']) || empty($result['id'])) {
            return new WP_Error(
                'enqueue_failed',
                !empty($result['error']) ? $result['error'] : __('Could not add the translation to the queue.', 'latw-ai-translation-for-translatepress')
            );
        }

        self::log('enqueued term job', array(
            'queue_id'    => (int) $result['id'],
            'term_id'     => $term_id,
            'taxonomy'    => $taxonomy,
            'target_lang' => $target_lang,
            'again'       => $again_mode,
            'strings'     => count($source_strings),
        ));

        return array((int) $result['id']);
    }

    /**
     * Collect dictionary rows of one taxonomy term for one target language,
     * preserving the reading order returned by LATWAITT_Term_Strings.
     *
     * @param WP_Term $term
     * @param string  $target_lang
     * @param string  $again_mode
     * @return array|WP_Error
     */
    private static function collect_term_rows(WP_Term $term, $target_lang, $again_mode = '') {
        global $wpdb;

        $query = self::query();
        if (!$query) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $default    = self::get_default_language();
        $dict_table = self::dictionary_table($target_lang);

        if ($dict_table === '') {
            return new WP_Error('trp_tables', __('TranslatePress tables for this language are not available.', 'latw-ai-translation-for-translatepress'));
        }

        $query->check_table($default, $target_lang);

        if (!self::table_exists($dict_table)) {
            return new WP_Error('trp_tables', __('TranslatePress tables for this language are not available.', 'latw-ai-translation-for-translatepress'));
        }

        $originals = LATWAITT_Term_Strings::originals_for_term($term);
        $orig_ids  = array_keys($originals);

        if (empty($orig_ids)) {
            return array();
        }

        LATWAITT_String_Translator::ensure_dictionary_rows($orig_ids, $target_lang);

        // The strings preview (self::preview_strings()) mirrors this
        // selection: change it there too.
        $statuses            = self::page_statuses($again_mode);
        $id_placeholders     = implode(', ', array_fill(0, count($orig_ids), '%d'));
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT d.id, d.original, d.original_id, d.block_type, d.status
                FROM %i d
                LEFT JOIN (SELECT original_id FROM %i WHERE status = %d GROUP BY original_id) h
                       ON h.original_id = d.original_id
                WHERE d.original_id IN ({$id_placeholders})
                  AND d.status IN ({$status_placeholders})
                  AND d.block_type <> 2
                  AND (h.original_id IS NULL OR %d = 1)
                GROUP BY d.id
                ORDER BY d.id ASC";

        $params = array_merge(
            array($dict_table, $dict_table, (int) $query->get_constant_human_reviewed()),
            array_map('intval', $orig_ids),
            $statuses,
            array($again_mode === self::MODE_AGAIN ? 1 : 0)
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed fragments, values bound through prepare()
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
        $rows = self::dedupe_rows($rows);

        // Preserve reading order (name → upper description → lower content → SEO → images).
        $rank = array_flip(array_values(array_map('intval', $orig_ids)));
        usort($rows, function ($a, $b) use ($rank) {
            $ra = isset($rank[(int) $a['original_id']]) ? $rank[(int) $a['original_id']] : PHP_INT_MAX;
            $rb = isset($rank[(int) $b['original_id']]) ? $rank[(int) $b['original_id']] : PHP_INT_MAX;
            return $ra === $rb ? ((int) $a['id'] - (int) $b['id']) : ($ra - $rb);
        });

        return $rows;
    }

    /**
     * Queue a batch of dictionary rows for one language.
     *
     * @param int[]  $row_ids          Row ids in the target language's dictionary.
     * @param string $target_lang
     * @param string $translation_type 'on-demand' or 'auto'.
     * @param array  $hints            Optional row id => ['ref' => ..., 'hint' => ...]
     *                                 carried into the job for the admin screens.
     * @param string $again_mode       '' for untranslated rows only, or which
     *                                 Translate Again: self::MODE_AGAIN_MACHINE
     *                                 or self::MODE_AGAIN. Carried as the
     *                                 suffix of the job's translation_type,
     *                                 which is what writable_statuses() reads
     *                                 when the answer is saved.
     * @return int[]|WP_Error
     */
    public static function dispatch_string_translation(array $row_ids, $target_lang, $translation_type = 'on-demand', array $hints = array(), $again_mode = '') {
        if (!self::is_trp_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $target_lang = (string) $target_lang;

        if (!self::is_translation_language($target_lang)) {
            return new WP_Error('bad_langs', __('Source and target language must differ.', 'latw-ai-translation-for-translatepress'));
        }

        $again_mode = self::valid_again_mode($again_mode);
        $rows       = self::get_dictionary_rows($target_lang, $row_ids, self::page_statuses($again_mode));

        return self::enqueue_string_rows($rows, 'trp_string_job', self::get_default_language(), $target_lang, $translation_type, $hints, $again_mode);
    }

    /**
     * Queue a batch of gettext rows for one language.
     *
     * @param int[]  $row_ids          Row ids in that language's gettext table.
     * @param string $target_lang
     * @param string $translation_type
     * @param array  $hints
     * @param string $again_mode       As dispatch_string_translation(). Only
     *                                 self::MODE_AGAIN reads (and replaces) a
     *                                 language-file translation (4).
     * @return int[]|WP_Error
     */
    public static function dispatch_gettext_translation(array $row_ids, $target_lang, $translation_type = 'on-demand', array $hints = array(), $again_mode = '') {
        if (!self::is_trp_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $target_lang = (string) $target_lang;
        $source_lang = self::get_gettext_source_language($target_lang);

        if ($target_lang === '' || $target_lang === $source_lang || !isset(self::get_active_languages()[$target_lang])) {
            return new WP_Error('bad_langs', __('Source and target language must differ.', 'latw-ai-translation-for-translatepress'));
        }

        $again_mode = self::valid_again_mode($again_mode);
        $rows       = self::get_gettext_rows($target_lang, $row_ids, self::page_statuses($again_mode), $again_mode === self::MODE_AGAIN);

        return self::enqueue_string_rows($rows, 'trp_gettext_job', $source_lang, $target_lang, $translation_type, $hints, $again_mode);
    }

    /**
     * Shared tail of the two string dispatchers.
     *
     * @param array  $rows
     * @param string $element_type
     * @param string $source_lang
     * @param string $target_lang
     * @param string $translation_type
     * @param array  $hints
     * @param string $again_mode       From valid_again_mode().
     * @return int[]|WP_Error
     */
    private static function enqueue_string_rows(array $rows, $element_type, $source_lang, $target_lang, $translation_type, array $hints, $again_mode = '') {
        if (empty($rows)) {
            return new WP_Error('empty_batch', __('None of the selected strings is still untranslated in this language.', 'latw-ai-translation-for-translatepress'));
        }

        $source_strings = array();
        foreach ($rows as $row) {
            $id   = (int) $row['id'];
            $text = self::row_source_text($row);

            if ($text === '') {
                continue;
            }

            $source_strings[$id] = array(
                'data' => $text,
                'kind' => $element_type === 'trp_gettext_job' ? 'gettext' : 'dictionary',
                'ref'  => isset($hints[$id]['ref']) ? (string) $hints[$id]['ref'] : (string) $id,
                'hint' => isset($hints[$id]['hint']) ? (string) $hints[$id]['hint'] : (isset($row['domain']) ? (string) $row['domain'] : ''),
            );
        }

        if (empty($source_strings)) {
            return new WP_Error('empty_batch', __('No strings selected.', 'latw-ai-translation-for-translatepress'));
        }

        // With LATW Cloud as the engine the batch waits for it, as a page does.
        $to_cloud = LATWAITT_Cloud::is_engine();

        // 'auto' or 'on-demand', with '-again' / '-again-machine' for
        // Translate Again — the only thing that widens what the save may
        // write over (writable_statuses()), exactly as for a page job.
        $type = $translation_type === 'auto' ? 'auto' : 'on-demand';
        if ($again_mode !== '') {
            $type .= '-' . $again_mode;
        }

        $result = LATWAITT_Database::log_translation(array(
            'post_id'             => 0,
            'source_lang'         => $source_lang,
            'target_lang'         => $target_lang,
            'source_post_id'      => 0,
            'status'              => $to_cloud ? 'cloud' : 'pending',
            'provider'            => $to_cloud ? LATWAITT_Cloud::PROVIDER : null,
            'translation_type'    => $type,
            'element_type'        => $element_type,
            'source_strings_json' => wp_json_encode($source_strings),
        ));

        if (empty($result['success']) || empty($result['id'])) {
            return new WP_Error(
                'enqueue_failed',
                !empty($result['error']) ? $result['error'] : __('Could not queue the string batch.', 'latw-ai-translation-for-translatepress')
            );
        }

        if ($to_cloud) {
            LATWAITT_Cloud_Outbox::add(LATWAITT_Cloud_TRP::STRING_BATCH, (string) (int) $result['id'], $target_lang, (int) $result['id']);
        }

        self::log('enqueued string batch', array(
            'queue_id'     => (int) $result['id'],
            'element_type' => $element_type,
            'target_lang'  => $target_lang,
            'strings'      => count($source_strings),
            'again'        => $again_mode,
        ));

        return array((int) $result['id']);
    }

    /**
     * The dictionary rows a page job for this post should carry.
     *
     * Creates the target-language rows TranslatePress has not created yet
     * (it does so lazily, on the first render in that language) through its
     * own insert_strings(), so every string has a row id to key the job by.
     *
     * With $again_mode self::MODE_AGAIN (Translate Again) every row of the
     * page is collected — machine translations and hand corrections alike —
     * instead of only the untranslated ones; with self::MODE_AGAIN_MACHINE
     * or self::MODE_AGAIN_KEEP_LATW the untranslated and machine-translated
     * ones (the caller leaves out LATW's for the latter). Retired translation
     * blocks (block_type 2) never are.
     *
     * "The page" is what TranslatePress linked to it (post_parent_id) plus
     * the strings of its short description and images that TranslatePress
     * collected without linking them (self::extra_page_originals()), under
     * the same status rules.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @param string $again_mode '', self::MODE_AGAIN, self::MODE_AGAIN_MACHINE
     *                           or self::MODE_AGAIN_KEEP_LATW.
     * @return array|WP_Error Rows with id, original, original_id.
     */
    private static function collect_page_rows($post_id, $target_lang, $again_mode = '') {
        global $wpdb;

        $query = self::query();
        if (!$query) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $default    = self::get_default_language();
        $meta_table = $query->get_table_name_for_original_meta();
        $orig_table = $query->get_table_name_for_original_strings();
        $dict_table = self::dictionary_table($target_lang);

        if ($dict_table === '' || !self::valid_table_name($meta_table) || !self::valid_table_name($orig_table)) {
            return new WP_Error('trp_tables', __('TranslatePress tables for this language are not available.', 'latw-ai-translation-for-translatepress'));
        }

        // Creates the dictionary table when this language has none yet.
        $query->check_table($default, $target_lang);

        if (!self::table_exists($dict_table)) {
            return new WP_Error('trp_tables', __('TranslatePress tables for this language are not available.', 'latw-ai-translation-for-translatepress'));
        }

        $meta_key = $query->get_meta_key_for_post_parent_id();

        // Originals of this post with no row in the target dictionary.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress tables, read right before they are written
        $missing = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT o.original
             FROM %i m
             INNER JOIN %i o ON o.id = m.original_id
             LEFT JOIN (SELECT original_id FROM %i GROUP BY original_id) have ON have.original_id = m.original_id
             WHERE m.meta_key = %s
               AND m.meta_value = %s
               AND have.original_id IS NULL',
            $meta_table,
            $orig_table,
            $dict_table,
            $meta_key,
            (string) $post_id
        ));

        $missing = array_values(array_filter(array_map('strval', (array) $missing), function ($text) {
            return trim($text) !== '';
        }));

        if (!empty($missing)) {
            // TranslatePress's own insert: status NOT_TRANSLATED, the same
            // rows it would create if someone opened the page in this language.
            $query->insert_strings($missing, $target_lang);
        }

        // The strings of the product's short description and of the page's
        // images that TranslatePress collected but never linked to the page
        // (self::extra_page_originals()) travel with it.
        $extra_ids = array_keys(self::extra_page_originals($post_id));
        if (!empty($extra_ids)) {
            LATWAITT_String_Translator::ensure_dictionary_rows($extra_ids, $target_lang);
        }

        $statuses            = self::page_statuses($again_mode);
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%d'));

        // The page's own rows (linked by TranslatePress), then its extra rows.
        $scopes = array(
            array(
                'join'         => 'INNER JOIN %i m ON m.original_id = d.original_id',
                'where'        => 'm.meta_key = %s AND m.meta_value = %s',
                'join_params'  => array($meta_table),
                'where_params' => array($meta_key, (string) $post_id),
            ),
        );

        if (!empty($extra_ids)) {
            $scopes[] = array(
                'join'         => '',
                'where'        => 'd.original_id IN (' . implode(', ', array_fill(0, count($extra_ids), '%d')) . ')',
                'join_params'  => array(),
                'where_params' => array_map('intval', $extra_ids),
            );
        }

        $rows = array();
        foreach ($scopes as $scope) {
            // A row whose original another row already carries a correction for
            // is left alone: TranslatePress resolves such duplicates itself, and
            // our cleanup after the save must never remove the corrected one.
            // Translate Again replaces the correction too, so it skips nothing;
            // its machine-only variant keeps the guard.
            // The strings preview (self::preview_strings()) mirrors this
            // selection: change it there too.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $sql = "SELECT d.id, d.original, d.original_id, d.block_type, d.status
                    FROM %i d
                    {$scope['join']}
                    LEFT JOIN (SELECT original_id FROM %i WHERE status = %d GROUP BY original_id) h
                           ON h.original_id = d.original_id
                    WHERE {$scope['where']}
                      AND d.status IN ({$status_placeholders})
                      AND d.block_type <> 2
                      AND (h.original_id IS NULL OR %d = 1)
                    GROUP BY d.id
                    ORDER BY d.id ASC";

            $params = array_merge(
                array($dict_table),
                $scope['join_params'],
                array($dict_table, (int) $query->get_constant_human_reviewed()),
                $scope['where_params'],
                $statuses,
                array($again_mode === self::MODE_AGAIN ? 1 : 0)
            );

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
            $rows = array_merge($rows, (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A));
        }

        return self::dedupe_rows($rows);
    }

    /**
     * Keep one row per original text — the same sentence twice on a page is
     * sent, and paid for, once. TranslatePress removes the leftover
     * duplicate when the translation is saved.
     *
     * @param array $rows
     * @return array
     */
    private static function dedupe_rows(array $rows) {
        $seen = array();
        $out  = array();

        foreach ($rows as $row) {
            $text = self::row_source_text($row);
            $key  = $text . "\0" . (isset($row['domain']) ? (string) $row['domain'] : '') . "\0" . (isset($row['plural_form']) ? (int) $row['plural_form'] : 0);

            if (trim($text) === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[]      = $row;
        }

        return $out;
    }

    /**
     * The text a row asks to be translated. For a gettext plural form above
     * zero that is the plural original, the way TranslatePress sends it.
     *
     * @param array $row
     * @return string
     */
    private static function row_source_text(array $row) {
        if (!empty($row['original_plural']) && isset($row['plural_form']) && (int) $row['plural_form'] > 0) {
            return (string) $row['original_plural'];
        }

        return isset($row['original']) ? (string) $row['original'] : '';
    }

    /**
     * Dictionary rows by id, narrowed to the given statuses.
     *
     * @param string $target_lang
     * @param int[]  $row_ids
     * @param int[]  $statuses
     * @return array
     */
    public static function get_dictionary_rows($target_lang, array $row_ids, array $statuses = array(0)) {
        global $wpdb;

        $row_ids    = array_values(array_unique(array_filter(array_map('intval', $row_ids))));
        $statuses   = array_values(array_unique(array_map('intval', $statuses)));
        $dict_table = self::dictionary_table($target_lang);

        if (empty($row_ids) || empty($statuses) || $dict_table === '' || !self::table_exists($dict_table)) {
            return array();
        }

        $id_placeholders     = implode(', ', array_fill(0, count($row_ids), '%d'));
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT id, original, translated, status, block_type, original_id
                FROM %i
                WHERE id IN ({$id_placeholders})
                  AND status IN ({$status_placeholders})
                  AND block_type <> 2
                ORDER BY id ASC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($dict_table), $row_ids, $statuses)), ARRAY_A);

        return self::dedupe_rows((array) $rows);
    }

    /**
     * Gettext rows by id, narrowed to the given statuses, with the plural
     * original and context from the gettext originals table.
     *
     * @param string $lang
     * @param int[]  $row_ids
     * @param int[]  $statuses
     * @param bool   $again    Translate Again: a language-file translation
     *                         (4) may be read too, when $statuses asks for it.
     * @return array
     */
    public static function get_gettext_rows($lang, array $row_ids, array $statuses = array(0), $again = false) {
        global $wpdb;

        $query    = self::query();
        $row_ids  = array_values(array_unique(array_filter(array_map('intval', $row_ids))));
        $statuses = array_values(array_unique(array_map('intval', $statuses)));
        $table    = self::gettext_table($lang);

        // A language-file translation (4) is never collected, whatever was
        // asked — except by Translate Again, which replaces it on purpose.
        if (!$again) {
            $statuses = array_values(array_diff($statuses, array($query ? (int) $query->get_constant_gettext_translated_in_language_file() : 4)));
        }

        if (!$query || empty($row_ids) || empty($statuses) || $table === '' || !self::table_exists($table)) {
            return array();
        }

        $originals = $query->get_table_name_for_gettext_original_strings();
        if (!self::valid_table_name($originals)) {
            return array();
        }

        $id_placeholders     = implode(', ', array_fill(0, count($row_ids), '%d'));
        $status_placeholders = implode(', ', array_fill(0, count($statuses), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT t.id, t.original, t.translated, t.domain, t.status, t.original_id, t.plural_form,
                       o.original_plural, o.context
                FROM %i t
                LEFT JOIN %i o ON o.id = t.original_id
                WHERE t.id IN ({$id_placeholders})
                  AND t.status IN ({$status_placeholders})
                ORDER BY t.id ASC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table, $originals), $row_ids, $statuses)), ARRAY_A);

        return self::dedupe_rows((array) $rows);
    }

    /* ------------------------------------------------------------------
     * Outdated mode and reference strings
     * ------------------------------------------------------------------ */

    /**
     * How a post that is already partly translated gets re-translated.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @param string $origin 'on-demand' or 'auto'.
     * @return string One of the MODE_* constants.
     */
    public static function get_outdated_mode($post_id, $target_lang, $origin = 'on-demand') {
        /**
         * How a post that is already translated gets re-translated.
         *
         * The core always answers 'full'. In this build only untranslated
         * strings are ever sent, so 'full' and 'delta' behave the same;
         * 'delta-context' also sends the page's translated strings to the
         * model as reference, so the new ones match them.
         *
         * @param string $mode        'full', 'delta' or 'delta-context'.
         * @param int    $post_id
         * @param string $target_lang
         * @param string $origin      'on-demand' or 'auto'.
         */
        $mode = apply_filters('latwaitt_outdated_mode', self::MODE_FULL, (int) $post_id, (string) $target_lang, (string) $origin);

        return in_array($mode, array(self::MODE_FULL, self::MODE_DELTA, self::MODE_DELTA_CONTEXT), true)
            ? $mode
            : self::MODE_FULL;
    }

    /**
     * The page's strings that are already translated, as reference for the
     * model.
     *
     * Keys are prefixed `ctx_` so they can never be mistaken for a row the
     * job is meant to write: reference strings are shown to the model and
     * never saved.
     *
     * Corrections made by hand (status 2) are exactly the reference worth
     * having, so they come first.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @param array  $source_strings The map about to be queued.
     * @return array<string,array{source:string,translation:string}>|WP_Error
     */
    public static function get_carried_translations($post_id, $target_lang, array $source_strings) {
        global $wpdb;

        $query = self::query();
        if (!$query) {
            return array();
        }

        $meta_table = $query->get_table_name_for_original_meta();
        $dict_table = self::dictionary_table($target_lang);

        if ($dict_table === '' || !self::table_exists($dict_table) || !self::valid_table_name($meta_table)) {
            return array();
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress tables, read once per dispatch
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT d.id, d.original, d.translated
             FROM %i d
             INNER JOIN %i m ON m.original_id = d.original_id
             WHERE m.meta_key = %s
               AND m.meta_value = %s
               AND d.status IN (%d, %d)
               AND d.translated <> \'\'
             GROUP BY d.id
             ORDER BY d.status DESC, d.id ASC
             LIMIT %d',
            $dict_table,
            $meta_table,
            $query->get_meta_key_for_post_parent_id(),
            (string) (int) $post_id,
            (int) $query->get_constant_human_reviewed(),
            (int) $query->get_constant_machine_translated(),
            self::CONTEXT_LIMIT
        ), ARRAY_A);

        $source     = array();
        $translated = array();

        foreach ((array) $rows as $row) {
            $key              = 'ctx_' . (int) $row['id'];
            $source[$key]     = (string) $row['original'];
            $translated[$key] = (string) $row['translated'];
        }

        if (empty($source)) {
            return array();
        }

        /**
         * The translation actually published for each reference string.
         *
         * In TranslatePress the dictionary already is the published
         * translation, so the core passes it through unchanged; an extension
         * can still add, replace or veto. Return a WP_Error to refuse the
         * dispatch.
         *
         * @param array  $translated     Reference translations, keyed like $source.
         * @param array  $source         Reference originals, `ctx_{row id}` => text.
         * @param int    $target_post_id The post (TranslatePress translates in place).
         * @param int    $post_id        The same post.
         * @param string $target_lang
         */
        $published = apply_filters('latwaitt_published_translations', $translated, $source, (int) $post_id, (int) $post_id, (string) $target_lang);

        if (is_wp_error($published)) {
            return $published;
        }

        if (is_array($published)) {
            $translated = $published;
        }

        // Never show the model a sentence it is being asked to translate as
        // if it were already done.
        $pending = array_flip(array_map('strval', $source_strings));

        $carried = array();
        foreach ($source as $key => $text) {
            if (isset($pending[$text]) || !isset($translated[$key]) || !is_scalar($translated[$key]) || trim((string) $translated[$key]) === '') {
                continue;
            }

            $carried[(string) $key] = array(
                'source'      => $text,
                'translation' => (string) $translated[$key],
            );
        }

        return $carried;
    }

    /**
     * The reference strings a queue row carries.
     *
     * @param array $translation Queue row.
     * @return array<string,array{source:string,translation:string}>
     */
    public static function get_row_carried_translations($translation) {
        if (empty($translation['context_strings_json'])) {
            return array();
        }

        $decoded = json_decode((string) $translation['context_strings_json'], true);

        return is_array($decoded) ? $decoded : array();
    }

    /**
     * What an engine is sent for a queue row: its source strings, keyed by
     * row id as the answer has to come back, without the empty ones. The
     * local queue sends exactly this, and LATW Cloud reads exactly this
     * (LATWAITT_Cloud_TRP), so both count and translate the same text.
     *
     * Reference strings (`context_strings_json`) are never part of it: they
     * are keyed `ctx_` and shown to the model only.
     *
     * @param array $translation Queue row.
     * @return array<string,string>
     */
    public static function get_row_payload($translation) {
        $source_strings = array();
        if (!empty($translation['source_strings_json'])) {
            $decoded = json_decode((string) $translation['source_strings_json'], true);
            if (is_array($decoded)) {
                $source_strings = $decoded;
            }
        }

        $payload = array();
        foreach ($source_strings as $key => $field) {
            $value = is_array($field) && isset($field['data']) ? $field['data'] : $field;
            if (!is_scalar($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '') {
                continue;
            }
            $payload[(string) $key] = $value;
        }

        return $payload;
    }

    /* ------------------------------------------------------------------
     * Page reading order and source paragraph context
     * ------------------------------------------------------------------ */

    /**
     * Whether a page job should include original full paragraphs as read-only
     * SOURCE CONTEXT for sentences split across inline HTML tags.
     *
     * Core answers false (no extra input tokens). The Pro add-on enables this
     * when the site chooses it under Settings → Translation.
     *
     * @param int    $post_id
     * @param string $target_lang
     * @return bool
     */
    public static function wants_page_source_context($post_id, $target_lang) {
        /**
         * Whether to include full original paragraphs from the page as
         * read-only context when TranslatePress split sentences across inline
         * HTML formatting (bold, links, spans).
         *
         * @param bool   $enabled
         * @param int    $post_id
         * @param string $target_lang
         */
        return (bool) apply_filters('latwaitt_page_source_context', false, (int) $post_id, (string) $target_lang);
    }

    /**
     * Reorder a page job's payload in document reading order and, when asked,
     * collect the original full paragraphs that contain split sentence
     * fragments from the payload.
     *
     * Keys and values in the returned payload are never modified — only the
     * order of entries changes so fragments of the same sentence appear next
     * to each other instead of scattered by dictionary row id.
     *
     * @param int   $post_id
     * @param array $payload         row id => original string.
     * @param bool  $collect_context Whether to also build SOURCE CONTEXT paragraphs.
     * @return array{payload:array,context:string[]}
     */
    public static function prepare_page_payload($post_id, array $payload, $collect_context = false) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || empty($payload)) {
            return array(
                'payload' => $payload,
                'context' => array(),
            );
        }

        $blocks = self::get_post_source_blocks($post_id);
        if (empty($blocks)) {
            return array(
                'payload' => $payload,
                'context' => array(),
            );
        }

        return self::prepare_page_payload_from_blocks($payload, $blocks, (bool) $collect_context);
    }

    /**
     * Extract clean plain-text blocks in reading order from a post's title,
     * excerpt (WooCommerce short description) and content.
     *
     * @param int $post_id
     * @return string[]
     */
    public static function get_post_source_blocks($post_id) {
        $post = get_post((int) $post_id);
        if (!$post instanceof WP_Post) {
            return array();
        }

        $sources = array();
        foreach (array($post->post_title, $post->post_excerpt, $post->post_content) as $raw) {
            $raw = (string) $raw;
            if (trim($raw) !== '') {
                $sources[] = $raw;
            }
        }

        /**
         * Raw HTML/text fields used to determine reading order and optional
         * paragraph context for a page job.
         *
         * Extensions or themes can append custom fields (such as ACF fields or
         * extra WooCommerce product tabs) in reading order.
         *
         * @param string[] $sources
         * @param int      $post_id
         */
        $sources = apply_filters('latwaitt_page_source_context_sources', $sources, (int) $post_id);

        return is_array($sources) ? self::extract_source_blocks($sources) : array();
    }

    /**
     * Turn raw HTML/text sections into cleaned plain-text blocks (one entry
     * per paragraph, heading, list item or table cell), preserving reading
     * order and stripping inline markup without joining separate blocks.
     *
     * @param string[] $sources
     * @return string[]
     */
    public static function extract_source_blocks(array $sources) {
        $blocks = array();
        $seen   = array();

        foreach ($sources as $raw) {
            if (!is_scalar($raw)) {
                continue;
            }

            $text = (string) $raw;
            if (trim($text) === '') {
                continue;
            }

            // Drop script/style bodies and HTML/Gutenberg comments.
            $text = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', "\n", $text);
            $text = (string) preg_replace('/<!--.*?-->/s', "\n", $text);

            // Drop WordPress shortcode wrappers with attributes and closing
            // shortcode tags while keeping inner prose and plain bracketed
            // text such as [kg] or [165 mm].
            $text = (string) preg_replace('/\[\/[a-zA-Z][a-zA-Z0-9_-]*\]/', "\n", $text);
            $text = (string) preg_replace('/\[[a-zA-Z][a-zA-Z0-9_-]*\s+[^\]]*\]/', "\n", $text);

            // Keep <br> inside the same paragraph so fragments around a line
            // break stay in one block; break on block-level elements so
            // adjacent paragraphs, list items or table cells stay distinct.
            $text = (string) preg_replace('/<br\s*\/?>/i', ' ', $text);
            $text = (string) preg_replace(
                '/<\/?(?:p|div|li|ul|ol|h[1-6]|tr|td|th|blockquote|section|article|header|footer|aside|dt|dd|figcaption|figure|pre|hr|table|thead|tbody|tfoot)\b[^>]*>/i',
                "\n\n",
                $text
            );

            // Strip inline tags (<strong>, <a>, <span>, …) without inserting
            // artificial spaces inside hyphenated words like <b>A</b>-Klasse.
            $text = strip_tags($text);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = str_replace("\xC2\xA0", ' ', $text);

            $lines = preg_split('/\r?\n+/', $text);
            if (!is_array($lines)) {
                continue;
            }

            foreach ($lines as $line) {
                $clean = trim((string) preg_replace('/[ \t]+/u', ' ', $line));
                if ($clean === '' || isset($seen[$clean])) {
                    continue;
                }

                $seen[$clean] = true;
                $blocks[]     = $clean;

                if (count($blocks) >= self::SOURCE_CONTEXT_SCAN_LIMIT) {
                    return $blocks;
                }
            }
        }

        return $blocks;
    }

    /**
     * Pure core of prepare_page_payload(): reorder `$payload` against
     * pre-extracted `$blocks` and optionally select the paragraphs that
     * contain split fragments.
     *
     * @param array    $payload
     * @param string[] $blocks
     * @param bool     $collect_context
     * @return array{payload:array,context:string[]}
     */
    public static function prepare_page_payload_from_blocks(array $payload, array $blocks, $collect_context = false) {
        if (empty($payload) || empty($blocks)) {
            return array(
                'payload' => $payload,
                'context' => array(),
            );
        }

        $match_blocks = array();
        foreach ($blocks as $bi => $block) {
            $match_blocks[$bi] = self::normalize_for_source_match((string) $block);
        }

        // First pass: find all boundary-aligned block matches for each payload
        // string so shared short words (e.g. "sowie") can be grouped with the
        // paragraph that holds the rest of their sentence.
        $candidates = array(); // key => list of [block_index, offset, is_fragment, norm_needle]
        $block_hits = array(); // block_index => count of distinct payload keys matching it

        foreach ($payload as $key => $value) {
            $needle = self::normalize_for_source_match((string) $value);
            if ($needle === '') {
                continue;
            }

            foreach ($match_blocks as $bi => $haystack) {
                if ($haystack === '') {
                    continue;
                }

                $offset = self::find_fragment_in_block($haystack, $needle);
                if ($offset === false) {
                    continue;
                }

                $candidates[$key][] = array(
                    'block'       => $bi,
                    'offset'      => $offset,
                    'is_fragment' => ($needle !== $haystack),
                    'needle'      => $needle,
                );
                $block_hits[$bi] = isset($block_hits[$bi]) ? $block_hits[$bi] + 1 : 1;
            }
        }

        // Assign each matched key to its best block: prefer the block with the
        // most matching payload strings (so a shared word like "sowie" stays
        // inside the sentence currently being translated), breaking ties by
        // earliest appearance in the document.
        $matched          = array(); // list of [key, block, offset, original_index]
        $unmatched_keys   = array();
        $block_fragments  = array(); // block_index => list of normalized fragment needles
        $original_index   = 0;

        foreach ($payload as $key => $value) {
            if (empty($candidates[$key])) {
                $unmatched_keys[] = $key;
                $original_index++;
                continue;
            }

            $best = $candidates[$key][0];
            $best_hits = isset($block_hits[$best['block']]) ? $block_hits[$best['block']] : 0;

            foreach ($candidates[$key] as $cand) {
                $hits = isset($block_hits[$cand['block']]) ? $block_hits[$cand['block']] : 0;
                if (
                    $hits > $best_hits
                    || ($hits === $best_hits && ($cand['block'] < $best['block'] || ($cand['block'] === $best['block'] && $cand['offset'] < $best['offset'])))
                ) {
                    $best      = $cand;
                    $best_hits = $hits;
                }
            }

            $matched[] = array(
                'key'    => $key,
                'block'  => $best['block'],
                'offset' => $best['offset'],
                'index'  => $original_index,
            );

            if ($collect_context && $best['is_fragment']) {
                $block_fragments[$best['block']][] = $best['needle'];
            }

            $original_index++;
        }

        usort($matched, function ($a, $b) {
            if ($a['block'] !== $b['block']) {
                return $a['block'] - $b['block'];
            }
            if ($a['offset'] !== $b['offset']) {
                return $a['offset'] - $b['offset'];
            }

            return $a['index'] - $b['index'];
        });

        $ordered = array();
        foreach ($matched as $item) {
            $k           = $item['key'];
            $ordered[$k] = $payload[$k];
        }
        foreach ($unmatched_keys as $k) {
            $ordered[$k] = $payload[$k];
        }

        $context = array();
        if ($collect_context && !empty($block_fragments)) {
            ksort($block_fragments, SORT_NUMERIC);
            $total_chars = 0;

            foreach ($block_fragments as $bi => $fragments) {
                if (count($context) >= self::SOURCE_CONTEXT_BLOCK_LIMIT) {
                    break;
                }

                // Include the paragraph when 2+ fragments from the payload live
                // inside it, or when even 1 non-trivial fragment (multi-word or
                // >= 8 chars) is a slice of a longer paragraph (for example
                // when middle words were already translated on another page).
                $include = count($fragments) >= 2;
                if (!$include) {
                    foreach ($fragments as $frag) {
                        $frag_len = function_exists('mb_strlen') ? mb_strlen($frag, 'UTF-8') : strlen($frag);
                        if (strpos($frag, ' ') !== false || $frag_len >= 8) {
                            $include = true;
                            break;
                        }
                    }
                }

                if (!$include) {
                    continue;
                }

                $paragraph = (string) $blocks[$bi];
                $para_len  = function_exists('mb_strlen') ? mb_strlen($paragraph, 'UTF-8') : strlen($paragraph);
                if ($total_chars + $para_len > self::SOURCE_CONTEXT_CHAR_LIMIT) {
                    continue;
                }

                $context[]    = $paragraph;
                $total_chars += $para_len;
            }
        }

        return array(
            'payload' => $ordered,
            'context' => $context,
        );
    }

    /**
     * Normalize a string or block for matching: strip inline markup, decode
     * HTML entities, normalize spaces and fold wptexturize quotes/dashes so
     * frontend TranslatePress strings match raw WP_Post content.
     *
     * @param string $text
     * @return string
     */
    private static function normalize_for_source_match($text) {
        $text = (string) preg_replace('/<br\s*\/?>/i', ' ', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(
            array("\xC2\xA0", '„', '“', '”', '«', '»', '’', '‘', '‚', '–', '—'),
            array(' ', '"', '"', '"', '"', '"', "'", "'", "'", '-', '-'),
            $text
        );
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text;
    }

    /**
     * Find `$needle` inside `$haystack` aligned on word boundaries whenever
     * `$needle` begins or ends with a letter or digit, so short words like
     * "in" never match inside "sind".
     *
     * @param string $haystack
     * @param string $needle
     * @return int|false Byte offset, or false when not found.
     */
    private static function find_fragment_in_block($haystack, $needle) {
        $needle_len = strlen($needle);
        $hay_len    = strlen($haystack);

        if ($needle_len === 0 || $needle_len > $hay_len) {
            return false;
        }

        $check_left  = (bool) preg_match('/^[\p{L}\p{N}]/u', $needle);
        $check_right = (bool) preg_match('/[\p{L}\p{N}]$/u', $needle);
        $search_from = 0;

        while (($pos = strpos($haystack, $needle, $search_from)) !== false) {
            $ok = true;

            if ($check_left && $pos > 0) {
                $start = $pos - 1;
                while ($start > 0 && (ord($haystack[$start]) & 0xC0) === 0x80) {
                    $start--;
                }
                $prev_char = substr($haystack, $start, $pos - $start);
                if (preg_match('/^[\p{L}\p{N}]$/u', $prev_char)) {
                    $ok = false;
                }
            }

            if ($ok && $check_right && ($pos + $needle_len) < $hay_len) {
                $end      = $pos + $needle_len;
                $next_end = $end + 1;
                while ($next_end < $hay_len && (ord($haystack[$next_end]) & 0xC0) === 0x80) {
                    $next_end++;
                }
                $next_char = substr($haystack, $end, $next_end - $end);
                if (preg_match('/^[\p{L}\p{N}]$/u', $next_char)) {
                    $ok = false;
                }
            }

            if ($ok) {
                return $pos;
            }

            $search_from = $pos + 1;
        }

        return false;
    }

    /**
     * Whether a queue row should show its reference strings to the model.
     *
     * @param array $translation Queue row.
     * @return bool
     */
    public static function row_wants_context($translation) {
        $type = isset($translation['translation_type']) ? (string) $translation['translation_type'] : '';

        return strpos($type, '-' . self::MODE_DELTA_CONTEXT) !== false;
    }

    /**
     * Statuses a row may still have for a job to write it.
     *
     * Normally only NOT_TRANSLATED: machine translations, corrections made by
     * hand and language-file translations are all left as they are. A
     * Translate Again job (self::is_again_row()) replaces every one of them —
     * that is the whole point of it — and its machine-only variant
     * (self::is_again_machine_row()) machine translations as well. These are
     * the only places the rule widens.
     *
     * @param array $translation Queue row.
     * @return int[]
     */
    public static function writable_statuses($translation = array()) {
        if (self::is_again_row($translation)) {
            return self::all_statuses();
        }

        return self::is_again_machine_row($translation) || self::is_again_keep_latw_row($translation)
            ? self::machine_statuses()
            : array(self::status_not_translated());
    }

    /**
     * Whether a queue row is a Translate Again job: its translation_type
     * ends in `-again` ('on-demand-again', 'cloud-again').
     *
     * @param array $translation Queue row.
     * @return bool
     */
    public static function is_again_row($translation) {
        $type   = is_array($translation) && isset($translation['translation_type']) ? (string) $translation['translation_type'] : '';
        $suffix = '-' . self::MODE_AGAIN;

        return $type !== '' && substr($type, -strlen($suffix)) === $suffix;
    }

    /**
     * Whether a queue row is a Translate Again job that keeps hand
     * corrections: its translation_type ends in `-again-machine`
     * ('on-demand-again-machine'). Not an is_again_row(): every guard that
     * protects a hand correction applies to it as to a normal job.
     *
     * @param array $translation Queue row.
     * @return bool
     */
    public static function is_again_machine_row($translation) {
        $type   = is_array($translation) && isset($translation['translation_type']) ? (string) $translation['translation_type'] : '';
        $suffix = '-' . self::MODE_AGAIN_MACHINE;

        return $type !== '' && substr($type, -strlen($suffix)) === $suffix;
    }

    /**
     * Whether a queue row is a Translate Again job that keeps LATW's own
     * translations: its translation_type ends in `-again-keep-latw`
     * (self::MODE_AGAIN_KEEP_LATW). Writes like is_again_machine_row(); its
     * collection and its save also leave out what LATW translated.
     *
     * @param array $translation Queue row.
     * @return bool
     */
    public static function is_again_keep_latw_row($translation) {
        $type   = is_array($translation) && isset($translation['translation_type']) ? (string) $translation['translation_type'] : '';
        $suffix = '-' . self::MODE_AGAIN_KEEP_LATW;

        return $type !== '' && substr($type, -strlen($suffix)) === $suffix;
    }

    /**
     * Whether a Translate Again mode keeps hand corrections: every mode but
     * self::MODE_AGAIN. The collection guards that skip an original with a
     * correction elsewhere apply to these.
     *
     * @param string $again_mode
     * @return bool
     */
    public static function again_keeps_corrections($again_mode) {
        return in_array($again_mode, array(self::MODE_AGAIN_MACHINE, self::MODE_AGAIN_KEEP_LATW), true);
    }

    /**
     * Not translated and machine translated, from TRP_Query: what Translate
     * Again collects and may write when it keeps hand corrections.
     *
     * @return int[]
     */
    public static function machine_statuses() {
        $query = self::query();
        if (!$query) {
            return array(0, 1);
        }

        return array_values(array_unique(array(
            (int) $query->get_constant_not_translated(),
            (int) $query->get_constant_machine_translated(),
        )));
    }

    /**
     * Every status a string row can have, from TRP_Query: not translated,
     * machine translated, corrected by hand and — gettext only — translated
     * by a language file. What Translate Again collects and may write.
     *
     * @return int[]
     */
    public static function all_statuses() {
        $query = self::query();
        if (!$query) {
            return array(0, 1, 2, 4);
        }

        return array_values(array_unique(array(
            (int) $query->get_constant_not_translated(),
            (int) $query->get_constant_machine_translated(),
            (int) $query->get_constant_human_reviewed(),
            (int) $query->get_constant_gettext_translated_in_language_file(),
        )));
    }

    /**
     * Statuses a job collects: only NOT_TRANSLATED, every one for Translate
     * Again, or NOT_TRANSLATED and MACHINE_TRANSLATED for its machine-only
     * variant. Shared by page jobs and string batches
     * (LATWAITT_String_Translator::get_row_map()). It only decides what is
     * read into a job; what may be written is writable_statuses()'s call.
     *
     * @param string $again_mode '', self::MODE_AGAIN or self::MODE_AGAIN_MACHINE.
     * @return int[]
     */
    public static function page_statuses($again_mode) {
        if ($again_mode === self::MODE_AGAIN) {
            return self::all_statuses();
        }

        return self::again_keeps_corrections($again_mode) ? self::machine_statuses() : array(self::status_not_translated());
    }

    /* ------------------------------------------------------------------
     * Preview — what a job would send, read-only
     * ------------------------------------------------------------------ */

    /**
     * The modes the strings preview answers for, keyed the way the screens
     * send again_scope ('' is a normal job, missing translations only).
     *
     * @return array<string,string> again_scope => again mode.
     */
    public static function preview_modes() {
        return array(
            ''          => '',
            'machine'   => self::MODE_AGAIN_MACHINE,
            'keep_latw' => self::MODE_AGAIN_KEEP_LATW,
            'all'       => self::MODE_AGAIN,
        );
    }

    /**
     * The strings of one post in one language, each with its translation, its
     * status and whether a job started now would send it — in every mode.
     *
     * Read-only, unlike dispatch_page_translation(): the page is not opened
     * when TranslatePress has not read it, its <head> SEO strings are not
     * refreshed and no dictionary row is created. A string with no row yet is
     * shown as not translated, which is what the job would make of it.
     *
     * The strings are those collect_page_rows() reads: the ones TranslatePress
     * linked to the post plus self::extra_page_originals().
     *
     * @param int    $post_id
     * @param string $target_lang
     * @return array|WP_Error self::preview_strings()'s items.
     */
    public static function preview_post_strings($post_id, $target_lang) {
        global $wpdb;

        $query = self::query();
        if (!$query) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $post_id    = (int) $post_id;
        $meta_table = $query->get_table_name_for_original_meta();
        $orig_table = $query->get_table_name_for_original_strings();
        $originals  = array();

        if (self::valid_table_name($meta_table) && self::valid_table_name($orig_table) && self::table_exists($meta_table) && self::table_exists($orig_table)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- TranslatePress tables, read for an admin preview
            $linked = $wpdb->get_results($wpdb->prepare(
                'SELECT DISTINCT o.id, o.original
                 FROM %i m
                 INNER JOIN %i o ON o.id = m.original_id
                 WHERE m.meta_key = %s
                   AND m.meta_value = %s
                 ORDER BY o.id ASC',
                $meta_table,
                $orig_table,
                $query->get_meta_key_for_post_parent_id(),
                (string) $post_id
            ), ARRAY_A);

            foreach ((array) $linked as $row) {
                $originals[(int) $row['id']] = (string) $row['original'];
            }
        }

        $originals += self::extra_page_originals($post_id);

        // In reading order, as the job sends them.
        $prepared = self::prepare_page_payload($post_id, $originals, false);

        return self::preview_strings($prepared['payload'], $target_lang);
    }

    /**
     * The strings of one taxonomy term in one language: as
     * self::preview_post_strings(), for the originals collect_term_rows()
     * reads. The term's archive is not opened.
     *
     * @param WP_Term $term
     * @param string  $target_lang
     * @return array|WP_Error
     */
    public static function preview_term_strings(WP_Term $term, $target_lang) {
        if (!self::query()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        return self::preview_strings(LATWAITT_Term_Strings::originals_for_term($term), $target_lang);
    }

    /**
     * Each original with its translation in one language, its status and, per
     * mode of self::preview_modes(), whether a job would send it and if not,
     * why.
     *
     * The verdict mirrors what collect_page_rows() and collect_term_rows()
     * select, then dedupe_rows() and, for the keep-LATW mode,
     * LATWAITT_String_Registry::without_latw_rows(): a row is read when its
     * status is one of self::page_statuses() for the mode and its block is not
     * retired; an original corrected by hand in any of its rows is skipped
     * by every mode but self::MODE_AGAIN; the same text is sent once. A change
     * to those queries has to be made here too, or the preview stops telling
     * the truth.
     *
     * @param array<int,string> $originals   original id => text, in the order to show.
     * @param string            $target_lang
     * @return array{items:array,counts:array}
     */
    private static function preview_strings(array $originals, $target_lang) {
        global $wpdb;

        $query   = self::query();
        $human   = (int) $query->get_constant_human_reviewed();
        $retired = self::block_type_deprecated();

        $rows_by_original = array();
        $dict_table       = self::dictionary_table($target_lang);

        // No table yet: TranslatePress creates it on the first job, so every
        // string is simply not translated.
        if (!empty($originals) && $dict_table !== '' && self::table_exists($dict_table)) {
            foreach (array_chunk(array_map('intval', array_keys($originals)), 500) as $chunk) {
                $in = implode(', ', array_fill(0, count($chunk), '%d'));

                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
                $sql = "SELECT id, original_id, translated, status, block_type
                        FROM %i
                        WHERE original_id IN ({$in})
                        ORDER BY id ASC";

                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare(); TranslatePress table, read for an admin preview
                $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($dict_table), $chunk)), ARRAY_A);

                foreach ((array) $rows as $row) {
                    $rows_by_original[(int) $row['original_id']][] = $row;
                }
            }
        }

        // Which machine translations are LATW's.
        $machine_ids = array();
        foreach ($rows_by_original as $rows) {
            foreach ($rows as $row) {
                if ((int) $row['status'] !== $human && (int) $row['status'] !== self::status_not_translated()) {
                    $machine_ids[] = (int) $row['id'];
                }
            }
        }
        $latw = empty($machine_ids) ? array() : LATWAITT_String_Registry::latw_rows(LATWAITT_String_Registry::KIND_REGULAR, $target_lang, $machine_ids);

        $modes      = self::preview_modes();
        $sent_texts = array_fill_keys(array_keys($modes), array());
        $counts     = array(
            'total'   => 0,
            'missing' => 0,
            'machine' => 0,
            'latw'    => 0,
            'manual'  => 0,
            'send'    => array_fill_keys(array_keys($modes), 0),
        );
        $items = array();

        foreach ($originals as $original_id => $text) {
            $original_id = (int) $original_id;
            $text        = (string) $text;

            if (trim($text) === '') {
                continue;
            }

            $rows      = isset($rows_by_original[$original_id]) ? $rows_by_original[$original_id] : array();
            $live      = array();
            $corrected = null;

            foreach ($rows as $row) {
                if ((int) $row['status'] === $human && ($corrected === null || (int) $corrected['block_type'] === $retired)) {
                    $corrected = $row;
                }
                if ((int) $row['block_type'] !== $retired) {
                    $live[] = $row;
                }
            }

            // Only retired blocks left: TranslatePress counts it as done and
            // no job reads it.
            if (!empty($rows) && empty($live)) {
                continue;
            }

            $machine = null;
            foreach ($live as $row) {
                if ((int) $row['status'] !== $human && (int) $row['status'] !== self::status_not_translated() && trim((string) $row['translated']) !== '') {
                    $machine = $row;
                    break;
                }
            }

            if ($corrected !== null) {
                $status = 'manual';
                $shown  = $corrected;
            } elseif ($machine !== null) {
                $status = isset($latw[(int) $machine['id']]) ? 'latw' : 'machine';
                $shown  = $machine;
            } else {
                $status = 'missing';
                $shown  = !empty($live) ? $live[0] : null;
            }

            $send   = array();
            $reason = array();

            foreach ($modes as $scope => $again_mode) {
                $verdict = self::preview_verdict($live, $corrected !== null, $latw, $again_mode);

                // dedupe_rows(): the same text is sent, and paid for, once.
                if ($verdict === '' && isset($sent_texts[$scope][$text])) {
                    $verdict = 'duplicate';
                }
                if ($verdict === '') {
                    $sent_texts[$scope][$text] = true;
                    $counts['send'][$scope]++;
                }

                $send[$scope]   = $verdict === '';
                $reason[$scope] = $verdict;
            }

            $counts['total']++;
            $counts[$status]++;

            $items[] = array(
                'original_id' => $original_id,
                'row_id'      => $shown !== null ? (int) $shown['id'] : 0,
                'source'      => $text,
                'translation' => $shown !== null && $status !== 'missing' ? (string) $shown['translated'] : '',
                'status'      => $status,
                'send'        => $send,
                'reason'      => $reason,
            );
        }

        return array(
            'items'  => $items,
            'counts' => $counts,
        );
    }

    /**
     * Whether a job in one mode would send an original, from its dictionary
     * rows: '' when it would, otherwise why not — 'translated', 'manual' or
     * 'latw'. See self::preview_strings() for the queries it mirrors.
     *
     * @param array  $live       The original's rows that are not retired blocks, by id.
     * @param bool   $corrected  Whether any of its rows is a hand correction.
     * @param array  $latw       Row id => true for LATW's translations.
     * @param string $again_mode
     * @return string
     */
    private static function preview_verdict(array $live, $corrected, array $latw, $again_mode) {
        // No row yet: the job creates it, untranslated, and sends it.
        if (empty($live)) {
            return '';
        }

        if ($corrected && $again_mode !== self::MODE_AGAIN) {
            return 'manual';
        }

        $statuses = self::page_statuses($again_mode);
        $first    = null;

        foreach ($live as $row) {
            if (in_array((int) $row['status'], $statuses, true)) {
                $first = $row;
                break;
            }
        }

        if ($first === null) {
            return 'translated';
        }

        // The row that survives dedupe_rows() is the one without_latw_rows() checks.
        if ($again_mode === self::MODE_AGAIN_KEEP_LATW && isset($latw[(int) $first['id']])) {
            return 'latw';
        }

        return '';
    }

    /**
     * A Translate Again mode as a dispatcher accepts it: self::MODE_AGAIN,
     * self::MODE_AGAIN_MACHINE, self::MODE_AGAIN_KEEP_LATW, or '' — a normal
     * job — for anything else.
     *
     * @param mixed $again_mode
     * @return string
     */
    public static function valid_again_mode($again_mode) {
        return in_array($again_mode, array(self::MODE_AGAIN, self::MODE_AGAIN_MACHINE, self::MODE_AGAIN_KEEP_LATW), true) ? $again_mode : '';
    }

    /**
     * TranslatePress's NOT_TRANSLATED status, from TRP_Query.
     *
     * The fallback only matters when TranslatePress is not loaded, and then
     * none of its tables is queried.
     *
     * @return int
     */
    public static function status_not_translated() {
        $query = self::query();

        return $query ? (int) $query->get_constant_not_translated() : 0;
    }

    /**
     * TranslatePress's BLOCK_TYPE_DEPRECATED, from TRP_Query: a translation
     * block that was retired and counts as done.
     *
     * @return int
     */
    public static function block_type_deprecated() {
        $query = self::query();

        return $query && method_exists($query, 'get_constant_block_type_deprecated')
            ? (int) $query->get_constant_block_type_deprecated()
            : 2;
    }

    /**
     * The part of a job's payload that still needs translating.
     *
     * Called right before a job goes to the engine: a string TranslatePress
     * translated on its own while the job waited in the queue — a visitor
     * opened the page with the TranslatePress engine on — is dropped rather
     * than paid for twice.
     *
     * A keep-LATW Translate Again job (self::is_again_keep_latw_row()) also
     * drops what LATW translated since it was queued: another job of the same
     * batch that shared the string got there first.
     *
     * @param array $translation Queue row.
     * @param array $payload     row id => text.
     * @return array The payload without rows that are no longer writable.
     */
    public static function filter_still_pending(array $translation, array $payload) {
        $element_type = isset($translation['element_type']) ? (string) $translation['element_type'] : '';
        $target_lang  = isset($translation['target_lang']) ? (string) $translation['target_lang'] : '';
        $ids          = array_map('intval', array_keys($payload));

        if ($element_type === 'trp_gettext_job') {
            $rows = self::get_gettext_rows($target_lang, $ids, self::writable_statuses($translation), self::is_again_row($translation));
        } elseif ($element_type === 'trp_page_job' || $element_type === 'trp_term_job' || $element_type === 'trp_string_job') {
            $rows = self::get_dictionary_rows($target_lang, $ids, self::writable_statuses($translation));
        } else {
            return $payload;
        }

        $still = array();
        foreach ($rows as $row) {
            $still[(int) $row['id']] = true;
        }

        $payload = array_intersect_key($payload, $still);

        if (self::is_again_keep_latw_row($translation)) {
            $payload = LATWAITT_String_Registry::without_latw_rows(LATWAITT_String_Registry::kind_for($translation), $target_lang, $payload);
        }

        return $payload;
    }

    /* ------------------------------------------------------------------
     * Locks — shared with TranslatePress's own engine
     * ------------------------------------------------------------------ */

    /**
     * Claim TranslatePress's machine-translation locks for these strings.
     *
     * The same table and the same hash TRP_Machine_Translator::translate()
     * uses — sha1( context|source|target|string ) — so a visitor's page load
     * with our engine on and a queued job for the same page cannot both pay
     * for one string. Strings someone else holds drop out of the result.
     *
     * When locking is switched off (trp_prevent_concurrent_machine_translation)
     * or the table is unavailable, everything is returned and no owner is
     * issued: better to translate than to stall.
     *
     * @param array  $strings     key => text.
     * @param string $target_lang
     * @param string $source_lang
     * @param string $context     self::LOCK_CONTEXT_REGULAR or self::LOCK_CONTEXT_GETTEXT.
     * @return array{strings:array,owner:string} The claimed subset and the
     *         owner token to release them with ('' when nothing was claimed).
     */
    public static function claim_locks(array $strings, $target_lang, $source_lang, $context = self::LOCK_CONTEXT_REGULAR) {
        $unlocked = array('strings' => $strings, 'owner' => '');
        $query    = self::query();

        if (empty($strings) || !$query || !method_exists($query, 'claim_machine_translation_locks')) {
            return $unlocked;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter
        if (!apply_filters('trp_prevent_concurrent_machine_translation', true, $strings, $target_lang, $source_lang)) {
            return $unlocked;
        }

        if (!$query->check_machine_translation_lock_table()) {
            return $unlocked;
        }

        $hashes = array();
        foreach ($strings as $key => $text) {
            $hashes[$key] = sha1($context . '|' . $source_lang . '|' . $target_lang . '|' . $text);
        }

        $owner   = wp_generate_uuid4();
        $claimed = $query->claim_machine_translation_locks(array_values($hashes), $owner, self::lock_timeout());

        if ($claimed === null) {
            $query->delete_machine_translation_locks(array($owner));

            return $unlocked;
        }

        $claimed = array_flip((array) $claimed);
        $out     = array();

        foreach ($hashes as $key => $hash) {
            if (isset($claimed[$hash])) {
                $out[$key] = $strings[$key];
            }
        }

        if (count($out) < count($strings)) {
            self::log('strings held by a concurrent translation were left out', array(
                'requested' => count($strings),
                'claimed'   => count($out),
                'target'    => $target_lang,
            ));
        }

        return array(
            'strings' => $out,
            'owner'   => empty($out) ? '' : $owner,
        );
    }

    /**
     * Release locks claimed with claim_locks().
     *
     * After a successful save the locks are refreshed rather than deleted,
     * the way TRP_Machine_Translator::release_locks() does: they then stand
     * as "just translated" markers until the timeout, so a request whose
     * dictionary read predates our save does not translate the strings again.
     * After a failure they are deleted so the strings can be retried at once.
     *
     * @param string $owner
     * @param bool   $saved
     */
    public static function release_locks($owner, $saved) {
        $query = self::query();

        if ((string) $owner === '' || !$query) {
            return;
        }

        if ($saved) {
            $query->refresh_machine_translation_locks(array((string) $owner));
        } else {
            $query->delete_machine_translation_locks(array((string) $owner));
        }
    }

    /**
     * Seconds after which TranslatePress treats a lock as abandoned.
     *
     * @return int
     */
    public static function lock_timeout() {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter
        return (int) apply_filters('trp_machine_translation_lock_timeout', 50);
    }

    /**
     * Lock context and source language for a queue row.
     *
     * @param array $translation
     * @return array{0:string,1:string} [context, source language]
     */
    public static function lock_scope_for_row(array $translation) {
        $is_gettext = isset($translation['element_type']) && $translation['element_type'] === 'trp_gettext_job';
        $target     = isset($translation['target_lang']) ? (string) $translation['target_lang'] : '';

        return $is_gettext
            ? array(self::LOCK_CONTEXT_GETTEXT, self::get_gettext_source_language($target))
            : array(self::LOCK_CONTEXT_REGULAR, self::get_default_language());
    }

    /* ------------------------------------------------------------------
     * Write-back
     * ------------------------------------------------------------------ */

    /**
     * Write a completed job into TranslatePress.
     *
     * @param array $translation     Queue row.
     * @param array $translated_data Engine output keyed like the source map.
     * @return int|WP_Error Number of rows written.
     */
    public static function save_translation($translation, $translated_data) {
        if (!self::is_trp_active()) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $target_lang = isset($translation['target_lang']) ? (string) $translation['target_lang'] : '';
        if ($target_lang === '') {
            return new WP_Error('no_target_lang', 'Job has no target language');
        }

        if (!is_array($translated_data)) {
            return new WP_Error('bad_payload', 'Translated payload is not an object');
        }

        $source_strings = array();
        if (!empty($translation['source_strings_json'])) {
            $decoded = json_decode((string) $translation['source_strings_json'], true);
            if (is_array($decoded)) {
                $source_strings = $decoded;
            }
        }

        if (empty($source_strings)) {
            return new WP_Error('no_source_strings', 'Job has no stored source strings');
        }

        // Only answers to rows the job actually asked about; anything else the
        // model volunteered — a reference string, an invented key — is ignored.
        $rows = array();
        foreach ($source_strings as $key => $unused) {
            if (!is_numeric($key) || !isset($translated_data[$key]) || !is_scalar($translated_data[$key])) {
                continue;
            }

            $value = (string) $translated_data[$key];
            if (trim($value) === '') {
                continue;
            }

            $rows[(int) $key] = $value;
        }

        if (empty($rows)) {
            return new WP_Error('no_matching_fields', 'No translated string matched the source map');
        }

        $statuses       = self::writable_statuses($translation);
        $element_type   = isset($translation['element_type']) ? (string) $translation['element_type'] : '';
        $translation_id = isset($translation['id']) ? (int) $translation['id'] : 0;

        // A keep-LATW job does not write over a string another LATW job
        // translated while this one was out: everything LATW had translated
        // before it was sent never went out at all (filter_still_pending()).
        if (self::is_again_keep_latw_row($translation)) {
            $rows = LATWAITT_String_Registry::without_latw_rows(LATWAITT_String_Registry::kind_for($translation), $target_lang, $rows, $translation_id);

            if (empty($rows)) {
                return 0;
            }
        }

        $again   = self::is_again_row($translation);
        $written = $element_type === 'trp_gettext_job'
            ? self::save_gettext_translations($target_lang, $rows, $statuses, $again, $translation_id)
            : self::save_dictionary_translations($target_lang, $rows, $statuses, $again, $translation_id);

        if (is_wp_error($written)) {
            return $written;
        }

        self::log('saved translations', array(
            'queue_id'     => isset($translation['id']) ? (int) $translation['id'] : 0,
            'element_type' => $element_type,
            'target_lang'  => $target_lang,
            'answered'     => count($rows),
            'written'      => (int) $written,
        ));

        return (int) $written;
    }

    /**
     * Save dictionary translations through TRP_Query::update_strings().
     *
     * Each row is read back first and written only if it still has one of
     * $statuses — status 0, see writable_statuses() — so a
     * string corrected in the TranslatePress editor while the job was out
     * stays exactly as the person left it. original, original_id and
     * block_type are taken from that fresh read, never from the job.
     *
     * A row whose original is carried by another row with a correction is
     * skipped too: remove_possible_duplicates() below deletes every other
     * row with the same original, and that must never be the corrected one.
     *
     * Translate Again ($again) is the one exception: it replaces corrections
     * on purpose, so neither guard applies and the duplicates go as well.
     *
     * Every row written is recorded as LATW's translation
     * (LATWAITT_String_Registry::record()).
     *
     * @param string $target_lang
     * @param array  $rows     row id => translated text.
     * @param int[]  $statuses Statuses a row may have to be written.
     * @param bool   $again    A Translate Again job (self::is_again_row()).
     * @param int    $translation_id Queue row being saved; 0 when none is.
     * @return int|WP_Error Rows written; 0 when every row had moved on.
     */
    public static function save_dictionary_translations($target_lang, array $rows, array $statuses = array(0), $again = false, $translation_id = 0) {
        $query = self::query();
        if (!$query) {
            return new WP_Error('trp_missing', 'TranslatePress is not active');
        }

        // Human-reviewed is never writable, whatever the caller passed —
        // unless this is Translate Again, which replaces it on purpose.
        if (!$again) {
            $statuses = array_values(array_diff(array_map('intval', $statuses), array((int) $query->get_constant_human_reviewed())));
        }

        $current = self::get_dictionary_rows($target_lang, array_keys($rows), $statuses);
        if (empty($current)) {
            return 0;
        }

        $protected = $again ? array() : self::originals_with_correction($target_lang, $current);
        $machine   = (int) $query->get_constant_machine_translated();
        $update    = array();

        foreach ($current as $row) {
            $id = (int) $row['id'];

            if (!isset($rows[$id]) || isset($protected[(string) $row['original']])) {
                continue;
            }

            $update[] = array(
                'id'          => $id,
                'original'    => (string) $row['original'],
                'translated'  => function_exists('trp_sanitize_string') ? trp_sanitize_string($rows[$id]) : wp_kses_post($rows[$id]),
                'status'      => $machine,
                'block_type'  => (int) $row['block_type'],
                'original_id' => (int) $row['original_id'],
            );
        }

        if (empty($update)) {
            return 0;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter, the same gate its renderer honours
        if (!apply_filters('trp_allow_string_saving', true, array(), $update)) {
            return new WP_Error('saving_blocked', 'TranslatePress refused to save these strings (trp_allow_string_saving)');
        }

        if (!$query->update_strings($update, $target_lang, array('id', 'original', 'translated', 'status', 'block_type', 'original_id'))) {
            return new WP_Error('save_failed', 'TranslatePress could not save the translations');
        }

        $query->remove_possible_duplicates($update, $target_lang, 'regular');

        LATWAITT_String_Registry::record(LATWAITT_String_Registry::KIND_REGULAR, $target_lang, wp_list_pluck($update, 'id'), $translation_id);

        return count($update);
    }

    /**
     * Save gettext translations through TRP_Gettext_Insert_Update.
     *
     * Same guard as the dictionary path; status 4 (translated by a language
     * file) is never writable either — again except for Translate Again.
     *
     * @param string $lang
     * @param array  $rows     row id => translated text.
     * @param int[]  $statuses
     * @param bool   $again    A Translate Again job: 2 and 4 are writable.
     * @param int    $translation_id Queue row being saved; 0 when none is.
     * @return int|WP_Error
     */
    public static function save_gettext_translations($lang, array $rows, array $statuses = array(0), $again = false, $translation_id = 0) {
        $query = self::query();
        if (!$query) {
            return new WP_Error('trp_missing', 'TranslatePress is not active');
        }

        $insert_update = $query->get_query_component('gettext_insert_update');
        if (!is_object($insert_update) || !method_exists($insert_update, 'update_gettext_strings')) {
            return new WP_Error('trp_gettext_missing', 'TranslatePress gettext storage is not available');
        }

        if (!$again) {
            $statuses = array_values(array_diff(
                array_map('intval', $statuses),
                array((int) $query->get_constant_human_reviewed(), (int) $query->get_constant_gettext_translated_in_language_file())
            ));
        }

        $current = self::get_gettext_rows($lang, array_keys($rows), $statuses, $again);
        if (empty($current)) {
            return 0;
        }

        $protected = $again ? array() : self::gettext_originals_with_correction($lang, $current);
        $machine   = (int) $query->get_constant_machine_translated();
        $update    = array();

        foreach ($current as $row) {
            $id  = (int) $row['id'];
            $key = (string) $row['original'] . "\0" . (string) $row['domain'] . "\0" . (int) $row['plural_form'];

            if (!isset($rows[$id]) || isset($protected[$key])) {
                continue;
            }

            $update[] = array(
                'id'          => $id,
                'original'    => (string) $row['original'],
                'translated'  => function_exists('trp_sanitize_string') ? trp_sanitize_string($rows[$id]) : wp_kses_post($rows[$id]),
                'domain'      => (string) $row['domain'],
                'status'      => $machine,
                'plural_form' => (int) $row['plural_form'],
            );
        }

        if (empty($update)) {
            return 0;
        }

        if (!$insert_update->update_gettext_strings($update, $lang, array('id', 'original', 'translated', 'domain', 'status', 'plural_form'))) {
            return new WP_Error('save_failed', 'TranslatePress could not save the gettext translations');
        }

        $query->remove_possible_duplicates($update, $lang, 'gettext');

        LATWAITT_String_Registry::record(LATWAITT_String_Registry::KIND_GETTEXT, $lang, wp_list_pluck($update, 'id'), $translation_id);

        return count($update);
    }

    /* ------------------------------------------------------------------
     * Corrections
     * ------------------------------------------------------------------ */

    /**
     * Replace the translation of individual strings on someone's explicit
     * instruction — the add-on's MCP correction tool, string by string.
     *
     * The third way a translation is written, beside a job (rule 1) and
     * Translate Again (rule 2), and the narrowest: it touches exactly the
     * strings named, in one language, with text the caller supplies — no
     * engine, no queue row, no locks. What it writes is HUMAN_REVIEWED (2),
     * because a person asked for this wording, and from then on every job
     * leaves it alone the way it leaves a correction made in TranslatePress's
     * editor.
     *
     * A string that already carries a hand correction is replaced only when
     * $replace_corrections says so; otherwise it is reported back with the
     * correction's text, so the caller can show it to the person first.
     *
     * Rows TranslatePress has not created yet for a page string are created
     * first (rule 7), so a string never shown in that language can still be
     * given a translation. A gettext string has a row only once a page using
     * it was rendered in that language; without one it is reported not_found.
     * A gettext string with plural forms is refused — one text cannot stand
     * for all of them.
     *
     * @param string $target_lang         WordPress locale.
     * @param array  $corrections         String id ('r123' / 'g45', see
     *                                    LATWAITT_String_Translator::parse_id())
     *                                    => new translation.
     * @param bool   $replace_corrections Whether a hand correction may be replaced.
     * @return array|WP_Error String id => array with 'result' — saved,
     *                        corrected_by_hand, not_found, plural_forms,
     *                        invalid_id or empty — plus 'previous' (saved) or
     *                        'current' (corrected_by_hand). In the order given.
     */
    public static function save_corrections($target_lang, array $corrections, $replace_corrections = false) {
        $query = self::query();
        if (!self::is_trp_active() || !$query) {
            return new WP_Error('trp_missing', __('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
        }

        $target_lang = (string) $target_lang;
        $results     = array();
        $by_type     = array(
            LATWAITT_String_Translator::TYPE_REGULAR => array(),
            LATWAITT_String_Translator::TYPE_GETTEXT => array(),
        );

        foreach ($corrections as $string_id => $text) {
            $string_id = (string) $string_id;
            $parsed    = LATWAITT_String_Translator::parse_id($string_id);

            if (!$parsed) {
                $results[$string_id] = array('result' => 'invalid_id');
                continue;
            }

            if (!is_scalar($text) || trim((string) $text) === '') {
                $results[$string_id] = array('result' => 'empty');
                continue;
            }

            $results[$string_id] = null;

            $by_type[$parsed[0]][(int) $parsed[1]] = array(
                'id'   => $string_id,
                'text' => (string) $text,
            );
        }

        if (!empty($by_type[LATWAITT_String_Translator::TYPE_REGULAR])) {
            $saved = self::save_dictionary_corrections($target_lang, $by_type[LATWAITT_String_Translator::TYPE_REGULAR], (bool) $replace_corrections);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $results = array_replace($results, $saved);
        }

        if (!empty($by_type[LATWAITT_String_Translator::TYPE_GETTEXT])) {
            $saved = self::save_gettext_corrections($target_lang, $by_type[LATWAITT_String_Translator::TYPE_GETTEXT], (bool) $replace_corrections);
            if (is_wp_error($saved)) {
                return $saved;
            }
            $results = array_replace($results, $saved);
        }

        $counts = array_count_values(array_map(function ($result) {
            return is_array($result) ? $result['result'] : 'not_found';
        }, $results));

        self::log('saved corrections', array(
            'target_lang' => $target_lang,
            'requested'   => count($corrections),
            'replace'     => (bool) $replace_corrections,
            'results'     => $counts,
        ));

        return $results;
    }

    /**
     * Page strings for save_corrections().
     *
     * One row is written per original — the best one there is, so a
     * translation is replaced rather than added beside — and the
     * remove_possible_duplicates() that follows deletes the rest, exactly
     * as after a job.
     *
     * @param string $target_lang
     * @param array  $items original id => array('id' => string id, 'text' => translation).
     * @param bool   $replace
     * @return array|WP_Error String id => result.
     */
    private static function save_dictionary_corrections($target_lang, array $items, $replace) {
        global $wpdb;

        $query = self::query();
        $table = self::dictionary_table($target_lang);
        $out   = array();

        foreach ($items as $item) {
            $out[$item['id']] = array('result' => 'not_found');
        }

        // The site's own language has no dictionary, and ensure_dictionary_rows()
        // would create one for it.
        if ($table === '' || !self::is_translation_language($target_lang)) {
            return $out;
        }

        LATWAITT_String_Translator::ensure_dictionary_rows(array_keys($items), $target_lang);

        if (!self::table_exists($table)) {
            return $out;
        }

        $ids          = array_map('intval', array_keys($items));
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT id, original, translated, status, block_type, original_id
                FROM %i
                WHERE original_id IN ({$placeholders})
                  AND block_type <> %d
                ORDER BY id ASC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table), $ids, array(self::block_type_deprecated()))), ARRAY_A);

        $human  = (int) $query->get_constant_human_reviewed();
        $update = array();

        foreach (self::best_row_per_original((array) $rows, $human) as $original_id => $best) {
            if (!isset($items[$original_id])) {
                continue;
            }

            $item   = $items[$original_id];
            $status = (int) $best['status'];

            if ($status === $human && !$replace) {
                $out[$item['id']] = array('result' => 'corrected_by_hand', 'current' => (string) $best['translated']);
                continue;
            }

            $update[] = array(
                'id'          => (int) $best['id'],
                'original'    => (string) $best['original'],
                'translated'  => function_exists('trp_sanitize_string') ? trp_sanitize_string($item['text']) : wp_kses_post($item['text']),
                'status'      => $human,
                'block_type'  => (int) $best['block_type'],
                'original_id' => (int) $best['original_id'],
            );

            $out[$item['id']] = array(
                'result'   => 'saved',
                'previous' => $status === self::status_not_translated() ? '' : (string) $best['translated'],
            );
        }

        if (empty($update)) {
            return $out;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- consuming TranslatePress's own filter, the same gate its renderer honours
        if (!apply_filters('trp_allow_string_saving', true, array(), $update)) {
            return new WP_Error('saving_blocked', 'TranslatePress refused to save these strings (trp_allow_string_saving)');
        }

        if (!$query->update_strings($update, $target_lang, array('id', 'original', 'translated', 'status', 'block_type', 'original_id'))) {
            return new WP_Error('save_failed', 'TranslatePress could not save the translations');
        }

        $query->remove_possible_duplicates($update, $target_lang, 'regular');

        return $out;
    }

    /**
     * Gettext strings for save_corrections().
     *
     * A language-file translation (4) is replaced freely: it is not a
     * person's choice. A hand correction (2) only with $replace.
     *
     * @param string $lang
     * @param array  $items original id => array('id' => string id, 'text' => translation).
     * @param bool   $replace
     * @return array|WP_Error String id => result.
     */
    private static function save_gettext_corrections($lang, array $items, $replace) {
        global $wpdb;

        $query = self::query();
        $table = self::gettext_table($lang);
        $out   = array();

        foreach ($items as $item) {
            $out[$item['id']] = array('result' => 'not_found');
        }

        $insert_update = $query->get_query_component('gettext_insert_update');
        if (!is_object($insert_update) || !method_exists($insert_update, 'update_gettext_strings')) {
            return new WP_Error('trp_gettext_missing', 'TranslatePress gettext storage is not available');
        }

        $originals = $query->get_table_name_for_gettext_original_strings();

        if ($table === '' || !self::table_exists($table) || !self::valid_table_name($originals)) {
            return $out;
        }

        $ids          = array_map('intval', array_keys($items));
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT t.id, t.original, t.translated, t.domain, t.status, t.original_id, t.plural_form,
                       o.original_plural
                FROM %i t
                LEFT JOIN %i o ON o.id = t.original_id
                WHERE t.original_id IN ({$placeholders})
                ORDER BY t.id ASC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table, $originals), $ids)), ARRAY_A);

        // A string with plural forms is refused, however many of its form
        // rows TranslatePress has created in this language so far: it adds
        // them one at a time, as each form is first printed, so a language
        // may hold only the plural row (plural_form 1) and no singular one.
        // The original's plural text is what says it has forms.
        $plural = array();
        foreach ((array) $rows as $row) {
            if (trim((string) $row['original_plural']) !== '' || (int) $row['plural_form'] > 0) {
                $plural[(int) $row['original_id']] = true;
            }
        }

        $human  = (int) $query->get_constant_human_reviewed();
        $update = array();

        foreach (self::best_row_per_original((array) $rows, $human) as $original_id => $best) {
            if (!isset($items[$original_id])) {
                continue;
            }

            $item   = $items[$original_id];
            $status = (int) $best['status'];

            if (isset($plural[$original_id])) {
                $out[$item['id']] = array('result' => 'plural_forms');
                continue;
            }

            if ($status === $human && !$replace) {
                $out[$item['id']] = array('result' => 'corrected_by_hand', 'current' => (string) $best['translated']);
                continue;
            }

            $update[] = array(
                'id'          => (int) $best['id'],
                'original'    => (string) $best['original'],
                'translated'  => function_exists('trp_sanitize_string') ? trp_sanitize_string($item['text']) : wp_kses_post($item['text']),
                'domain'      => (string) $best['domain'],
                'status'      => $human,
                'plural_form' => (int) $best['plural_form'],
            );

            $out[$item['id']] = array(
                'result'   => 'saved',
                'previous' => $status === self::status_not_translated() ? '' : (string) $best['translated'],
            );
        }

        if (empty($update)) {
            return $out;
        }

        if (!$insert_update->update_gettext_strings($update, $lang, array('id', 'original', 'translated', 'domain', 'status', 'plural_form'))) {
            return new WP_Error('save_failed', 'TranslatePress could not save the gettext translations');
        }

        $query->remove_possible_duplicates($update, $lang, 'gettext');

        return $out;
    }

    /**
     * The row a correction replaces, per original: a hand correction first,
     * then any other translation, then an untranslated row; the oldest row
     * among equals.
     *
     * @param array $rows  Rows with id, status, translated and original_id, ordered by id.
     * @param int   $human HUMAN_REVIEWED.
     * @return array<int,array> original id => row.
     */
    private static function best_row_per_original(array $rows, $human) {
        $rank = function ($row) use ($human) {
            $status = (int) $row['status'];
            if ($status === $human) {
                return 3;
            }

            return ($status !== self::status_not_translated() && (string) $row['translated'] !== '') ? 2 : 1;
        };

        $best = array();
        foreach ($rows as $row) {
            $original_id = (int) $row['original_id'];
            if (!isset($best[$original_id]) || $rank($row) > $rank($best[$original_id])) {
                $best[$original_id] = $row;
            }
        }

        return $best;
    }

    /**
     * Originals among $rows that another dictionary row already carries a
     * human correction for.
     *
     * @param string $target_lang
     * @param array  $rows
     * @return array<string,true> original text => true
     */
    private static function originals_with_correction($target_lang, array $rows) {
        global $wpdb;

        $query = self::query();
        $table = self::dictionary_table($target_lang);
        $ids   = array();

        foreach ($rows as $row) {
            $ids[] = (int) $row['original_id'];
        }

        $ids = array_values(array_unique(array_filter($ids)));

        if (!$query || empty($ids) || $table === '') {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT original FROM %i WHERE original_id IN ({$placeholders}) AND status = %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $found = $wpdb->get_col($wpdb->prepare($sql, array_merge(array($table), $ids, array((int) $query->get_constant_human_reviewed()))));

        return array_fill_keys(array_map('strval', (array) $found), true);
    }

    /**
     * Gettext counterpart of originals_with_correction(): the key is
     * original + domain + plural form, the way TranslatePress deduplicates.
     *
     * @param string $lang
     * @param array  $rows
     * @return array<string,true>
     */
    private static function gettext_originals_with_correction($lang, array $rows) {
        global $wpdb;

        $query = self::query();
        $table = self::gettext_table($lang);
        $ids   = array();

        foreach ($rows as $row) {
            $ids[] = (int) $row['original_id'];
        }

        $ids = array_values(array_unique(array_filter($ids)));

        if (!$query || empty($ids) || $table === '') {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT original, domain, plural_form FROM %i WHERE original_id IN ({$placeholders}) AND status = %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments, values bound through prepare()
        $found = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table), $ids, array((int) $query->get_constant_human_reviewed()))), ARRAY_A);

        $out = array();
        foreach ((array) $found as $row) {
            $out[(string) $row['original'] . "\0" . (string) $row['domain'] . "\0" . (int) $row['plural_form']] = true;
        }

        return $out;
    }

    /* ------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * Log through the plugin logger, falling back to error_log during bootstrap.
     *
     * @param string $message
     * @param array  $context
     * @param string $level
     */
    public static function log($message, $context = array(), $level = 'info') {
        $line = 'trp_service: ' . $message;

        if (function_exists('LATWAITT')) {
            $plugin = LATWAITT();
            if ($plugin && isset($plugin->logger) && is_object($plugin->logger)) {
                $plugin->logger->log($line, $level, $context);
                return;
            }
        }

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- last-resort fallback for the rare call before the plugin's own logger exists
        error_log('[LATWAITT][' . $level . '] ' . $line . ' ' . wp_json_encode($context));
    }
}
