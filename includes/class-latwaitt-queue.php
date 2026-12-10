<?php
/**
 * Translation queue.
 *
 * Jobs are inserted as `pending` by the dispatchers, then picked up by the cron
 * and submitted to the configured engine. Four job kinds share the pipeline:
 *
 *   trp_page_job    — the untranslated dictionary strings of one post.
 *   trp_term_job    — the dictionary strings of one taxonomy term.
 *   trp_string_job  — a batch of TranslatePress dictionary strings.
 *   trp_gettext_job — a batch of TranslatePress gettext strings.
 *
 * Every job's source map is keyed by the row id in TranslatePress's dictionary
 * or gettext table for the target language.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Queue {

    /**
     * Element types whose row carries a batch of strings rather than one post.
     * Dictionary and gettext batches share every code path except the save.
     */
    const STRING_JOB_TYPES = array('trp_string_job', 'trp_gettext_job');

    /**
     * Minutes after which a row still in 'preparing' is taken to belong to a
     * request that died. A synchronous engine translates the whole job inside
     * the cron request; a host that kills it at its time limit leaves the row
     * there, shown as in progress and blocking that page and language.
     */
    const STALLED_AFTER_MINUTES = 30;

    /**
     * @var LATWAITT_Logger
     */
    private $logger;

    public function __construct() {
        $this->logger = LATWAITT()->logger;
    }

    /**
     * Whether a row's element_type is a string batch (dictionary or gettext).
     *
     * @param string $element_type
     * @return bool
     */
    public static function is_string_job($element_type) {
        return in_array((string) $element_type, self::STRING_JOB_TYPES, true);
    }

    /**
     * Submit a page or string job to the engine.
     *
     * The stored source map is keyed by dictionary/gettext row id; the model
     * must answer with the very same keys.
     *
     * Right before sending, the payload is narrowed three times: to the rows
     * that are still untranslated (TranslatePress may have translated some
     * itself while the job waited), to the rows no other job has out at the
     * engine right now (self::drop_in_flight()), and to the rows whose
     * TranslatePress lock this process wins — a visitor's page load
     * translating the same strings with our engine holds them, and they are
     * not paid for twice.
     */
    private function submit_background_job($translation_id, $source_lang, $target_lang) {
        try {
            $translation = LATWAITT_Database::get_translation($translation_id);
            if (!$translation) {
                throw new Exception(esc_html('Translation row not found'));
            }

            if (empty($translation['source_strings_json'])) {
                throw new Exception(esc_html('Job has no source strings'));
            }

            // Reference strings for a delta-context job. Keyed ctx_{id}, so
            // they never collide with a row the job writes.
            $carried = LATWAITT_TRP_Service::get_row_carried_translations($translation);

            $payload = LATWAITT_TRP_Service::get_row_payload($translation);

            if (empty($payload)) {
                throw new Exception(esc_html('All source strings in the job are empty'));
            }

            $queued_count = count($payload);
            $payload      = LATWAITT_TRP_Service::filter_still_pending($translation, $payload);
            $payload      = $this->drop_in_flight($translation, $payload);

            list($lock_context, $lock_source) = LATWAITT_TRP_Service::lock_scope_for_row($translation);
            $claim      = LATWAITT_TRP_Service::claim_locks($payload, $target_lang, $lock_source, $lock_context);
            $payload    = $claim['strings'];
            $lock_owner = $claim['owner'];

            if (empty($payload)) {
                // Everything was translated in the meantime, or is being
                // translated right now by TranslatePress with our engine.
                // Nothing is left to pay for.
                $this->logger->info('job has nothing left to translate, closing without an engine call', array(
                    'translation_id' => $translation_id,
                    'queued'         => $queued_count,
                ));

                LATWAITT()->response_checker->complete_without_engine($translation_id);

                return;
            }

            $element_type   = isset($translation['element_type']) ? (string) $translation['element_type'] : 'trp_page_job';
            $is_page_job    = ($element_type === 'trp_page_job');
            $is_term_job    = ($element_type === 'trp_term_job');
            if ($is_page_job) {
                $scope = 'page_strings';
            } elseif ($is_term_job) {
                // Short label-only terms get the terse 'term' prompt; categories
                // with full descriptions or SEO copy get 'page_strings'.
                $has_prose = count($payload) > 3;
                if (!$has_prose) {
                    foreach ($payload as $text) {
                        if (strlen((string) $text) > 120) {
                            $has_prose = true;
                            break;
                        }
                    }
                }
                $scope = $has_prose ? 'page_strings' : 'term';
            } else {
                $scope = 'strings';
            }
            $source_context = array();

            if ($is_page_job) {
                $post_id = !empty($translation['source_post_id']) ? (int) $translation['source_post_id'] : (int) $translation['post_id'];
                $want_source_context = LATWAITT_TRP_Service::wants_page_source_context($post_id, $target_lang);
                $prepared = LATWAITT_TRP_Service::prepare_page_payload($post_id, $payload, $want_source_context);
                $payload        = $prepared['payload'];
                $source_context = $prepared['context'];
            }

            $context = LATWAITT_TRP_Service::row_wants_context($translation) ? $carried : array();

            try {
                $this->submit_payload($translation_id, $payload, $source_lang, $target_lang, array(
                    'fields'         => count($payload),
                    'dropped'        => $queued_count - count($payload),
                    'context'        => count($context),
                    'source_context' => count($source_context),
                ), $scope, $context, $source_context);
            } catch (Exception $e) {
                LATWAITT_TRP_Service::release_locks($lock_owner, false);
                throw $e;
            }

            // A synchronous engine has already written its answer by now, so
            // the locks become "just translated" markers. For a job still out
            // at the engine they simply expire: they exist to stop a
            // concurrent page load for the next few seconds, not to hold
            // strings for the hours a batch may take — the write-back's own
            // status check covers that.
            $row = LATWAITT_Database::get_translation($translation_id);
            if ($row && $row['status'] === 'completed') {
                LATWAITT_TRP_Service::release_locks($lock_owner, true);
            } elseif ($row && in_array($row['status'], array('failed', 'cancelled'), true)) {
                LATWAITT_TRP_Service::release_locks($lock_owner, false);
            }

        } catch (Exception $e) {
            $this->fail($translation_id, $e->getMessage());
        }
    }

    /**
     * The payload less the strings another job has out at the engine.
     *
     * TranslatePress keeps one translation per string and language for the
     * whole site, so products that share a paragraph share its row. In a
     * batch, every job queued for such a product carries that row, and the
     * TranslatePress locks claimed at submit time expire long before a
     * background job comes back — without this, the paragraph would be paid
     * for once per job. One job translating it is enough: its answer is
     * written onto the row every one of them shares.
     *
     * "Out at the engine" is a row with a response id that has not finished:
     * submitted and not yet completed, failed or cancelled. A job that fails
     * is retried (LATWAITT_Response_Checker::MAX_RETRIES); if it fails for
     * good, the strings it carried stay untranslated and the next job for
     * that page picks them up. Rows that are only queued count for nothing —
     * the first of them to be sent takes the string.
     *
     * Dictionary jobs (pages and String Translation batches) share a table
     * and are compared with each other; gettext jobs with gettext jobs.
     *
     * @param array $translation Queue row being sent.
     * @param array $payload     row id => text.
     * @return array
     */
    private function drop_in_flight(array $translation, array $payload) {
        global $wpdb;

        if (empty($payload)) {
            return $payload;
        }

        $element_type = isset($translation['element_type']) ? (string) $translation['element_type'] : 'trp_page_job';
        $types        = $element_type === 'trp_gettext_job' ? array('trp_gettext_job') : array('trp_page_job', 'trp_term_job', 'trp_string_job');
        $placeholders = implode(', ', array_fill(0, count($types), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
        $sql = "SELECT source_strings_json FROM %i
                WHERE id <> %d
                  AND target_lang = %s
                  AND element_type IN ({$placeholders})
                  AND response_id IS NOT NULL
                  AND status NOT IN ('completed', 'failed', 'cancelled')";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, values bound through prepare(), read right before sending
        $rows = $wpdb->get_col($wpdb->prepare($sql, array_merge(
            array(LATWAITT_Database::get_table_name(), (int) $translation['id'], (string) $translation['target_lang']),
            $types
        )));

        if (empty($rows)) {
            return $payload;
        }

        $busy = array();
        foreach ($rows as $json) {
            $decoded = json_decode((string) $json, true);
            if (!is_array($decoded)) {
                continue;
            }
            foreach (array_keys($decoded) as $row_id) {
                $busy[(string) $row_id] = true;
            }
        }

        $left = array_diff_key($payload, $busy);

        if (count($left) < count($payload)) {
            $this->logger->info('strings another job is translating right now were left out', array(
                'translation_id' => (int) $translation['id'],
                'left_out'       => count($payload) - count($left),
            ));
        }

        return $left;
    }

    /**
     * Shared submit + bookkeeping for every job kind.
     *
     * @param int      $translation_id
     * @param array    $payload
     * @param string   $source_lang
     * @param string   $target_lang
     * @param array    $log_context
     * @param string   $scope
     * @param array    $context        Reused strings shown to the model as reference.
     * @param string[] $source_context Original page paragraphs for split sentences.
     */
    private function submit_payload($translation_id, $payload, $source_lang, $target_lang, $log_context = array(), $scope = 'post', $context = array(), $source_context = array()) {
        $provider = LATWAITT_LLM_Factory::create();
        $provider->set_payload_scope($scope);
        $provider->set_payload_context($context);
        $provider->set_source_context($source_context);

        $mode = LATWAITT_LLM_Factory::get_dispatch_mode($provider);

        if ($mode === LATWAITT_LLM_Provider::MODE_SYNC) {
            $this->submit_payload_sync($translation_id, $payload, $source_lang, $target_lang, $provider, $log_context);

            return;
        }

        if ($mode === LATWAITT_LLM_Provider::MODE_BATCH) {
            // The row id is the custom_id: it is unique, it is already known,
            // and it is what the poller has in hand when the batch comes back.
            $response_data = $provider->submit_batch_translation(
                $payload,
                $source_lang,
                $target_lang,
                (string) $translation_id
            );
        } else {
            $response_data = $provider->submit_background_translation($payload, $source_lang, $target_lang);
        }

        if (is_wp_error($response_data)) {
            throw new Exception(esc_html($response_data->get_error_message()));
        }

        $submitted = array(
            'response_id'           => $response_data['id'],
            'response_status'       => $response_data['status'],
            'response_submitted_at' => current_time('mysql', true),
            'request_data'          => $response_data['_prompt'] ?? wp_json_encode($payload),
            'model'                 => $response_data['model'] ?? $provider->get_model(),
            'provider'              => $provider->get_provider_id(),
            'reasoning_effort'      => self::effort_for($provider),
        );

        // Cancelled while it was being submitted: the row stays cancelled, so
        // the poller never collects the answer and nothing is written. The
        // response id is kept for History.
        if (!LATWAITT_Database::update_translation_if_status($translation_id, array_merge(array('status' => $response_data['status']), $submitted), 'preparing')) {
            LATWAITT_Database::update_translation($translation_id, $submitted);

            $this->logger->info('Job cancelled while it was being submitted; its answer will not be collected', array(
                'translation_id' => $translation_id,
                'response_id'    => $response_data['id'],
            ));

            return;
        }

        $this->logger->info('Job submitted', array_merge(array(
            'translation_id' => $translation_id,
            'response_id'    => $response_data['id'],
            'provider'       => $provider->get_provider_id(),
            'target_lang'    => $target_lang,
        ), $log_context));
    }

    /**
     * The reasoning effort to record for a job: none for a machine-translation
     * engine, which ignores the setting, so History does not show one.
     *
     * @param LATWAITT_LLM_Provider $provider
     * @return string|null
     */
    private static function effort_for($provider) {
        if (LATWAITT_LLM_Factory::is_mt_provider($provider->get_provider_id())) {
            return null;
        }

        return get_option('latwaitt_reasoning_effort', 'low');
    }

    /**
     * Translate in this request and hand the answer straight to the checker.
     *
     * Engines without a non-blocking mode — the machine-translation ones, and
     * any language model that has no async tier — answer immediately. There is
     * nothing to poll, so the row goes to the same completion path the poller
     * uses rather than waiting for a cron tick that would find nothing.
     *
     * @param int                   $translation_id
     * @param array                 $payload
     * @param string                $source_lang
     * @param string                $target_lang
     * @param LATWAITT_LLM_Provider $provider
     * @param array                 $log_context
     * @throws Exception
     */
    private function submit_payload_sync($translation_id, $payload, $source_lang, $target_lang, $provider, $log_context = array()) {
        // Record what the engine is sent, as the Background and Batch paths
        // do with `_prompt`: a language model gets the whole prompt, a
        // machine-translation engine just the payload as JSON. Built from the
        // same scope and context translate_sync() sees below, so it is the
        // same text. Written before the call, so a failed job keeps it.
        $request = $provider->build_json_translation_prompt($payload, $source_lang, $target_lang);

        LATWAITT_Database::update_translation($translation_id, array(
            'response_submitted_at' => current_time('mysql', true),
            'request_data'          => $request,
            'model'                 => $provider->get_model(),
            'provider'              => $provider->get_provider_id(),
            'reasoning_effort'      => self::effort_for($provider),
        ));

        self::extend_time_limit();

        $result = $provider->translate_sync($payload, $source_lang, $target_lang);

        if (is_wp_error($result)) {
            throw new Exception(esc_html($result->get_error_message()));
        }

        $this->logger->info('Job translated synchronously', array_merge(array(
            'translation_id' => $translation_id,
            'provider'       => $provider->get_provider_id(),
            'target_lang'    => $target_lang,
        ), $log_context));

        // The engine call can take minutes, and the job can be cancelled from
        // the queue meanwhile. Taking the row from 'preparing' to 'saving' in
        // one statement decides it: a cancelled job keeps its status and its
        // answer is not written (the poller's claim does the same for Batch
        // and Background rows). The engine was paid either way, so the cost
        // is still recorded.
        if (!LATWAITT_Database::update_translation_if_status($translation_id, array('status' => 'saving'), 'preparing')) {
            LATWAITT()->response_checker->record_discarded_answer($translation_id, $result);

            return;
        }

        LATWAITT()->response_checker->complete_from_result($translation_id, $result);
    }

    /**
     * Give a synchronous job more than PHP's default 30 seconds.
     *
     * The whole job is translated inside this request and saved only at the
     * end, so being cut off loses all of it. Where the limit cannot be
     * changed, or a host kills the process regardless,
     * fail_stalled_items() frees the row later.
     */
    private static function extend_time_limit() {
        $current = (int) ini_get('max_execution_time');

        // 0 is "no limit" already; never replace it with a finite one.
        if ($current === 0 || $current >= 600 || !function_exists('set_time_limit') || !wp_is_ini_value_changeable('max_execution_time')) {
            return;
        }

        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long batch needs the headroom; guarded above, and a limit is never lowered
        set_time_limit(600);
    }

    /**
     * Mark a job as failed.
     */
    private function fail($translation_id, $message, $context = array()) {
        $data = array(
            'status'        => 'failed',
            'error_message' => $message,
        );

        // A job the user cancelled while it was being sent stays cancelled.
        if (!LATWAITT_Database::update_translation_if_status($translation_id, $data, 'preparing')) {
            $row = LATWAITT_Database::get_translation($translation_id);
            if ($row && $row['status'] === 'cancelled') {
                $this->logger->info('Cancelled job failed while it was being sent', array(
                    'translation_id' => $translation_id,
                    'error'          => $message,
                ));

                return;
            }

            LATWAITT_Database::update_translation($translation_id, $data);
        }

        $this->logger->error('Job submission failed', array_merge(array(
            'translation_id' => $translation_id,
            'error'          => $message,
        ), $context));
    }

    /**
     * Send pending jobs to OpenAI, respecting the concurrency ceiling.
     * Called by the cron each minute before statuses are polled.
     */
    public function dispatch_pending_translations() {
        $this->fail_stalled_items();

        $active_count    = $this->get_pending_response_count();
        $concurrency     = (int) apply_filters('latwaitt_queue_concurrency', 1);
        $concurrency     = max(1, $concurrency);
        $available_slots = $concurrency - $active_count;

        if ($available_slots <= 0) {
            $this->logger->debug('No available slots for dispatching pending translations', array(
                'active_count' => $active_count,
            ));
            return;
        }

        $pending = $this->get_pending_items($available_slots);

        if (empty($pending)) {
            $this->logger->debug('No pending translations to dispatch');
            return;
        }

        $this->logger->info('Dispatching pending translations', array(
            'count'           => count($pending),
            'available_slots' => $available_slots,
        ));

        foreach ($pending as $item) {
            // Claim atomically so parallel crons never submit the same job twice.
            if (!$this->claim_pending_item($item['id'])) {
                continue;
            }

            $element_type = isset($item['element_type']) ? $item['element_type'] : '';

            if ($element_type === 'trp_page_job' || $element_type === 'trp_term_job' || self::is_string_job($element_type)) {
                $this->submit_background_job(
                    $item['id'],
                    $item['source_lang'],
                    $item['target_lang']
                );
            } else {
                LATWAITT_Database::update_translation($item['id'], array(
                    'status'        => 'failed',
                    'error_message' => 'Unknown element_type "' . $element_type . '"',
                ));
            }
        }
    }

    /**
     * Fail rows left in 'preparing' by a request that never came back.
     *
     * Failed rather than sent again: a job that ran into the host's time
     * limit once would run into it on every retry. A failed row frees the
     * page and language, and the message says what to do.
     */
    private function fail_stalled_items() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, row recovery, nothing to cache
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET status = 'failed', error_message = %s, updated_at = %s WHERE status = 'preparing' AND updated_at < %s",
                LATWAITT_Database::get_table_name(),
                __('The translation was interrupted before it finished, most likely by the server\'s time limit for a request. Nothing was saved. Start it again; if it stops again, translate fewer strings at a time or use an engine with a background mode.', 'latw-ai-translation-for-translatepress'),
                current_time('mysql', true),
                gmdate('Y-m-d H:i:s', time() - self::STALLED_AFTER_MINUTES * MINUTE_IN_SECONDS)
            )
        );

        if ($wpdb->rows_affected > 0) {
            LATWAITT_Database::flush_cache();
            $this->logger->warning('Jobs left in preparing by an interrupted request were marked failed', array(
                'rows'          => (int) $wpdb->rows_affected,
                'after_minutes' => self::STALLED_AFTER_MINUTES,
            ));
        }
    }

    /**
     * Pending rows that have not been submitted yet.
     */
    private function get_pending_items($limit) {
        global $wpdb;
        $table_name = LATWAITT_Database::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE status = %s AND response_id IS NULL ORDER BY created_at ASC LIMIT %d',
                $table_name,
                'pending',
                $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Move a row from 'pending' to 'preparing'. Returns true when this process
     * won the race and owns the item.
     */
    private function claim_pending_item($id) {
        global $wpdb;
        $table_name = LATWAITT_Database::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, row claimed atomically, nothing to cache
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET status = 'preparing', updated_at = %s WHERE id = %d AND status = 'pending'",
                $table_name,
                current_time('mysql', true),
                $id
            )
        );

        $claimed = $wpdb->rows_affected > 0;
        if ($claimed) {
            LATWAITT_Database::flush_cache();
        }

        return $claimed;
    }

    /**
     * How many responses are currently in flight at OpenAI.
     */
    private function get_pending_response_count() {
        global $wpdb;
        $table_name = LATWAITT_Database::get_table_name();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s) AND response_id IS NOT NULL',
                $table_name,
                'queued',
                'in_progress'
            )
        );

        return (int) $count;
    }

    /**
     * Counters for the dashboard.
     */
    public function get_queue_status() {
        $last_changed = LATWAITT_Database::get_last_changed();
        $cache_key    = 'queue_status:' . $last_changed;
        $cached       = wp_cache_get($cache_key, LATWAITT_Database::CACHE_GROUP);
        if (false !== $cached) {
            return $cached;
        }

        global $wpdb;
        $table_name = LATWAITT_Database::get_table_name();

        $stats = array(
            'pending'     => 0,
            'in_progress' => 0,
            'completed'   => 0,
            'failed'      => 0,
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $stats['pending'] = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s)',
                $table_name,
                'requested',
                'pending',
                'preparing'
            )
        );

        // Rows LATW Cloud is translating count as in progress too: they have
        // no response id, the work runs on LATW's side.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $stats['in_progress'] = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE (status IN (%s, %s) AND response_id IS NOT NULL) OR status = %s',
                $table_name,
                'queued',
                'in_progress',
                'cloud'
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $stats['completed'] = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status = %s AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
                $table_name,
                'completed'
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $stats['failed'] = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status = %s AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)',
                $table_name,
                'failed'
            )
        );

        wp_cache_set($cache_key, $stats, LATWAITT_Database::CACHE_GROUP, HOUR_IN_SECONDS);

        return $stats;
    }

    /**
     * In-flight jobs for a specific set of objects, keyed for a per-language
     * status lookup while rendering a list.
     *
     * The admin table reads this instead of scanning the paginated queue view:
     * a job for the post being rendered may sit on any page of that view, so
     * paging it would drop the "queued"/"translating" markers at random.
     *
     * @param string $element_type The row's actual `element_type` value —
     *                              'trp_page_job' for posts.
     * @param int[]  $object_ids
     * @return array<int,array<string,string>> object id => [ lang => status ]
     */
    public function get_active_jobs_for($element_type, array $object_ids) {
        $object_ids = array_values(array_unique(array_filter(array_map('intval', $object_ids))));
        if (empty($object_ids)) {
            return array();
        }

        global $wpdb;

        $table_name   = LATWAITT_Database::get_table_name();
        $placeholders = implode(', ', array_fill(0, count($object_ids), '%d'));

        $params = array_merge(
            array($table_name, (string) $element_type),
            $object_ids,
            array('requested', 'pending', 'preparing', 'queued', 'in_progress', 'cloud')
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders generated, values bound below
        $sql = "SELECT source_post_id, target_lang, status
                FROM %i
                WHERE element_type = %s
                  AND source_post_id IN ({$placeholders})
                  AND status IN (%s, %s, %s, %s, %s, %s)";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        $out = array();
        foreach ((array) $rows as $row) {
            $out[(int) $row['source_post_id']][(string) $row['target_lang']] = (string) $row['status'];
        }

        return $out;
    }

    /**
     * In-flight queue rows, decorated for the admin table.
     *
     * @param int $page
     * @param int $per_page
     * @return array{items:array,total:int,total_pages:int,current_page:int,per_page:int}
     */
    public function get_queue_items($page = 1, $per_page = 20) {
        $page     = max(1, (int) $page);
        $per_page = max(1, (int) $per_page);

        $last_changed = LATWAITT_Database::get_last_changed();
        $cache_key    = "queue_items:{$page}:{$per_page}:{$last_changed}";
        $cached       = wp_cache_get($cache_key, LATWAITT_Database::CACHE_GROUP);
        if (false !== $cached) {
            return $cached;
        }

        global $wpdb;
        $table_name = LATWAITT_Database::get_table_name();
        $offset     = ($page - 1) * $per_page;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $total = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s, %s, %s)',
                $table_name,
                'requested',
                'pending',
                'preparing',
                'queued',
                'in_progress',
                'cloud'
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $translations = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE status IN (%s, %s, %s, %s, %s, %s)
                 ORDER BY CASE status
                     WHEN 'in_progress' THEN 1
                     WHEN 'cloud'       THEN 1
                     WHEN 'queued'      THEN 2
                     WHEN 'preparing'   THEN 3
                     WHEN 'pending'     THEN 4
                     WHEN 'requested'   THEN 5
                     ELSE 6 END ASC,
                 created_at ASC
                 LIMIT %d OFFSET %d",
                $table_name,
                'requested',
                'pending',
                'preparing',
                'queued',
                'in_progress',
                'cloud',
                $per_page,
                $offset
            ),
            ARRAY_A
        );

        $items = array();

        foreach ((array) $translations as $translation) {
            $element_type   = isset($translation['element_type']) ? $translation['element_type'] : '';
            $source_post_id = (int) $translation['source_post_id'];

            $base = array(
                'translation_id'  => (int) $translation['id'],
                'target_lang'     => $translation['target_lang'],
                'status'          => $translation['status'],
                'response_id'     => $translation['response_id'],
                'response_status' => $translation['response_status'],
                'scheduled'       => strtotime($translation['created_at']),
                'element_type'    => $element_type,
            );

            if (self::is_string_job($element_type)) {
                $count = 0;
                if (!empty($translation['source_strings_json'])) {
                    $decoded = json_decode($translation['source_strings_json'], true);
                    $count   = is_array($decoded) ? count($decoded) : 0;
                }

                $items[] = array_merge($base, array(
                    'post_id'    => 0,
                    'post_title' => sprintf(
                        /* translators: %d: number of strings */
                        _n('%d string', '%d strings', $count, 'latw-ai-translation-for-translatepress'),
                        $count
                    ),
                    'post_type'  => 'string_batch',
                ));
                continue;
            }

            if ($element_type === 'trp_term_job') {
                $raw_meta   = isset($translation['fields_translated']) ? $translation['fields_translated'] : null;
                $meta       = is_array($raw_meta) ? $raw_meta : (!empty($raw_meta) ? json_decode((string) $raw_meta, true) : array());
                $tax_slug   = is_array($meta) && !empty($meta['taxonomy']) ? (string) $meta['taxonomy'] : '';
                $term_obj   = ($source_post_id > 0 && $tax_slug !== '') ? get_term($source_post_id, $tax_slug) : null;
                $term_title = ($term_obj instanceof WP_Term)
                    ? $term_obj->name
                    : (is_array($meta) && !empty($meta['term_name']) ? (string) $meta['term_name'] : '#' . $source_post_id);
                $tax_obj    = $tax_slug !== '' ? get_taxonomy($tax_slug) : null;
                $tax_label  = ($tax_obj && !empty($tax_obj->labels->singular_name)) ? (string) $tax_obj->labels->singular_name : ($tax_slug !== '' ? $tax_slug : 'term');

                $items[] = array_merge($base, array(
                    'post_id'    => $source_post_id,
                    'post_title' => $term_title,
                    'post_type'  => $tax_label,
                ));
                continue;
            }

            $post = get_post($source_post_id);
            if ($post) {
                $items[] = array_merge($base, array(
                    'post_id'    => $source_post_id,
                    'post_title' => $post->post_title,
                    'post_type'  => $post->post_type,
                ));
            }
        }

        $result = array(
            'items'        => $items,
            'total'        => $total,
            'total_pages'  => (int) ceil($total / $per_page),
            'current_page' => $page,
            'per_page'     => $per_page,
        );

        wp_cache_set($cache_key, $result, LATWAITT_Database::CACHE_GROUP, HOUR_IN_SECONDS);

        return $result;
    }
}
