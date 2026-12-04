<?php
/**
 * Which TranslatePress translations this plugin wrote.
 *
 * TranslatePress stores a machine translation as status 1 and nothing more:
 * a translation from its own Google or DeepL engine and one written by a LATW
 * job look the same. Translate Again's "keep LATW translations" mode
 * (LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW) needs to tell them apart, so
 * every write of ours is recorded here: one row per string and language, with
 * a hash of the exact text written, the job that wrote it and when.
 *
 * A row is only a claim. A string counts as translated by LATW while its
 * TranslatePress row is still machine translated (status 1) and its text still
 * hashes to what was recorded. Once anything else has written to it — another
 * engine, a hand correction, TranslatePress's own editor — the hash no longer
 * matches and the claim lapses on its own; nothing here has to be told.
 *
 * Keyed by the row id in TranslatePress's dictionary or gettext table for the
 * language: the id every job, every payload and every save already carries.
 * TranslatePress never reuses one, and the row a save writes is the row
 * remove_possible_duplicates() keeps.
 *
 * Translations written before this table existed are recorded from the queue's
 * history (backfill_step()), newest job first, a few at a time on the minute
 * cron. Until that has finished the keep-LATW mode is refused (is_ready()),
 * because a missing record would let it replace a LATW translation.
 *
 * Read-only towards TranslatePress: nothing here writes to its tables.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_String_Registry {

    /** A string of a page or a String Translation batch (dictionary table). */
    const KIND_REGULAR = 'regular';

    /** A theme or plugin string (gettext table). */
    const KIND_GETTEXT = 'gettext';

    /**
     * How far the history backfill has got: '' before it starts, the lowest
     * queue row id processed so far while it runs, 'done' afterwards.
     */
    const BACKFILL_OPTION = 'latwaitt_registry_backfill';

    /** Completed jobs read from the history per cron run. */
    const BACKFILL_JOBS_PER_RUN = 100;

    /** Rows per INSERT and per IN () list. */
    const CHUNK = 500;

    /**
     * Per-request answer of self::table_exists(): a site upgraded but not yet
     * through LATWAITT_Database::maybe_upgrade() has no table to write to.
     *
     * @var bool|null
     */
    private static $table_exists = null;

    /**
     * @return string
     */
    public static function get_table_name() {
        global $wpdb;

        return $wpdb->prefix . 'latwaitt_strings';
    }

    /**
     * The CREATE TABLE statement, for LATWAITT_Database::create_tables().
     *
     * No IF NOT EXISTS, for the reason given there: dbDelta() reads the table
     * name with |CREATE TABLE ([^ ]*)|.
     *
     * @param string $charset_collate
     * @return string
     */
    public static function create_table_sql($charset_collate) {
        $table_name = self::get_table_name();

        return "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(10) NOT NULL,
            target_lang varchar(20) NOT NULL,
            row_id bigint(20) unsigned NOT NULL,
            translated_hash char(32) NOT NULL,
            translation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            translated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY string_lang (kind,target_lang,row_id)
        ) {$charset_collate};";
    }

    /**
     * @return bool
     */
    public static function table_exists() {
        global $wpdb;

        if (self::$table_exists === true) {
            return true;
        }

        $table_name = self::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check, cached for the request once true
        self::$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))) === $table_name;

        return self::$table_exists;
    }

    /**
     * The registry kind of a queue row.
     *
     * @param array|string $translation Queue row, or its element_type.
     * @return string
     */
    public static function kind_for($translation) {
        $element_type = is_array($translation)
            ? (isset($translation['element_type']) ? (string) $translation['element_type'] : '')
            : (string) $translation;

        return $element_type === 'trp_gettext_job' ? self::KIND_GETTEXT : self::KIND_REGULAR;
    }

    /**
     * Whether every earlier translation has been read from the history, so
     * that the registry can be trusted to say what LATW wrote.
     *
     * The keep-LATW mode is offered and accepted only then. The screens
     * disable it, and LATWAITT_Ajax_Handler refuses it — both, because a
     * request does not have to come from the rendered screen.
     *
     * @return bool
     */
    public static function is_ready() {
        return get_option(self::BACKFILL_OPTION, '') === 'done';
    }

    /**
     * Record the rows a save has just written.
     *
     * The text is read back from TranslatePress rather than taken from the
     * save, so the hash is of exactly what is stored. A row that is not
     * machine translated by the time it is read is not recorded.
     *
     * @param string $kind           self::KIND_REGULAR or self::KIND_GETTEXT.
     * @param string $lang           Target language.
     * @param int[]  $row_ids        Rows the save wrote.
     * @param int    $translation_id Queue row that wrote them; 0 when none did.
     */
    public static function record($kind, $lang, array $row_ids, $translation_id = 0) {
        $row_ids = self::clean_ids($row_ids);

        if (empty($row_ids) || !self::table_exists()) {
            return;
        }

        $now     = current_time('mysql', true);
        $current = self::current_texts($kind, $lang, $row_ids);
        $values  = array();

        foreach ($current as $row_id => $text) {
            $values[] = array($kind, (string) $lang, (int) $row_id, md5($text), (int) $translation_id, $now);
        }

        self::insert($values, true);
    }

    /**
     * Of these rows, the ones whose current translation is LATW's.
     *
     * @param string $kind
     * @param string $lang
     * @param int[]  $row_ids
     * @param int    $except_translation_id Leave out what this queue row
     *                                      wrote itself; 0 to keep everything.
     * @return array<int,true> row id => true.
     */
    public static function latw_rows($kind, $lang, array $row_ids, $except_translation_id = 0) {
        global $wpdb;

        $row_ids = self::clean_ids($row_ids);

        if (empty($row_ids) || !self::table_exists()) {
            return array();
        }

        $recorded = array();
        foreach (array_chunk($row_ids, self::CHUNK) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '%d'));

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
            $sql = "SELECT row_id, translated_hash, translation_id FROM %i
                    WHERE kind = %s AND target_lang = %s AND row_id IN ({$in})";

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, values bound through prepare(), read right before a decision
            $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array(self::get_table_name(), (string) $kind, (string) $lang), $chunk)), ARRAY_A);

            foreach ((array) $rows as $row) {
                if ($except_translation_id > 0 && (int) $row['translation_id'] === (int) $except_translation_id) {
                    continue;
                }
                $recorded[(int) $row['row_id']] = (string) $row['translated_hash'];
            }
        }

        if (empty($recorded)) {
            return array();
        }

        $out = array();
        foreach (self::current_texts($kind, $lang, array_keys($recorded)) as $row_id => $text) {
            if (hash_equals($recorded[$row_id], md5($text))) {
                $out[(int) $row_id] = true;
            }
        }

        return $out;
    }

    /**
     * A map keyed by row id, less the rows LATW translated.
     *
     * @param string $kind
     * @param string $lang
     * @param array  $map                   row id => anything.
     * @param int    $except_translation_id As latw_rows().
     * @return array
     */
    public static function without_latw_rows($kind, $lang, array $map, $except_translation_id = 0) {
        if (empty($map)) {
            return $map;
        }

        $latw = self::latw_rows($kind, $lang, array_keys($map), $except_translation_id);

        return empty($latw) ? $map : array_diff_key($map, $latw);
    }

    /**
     * Record one more slice of the queue's history.
     *
     * Runs on the minute cron until it reports done. Newest job first, and an
     * existing record is never overwritten here (INSERT IGNORE), so of two
     * jobs that wrote the same string the later one is what is recorded — and
     * a save made while the backfill runs, recorded by record(), wins over
     * both.
     *
     * A job's answer is recorded only for rows that still hold exactly that
     * answer and are still machine translated: anything that has replaced it
     * since is not LATW's translation any more.
     */
    public static function backfill_step() {
        global $wpdb;

        $state = get_option(self::BACKFILL_OPTION, '');

        if ($state === 'done' || !LATWAITT_TRP_Service::is_trp_active() || !self::table_exists()) {
            return;
        }

        $cursor = is_numeric($state) ? (int) $state : 0;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, read once per slice
        $jobs = $cursor > 0
            ? $wpdb->get_results($wpdb->prepare(
                "SELECT id, element_type, target_lang, translated_strings_json, completed_at, updated_at FROM %i
                 WHERE id < %d AND status = 'completed' AND translated_strings_json IS NOT NULL
                 ORDER BY id DESC LIMIT %d",
                LATWAITT_Database::get_table_name(),
                $cursor,
                self::BACKFILL_JOBS_PER_RUN
            ), ARRAY_A)
            : $wpdb->get_results($wpdb->prepare(
                "SELECT id, element_type, target_lang, translated_strings_json, completed_at, updated_at FROM %i
                 WHERE status = 'completed' AND translated_strings_json IS NOT NULL
                 ORDER BY id DESC LIMIT %d",
                LATWAITT_Database::get_table_name(),
                self::BACKFILL_JOBS_PER_RUN
            ), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (empty($jobs)) {
            update_option(self::BACKFILL_OPTION, 'done', false);
            return;
        }

        $recorded = 0;
        foreach ($jobs as $job) {
            $recorded += self::backfill_job($job);
        }

        $last = end($jobs);
        update_option(self::BACKFILL_OPTION, (string) (int) $last['id'], false);

        if (count($jobs) < self::BACKFILL_JOBS_PER_RUN) {
            update_option(self::BACKFILL_OPTION, 'done', false);
        }

        LATWAITT()->logger->info('LATW translation registry: history slice recorded', array(
            'jobs'     => count($jobs),
            'strings'  => $recorded,
            'down_to'  => (int) $last['id'],
        ));
    }

    /**
     * Record what one completed job wrote, where it still stands.
     *
     * @param array $job Queue row (id, element_type, target_lang, translated_strings_json, completed_at, updated_at).
     * @return int Strings recorded.
     */
    private static function backfill_job(array $job) {
        $element_type = (string) $job['element_type'];

        if (!in_array($element_type, array('trp_page_job', 'trp_term_job', 'trp_string_job', 'trp_gettext_job'), true)) {
            return 0;
        }

        $answer = json_decode((string) $job['translated_strings_json'], true);
        if (!is_array($answer) || empty($answer)) {
            return 0;
        }

        $kind = self::kind_for($element_type);
        $lang = (string) $job['target_lang'];
        $when = !empty($job['completed_at']) ? (string) $job['completed_at'] : (string) $job['updated_at'];

        $written = array();
        foreach ($answer as $key => $value) {
            if (is_numeric($key) && is_scalar($value) && trim((string) $value) !== '') {
                $written[(int) $key] = self::as_saved((string) $value);
            }
        }

        if (empty($written)) {
            return 0;
        }

        $values = array();
        foreach (self::current_texts($kind, $lang, array_keys($written)) as $row_id => $text) {
            if ($text === $written[$row_id] || trim($text) === trim($written[$row_id])) {
                $values[] = array($kind, $lang, (int) $row_id, md5($text), (int) $job['id'], $when);
            }
        }

        self::insert($values, false);

        return count($values);
    }

    /**
     * Text as LATWAITT_TRP_Service's saves store it.
     *
     * @param string $text
     * @return string
     */
    private static function as_saved($text) {
        return function_exists('trp_sanitize_string') ? trp_sanitize_string($text) : wp_kses_post($text);
    }

    /**
     * The current text of the rows that are machine translated right now.
     *
     * @param string $kind
     * @param string $lang
     * @param int[]  $row_ids
     * @return array<int,string> row id => translated text.
     */
    private static function current_texts($kind, $lang, array $row_ids) {
        $query = LATWAITT_TRP_Service::query();

        if (!$query || empty($row_ids)) {
            return array();
        }

        $machine = array((int) $query->get_constant_machine_translated());
        $out     = array();

        foreach (array_chunk($row_ids, self::CHUNK) as $chunk) {
            $rows = $kind === self::KIND_GETTEXT
                ? LATWAITT_TRP_Service::get_gettext_rows($lang, $chunk, $machine)
                : LATWAITT_TRP_Service::get_dictionary_rows($lang, $chunk, $machine);

            foreach ((array) $rows as $row) {
                $out[(int) $row['id']] = (string) $row['translated'];
            }
        }

        return $out;
    }

    /**
     * Write registry rows.
     *
     * @param array $values  Each [kind, target_lang, row_id, translated_hash, translation_id, translated_at].
     * @param bool  $replace Overwrite an existing record (a save) or keep it (the backfill).
     */
    private static function insert(array $values, $replace) {
        global $wpdb;

        foreach (array_chunk($values, self::CHUNK) as $chunk) {
            $params = array(self::get_table_name());
            foreach ($chunk as $value) {
                $params = array_merge($params, $value);
            }

            $tuples = implode(', ', array_fill(0, count($chunk), '(%s, %s, %d, %s, %d, %s)'));
            $sql    = ($replace ? 'INSERT' : 'INSERT IGNORE') . ' INTO %i (kind, target_lang, row_id, translated_hash, translation_id, translated_at) VALUES ' . $tuples;

            if ($replace) {
                $sql .= ' ON DUPLICATE KEY UPDATE translated_hash = VALUES(translated_hash), translation_id = VALUES(translation_id), translated_at = VALUES(translated_at)';
            }

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, fixed fragments, values bound through prepare()
            $wpdb->query($wpdb->prepare($sql, $params));
        }
    }

    /**
     * @param array $ids
     * @return int[]
     */
    private static function clean_ids(array $ids) {
        return array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
    }

    /**
     * Drop the table (uninstall).
     */
    public static function drop_table() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::get_table_name()));

        self::$table_exists = null;
        delete_option(self::BACKFILL_OPTION);
    }
}
