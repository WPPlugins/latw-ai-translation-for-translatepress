<?php
/**
 * Database handler for LATWAITT
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Database
{

    const CACHE_GROUP = 'latwaitt';

    /**
     * Version of the table's declared shape. Bump it with every change to
     * create_tables(), ensure_schema(), ensure_column_widths() or
     * ensure_indexes(), so the change reaches sites already on this plugin
     * version too.
     */
    const SCHEMA_VERSION = 2;

    /**
     * SCHEMA_VERSION|LATWAITT_VERSION of the last schema pass that completed.
     * Autoloaded: the steady state costs no query.
     */
    const SCHEMA_OPTION = 'latwaitt_db_schema';

    /**
     * Reset the cache last-changed timestamp, invalidating all cached reads.
     * Call this after every write to the translations table.
     */
    public static function flush_cache() {
        wp_cache_set( 'last_changed', microtime(), self::CACHE_GROUP );
    }

    /**
     * Return the current last-changed timestamp for building cache keys.
     */
    public static function get_last_changed() {
        $last_changed = wp_cache_get( 'last_changed', self::CACHE_GROUP );
        if ( false === $last_changed ) {
            $last_changed = microtime();
            wp_cache_set( 'last_changed', $last_changed, self::CACHE_GROUP );
        }
        return $last_changed;
    }

    /**
     * Get translations table name
     *
     * @return string
     */
    public static function get_table_name()
    {
        global $wpdb;
        return $wpdb->prefix . 'latwaitt_translations';
    }

    /**
     * Create plugin tables
     */
    public static function create_tables()
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();
        $table_name = self::get_table_name();

        // Translations table - table name is safe as it uses $wpdb->prefix.
        // No IF NOT EXISTS: dbDelta reads the table name with |CREATE TABLE
        // ([^ ]*)|, so IF NOT EXISTS makes it think the table is called "IF"
        // and it silently stops adding columns to an existing install.
        // dbDelta creates the table when it is missing anyway.
        // One row per job. post_id and source_post_id are both the page for a
        // trp_page_job (TranslatePress translates in place, so there is no
        // separate target post) and 0 for trp_string_job / trp_gettext_job.
        // source_strings_json and translated_strings_json are keyed by the row
        // id in TranslatePress's dictionary or gettext table for target_lang.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            source_lang varchar(10) NOT NULL,
            target_lang varchar(10) NOT NULL,
            source_post_id bigint(20) unsigned DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            translation_type varchar(50) DEFAULT 'on-demand',
            element_type varchar(20) NOT NULL DEFAULT 'trp_page_job',
            fields_translated text DEFAULT NULL,
            input_tokens_used int(11) DEFAULT 0,
            output_tokens_used int(11) DEFAULT 0,
            actual_cost decimal(10,6) DEFAULT 0.000000,
            error_message text DEFAULT NULL,
            retry_count int(11) DEFAULT 0,
            response_id varchar(100) DEFAULT NULL,
            response_status varchar(50) DEFAULT NULL,
            response_submitted_at datetime DEFAULT NULL,
            response_completed_at datetime DEFAULT NULL,
            request_data longtext DEFAULT NULL,
            response_data longtext DEFAULT NULL,
            model varchar(100) DEFAULT NULL,
            provider varchar(32) DEFAULT NULL,
            reasoning_effort varchar(20) DEFAULT NULL,
            source_strings_json longtext DEFAULT NULL,
            context_strings_json longtext DEFAULT NULL,
            translated_strings_json longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY post_id (post_id),
            KEY source_post_id (source_post_id),
            KEY status (status),
            KEY target_lang (target_lang),
            KEY created_at (created_at),
            KEY response_id (response_id),
            KEY response_status (response_status),
            KEY element_type (element_type)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        // Which TranslatePress translations this plugin wrote — what Translate
        // Again's "keep LATW translations" reads (LATWAITT_String_Registry).
        dbDelta(LATWAITT_String_Registry::create_table_sql($charset_collate));

        // Save database version
        update_option('latwaitt_db_version', LATWAITT_VERSION);
    }

    /**
     * How much automatic translation this site has done today.
     *
     * Counts rows whose translation_type marks them as automatic, so a manual
     * run on the Pages screen never eats into an automatic daily cap —
     * the cap exists to bound what happens without anyone watching.
     *
     * @return array{count:int,cost:float}
     */
    public static function get_auto_usage_today()
    {
        global $wpdb;

        $table = self::get_table_name();
        $since = gmdate('Y-m-d 00:00:00');

        $last_changed = self::get_last_changed();
        $cache_key    = "auto_usage:{$since}:{$last_changed}";
        $usage        = wp_cache_get($cache_key, self::CACHE_GROUP);

        if (false === $usage) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT COUNT(*) AS runs, COALESCE(SUM(actual_cost), 0) AS spend
                       FROM %i
                      WHERE (translation_type = %s OR translation_type LIKE %s)
                        AND created_at >= %s',
                    $table,
                    'auto',
                    // 'auto-delta' and 'auto-delta-context' are automatic too.
                    $wpdb->esc_like('auto-') . '%',
                    $since
                ),
                ARRAY_A
            );

            $usage = array(
                'count' => (int) (isset($row['runs']) ? $row['runs'] : 0),
                'cost'  => (float) (isset($row['spend']) ? $row['spend'] : 0),
            );

            wp_cache_set($cache_key, $usage, self::CACHE_GROUP, MINUTE_IN_SECONDS);
        }

        return $usage;
    }

    /**
     * Drop plugin tables (used on uninstall)
     */
    public static function drop_tables()
    {
        global $wpdb;

        $table_name = self::get_table_name();

        // Table name is safe as it uses $wpdb->prefix; run once on uninstall, nothing to cache.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query(
            $wpdb->prepare('DROP TABLE IF EXISTS %i', $table_name)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

        delete_option('latwaitt_db_version');
        delete_option(self::SCHEMA_OPTION);
    }

    /**
     * Log translation
     */
    public static function log_translation($data)
    {
        global $wpdb;

        $table_name = self::get_table_name();

        $defaults = array(
            'post_id' => 0,
            'source_lang' => '',
            'target_lang' => '',
            'source_post_id' => null,
            'status' => 'pending',
            'translation_type' => 'on-demand',
            'element_type' => 'trp_page_job',
            'fields_translated' => '',
            'input_tokens_used' => 0,
            'output_tokens_used' => 0,
            'actual_cost' => 0,
            'error_message' => null,
            'retry_count' => 0,
            'model' => null,
            'provider' => null,
            'reasoning_effort' => null,
            'created_at' => current_time('mysql', true),
            'updated_at' => current_time('mysql', true),
            'completed_at' => null,
        );

        $data = wp_parse_args($data, $defaults);

        // Serialize fields_translated if array
        if (is_array($data['fields_translated'])) {
            $data['fields_translated'] = wp_json_encode($data['fields_translated']);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->insert($table_name, $data);

        if ( $result ) {
            self::flush_cache();
        }

        return [
            'success' => $result,
            'id' => $wpdb->insert_id,
            'error' => $wpdb->last_error,
            'query' => $wpdb->last_query,
        ];
    }

    /**
     * Many rows at once, one statement per 500 (LATW Cloud's /prepare can
     * name thousands of items). Every row has the same columns.
     *
     * @param array $rows
     * @return int Rows inserted.
     */
    public static function insert_rows(array $rows)
    {
        global $wpdb;

        $inserted = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $columns = array_keys($chunk[0]);
            $tuple   = '(' . implode(', ', array_fill(0, count($columns), '%s')) . ')';
            $params  = array(self::get_table_name());
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $params[] = $row[$column];
                }
            }
            // Column names come from the caller's code, never from input.
            $sql = 'INSERT INTO %i (`' . implode('`, `', $columns) . '`) VALUES ' . implode(', ', array_fill(0, count($chunk), $tuple));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared here
            $inserted += (int) $wpdb->query($wpdb->prepare($sql, $params));
        }
        if ($inserted > 0) {
            self::flush_cache();
        }

        return $inserted;
    }

    /**
     * Delete one row (a LATW Cloud placeholder that is replaced or no longer needed).
     *
     * @param int $id
     */
    public static function delete_translation($id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(self::get_table_name(), array('id' => (int) $id), array('%d'));
        self::flush_cache();
    }

    /**
     * Update translation log
     */
    public static function update_translation($id, $data)
    {
        global $wpdb;

        $table_name = self::get_table_name();

        $data['updated_at'] = current_time('mysql', true);

        // Serialize fields_translated if array
        if (isset($data['fields_translated']) && is_array($data['fields_translated'])) {
            $data['fields_translated'] = wp_json_encode($data['fields_translated']);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, self::flush_cache() below handles the cache
        $result = $wpdb->update(
            $table_name,
            $data,
            array('id' => $id),
            null,
            array('%d')
        );
        self::flush_cache();
        return $result;
    }

    /**
     * Get translation by ID
     */
    public static function get_translation($id)
    {
        global $wpdb;

        $table_name = self::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $translation = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d',
                $table_name,
                $id
            ),
            ARRAY_A
        );

        if ($translation && !empty($translation['fields_translated'])) {
            $translation['fields_translated'] = json_decode($translation['fields_translated'], true);
        }

        return $translation;
    }

    /**
     * Get monthly costs
     */
    public static function get_monthly_costs($year = null, $month = null)
    {
        global $wpdb;

        if (!$year) {
            $year = gmdate('Y');
        }
        if (!$month) {
            $month = gmdate('m');
        }

        $last_changed = self::get_last_changed();
        $cache_key    = "monthly_costs:{$year}:{$month}:{$last_changed}";
        $cached       = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( false !== $cached ) {
            return $cached;
        }

        $table_name = self::get_table_name();

        $start_date = "{$year}-{$month}-01 00:00:00";
        $end_date = gmdate('Y-m-t 23:59:59', strtotime($start_date));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $result = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT SUM(actual_cost) FROM %i WHERE status = %s AND created_at BETWEEN %s AND %s',
                $table_name,
                'completed',
                $start_date,
                $end_date
            )
        );

        $costs = floatval($result);
        wp_cache_set( $cache_key, $costs, self::CACHE_GROUP, HOUR_IN_SECONDS );
        return $costs;
    }

    /**
     * Get paginated translation history
     */
    public static function get_history($page = 1, $per_page = 20) {
        $last_changed = self::get_last_changed();
        $cache_key    = "history:{$page}:{$per_page}:{$last_changed}";
        $cached       = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( false !== $cached ) {
            return $cached;
        }

        global $wpdb;
        $table_name = self::get_table_name();
        $offset = ($page - 1) * $per_page;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table_name));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, post_id, source_post_id, source_lang, target_lang, status, translation_type,
                        element_type, provider, model, reasoning_effort,
                        input_tokens_used, output_tokens_used, actual_cost,
                        error_message, retry_count, created_at, completed_at,
                        request_data, response_data, fields_translated, source_strings_json
                 FROM %i
                 ORDER BY id DESC
                 LIMIT %d OFFSET %d',
                $table_name, $per_page, $offset
            ),
            ARRAY_A
        );

        $result = array(
            'rows'         => $rows ?: array(),
            'total'        => $total,
            'total_pages'  => (int) ceil($total / $per_page),
            'current_page' => $page,
            'per_page'     => $per_page,
        );

        wp_cache_set( $cache_key, $result, self::CACHE_GROUP, HOUR_IN_SECONDS );
        return $result;
    }

    /**
     * Get translation stats
     */
    public static function get_stats($days = 30)
    {
        $last_changed = self::get_last_changed();
        $cache_key    = "stats:{$days}:{$last_changed}";
        $cached       = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( false !== $cached ) {
            return $cached;
        }

        global $wpdb;

        $table_name = self::get_table_name();
        $date_from = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));

        $stats = array(
            'total' => 0,
            'completed' => 0,
            'failed' => 0,
            'queued' => 0,
            'in-progress' => 0,
            'total_cost' => 0,
            'total_tokens' => 0,
            'total_characters' => 0,
        );

        // The machine-translation engines keep their billed characters in
        // input_tokens_used. Counted apart, so characters are never added to
        // a language model's tokens.
        $mt_providers = LATWAITT_LLM_Factory::get_mt_providers();
        if (empty($mt_providers)) {
            $mt_providers = array('');
        }
        $mt_in = implode(', ', array_fill(0, count($mt_providers), '%s'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $mt_in is a list of %s placeholders filled by prepare()
        $results = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fixed fragments and %i/%d/%s placeholders only, every value bound through prepare()
            $wpdb->prepare(
                "SELECT status, COUNT(*) as count, SUM(actual_cost) as cost,
                        SUM(CASE WHEN provider IN ($mt_in) THEN 0 ELSE input_tokens_used + output_tokens_used END) as tokens,
                        SUM(CASE WHEN provider IN ($mt_in) THEN input_tokens_used ELSE 0 END) as characters
                   FROM %i WHERE created_at >= %s GROUP BY status",
                array_merge($mt_providers, $mt_providers, array($table_name, $date_from))
            ),
            ARRAY_A
        );
        // phpcs:enable

        foreach ($results as $row) {
            $stats['total'] += $row['count'];
            $stats[$row['status']] = $row['count'];
            $stats['total_cost'] += floatval($row['cost']);
            $stats['total_tokens'] += intval($row['tokens']);
            $stats['total_characters'] += intval($row['characters']);
        }

        wp_cache_set( $cache_key, $stats, self::CACHE_GROUP, HOUR_IN_SECONDS );
        return $stats;
    }

    /**
     * Whether the translations table is actually there.
     *
     * Uses information_schema rather than `SHOW TABLES LIKE`: in LIKE the
     * underscores of the table prefix are single-character wildcards, so
     * `wp_latwaitt_translations` would also match `wpXlatwaittXtranslations`.
     *
     * @return bool
     */
    public static function table_exists()
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                self::get_table_name()
            )
        );

        return !empty($found);
    }

    /**
     * Bring the schema up to date.
     *
     * Deliberately not driven by version_compare. `latwaitt_db_version` is
     * stamped with the *plugin* version, so a version-gated branch never fires
     * on a site already running that version — which is exactly how a column
     * added during development reaches nobody's database. A branch that dies
     * halfway (a long ALTER timing out on a big table) would also leave the
     * option stamped and the remaining branches skipped forever.
     *
     * Instead the target shape is declared once and reconciled against what is
     * actually there. That is correct for a table created by any past version
     * and for a fresh install alike, and a partial run simply completes on the
     * next request.
     *
     * @return bool True when the table exists and every ALTER succeeded.
     */
    public static function ensure_schema()
    {
        global $wpdb;
        $table_name = self::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is our own table, not user input; DESCRIBE cannot take a %i placeholder
        $described = $wpdb->get_results("DESCRIBE {$table_name}", ARRAY_A);

        if (empty($described)) {
            // No table yet: create_tables() owns that path.
            return false;
        }

        $complete = true;

        $columns = array();
        $types   = array();
        foreach ($described as $latwaitt_described_column) {
            $columns[] = $latwaitt_described_column['Field'];
            $types[$latwaitt_described_column['Field']] = strtolower($latwaitt_described_column['Type']);
        }

        // column => [definition, column it should follow]. Order matters only
        // for readability of the resulting table, never for correctness.
        $target = array(
            'source_post_id'          => array('bigint(20) unsigned DEFAULT NULL', 'target_lang'),
            'translation_type'        => array("varchar(50) DEFAULT 'on-demand'", 'status'),
            'element_type'            => array("varchar(20) NOT NULL DEFAULT 'trp_page_job'", 'translation_type'),
            'request_data'            => array('longtext DEFAULT NULL', 'response_completed_at'),
            'response_data'           => array('longtext DEFAULT NULL', 'request_data'),
            'model'                   => array('varchar(100) DEFAULT NULL', 'response_data'),
            'provider'                => array('varchar(32) DEFAULT NULL', 'model'),
            'reasoning_effort'        => array('varchar(20) DEFAULT NULL', 'provider'),
            'source_strings_json'     => array('longtext DEFAULT NULL', 'reasoning_effort'),
            'context_strings_json'    => array('longtext DEFAULT NULL', 'source_strings_json'),
            'translated_strings_json' => array('longtext DEFAULT NULL', 'context_strings_json'),
        );

        foreach ($target as $column => $spec) {
            if (in_array($column, $columns, true)) {
                continue;
            }

            list($definition, $after) = $spec;
            $position = in_array($after, $columns, true) ? " AFTER `{$after}`" : '';

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is our own table; $column/$definition/$position come from the hardcoded $target map above, never user input
            if ($wpdb->query("ALTER TABLE {$table_name} ADD COLUMN `{$column}` {$definition}{$position}") === false) {
                $complete = false;
            }

            // Keep the local view in step so the next AFTER target resolves.
            $columns[] = $column;
            $types[$column] = '';
        }

        $widths  = self::ensure_column_widths($table_name, $types);
        $indexes = self::ensure_indexes($table_name);

        return $complete && $widths && $indexes;
    }

    /**
     * Widen any column that outgrew the width an older version gave it.
     *
     * Only ever widens, and only when the column is genuinely narrower than
     * the target, so the ALTER runs once per site and never truncates stored
     * data. Separate from the column pass, which can only add what is missing.
     *
     * @param string $table_name
     * @param array  $types      column => column type as MySQL reports it.
     * @return bool False when an ALTER failed.
     */
    private static function ensure_column_widths($table_name, $types)
    {
        global $wpdb;

        $complete = true;

        // column => [target width, full definition]. `model` holds whatever
        // the engine was asked for, and a model id typed by hand — an
        // OpenAI-compatible endpoint serving
        // `cognitivecomputations/dolphin3.0-r1-mistral-24b:free` — outgrows
        // the 50 characters the vendor-picked ids never came close to.
        $target = array(
            'model' => array(100, 'varchar(100) DEFAULT NULL'),
        );

        foreach ($target as $column => $spec) {
            if (!isset($types[$column])) {
                continue;
            }

            list($width, $definition) = $spec;

            if (!preg_match('/^varchar\((\d+)\)/', $types[$column], $matches)) {
                continue;
            }

            if ((int) $matches[1] >= $width) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is our own table; $column/$definition come from the hardcoded $target map above, never user input
            if ($wpdb->query("ALTER TABLE {$table_name} MODIFY COLUMN `{$column}` {$definition}") === false) {
                $complete = false;
            }
        }

        return $complete;
    }

    /**
     * Add any missing secondary index.
     *
     * Separate from the column pass because a table can carry every column and
     * still be missing an index: a column added by an earlier ALTER arrives
     * without the key the CREATE TABLE declares next to it.
     *
     * @param string $table_name
     * @return bool False when an ALTER failed.
     */
    private static function ensure_indexes($table_name)
    {
        global $wpdb;

        $complete = true;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is our own table, not user input; SHOW INDEX cannot take a %i placeholder
        $existing = $wpdb->get_col("SHOW INDEX FROM {$table_name}", 2);
        $existing = is_array($existing) ? $existing : array();

        $wanted = array(
            'post_id',
            'source_post_id',
            'status',
            'target_lang',
            'created_at',
            'response_id',
            'response_status',
            'element_type',
        );

        foreach ($wanted as $index) {
            if (in_array($index, $existing, true)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is our own table; $index comes from the hardcoded $wanted list above, never user input
            if ($wpdb->query("ALTER TABLE {$table_name} ADD KEY `{$index}` (`{$index}`)") === false) {
                $complete = false;
            }
        }

        return $complete;
    }

    /**
     * Upgrade the database schema if needed.
     *
     * Runs on init, on every request, so the pass itself — information_schema,
     * DESCRIBE and SHOW INDEX — only happens when the schema version or the
     * plugin version changed since the last pass that completed. A plugin
     * *update* never fires the activation hook, and this is what reaches it.
     * A pass that fails part-way is not stamped and runs again on the next
     * request.
     */
    public static function maybe_upgrade()
    {
        $stamp = self::SCHEMA_VERSION . '|' . LATWAITT_VERSION;

        if (get_option(self::SCHEMA_OPTION) === $stamp) {
            return;
        }

        if (!self::table_exists() || !LATWAITT_String_Registry::table_exists()) {
            self::create_tables();
        }

        if (!self::ensure_schema()) {
            return;
        }

        if (get_option('latwaitt_db_version') !== LATWAITT_VERSION) {
            update_option('latwaitt_db_version', LATWAITT_VERSION);
        }

        update_option(self::SCHEMA_OPTION, $stamp, true);
    }

    /**
     * Get translations by response status (for response checker)
     */
    public static function get_translations_by_response_status($statuses, $limit = 50)
    {
        global $wpdb;

        $table_name = self::get_table_name();

        if (!is_array($statuses)) {
            $statuses = array($statuses);
        }

        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        // Release any records stuck in 'checking' for more than 15 minutes (crashed cron recovery).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, row recovery, nothing to cache
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET status = 'queued' WHERE status = 'checking' AND updated_at < %s",
                $table_name,
                gmdate('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS)
            )
        );
        if ( $wpdb->rows_affected > 0 ) {
            self::flush_cache();
        }

        // $placeholders is a comma-separated run of literal %s built by
        // array_fill() above — never user input — and every value is bound
        // through prepare(). The sniffs cannot see that, and an ignore on the
        // call line does not reach the line the SQL sits on, so the block is
        // disabled explicitly.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
        $translations = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE status IN ({$placeholders}) AND response_id IS NOT NULL ORDER BY response_submitted_at ASC LIMIT %d",
                array_merge(array($table_name), $statuses, array($limit))
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        return $translations;
    }

    /**
     * Update a translation only while it still has the given status, in one
     * statement, so a change made in between (the user cancelling it) is
     * never overwritten.
     *
     * The queue moves a job it is working on out of 'preparing'; the user can
     * cancel it in the meantime from the Active Translation Queue. Every write
     * that ends that work goes through here, and loses to the cancel.
     *
     * @param int    $id
     * @param array  $data     Columns to write; must include 'status' when the
     *                         status is to change (updated_at is set here).
     * @param string $expected The status the row must still have.
     * @return bool True when the row had that status and was updated.
     */
    public static function update_translation_if_status($id, array $data, $expected)
    {
        global $wpdb;

        $data['updated_at'] = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, conditional update, self::flush_cache() below handles the cache
        $result = $wpdb->update(
            self::get_table_name(),
            $data,
            array('id' => (int) $id, 'status' => (string) $expected),
            null,
            array('%d', '%s')
        );
        self::flush_cache();

        return is_int($result) && $result > 0;
    }

    /**
     * Atomically claim a translation for processing by changing its status to 'checking'.
     * Returns true only if the row was actually updated (i.e. this process won the race).
     */
    public static function claim_translation_for_checking($id) {
        global $wpdb;

        $table_name = self::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, row claimed atomically, nothing to cache
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET status = 'checking', updated_at = %s WHERE id = %d AND status IN ('queued', 'in_progress')",
                $table_name,
                current_time('mysql', true),
                $id
            )
        );

        $claimed = $wpdb->rows_affected > 0;
        if ( $claimed ) {
            self::flush_cache();
        }
        return $claimed;
    }
}
