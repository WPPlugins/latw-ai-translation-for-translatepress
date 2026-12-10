<?php
/**
 * Requests waiting to be prepared.
 *
 * Starting a translation from a screen (Pages, Taxonomy Translation, Translate
 * Again, the add-on's Translate window) used to prepare every page in the
 * browser's request: open the page if TranslatePress had not seen it, collect
 * its strings, write the queue row. A long selection ran into the PHP time
 * limit, or stopped when the tab was closed.
 *
 * Now the request only records what was asked for — one row per item and
 * language with status `requested` and no strings — and returns. The
 * every-minute cron (LATWAITT_Response_Checker::run_check()) turns each of
 * these rows into the real job by calling the very same dispatcher the request
 * used to call, so modes, Translate Again widths, LATW Cloud, the glossary and
 * `latwaitt_pre_dispatch` behave exactly as before.
 *
 * A `requested` row carries:
 *   - element_type      trp_page_job or trp_term_job
 *   - source_post_id    the post or term id (post_id holds the same)
 *   - target_lang       the language to translate into
 *   - translation_type  'on-demand', or 'on-demand-again' / '-again-machine' /
 *                       '-again-keep-latw': the mode, in the same suffix
 *                       convention a finished row uses
 *   - fields_translated JSON; a term job adds `taxonomy` and `term_name`, as
 *                       the real term job does, and both kinds carry
 *                       `requested_by`, the user who pressed the button
 *   - retry_count       how many times a worker has taken it (0 = untouched)
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Request_Queue {

    /** Queue status of a request that has not been prepared yet. */
    const STATUS = 'requested';

    /**
     * WP-Cron event that starts a run at once after something was requested,
     * so nobody waits for the next minute. Its callback is the response
     * checker's run, which prepares the requests first.
     */
    const KICK_HOOK = 'latwaitt_prepare_requested';

    /** Transient held by the one worker that is preparing requests. */
    const LOCK_KEY = 'latwaitt_request_worker_lock';

    /**
     * Seconds one run may keep taking new requests. Checked before each item,
     * so a run lasts at most this plus one item.
     */
    const TIME_BUDGET = 25;

    /**
     * Minutes after which a request a worker took but never finished is taken
     * to belong to a process that died.
     */
    const STALE_AFTER_MINUTES = 10;

    /**
     * Seconds a run started by an open LATW screen may take (see
     * run_if_overdue()). Short: it holds the screen's status request.
     */
    const FALLBACK_BUDGET = 10;

    /**
     * Seconds after which a request nobody has taken counts as overdue: the
     * kick and the every-minute cron would have taken it by then.
     */
    const OVERDUE_AFTER = 90;

    /** How many times a request is taken before it is failed instead. */
    const MAX_ATTEMPTS = 3;

    /** Lock lifetime: the budget, one slow item (a 30 s loopback) and a margin. */
    const LOCK_TTL = 3 * MINUTE_IN_SECONDS;

    /**
     * Element types a request can be for.
     */
    const ELEMENT_TYPES = array('trp_page_job', 'trp_term_job');

    /* ------------------------------------------------------------------
     * Staging (the AJAX request)
     * ------------------------------------------------------------------ */

    /**
     * Record requested pairs as placeholder rows.
     *
     * A pair that already has a request or a job in flight for that item and
     * language is not added again.
     *
     * @param string   $element_type 'trp_page_job' or 'trp_term_job'.
     * @param int[]    $ids          Post ids or term ids.
     * @param string[] $languages    Target language codes (already validated).
     * @param string   $again_mode   '' or a LATWAITT_TRP_Service::MODE_AGAIN* mode.
     * @param string   $taxonomy     For a term job.
     * @return array{staged:int,already:int,rows:int[]}
     */
    public static function stage($element_type, array $ids, array $languages, $again_mode = '', $taxonomy = '') {
        $result = array('staged' => 0, 'already' => 0, 'rows' => array());

        if (!in_array($element_type, self::ELEMENT_TYPES, true)) {
            return $result;
        }

        $ids        = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $languages  = array_values(array_unique(array_map('strval', $languages)));
        $again_mode = LATWAITT_TRP_Service::valid_again_mode($again_mode);

        if (empty($ids) || empty($languages)) {
            return $result;
        }

        $active = LATWAITT()->queue->get_active_jobs_for($element_type, $ids);
        $now    = current_time('mysql', true);
        $source = LATWAITT_TRP_Service::get_default_language();
        $type   = $again_mode === '' ? 'on-demand' : 'on-demand-' . $again_mode;
        $user   = get_current_user_id();

        $term_names = array();
        if ($element_type === 'trp_term_job') {
            foreach ($ids as $id) {
                $term = get_term($id, $taxonomy);
                // A term the dispatcher would not find is left out here as well.
                if ($term instanceof WP_Term) {
                    $term_names[$id] = $term->name;
                }
            }
        }

        $rows = array();
        foreach ($ids as $id) {
            if ($element_type === 'trp_term_job' && !isset($term_names[$id])) {
                continue;
            }

            foreach ($languages as $lang) {
                if (!empty($active[$id][$lang])) {
                    $result['already']++;
                    continue;
                }

                $meta = array('requested_by' => $user);
                if ($element_type === 'trp_term_job') {
                    $meta['taxonomy']  = (string) $taxonomy;
                    $meta['term_name'] = $term_names[$id];
                }

                // Every row has the same columns (insert_rows()); the rest keep their defaults.
                $rows[] = array(
                    'post_id'           => $id,
                    'source_lang'       => $source,
                    'target_lang'       => $lang,
                    'source_post_id'    => $id,
                    'status'            => self::STATUS,
                    'translation_type'  => $type,
                    'element_type'      => $element_type,
                    'fields_translated' => wp_json_encode($meta),
                    'retry_count'       => 0,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                );
            }
        }

        if (empty($rows)) {
            return $result;
        }

        $result['staged'] = LATWAITT_Database::insert_rows($rows);

        if ($result['staged'] > 0) {
            LATWAITT_TRP_Service::log('requested translations recorded', array(
                'element_type' => $element_type,
                'rows'         => $result['staged'],
                'already'      => $result['already'],
                'again'        => $again_mode,
            ));
            self::kick();
        }

        return $result;
    }

    /**
     * Start a run now rather than at the next minute.
     *
     * A single WP-Cron event, due at once, plus a non-blocking request to
     * wp-cron.php: the browser's request is not held up, and the event runs
     * in a request of its own with the usual cron time limit. On a site that
     * disables WP-Cron nothing is spawned (spawn_cron() does nothing there);
     * the server's own cron then runs the event, at the latest with the
     * every-minute one.
     *
     * With LATW Cloud as the engine the every-minute event may be
     * unscheduled; waking it makes the next request schedule it again.
     */
    public static function kick() {
        LATWAITT_Response_Checker::wake();
        LATWAITT()->response_checker->sync_schedule();

        if (!wp_next_scheduled(self::KICK_HOOK)) {
            wp_schedule_single_event(time(), self::KICK_HOOK);
        }

        spawn_cron();
    }

    /**
     * Cancel a request that no worker has taken.
     *
     * One atomic UPDATE, so a worker that takes the row in the same moment
     * and this cancel cannot both win: whoever changes the row first decides.
     * A request a worker has already taken (and that is not stale) is being
     * prepared and cannot be cancelled any more — it becomes a real job a
     * moment later, which can be cancelled as usual.
     *
     * @param int $id Queue row.
     * @return bool Whether the row was cancelled.
     */
    public static function cancel($id) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, atomic claim
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET status = 'cancelled', error_message = %s, updated_at = %s
                 WHERE id = %d AND status = %s AND (retry_count = 0 OR updated_at < %s)",
                LATWAITT_Database::get_table_name(),
                'Cancelled by user',
                current_time('mysql', true),
                (int) $id,
                self::STATUS,
                self::stale_cutoff()
            )
        );

        $cancelled = $wpdb->rows_affected > 0;
        if ($cancelled) {
            LATWAITT_Database::flush_cache();
        }

        return $cancelled;
    }

    /* ------------------------------------------------------------------
     * Worker (the cron)
     * ------------------------------------------------------------------ */

    /**
     * Prepare requests until the time budget is spent.
     *
     * Called by LATWAITT_Response_Checker::run_check() right before it sends
     * the pending jobs, so what is prepared here goes out in the same run.
     * That is also what makes the manual "process queue now" button and
     * `wp latwaitt run` prepare requests, with no hook priority to reason about.
     *
     * @param int $budget Seconds the run may keep taking new requests.
     * @return int Requests that became a job or were dropped (not counting failures).
     */
    public static function run($budget = self::TIME_BUDGET) {
        if (!self::has_open()) {
            return 0;
        }

        // TranslatePress missing: nothing can be prepared. The requests stay.
        if (!LATWAITT_TRP_Service::is_trp_active()) {
            return 0;
        }

        if (get_transient(self::LOCK_KEY)) {
            LATWAITT_TRP_Service::log('request worker already running, skipping', array(), 'debug');
            return 0;
        }
        set_transient(self::LOCK_KEY, 1, self::LOCK_TTL);

        $deadline = microtime(true) + max(1, (int) $budget);
        $handled  = 0;

        // Cron has no user. Jobs started from a screen were started by someone
        // (their id travels in the row), and filters on latwaitt_pre_dispatch
        // or a locale-aware message may care who.
        $original_user = get_current_user_id();

        try {
            while (microtime(true) < $deadline) {
                $row = self::next_row();
                if (!$row) {
                    break;
                }

                if (self::resolve_interrupted($row)) {
                    continue;
                }

                if (!self::claim($row)) {
                    continue;
                }

                self::prepare($row);
                $handled++;
            }

            // LATW Cloud: what was prepared goes to it as one job. Also done
            // at shutdown, but a run that is cut off should not rely on that.
            if (LATWAITT_Cloud::is_engine()) {
                LATWAITT_Cloud_Outbox::flush();
            }
        } finally {
            if ($original_user !== get_current_user_id()) {
                wp_set_current_user($original_user);
            }
            delete_transient(self::LOCK_KEY);
        }

        // More to do than the budget allowed: carry on in a run of its own,
        // without waiting for the next minute.
        if (self::has_open() && !wp_next_scheduled(self::KICK_HOOK)) {
            wp_schedule_single_event(time() + 5, self::KICK_HOOK);
        }

        return $handled;
    }

    /**
     * Fallback for a site whose WP-Cron does not run: called by the status
     * request an open LATW screen sends every 15 seconds. When a request has
     * waited longer than the kick and the every-minute cron would take, it is
     * prepared here in a short run, so the queue still moves while a screen
     * is open. On a site where the cron works this finds nothing overdue and
     * costs one indexed read.
     *
     * Only the preparing: sending and collecting stay with the cron or the
     * "Process queue now" button, as before. With LATW Cloud as the engine,
     * preparing is all the site has to do.
     *
     * @return int Requests handled, as run().
     */
    public static function run_if_overdue() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be live, indexed status read
        $overdue = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE status = %s AND retry_count = 0 AND created_at < %s LIMIT 1',
                LATWAITT_Database::get_table_name(),
                self::STATUS,
                gmdate('Y-m-d H:i:s', time() - self::OVERDUE_AFTER)
            )
        );

        if (!$overdue) {
            return 0;
        }

        LATWAITT_TRP_Service::log('requests overdue, WP-Cron may not be running: preparing from an open screen', array(), 'warning');

        return self::run(self::FALLBACK_BUDGET);
    }

    /**
     * Whether any request is waiting.
     *
     * @return bool
     */
    public static function has_open() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be live, indexed status read
        return (bool) $wpdb->get_var(
            $wpdb->prepare('SELECT 1 FROM %i WHERE status = %s LIMIT 1', LATWAITT_Database::get_table_name(), self::STATUS)
        );
    }

    /**
     * Where a request counts as left behind by a process that died.
     *
     * @return string MySQL UTC datetime.
     */
    private static function stale_cutoff() {
        return gmdate('Y-m-d H:i:s', time() - self::STALE_AFTER_MINUTES * MINUTE_IN_SECONDS);
    }

    /**
     * The oldest request nobody is working on: untouched, or taken so long
     * ago that whoever took it is gone.
     *
     * @return array|null
     */
    private static function next_row() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be live
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE status = %s AND (retry_count = 0 OR updated_at < %s) ORDER BY created_at ASC, id ASC LIMIT 1',
                LATWAITT_Database::get_table_name(),
                self::STATUS,
                self::stale_cutoff()
            ),
            ARRAY_A
        );

        return $row ?: null;
    }

    /**
     * A request that was taken before and not finished: its worker died
     * (PHP time limit, killed process). Dispatching is not idempotent — a
     * died worker may have got as far as writing the job — so look first.
     *
     * - The job exists: the request is done; drop it. Nothing is dispatched
     *   twice.
     * - It does not, and the request has been taken MAX_ATTEMPTS times: a page
     *   that kills PHP three times would do it for ever; fail it with a
     *   message.
     * - Otherwise the request is simply taken again.
     *
     * @param array $row
     * @return bool True when the row was dealt with here.
     */
    private static function resolve_interrupted(array $row) {
        $attempts = (int) $row['retry_count'];
        if ($attempts === 0) {
            return false;
        }

        global $wpdb;

        // A job of this item and language written after the request was taken.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be live
        $job = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE element_type = %s AND source_post_id = %d AND target_lang = %s AND status <> %s AND id > %d AND created_at >= %s LIMIT 1',
                LATWAITT_Database::get_table_name(),
                $row['element_type'],
                (int) $row['source_post_id'],
                $row['target_lang'],
                self::STATUS,
                (int) $row['id'],
                $row['updated_at']
            )
        );

        if ($job) {
            self::finish($row);
            LATWAITT_TRP_Service::log('interrupted request had already become a job, dropped', array(
                'request_id' => (int) $row['id'],
                'job_id'     => (int) $job,
            ), 'warning');

            return true;
        }

        if ($attempts >= self::MAX_ATTEMPTS) {
            self::fail($row, __('Preparing this translation was interrupted several times, most likely by the server\'s time limit for a request. Open the page once on your site in a translated language and start it again.', 'latw-ai-translation-for-translatepress'));
            LATWAITT_TRP_Service::log('request failed after repeated interruptions', array(
                'request_id' => (int) $row['id'],
                'attempts'   => $attempts,
            ), 'error');

            return true;
        }

        return false;
    }

    /**
     * Take a request: one compare-and-swap UPDATE on the attempt counter and
     * the timestamp read a moment ago. Of two processes reaching for the same
     * row, one changes it and the other finds nothing to change.
     *
     * @param array $row
     * @return bool Whether this process owns the request now.
     */
    private static function claim(array $row) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, row claimed atomically
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET retry_count = retry_count + 1, updated_at = %s WHERE id = %d AND status = %s AND retry_count = %d AND updated_at = %s',
                LATWAITT_Database::get_table_name(),
                current_time('mysql', true),
                (int) $row['id'],
                self::STATUS,
                (int) $row['retry_count'],
                $row['updated_at']
            )
        );

        $claimed = $wpdb->rows_affected > 0;
        if ($claimed) {
            LATWAITT_Database::flush_cache();
        }

        return $claimed;
    }

    /**
     * Turn a taken request into the job.
     *
     * @param array $row
     */
    private static function prepare(array $row) {
        $meta = json_decode((string) $row['fields_translated'], true);
        $meta = is_array($meta) ? $meta : array();

        $user_id = isset($meta['requested_by']) ? (int) $meta['requested_by'] : 0;
        if ($user_id > 0 && get_userdata($user_id)) {
            wp_set_current_user($user_id);
            // Messages kept on the row, in the language of the person who asked.
            switch_to_user_locale($user_id);
        } else {
            wp_set_current_user(0);
        }

        // The mode, from the same suffix a finished row carries.
        $force_full = LATWAITT_TRP_Service::is_again_row($row)
            || LATWAITT_TRP_Service::is_again_machine_row($row)
            || LATWAITT_TRP_Service::is_again_keep_latw_row($row);
        $keep_corrections = LATWAITT_TRP_Service::is_again_machine_row($row) || LATWAITT_TRP_Service::is_again_keep_latw_row($row);
        $keep_latw        = LATWAITT_TRP_Service::is_again_keep_latw_row($row);

        try {
            if ($row['element_type'] === 'trp_term_job') {
                $result = LATWAITT_TRP_Service::dispatch_term_translation(
                    (int) $row['source_post_id'],
                    isset($meta['taxonomy']) ? (string) $meta['taxonomy'] : '',
                    $row['target_lang'],
                    'on-demand',
                    $force_full,
                    $keep_corrections,
                    $keep_latw
                );
            } else {
                $result = LATWAITT_TRP_Service::dispatch_page_translation(
                    (int) $row['source_post_id'],
                    $row['target_lang'],
                    $row['source_lang'],
                    'on-demand',
                    $force_full,
                    $keep_corrections,
                    $keep_latw
                );
            }
        } catch (Throwable $e) {
            $result = new WP_Error('dispatch_exception', $e->getMessage());
        }

        if (is_wp_error($result)) {
            self::fail($row, $result->get_error_message());
            LATWAITT_TRP_Service::log('requested translation could not be prepared', array(
                'request_id'  => (int) $row['id'],
                'item'        => (int) $row['source_post_id'],
                'target_lang' => $row['target_lang'],
                'code'        => $result->get_error_code(),
                'message'     => $result->get_error_message(),
            ), 'error');
        } elseif (LATWAITT_TRP_Service::$last_up_to_date) {
            // Nothing left to translate: nobody is told, there is nothing to
            // report and nothing to show in the queue.
            self::finish($row);
            LATWAITT_TRP_Service::log('requested translation needed nothing, dropped', array(
                'request_id'  => (int) $row['id'],
                'item'        => (int) $row['source_post_id'],
                'target_lang' => $row['target_lang'],
            ));
        } else {
            self::finish($row);
        }

        if ($user_id > 0) {
            restore_previous_locale();
        }
    }

    /**
     * The request is done: remove the placeholder. The real job row (if any)
     * is whatever the dispatcher wrote.
     *
     * @param array $row
     */
    private static function finish(array $row) {
        LATWAITT_Database::delete_translation((int) $row['id']);
    }

    /**
     * The request could not become a job: keep the row as a failure, so it
     * shows in the history with the reason.
     *
     * @param array  $row
     * @param string $message
     */
    private static function fail(array $row, $message) {
        LATWAITT_Database::update_translation((int) $row['id'], array(
            'status'        => 'failed',
            'error_message' => $message,
        ));
    }
}
