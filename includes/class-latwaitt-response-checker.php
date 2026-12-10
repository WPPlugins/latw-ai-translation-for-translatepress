<?php
/**
 * Polls the engines for finished responses and writes them into TranslatePress.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Response_Checker {

    const CRON_HOOK       = 'latwaitt_check_response_statuses';
    const LOCK_KEY        = 'latwaitt_response_checker_lock';
    const LAST_RAN_OPTION = 'latwaitt_cron_last_ran';

    /**
     * Timestamp of the last run started by hand (the "Check Responses" /
     * "Process queue now" buttons). Kept apart from LAST_RAN_OPTION so a
     * manual run never passes for a working cron.
     */
    const LAST_MANUAL_OPTION = 'latwaitt_cron_last_manual';

    /**
     * Timestamp of the last automatic run while DISABLE_WP_CRON was on — so
     * started by a server cron calling wp-cron.php, or by WP-CLI. Only these
     * prove the queue moves once page loads no longer start WP-Cron; a run
     * from before the constant was set does not.
     */
    const LAST_SERVER_RUN_OPTION = 'latwaitt_cron_last_server_run';

    /**
     * When a request first saw the event overdue, 0 once WP-Cron ran it.
     * Autoloaded: read on every request while the event is late.
     */
    const OVERDUE_SINCE_OPTION = 'latwaitt_cron_overdue_since';

    /**
     * How late the event must be before a request counts it as overdue.
     */
    const OVERDUE_AFTER = MINUTE_IN_SECONDS;

    /**
     * How long the event must stay overdue before WP-Cron is reported as not
     * running. Working WP-Cron fires within seconds of the next page load, so
     * this only has to ride out a busy lock or one slow request.
     */
    const STALL_GRACE = 2 * MINUTE_IN_SECONDS;

    /**
     * An automatic run this recent means WP-Cron works, only slowly (e.g. a
     * server cron every few minutes) — not reported as stalled.
     */
    const RECENT_RUN = 15 * MINUTE_IN_SECONDS;

    /**
     * How many times a response the engine reported as failed is sent again
     * before the row is marked failed for good.
     */
    const MAX_RETRIES = 3;

    /**
     * 'yes' once LATW Cloud is the engine and the local queue has drained: the
     * event is unscheduled until the engine changes again. Autoloaded, so the
     * steady state costs no query.
     */
    const IDLE_OPTION = 'latwaitt_cron_idle';

    /**
     * Short-lived cache of "rows for a local engine are still open", read on
     * every request while LATW Cloud is the engine and the queue drains.
     */
    const LOCAL_WORK_TRANSIENT = 'latwaitt_local_work_open';

    /**
     * @var LATWAITT_Logger
     */
    private $logger;

    public function __construct() {
        $this->logger = LATWAITT()->logger;
        $this->init_hooks();
    }

    private function init_hooks() {
        add_action(self::CRON_HOOK, array($this, 'check_all_pending_responses'));

        // Started right after a screen requested translations
        // (LATWAITT_Request_Queue::kick()): the same run, without waiting for
        // the next minute.
        add_action(LATWAITT_Request_Queue::KICK_HOOK, array($this, 'check_all_pending_responses'));

        // A change of engine may leave work for the local queue behind.
        add_action('add_option_' . LATWAITT_LLM_Factory::OPTION_PROVIDER, array(__CLASS__, 'wake'));
        add_action('update_option_' . LATWAITT_LLM_Factory::OPTION_PROVIDER, array(__CLASS__, 'wake'));
        // Connecting or disconnecting LATW Cloud changes the engine too.
        add_action('add_option_' . LATWAITT_Cloud_Connection::OPTION, array(__CLASS__, 'wake'));
        add_action('delete_option_' . LATWAITT_Cloud_Connection::OPTION, array(__CLASS__, 'wake'));

        $this->sync_schedule();

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('latwaitt run', array(__CLASS__, 'cli_run'));
        }
    }

    /**
     * Schedule the event while there is work for it, unschedule it otherwise.
     *
     * The action itself stays registered either way, so a stray event,
     * `wp latwaitt run` and the "Check Responses" button keep working.
     */
    public function sync_schedule() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);

        if (!self::is_needed()) {
            if ($timestamp) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
                self::clear_overdue();
            }
            return;
        }

        if (!$timestamp) {
            // A fresh schedule: nothing has been waiting yet.
            self::clear_overdue();
            $this->schedule_checks();
            return;
        }

        // Note when the event was first seen late. WP-Cron clears it as soon
        // as it runs; a manual run does not, so it keeps counting.
        if ($timestamp && $timestamp < time() - self::OVERDUE_AFTER && !get_option(self::OVERDUE_SINCE_OPTION)) {
            update_option(self::OVERDUE_SINCE_OPTION, time(), true);
        }

        if ($timestamp < time() - 300) {
            wp_clear_scheduled_hook(self::CRON_HOOK);
            $this->schedule_checks();
        }
    }

    /**
     * Whether DISABLE_WP_CRON is on: page loads never start WP-Cron.
     *
     * @return bool
     */
    private static function wp_cron_disabled() {
        return defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
    }

    /**
     * The last run that shows the queue moves on its own as the site is set
     * up now: with DISABLE_WP_CRON only a server cron / WP-CLI run counts.
     *
     * @return int Unix timestamp, 0 if none.
     */
    private static function last_automatic_run() {
        $option = self::wp_cron_disabled() ? self::LAST_SERVER_RUN_OPTION : self::LAST_RAN_OPTION;

        return (int) get_option($option, 0);
    }

    /**
     * Forget that the event was overdue.
     */
    private static function clear_overdue() {
        if (get_option(self::OVERDUE_SINCE_OPTION)) {
            update_option(self::OVERDUE_SINCE_OPTION, 0, true);
        }
    }

    /**
     * Whether WP-Cron is confirmed not to run on this site, i.e. no automatic
     * run happened recently and either:
     * - DISABLE_WP_CRON is on: page loads never start WP-Cron, so this is
     *   known at once (WordPress Playground, hosts that disable it). A server
     *   cron calling wp-cron.php leaves a recent run and clears it; or
     * - the event has stayed overdue past the grace period. A cron that is
     *   only a moment late is not reported.
     *
     * @return bool
     */
    public static function is_stalled() {
        if (!self::is_needed()) {
            return false;
        }

        $last_ran = self::last_automatic_run();
        if ($last_ran && time() - $last_ran < self::RECENT_RUN) {
            return false;
        }

        if (self::wp_cron_disabled()) {
            return true;
        }

        $since = (int) get_option(self::OVERDUE_SINCE_OPTION, 0);

        return $since && time() - $since >= self::STALL_GRACE;
    }

    /**
     * Whether this site needs the cron at all.
     *
     * With LATW Cloud as the engine nothing here waits for it: LATW Cloud reads
     * the content and writes the translation back through the REST API, and its
     * rows (status 'cloud') are never touched by the cron. It is only kept
     * until rows sent to a local engine before the switch are finished.
     *
     * @return bool
     */
    public static function is_needed() {
        if (!LATWAITT_Cloud::is_engine()) {
            return true;
        }
        if (get_option(self::IDLE_OPTION) === 'yes') {
            return false;
        }
        if (self::has_local_work()) {
            return true;
        }

        update_option(self::IDLE_OPTION, 'yes', true);

        return false;
    }

    /**
     * Look at the local queue again — after a change of engine, or when an
     * extension queues work for a local engine while LATW Cloud is selected.
     */
    public static function wake() {
        delete_option(self::IDLE_OPTION);
        delete_transient(self::LOCAL_WORK_TRANSIENT);
    }

    /**
     * Rows a local engine still has to finish (status set by the dispatcher
     * and the checker; LATW Cloud's own rows are excluded).
     *
     * @return bool
     */
    private static function has_local_work() {
        $cached = get_transient(self::LOCAL_WORK_TRANSIENT);
        if ($cached !== false) {
            return $cached === 'yes';
        }

        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE status IN (%s, %s, %s, %s, %s, %s) AND (provider IS NULL OR provider <> %s)',
                LATWAITT_Database::get_table_name(),
                // 'requested': screens' requests the cron has yet to prepare — a
                // job for LATW Cloud included, which is prepared here too.
                LATWAITT_Request_Queue::STATUS,
                'pending',
                'preparing',
                'queued',
                'in_progress',
                'checking',
                LATWAITT_Cloud::PROVIDER
            )
        );

        // A failed query keeps the cron: a row left behind costs more than a tick.
        $open = $count === null || (int) $count > 0;
        set_transient(self::LOCAL_WORK_TRANSIENT, $open ? 'yes' : 'no', MINUTE_IN_SECONDS);

        return $open;
    }

    /**
     * `wp latwaitt run` — process the queue once, synchronously.
     */
    public static function cli_run() {
        LATWAITT()->response_checker->check_all_pending_responses();

        $still_pending = LATWAITT_Database::get_translations_by_response_status(
            array('queued', 'in_progress'),
            1000
        );
        $pending_count = count($still_pending);

        WP_CLI::success(
            $pending_count > 0
                ? sprintf('Queue processed. %d response(s) still pending.', $pending_count)
                : 'Queue processed. No pending responses.'
        );
    }

    /**
     * Register the one-minute schedule the checker runs on.
     *
     * @deprecated Kept as a shim. The filter is registered on the main plugin
     *             class instead, because this class is not loaded yet when that
     *             registration happens.
     *
     * @param array $schedules
     * @return array
     */
    public static function add_cron_schedules($schedules) {
        return LATWAITT()->add_cron_schedules($schedules);
    }

    /**
     * Put the checker on the cron, and say so when that fails.
     *
     * A failed wp_schedule_event() used to pass unnoticed, which meant the queue
     * silently stopped being processed: translations sat at 'queued' forever with
     * nothing in the log to explain it. When the one-minute schedule is missing
     * for any reason, fall back to a core schedule rather than not running at all.
     */
    private function schedule_checks() {
        $schedules = wp_get_schedules();
        $recurrence = isset($schedules['every_minute']) ? 'every_minute' : 'hourly';

        if ('every_minute' !== $recurrence) {
            $this->logger->warning('Cron schedule "every_minute" is not registered; falling back', array(
                'fallback'            => $recurrence,
                'available_schedules' => array_keys((array) $schedules),
            ));
        }

        $scheduled = wp_schedule_event(time(), $recurrence, self::CRON_HOOK, array(), true);

        if (is_wp_error($scheduled)) {
            $this->logger->error('Failed to schedule the response checker cron', array(
                'recurrence' => $recurrence,
                'error_code' => $scheduled->get_error_code(),
                'error'      => $scheduled->get_error_message(),
            ));
        }
    }

    /**
     * Cron entry point.
     */
    public function check_all_pending_responses() {
        // Record who started the run (even if locked). Only WP-Cron and WP-CLI
        // (a server cron) prove that the queue moves on its own; a click on
        // the button must not make WP-Cron look healthy.
        $cli = defined('WP_CLI') && WP_CLI;
        if (wp_doing_cron() || $cli) {
            update_option(self::LAST_RAN_OPTION, time(), false);
            if ($cli || self::wp_cron_disabled()) {
                update_option(self::LAST_SERVER_RUN_OPTION, time(), false);
            }
            self::clear_overdue();
        } else {
            update_option(self::LAST_MANUAL_OPTION, time(), false);
        }

        if (get_transient(self::LOCK_KEY)) {
            $this->logger->debug('Response checker already running – skipping');
            return;
        }
        set_transient(self::LOCK_KEY, 1, 15 * MINUTE_IN_SECONDS);

        try {
            $this->run_check();
        } finally {
            delete_transient(self::LOCK_KEY);
            // The run may have drained the local queue — let the next request see it.
            delete_transient(self::LOCAL_WORK_TRANSIENT);
        }
    }

    /**
     * Return WP-Cron health status for display in the dashboard.
     *
     * Only runs started by WP-Cron (or WP-CLI) count: a manual "Check
     * Responses" never makes the cron look healthy.
     *
     * @return array {
     *     @type bool        $disabled_wp_cron   True when DISABLE_WP_CRON is set to true.
     *     @type bool        $alternate_wp_cron  True when ALTERNATE_WP_CRON is set to true.
     *     @type int|false   $next_scheduled     Unix timestamp of next scheduled run, or false.
     *     @type int|false   $last_ran           Unix timestamp of the last automatic run (with DISABLE_WP_CRON: by a server cron), or false.
     *     @type int|false   $last_manual        Unix timestamp of the last manual run, or false.
     *     @type int|false   $overdue_since      When the event was first seen overdue, or false.
     *     @type bool        $is_overdue         True when the event is waiting past its due time.
     *     @type bool        $stalled            True when WP-Cron is confirmed not to run (see is_stalled()).
     *     @type bool        $needed             False when LATW Cloud is the engine and no local work is left.
     *     @type string      $status             'ok' | 'waiting' | 'warning' | 'error'.
     * }
     */
    public static function get_cron_health() {
        $disabled      = self::wp_cron_disabled();
        $alternate     = defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON;
        $next          = wp_next_scheduled(self::CRON_HOOK);
        $last_ran      = self::last_automatic_run();
        $last_manual   = (int) get_option(self::LAST_MANUAL_OPTION, 0);
        $overdue_since = (int) get_option(self::OVERDUE_SINCE_OPTION, 0);
        $stalled       = self::is_stalled();

        if ($stalled) {
            $status = 'error'; // confirmed: WP-Cron does not run here
        } elseif ($last_ran && (time() - $last_ran) < 10 * MINUTE_IN_SECONDS) {
            $status = 'ok'; // WP-Cron (or a server cron) ran it recently
        } elseif (!$next) {
            $status = 'error'; // not scheduled at all
        } elseif ($disabled) {
            // Runs only if the host calls wp-cron.php from a real cron job.
            $status = 'warning';
        } else {
            // Not seen running yet: give it time before calling it broken.
            $status = 'waiting';
        }

        return array(
            'disabled_wp_cron'  => $disabled,
            'alternate_wp_cron' => $alternate,
            'next_scheduled'    => $next,
            'last_ran'          => $last_ran ?: false,
            'last_manual'       => $last_manual ?: false,
            'overdue_since'     => $overdue_since ?: false,
            'is_overdue'        => (bool) $overdue_since,
            'stalled'           => $stalled,
            'needed'            => self::is_needed(),
            'status'            => $status,
        );
    }

    /**
     * Prepare requested translations, dispatch anything still pending, then
     * poll the in-flight responses.
     */
    private function run_check() {
        // Until it reports done: record what earlier jobs translated, so
        // Translate Again can keep LATW's translations (is_ready()).
        LATWAITT_String_Registry::backfill_step();

        // Requests recorded by the screens become jobs first, so the jobs go
        // out in this very run. Here rather than on its own hook priority:
        // the manual "process queue now" button and `wp latwaitt run` come
        // through this method too and must prepare them as well.
        LATWAITT_Request_Queue::run();

        LATWAITT()->queue->dispatch_pending_translations();

        $translations = LATWAITT_Database::get_translations_by_response_status(
            array('queued', 'in_progress'),
            50
        );

        if (empty($translations)) {
            $this->logger->debug('No pending responses found');
            return;
        }

        $this->logger->info('Found ' . count($translations) . ' pending responses');

        foreach ($translations as $translation) {
            $this->check_single_response($translation);
        }
    }

    /**
     * Poll one response and act on its status.
     */
    private function check_single_response($translation) {
        $translation_id = $translation['id'];
        $response_id    = $translation['response_id'];

        // Claim it so a parallel cron doesn't process the same response.
        if (!LATWAITT_Database::claim_translation_for_checking($translation_id)) {
            $this->logger->debug('Translation already claimed by another process – skipping', array(
                'translation_id' => $translation_id,
            ));
            return;
        }

        try {
            /**
             * The API client that should poll this row.
             *
             * Rows carry the provider they were dispatched with, so a job in
             * flight is polled against the API that accepted it rather than
             * whichever provider happens to be configured right now.
             *
             * @param object $api      Client exposing get_response_status().
             * @param string $provider The row's provider.
             * @param array  $translation
             */
            $row_provider = isset($translation['provider']) && $translation['provider'] !== ''
                ? (string) $translation['provider']
                : LATWAITT_LLM_Factory::DEFAULT_PROVIDER;

            $api = LATWAITT_LLM_Factory::create_known($row_provider);

            if (!$api instanceof LATWAITT_LLM_Provider) {
                // The row names an engine nothing claims any more — an add-on
                // switched off, most likely. Better to say so than to poll it
                // against whatever happens to be configured now.
                throw new Exception(esc_html(sprintf(
                    /* translators: %s: engine id recorded on the queue row */
                    __('No translation engine is available for "%s".', 'latw-ai-translation-for-translatepress'),
                    $row_provider
                )));
            }

            $api = apply_filters('latwaitt_provider_api', $api, $row_provider, $translation);

            // A batch id and a background id live in the same column, so the
            // engine says which one this is and the poll goes to the right API.
            if ($api->is_batch_id($response_id)) {
                $this->check_batch_response($translation, $api);

                return;
            }

            $response_data = $api->get_response_status($response_id);

            if (is_wp_error($response_data)) {
                $this->logger->error('Response status check returned an error', array(
                    'translation_id' => $translation_id,
                    'response_id'    => $response_id,
                    'error_message'  => $response_data->get_error_message(),
                    'error_code'     => $response_data->get_error_code(),
                ));
                throw new Exception(esc_html($response_data->get_error_message()));
            }

            $response_status = $response_data['status'];

            $this->logger->debug('Response status: ' . $response_status, array(
                'translation_id' => $translation_id,
                'response_id'    => $response_id,
            ));

            LATWAITT_Database::update_translation($translation_id, array(
                'status'          => $response_status,
                'response_status' => $response_status,
            ));

            if ($response_status === 'completed') {
                $this->process_completed_response($translation, $api->parse_translation_response($response_data));
            }

            if (in_array($response_status, array('failed', 'cancelled', 'incomplete'), true)) {
                $this->logger->error('OpenAI response has non-success status', array(
                    'translation_id'     => $translation_id,
                    'response_id'        => $response_id,
                    'response_status'    => $response_status,
                    'incomplete_details' => $response_data['incomplete_details'] ?? null,
                    'error'              => $response_data['error'] ?? null,
                    'source_post_id'     => $translation['source_post_id'] ?? null,
                    'target_lang'        => $translation['target_lang'] ?? null,
                ));
                $this->handle_failed_response($translation, $response_data);
            }

        } catch (\Throwable $e) {
            $this->logger->error('Response status check failed', array(
                'translation_id' => $translation_id,
                'response_id'    => $response_id,
                'error'          => $e->getMessage(),
                'trace'          => $e->getTraceAsString(),
            ));

            // Release the claim so the next cron run retries it.
            LATWAITT_Database::update_translation($translation_id, array(
                'status' => 'queued',
            ));
        }
    }

    /**
     * Poll a batch, and collect this row's line when it is done.
     *
     * Batches take minutes to hours, so most checks end here with the row left
     * pending. That is the trade: about half the price for an answer that
     * arrives within the provider's 24-hour window rather than immediately.
     *
     * @param array                 $translation
     * @param LATWAITT_LLM_Provider $api
     * @throws Exception
     */
    private function check_batch_response($translation, $api) {
        $translation_id = $translation['id'];
        $batch_id       = $translation['response_id'];

        $batch = $api->get_batch_status($batch_id);

        if (is_wp_error($batch)) {
            throw new Exception(esc_html($batch->get_error_message()));
        }

        $status = $api->normalize_batch_status($batch);

        $this->logger->debug('Batch status: ' . $status, array(
            'translation_id' => $translation_id,
            'batch_id'       => $batch_id,
        ));

        if ($status === LATWAITT_LLM_Provider::STATUS_IN_PROGRESS) {
            // Release the claim so the next tick picks it up again.
            LATWAITT_Database::update_translation($translation_id, array(
                'status'          => 'queued',
                'response_status' => LATWAITT_LLM_Provider::STATUS_IN_PROGRESS,
            ));

            return;
        }

        if ($status === LATWAITT_LLM_Provider::STATUS_FAILED) {
            $this->logger->error('Batch ended without a usable result', array(
                'translation_id' => $translation_id,
                'batch_id'       => $batch_id,
                'reason'         => $api->get_batch_failure_reason($batch),
            ));

            $this->handle_failed_response($translation, array(
                'status' => 'failed',
                'error'  => array('message' => $api->get_batch_failure_reason($batch)),
            ));

            return;
        }

        // The row id was the custom_id at submit time.
        $result = $api->get_batch_result($batch, (string) $translation_id);

        if (is_wp_error($result)) {
            throw new Exception(esc_html($result->get_error_message()));
        }

        LATWAITT_Database::update_translation($translation_id, array(
            'status'          => 'completed',
            'response_status' => LATWAITT_LLM_Provider::STATUS_COMPLETED,
        ));

        $translation['response_status'] = LATWAITT_LLM_Provider::STATUS_COMPLETED;

        $this->process_completed_response($translation, $api->parse_translation_response($result));
    }

    /**
     * Route a finished response to the right write-back path.
     *
     * Takes the result of LATWAITT_LLM_Provider::parse_translation_response(),
     * not a raw engine response: which envelope a job came back in is the
     * engine's business, and both the poller and the synchronous path arrive
     * here having already unwrapped it.
     *
     * @param array          $translation
     * @param array|WP_Error $parsed
     */
    private function process_completed_response($translation, $parsed) {
        $translation_id = $translation['id'];

        try {
            if (is_wp_error($parsed)) {
                $this->logger->error('Failed to parse translation from the engine response', array(
                    'translation_id' => $translation_id,
                    'response_id'    => $translation['response_id'],
                    'error_code'     => $parsed->get_error_code(),
                    'error_message'  => $parsed->get_error_message(),
                ));
                throw new Exception(esc_html($parsed->get_error_message()));
            }

            if (!is_array($parsed) || !isset($parsed['translated_content'])) {
                throw new Exception(esc_html('The translation engine returned nothing usable'));
            }

            $input_tokens  = isset($parsed['input_tokens_used']) ? (int) $parsed['input_tokens_used'] : 0;
            $output_tokens = isset($parsed['output_tokens_used']) ? (int) $parsed['output_tokens_used'] : 0;

            /**
             * The strings coming back from the model, before anything is saved.
             *
             * The last point at which a translation can be corrected or
             * refused: returning an empty array or a WP_Error aborts the write
             * and marks the job failed.
             *
             * @param array $translated_data
             * @param array $translation     The queue row being processed.
             */
            $translated_data = apply_filters('latwaitt_translated_strings', $parsed['translated_content'], $translation);

            if (is_wp_error($translated_data)) {
                throw new Exception(esc_html($translated_data->get_error_message()));
            }

            if (!is_array($translated_data) || empty($translated_data)) {
                throw new Exception(esc_html('Translation rejected before saving'));
            }

            $element_type = isset($translation['element_type']) ? $translation['element_type'] : '';

            // Every branch ends in write_translations() → TRP_Service::save_translation(),
            // which writes page and string jobs through save_dictionary_translations()
            // and gettext jobs through save_gettext_translations().
            switch ($element_type) {
                case 'trp_page_job':
                    $this->process_completed_post($translation, $translated_data, $input_tokens, $output_tokens);
                    return;

                case 'trp_term_job':
                    $this->process_completed_term($translation, $translated_data, $input_tokens, $output_tokens);
                    return;

                case 'trp_string_job':
                case 'trp_gettext_job':
                    $this->process_completed_strings($translation, $translated_data, $input_tokens, $output_tokens);
                    return;
            }

            throw new Exception(esc_html('Unknown element_type "' . $element_type . '"'));

        } catch (\Throwable $e) {
            LATWAITT_Database::update_translation($translation_id, array(
                'status'        => 'failed',
                'error_message' => $e->getMessage(),
            ));

            $this->logger->error('Response processing failed', array(
                'translation_id' => $translation_id,
                'source_post_id' => $translation['source_post_id'] ?? null,
                'target_lang'    => $translation['target_lang'] ?? null,
                'error'          => $e->getMessage(),
                'trace'          => $e->getTraceAsString(),
            ));
        }
    }

    /**
     * Finish a row whose engine answered in the same request.
     *
     * The synchronous path has nothing to poll, so it hands the parsed answer
     * straight here instead of waiting for a cron tick that would find no
     * response id to check. Everything past this point — the
     * latwaitt_translated_strings filter, the write, the cost columns, the
     * completion actions — is the same code the poller runs.
     *
     * @param int   $translation_id
     * @param array $parsed Result of LATWAITT_LLM_Provider::parse_translation_response().
     */
    public function complete_from_result($translation_id, $parsed) {
        $translation = LATWAITT_Database::get_translation($translation_id);

        if (!$translation) {
            $this->logger->error('Cannot complete translation: row not found', array(
                'translation_id' => $translation_id,
            ));

            return;
        }

        LATWAITT_Database::update_translation($translation_id, array(
            'response_status' => LATWAITT_LLM_Provider::STATUS_COMPLETED,
        ));

        $translation['response_status'] = LATWAITT_LLM_Provider::STATUS_COMPLETED;

        $this->process_completed_response($translation, $parsed);
    }

    /**
     * A synchronous answer that came back for a job cancelled while the
     * engine was working on it: nothing is written and the row keeps its
     * status, but the tokens the engine charged for are recorded, so History
     * and the cost totals show what the cancelled job cost.
     *
     * @param int            $translation_id
     * @param array|WP_Error $parsed Result of LATWAITT_LLM_Provider::parse_translation_response().
     */
    public function record_discarded_answer($translation_id, $parsed) {
        $translation = LATWAITT_Database::get_translation($translation_id);

        if (!$translation) {
            return;
        }

        $input_tokens  = is_array($parsed) && isset($parsed['input_tokens_used']) ? (int) $parsed['input_tokens_used'] : 0;
        $output_tokens = is_array($parsed) && isset($parsed['output_tokens_used']) ? (int) $parsed['output_tokens_used'] : 0;

        LATWAITT_Database::update_translation($translation_id, array_merge(
            array(
                'response_status'       => LATWAITT_LLM_Provider::STATUS_COMPLETED,
                'response_completed_at' => current_time('mysql', true),
            ),
            $this->cost_columns($input_tokens, $output_tokens, $translation)
        ));

        $this->logger->info('Answer for a cancelled job discarded, nothing written', array(
            'translation_id' => $translation_id,
            'status'         => $translation['status'],
            'input_tokens'   => $input_tokens,
            'output_tokens'  => $output_tokens,
        ));
    }

    /**
     * Write back a translation LATW Cloud produced for one of its rows
     * (status 'cloud', see LATWAITT_Cloud_TRP).
     *
     * Goes through exactly the path a locally translated row takes —
     * `latwaitt_translated_strings`, the write-time `status = 0` guard of
     * LATWAITT_TRP_Service::save_translation() and the completion actions — so
     * a site behaves the same whichever engine translated the page. Tokens and
     * cost stay 0 here: LATW Cloud bills them.
     *
     * @param int   $translation_id Queue row: a page job or a string batch.
     * @param array $translated     Keyed like the content LATW Cloud read.
     * @return int|WP_Error The page's post id (0 for a string batch).
     */
    public function complete_cloud_translation($translation_id, array $translated) {
        $translation = LATWAITT_Database::get_translation($translation_id);
        if (!$translation || !self::is_cloud_row($translation)) {
            return new WP_Error('not_a_cloud_row', 'Queue row #' . (int) $translation_id . ' does not belong to LATW Cloud');
        }

        LATWAITT_Database::update_translation($translation_id, array(
            'response_status' => LATWAITT_LLM_Provider::STATUS_COMPLETED,
        ));
        $translation['response_status'] = LATWAITT_LLM_Provider::STATUS_COMPLETED;

        $this->process_completed_response($translation, array(
            'translated_content' => $translated,
            'input_tokens_used'  => 0,
            'output_tokens_used' => 0,
        ));

        $saved = LATWAITT_Database::get_translation($translation_id);
        if ($saved && $saved['status'] === 'completed') {
            return (int) $saved['post_id'];
        }

        return new WP_Error(
            'translation_failed',
            $saved && !empty($saved['error_message']) ? (string) $saved['error_message'] : 'The translation could not be saved'
        );
    }

    /**
     * A row translated by LATW Cloud, not by the engine configured on this site.
     *
     * @param array $translation Queue row.
     * @return bool
     */
    public static function is_cloud_row($translation) {
        return isset($translation['provider']) && $translation['provider'] === LATWAITT_Cloud::PROVIDER;
    }

    /**
     * Finish a row that has nothing left to send.
     *
     * Every string of the job was translated in the meantime — by
     * TranslatePress's own engine while the job waited, or by a person — or
     * is being translated right now by a concurrent page load. There is no
     * engine to ask and nothing to write; the row is closed as completed so
     * it does not sit in the queue.
     *
     * @param int $translation_id
     */
    public function complete_without_engine($translation_id) {
        $translation = LATWAITT_Database::get_translation($translation_id);

        if (!$translation) {
            $this->logger->error('Cannot complete translation: row not found', array(
                'translation_id' => $translation_id,
            ));

            return;
        }

        $completed_at = current_time('mysql', true);

        LATWAITT_Database::update_translation($translation_id, array_merge(
            array(
                'status'                => 'completed',
                'response_completed_at' => $completed_at,
                'completed_at'          => $completed_at,
                'error_message'         => null,
            ),
            $this->cost_columns(0, 0, $translation)
        ));

        $this->logger->info('Translation closed without an engine call — nothing left to translate', array(
            'translation_id' => $translation_id,
            'element_type'   => $translation['element_type'] ?? null,
            'target_lang'    => $translation['target_lang'] ?? null,
        ));

        // The title may be translated while the slug is still missing.
        $target_lang = isset($translation['target_lang']) ? (string) $translation['target_lang'] : '';
        $source_id   = isset($translation['source_post_id']) ? (int) $translation['source_post_id'] : 0;
        $element     = isset($translation['element_type']) ? (string) $translation['element_type'] : '';

        if ($element === 'trp_page_job') {
            LATWAITT_Slug_Strings::sync_post($source_id, $target_lang);
        } elseif ($element === 'trp_term_job') {
            LATWAITT_Slug_Strings::sync_term($source_id, $target_lang);
        }
    }

    /**
     * Write a translated page job into TranslatePress's dictionary.
     *
     * The name is kept from the builds that write posts; here the "post" is
     * the page the strings were collected from, and TranslatePress translates
     * it in place, so the target post is the source post.
     */
    private function process_completed_post($translation, $translated_data, $input_tokens, $output_tokens) {
        list($written, $completed_at) = $this->write_translations($translation, $translated_data, $input_tokens, $output_tokens);

        $post_id = isset($translation['source_post_id']) ? (int) $translation['source_post_id'] : 0;

        /**
         * Fires after a translated page has been written.
         *
         * TranslatePress translates a page in place, so the post id is the
         * original's.
         *
         * @param int    $target_post_id Post the strings belong to.
         * @param string $completed_at   GMT mysql timestamp of completion.
         * @param array  $translation    The queue row being processed.
         */
        do_action('latwaitt_translation_completed', $post_id, $completed_at, $translation);

        // The title is translated now: give the page a translated URL slug if
        // it has none. Never fails the job (sync_post() does not throw).
        LATWAITT_Slug_Strings::sync_post($post_id, isset($translation['target_lang']) ? (string) $translation['target_lang'] : '');

        $this->logger->info('Page translation completed', array(
            'translation_id' => $translation['id'],
            'post_id'        => $post_id,
            'target_lang'    => $translation['target_lang'] ?? null,
            'strings'        => $written,
        ));
    }

    /**
     * Write a translated taxonomy term job into TranslatePress's dictionary.
     */
    private function process_completed_term($translation, $translated_data, $input_tokens, $output_tokens) {
        list($written, $completed_at) = $this->write_translations($translation, $translated_data, $input_tokens, $output_tokens);

        $term_id = isset($translation['source_post_id']) ? (int) $translation['source_post_id'] : 0;

        /**
         * Fires after a translated taxonomy term job has been written.
         *
         * @param int    $term_id      Term id whose strings were written.
         * @param string $completed_at GMT mysql timestamp of completion.
         * @param array  $translation  The queue row being processed.
         */
        do_action('latwaitt_term_translation_completed', $term_id, $completed_at, $translation);

        // As for a page: a missing translated URL slug is added, never changed.
        LATWAITT_Slug_Strings::sync_term($term_id, isset($translation['target_lang']) ? (string) $translation['target_lang'] : '');

        $this->logger->info('Taxonomy term translation completed', array(
            'translation_id' => $translation['id'],
            'term_id'        => $term_id,
            'target_lang'    => $translation['target_lang'] ?? null,
            'strings'        => $written,
        ));
    }

    /**
     * Write a translated dictionary or gettext batch into TranslatePress.
     */
    private function process_completed_strings($translation, $translated_data, $input_tokens, $output_tokens) {
        list($written) = $this->write_translations($translation, $translated_data, $input_tokens, $output_tokens);

        $this->logger->info('String batch translation completed', array(
            'translation_id' => $translation['id'],
            'element_type'   => $translation['element_type'] ?? null,
            'target_lang'    => $translation['target_lang'] ?? null,
            'strings'        => $written,
        ));
    }

    /**
     * The write and the bookkeeping every completion path shares.
     *
     * A save that writes nothing is not a failure: every row of the job may
     * have been translated or corrected in the meantime, and leaving those
     * alone is exactly what the write-back is for. The cost is still
     * recorded — the engine was paid either way.
     *
     * @param array $translation
     * @param array $translated_data
     * @param int   $input_tokens
     * @param int   $output_tokens
     * @return array{0:int,1:string} Rows written, and the completion time.
     * @throws Exception When TranslatePress refused the write.
     */
    private function write_translations($translation, $translated_data, $input_tokens, $output_tokens) {
        $translation_id = $translation['id'];

        LATWAITT_Database::update_translation($translation_id, array(
            'status'                  => 'saving',
            'translated_strings_json' => wp_json_encode($translated_data),
        ));

        $written = LATWAITT_TRP_Service::save_translation($translation, $translated_data);

        if (is_wp_error($written)) {
            throw new Exception(esc_html($written->get_error_message()));
        }

        $completed_at = current_time('mysql', true);

        LATWAITT_Database::update_translation($translation_id, array_merge(
            array(
                'status'                => 'completed',
                'response_data'         => wp_json_encode($translated_data),
                'response_completed_at' => $completed_at,
                'completed_at'          => $completed_at,
            ),
            $this->cost_columns($input_tokens, $output_tokens, $translation)
        ));

        /**
         * Fires after any completed translation has been written.
         *
         * Carries the queue row, so a listener can tell a page job from a
         * string batch by its element_type.
         *
         * @param array  $translation  The queue row.
         * @param string $completed_at GMT mysql timestamp of completion.
         */
        do_action('latwaitt_translation_saved', $translation, $completed_at);

        return array((int) $written, $completed_at);
    }

    /**
     * Token/cost columns shared by every completion path.
     *
     * Priced against the model recorded on the row, not the one configured
     * right now. The two differ whenever the setting was changed while a job
     * was in flight, and the cost of work already done must not move when a
     * setting does.
     *
     * @param int   $input_tokens
     * @param int   $output_tokens
     * @param array $translation The queue row being completed.
     */
    private function cost_columns($input_tokens, $output_tokens, $translation = array()) {
        $model = isset($translation['model']) && $translation['model'] !== ''
            ? (string) $translation['model']
            : get_option('latwaitt_openai_model', LATWAITT_LLM_API::DEFAULT_MODEL);

        $cost_data = LATWAITT_Cost_Estimator::calculate_translation_cost($input_tokens, $output_tokens, $model);

        return array(
            'input_tokens_used'  => $input_tokens,
            'output_tokens_used' => $output_tokens,
            'actual_cost'        => $cost_data['total_cost'],
        );
    }

    /**
     * Retry a failed response up to MAX_RETRIES times, then give up.
     */
    private function handle_failed_response($translation, $response_data) {
        $translation_id = $translation['id'];
        $retry_count    = (int) $translation['retry_count'];

        $error_message = 'Response ' . $response_data['status'];
        if (isset($response_data['error']['message'])) {
            $error_message .= ': ' . $response_data['error']['message'];
        } elseif (isset($response_data['incomplete_details']['reason'])) {
            $error_message .= ': ' . $response_data['incomplete_details']['reason'];
        }

        // Back to 'pending' would hand a LATW Cloud row to the local queue, which
        // would translate it again with this site's own engine and key. LATW
        // Cloud retries on its side, so the row simply fails here.
        if ($retry_count < self::MAX_RETRIES && !self::is_cloud_row($translation)) {
            $this->logger->info('Retrying failed response', array(
                'translation_id' => $translation_id,
                'retry_count'    => $retry_count + 1,
            ));

            LATWAITT_Database::update_translation($translation_id, array(
                'retry_count'   => $retry_count + 1,
                'status'        => 'pending',
                'response_id'   => null,
                'error_message' => 'Retrying (attempt ' . ($retry_count + 1) . '): ' . $error_message,
            ));

            return;
        }

        $this->logger->error('Max retries exceeded - translation permanently failed', array(
            'translation_id' => $translation_id,
            'retry_count'    => $retry_count,
            'last_error'     => $error_message,
            'source_post_id' => $translation['source_post_id'] ?? null,
            'target_lang'    => $translation['target_lang'] ?? null,
        ));

        LATWAITT_Database::update_translation($translation_id, array(
            'status'        => 'failed',
            'error_message' => 'Max retries exceeded. Last error: ' . $error_message,
        ));
    }
}
