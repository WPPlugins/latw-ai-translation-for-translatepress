<?php
/**
 * AJAX endpoints.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_AJAX_Handler {

    /**
     * Page sizes the Translate Again modal offers. Anything else is 20.
     */
    const RETRANSLATE_PAGE_SIZES = array(20, 50, 100, 200);

    /**
     * Most posts the Translate Again modal's "select all that match" selects
     * at once — the String Translation screen's BULK_LIMIT, for the same
     * reason: a selection stays something a person can review.
     */
    const RETRANSLATE_SELECT_LIMIT = 1000;

    /**
     * @var LATWAITT_Security
     */
    private $security;

    /**
     * @var LATWAITT_Logger
     */
    private $logger;

    public function __construct() {
        $this->security = LATWAITT()->security;
        $this->logger   = LATWAITT()->logger;

        $this->init_hooks();
    }

    private function init_hooks() {
        add_action('wp_ajax_latwaitt_queue_translations', array($this, 'queue_translations'));
        add_action('wp_ajax_latwaitt_get_translation_status', array($this, 'get_translation_status'));
        add_action('wp_ajax_latwaitt_get_stats', array($this, 'get_stats'));
        add_action('wp_ajax_latwaitt_get_translated_posts', array($this, 'get_translated_posts'));
        add_action('wp_ajax_latwaitt_dismiss_upgrade_banner', array($this, 'dismiss_upgrade_banner'));
        add_action('wp_ajax_latwaitt_check_responses', array($this, 'check_responses'));
        add_action('wp_ajax_latwaitt_cancel_translation', array($this, 'cancel_translation'));
        add_action('wp_ajax_latwaitt_queue_activity', array($this, 'queue_activity'));

        // String translation
        add_action('wp_ajax_latwaitt_queue_string_translations', array($this, 'queue_string_translations'));
        add_action('wp_ajax_latwaitt_get_string_batch_details', array($this, 'get_string_batch_details'));

        // Taxonomy translation
        add_action('wp_ajax_latwaitt_queue_term_translations', array($this, 'queue_term_translations'));
        add_action('wp_ajax_latwaitt_get_matching_term_ids', array($this, 'get_matching_term_ids'));

        // Strings preview, from the Pages and Taxonomy Translation screens
        add_action('wp_ajax_latwaitt_preview_strings', array($this, 'preview_strings'));

        // Media screen: translate images' texts, and preview one image
        add_action('wp_ajax_latwaitt_queue_media_translations', array($this, 'queue_media_translations'));
        add_action('wp_ajax_latwaitt_preview_media', array($this, 'preview_media'));

        // Review notice
        add_action('wp_ajax_latwaitt_dismiss_review_notice', array($this, 'dismiss_review_notice'));
    }

    /* ------------------------------------------------------------------
     * Guards
     * ------------------------------------------------------------------ */

    /**
     * Verify nonce + capability, or throw.
     *
     * @param string $method 'POST', 'GET' or 'REQUEST'.
     * @throws Exception
     */
    private function authorize($method = 'POST') {
        switch ($method) {
            case 'GET':
                $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
                break;
            case 'REQUEST':
                $nonce = isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '';
                break;
            default:
                $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        }

        if ($nonce === '' || !wp_verify_nonce($nonce, 'latwaitt_action')) {
            throw new Exception(esc_html__('Security check failed', 'latw-ai-translation-for-translatepress'));
        }

        if (!current_user_can('manage_options')) {
            throw new Exception(esc_html__('Permission denied', 'latw-ai-translation-for-translatepress'));
        }
    }

    /**
     * Fail the request with a logged message.
     */
    private function bail(Throwable $e, $where) {
        if ($this->logger) {
            $this->logger->error('AJAX ' . $where . ' error: ' . $e->getMessage(), array(
                'where' => $e->getFile() . ':' . $e->getLine(),
            ));
        }
        wp_send_json_error(array('message' => $e->getMessage()));
    }

    /* ------------------------------------------------------------------
     * LATW Cloud
     * ------------------------------------------------------------------ */

    /**
     * With LATW Cloud as the engine, hand what this request prepared to LATW
     * Cloud now, so the answer can say which job it became — or, when LATW Cloud
     * refuses it, fail the request with its reason instead of reporting success.
     *
     * @param string $message
     * @return string
     * @throws Exception When LATW Cloud did not accept the job.
     */
    private function with_cloud_job($message) {
        if (!LATWAITT_Cloud::is_engine()) {
            return $message;
        }

        $result = LATWAITT_Cloud_Outbox::flush();
        if (!empty($result['errors'])) {
            throw new Exception(esc_html(implode(' ', $result['errors'])));
        }
        if (!empty($result['job']['number'])) {
            $message .= ' ' . sprintf(
                /* translators: %d: job number in LATW Cloud */
                __('Sent to LATW Cloud as job #%d.', 'latw-ai-translation-for-translatepress'),
                (int) $result['job']['number']
            );
        }

        return trim($message);
    }

    /**
     * With LATW Cloud as the engine a page already waiting for it (prepared
     * for a job started here or in its panel) is not sent again: the request
     * is refused before anything is prepared, and the message names the pages.
     * LATW Cloud refuses such a job too; this answers before a second queue
     * row is written. The Pages screen disables the language's checkbox; this
     * is the server-side half of that gate.
     *
     * @param array $pairs [{type, id, locale, label}]
     * @throws Exception
     */
    private function refuse_items_in_cloud(array $pairs) {
        if (!LATWAITT_Cloud::is_engine()) {
            return;
        }

        $site = new LATWAITT_Cloud_TRP();
        $busy = array();
        foreach ($pairs as $pair) {
            if ($site->in_cloud($pair['type'], $pair['id'], $pair['locale'])) {
                $busy[] = sprintf('"%s" → %s', $pair['label'], $pair['locale']);
            }
        }
        if (empty($busy)) {
            return;
        }

        $shown = implode(', ', array_slice($busy, 0, 3));
        if (count($busy) > 3) {
            /* translators: %d: number of further items */
            $shown .= ' ' . sprintf(__('and %d more', 'latw-ai-translation-for-translatepress'), count($busy) - 3);
        }
        throw new Exception(esc_html(sprintf(
            /* translators: %s: pages with their target language */
            __('Already being translated in LATW Cloud: %s. Wait until that job finishes or deselect these pages.', 'latw-ai-translation-for-translatepress'),
            $shown
        )));
    }

    /* ------------------------------------------------------------------
     * Posts
     * ------------------------------------------------------------------ */

    /**
     * Refuse Translate Again's "keep LATW translations" until the record of
     * earlier LATW translations is complete.
     *
     * The screens disable the choice until then; this is the server-side
     * half of that gate, because a request does not have to come from the
     * rendered screen. Running the mode on a partial record would replace
     * LATW translations it has not read yet.
     *
     * @throws Exception
     */
    private function require_registry_ready() {
        if (!LATWAITT_String_Registry::is_ready()) {
            throw new Exception(esc_html__('LATW is still reading which translations it made earlier. "Keep translations made with LATW" is available as soon as it has finished — usually within a few minutes.', 'latw-ai-translation-for-translatepress'));
        }
    }

    /**
     * Ids of the posts that exist, in one query.
     *
     * @param int[] $post_ids
     * @return int[]
     */
    private function existing_post_ids(array $post_ids) {
        global $wpdb;

        $post_ids = array_values(array_unique(array_filter(array_map('intval', $post_ids))));
        if (empty($post_ids)) {
            return array();
        }

        $placeholders = implode(', ', array_fill(0, count($post_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- placeholders generated, values bound
        $found = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", $post_ids));

        return array_map('intval', (array) $found);
    }

    /**
     * @param string $lang
     * @return string
     */
    private function language_not_configured_message($lang) {
        return sprintf(
            /* translators: %s: language code */
            __('Language "%s" is not set up in TranslatePress.', 'latw-ai-translation-for-translatepress'),
            $lang
        );
    }

    /**
     * A list of ids from the request: a comma-separated string, or an array.
     *
     * The screens send the string. A selection of up to 1000 pages sent as
     * `post_ids[]` is 1000 request variables, and PHP's default
     * max_input_vars (1000) silently drops whatever comes after them — the
     * languages and the nonce included. The array form is still read, for
     * anything that posts it.
     *
     * Call only after authorize() has checked the nonce.
     *
     * @param string $key
     * @return int[]
     */
    private function posted_ids($key) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize() by every caller
        if (!isset($_POST[$key])) {
            return array();
        }

        $raw = wp_unslash($_POST[$key]); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every item is cast to int below
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        return array_map('intval', (array) $raw);
    }

    /**
     * Answer a request that was recorded for the cron to prepare.
     *
     * Ends the request: a success when something was added or was already
     * waiting, an error carrying the reasons when neither.
     *
     * @param array  $staged {staged:int, already:int}
     * @param array  $errors Reasons some items were left out.
     * @param string $where  For the log.
     * @param int    $left   Items a "select all" run did not reach (its limit), still to be queued.
     * @throws Exception When nothing was recorded and nothing was already waiting.
     */
    private function respond_requested(array $staged, array $errors, $where, $left = 0) {
        $added   = (int) $staged['staged'];
        $already = (int) $staged['already'];
        $errors  = array_values(array_unique($errors));

        $this->logger->info($where . ': requests recorded', array(
            'added'   => $added,
            'already' => $already,
            'errors'  => count($errors),
        ));

        if ($added === 0 && $already === 0) {
            throw new Exception(esc_html(
                !empty($errors)
                    ? implode('; ', $errors)
                    : __('No translations were queued. Please check the logs for details.', 'latw-ai-translation-for-translatepress')
            ));
        }

        if ($added === 0) {
            $message = sprintf(
                /* translators: %d: number of translations that were already in the queue */
                _n('%d translation is already waiting in the queue.', '%d translations are already waiting in the queue.', $already, 'latw-ai-translation-for-translatepress'),
                $already
            );
        } else {
            $message = sprintf(
                /* translators: %d: number of translations added to the queue */
                _n('%d translation added to the queue. LATW prepares it in the background — you can close this window.', '%d translations added to the queue. LATW prepares them in the background — you can close this window.', $added, 'latw-ai-translation-for-translatepress'),
                $added
            );

            if ($already > 0) {
                $message .= ' ' . sprintf(
                    /* translators: %d: number of translations that were already in the queue and not added again */
                    _n('%d was already waiting and was not added again.', '%d were already waiting and were not added again.', $already, 'latw-ai-translation-for-translatepress'),
                    $already
                );
            }
        }

        if ($left > 0) {
            $message .= ' ' . sprintf(
                /* translators: %d: number of selected items that were not queued in this run */
                _n('%d more item matches and was not queued in this run. Run it again to queue it.', '%d more items match and were not queued in this run. Run it again to queue them.', (int) $left, 'latw-ai-translation-for-translatepress'),
                (int) $left
            );
        }

        wp_send_json_success(array(
            'message'               => $message,
            'queued_count'          => $added,
            'already_waiting_count' => $already,
            // Whether a page needs anything is found out when it is prepared;
            // nothing is known about that yet.
            'up_to_date_count'      => 0,
            'left'                  => (int) $left,
            'errors'                => $errors,
        ));
    }

    /**
     * Queue post translations.
     *
     * Records the requested page and language pairs for the cron to prepare
     * (LATWAITT_Request_Queue) and answers at once.
     */
    public function queue_translations() {
        try {
            $this->authorize();

            // The active engine's key, not OpenAI's: Gemini, DeepL or MyMemory
            // may be the one selected.
            if (!LATWAITT_LLM_Factory::has_api_key()) {
                throw new Exception(esc_html(LATWAITT_LLM_Factory::missing_api_key_message()));
            }

            if (!LATWAITT_TRP_Service::is_trp_active()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $post_ids         = $this->posted_ids('post_ids');
            $target_languages = isset($_POST['target_languages']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['target_languages'])) : array();
            // Translate Again: the page's existing translations are replaced
            // too (which ones: again_scope, below). Without it only strings
            // with no translation are sent, and a page with nothing left is
            // dropped from the queue when it is prepared, not re-sent.
            $force_full = isset($_POST['force_full']) && absint(wp_unslash($_POST['force_full'])) === 1;
            // Which Translate Again: 'machine' replaces machine translations
            // and keeps hand corrections, 'keep_latw' keeps the ones LATW
            // wrote as well, 'all' replaces everything. Anything else — a
            // missing field included — is 'machine': hand corrections are
            // lost only when the request says so.
            $again_scope      = isset($_POST['again_scope']) ? sanitize_key(wp_unslash($_POST['again_scope'])) : '';
            $keep_corrections = $force_full && $again_scope !== 'all';
            $keep_latw        = $keep_corrections && $again_scope === 'keep_latw';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            /**
             * Which posts to queue, when the request does not name them.
             *
             * "Select all N pages that match the filters" sends the filters
             * instead of every id; an add-on that draws that bar lists the
             * matches again here, on the server, and answers with what to
             * queue. This plugin has no such feature, so on its own nothing
             * answers and a request without post ids is refused below.
             *
             * Return null to leave the request as it is, a WP_Error to stop it
             * with its message, or [ 'groups' => [ [ 'ids' => int[], 'langs' =>
             * string[] ], … ], 'left' => int ] — the posts and the languages to
             * queue for them, and how many matching posts were not reached
             * this run. The same checks and the same scope (`force_full`,
             * `again_scope`) apply to every group.
             *
             * @param array|WP_Error|null $selection Null.
             * @param array               $request   Unslashed $_POST; read and sanitize what you need.
             * @param string[]            $target_languages The languages ticked on the page.
             */
            $selection = apply_filters('latwaitt_queue_translations_selection', null, wp_unslash($_POST), $target_languages); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in authorize(); the add-on sanitizes what it reads

            if (is_wp_error($selection)) {
                throw new Exception(esc_html($selection->get_error_message()));
            }

            $left           = 0;
            $from_selection = is_array($selection) && isset($selection['groups']) && is_array($selection['groups']);

            if ($from_selection) {
                $groups = array();
                foreach ($selection['groups'] as $group) {
                    $group_ids   = isset($group['ids']) ? array_map('intval', (array) $group['ids']) : array();
                    $group_langs = isset($group['langs']) ? array_map('strval', (array) $group['langs']) : array();
                    if (!empty($group_ids) && !empty($group_langs)) {
                        $groups[] = array('ids' => $group_ids, 'langs' => $group_langs);
                    }
                }
                $left = isset($selection['left']) ? max(0, (int) $selection['left']) : 0;
            } else {
                $groups = array(array('ids' => $post_ids, 'langs' => $target_languages));
            }

            if (empty($target_languages) || (!$from_selection && empty($post_ids))) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            if ($from_selection && empty($groups)) {
                throw new Exception(esc_html__('None of the pages that match has anything left to translate in the ticked languages.', 'latw-ai-translation-for-translatepress'));
            }

            if ($keep_latw) {
                $this->require_registry_ready();
            }

            $this->logger->info('queue_translations: request received', array(
                'posts'            => array_sum(array_map(function ($group) {
                    return count($group['ids']);
                }, $groups)),
                'languages'        => count($target_languages),
                'select_all'       => $from_selection,
                'force_full'       => $force_full,
                'keep_corrections' => $keep_corrections,
                'keep_latw'        => $keep_latw,
            ));

            // TranslatePress keeps every page in the default language and
            // translates it in place.
            $source_lang = LATWAITT_TRP_Service::get_default_language();

            $pairs = array();
            foreach ($groups as $group) {
                foreach ($group['ids'] as $post_id) {
                    foreach ($group['langs'] as $target_lang) {
                        if ($target_lang !== $source_lang) {
                            $pairs[] = array('type' => (string) get_post_type($post_id), 'id' => (string) $post_id, 'locale' => $target_lang, 'label' => get_the_title($post_id));
                        }
                    }
                }
            }
            $this->refuse_items_in_cloud($pairs);

            $errors = array();

            // Nothing is prepared here: the requests are recorded and the cron
            // prepares them (LATWAITT_Request_Queue), so the browser window
            // does not have to stay open and a long selection cannot run into
            // the PHP time limit.
            $again_mode = !$force_full ? '' : (!$keep_corrections ? LATWAITT_TRP_Service::MODE_AGAIN : ($keep_latw ? LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW : LATWAITT_TRP_Service::MODE_AGAIN_MACHINE));
            $staged     = array('staged' => 0, 'already' => 0);

            foreach ($groups as $group) {
                // Languages the dispatcher would refuse are refused here, once.
                $languages = array();
                foreach (array_unique($group['langs']) as $target_lang) {
                    if ($target_lang === $source_lang) {
                        continue;
                    }
                    if (!LATWAITT_TRP_Service::is_translation_language($target_lang)) {
                        $errors[] = $this->language_not_configured_message($target_lang);
                        continue;
                    }
                    $languages[] = $target_lang;
                }

                // Posts that no longer exist are left out, as the dispatcher would.
                $existing = $this->existing_post_ids($group['ids']);
                if (count($existing) < count(array_unique($group['ids']))) {
                    $errors[] = __('Post not found.', 'latw-ai-translation-for-translatepress');
                }

                $result            = LATWAITT_Request_Queue::stage('trp_page_job', $existing, $languages, $again_mode);
                $staged['staged'] += (int) $result['staged'];
                $staged['already'] += (int) $result['already'];
            }

            $this->respond_requested($staged, $errors, 'queue_translations', $left);

        } catch (Throwable $e) {
            $this->bail($e, 'queue_translations');
        }
    }

    /* ------------------------------------------------------------------
     * Pages
     * ------------------------------------------------------------------ */

    /**
     * Posts of one post type that have a translation, for the "Translate
     * Again" picker on the Pages screen.
     */
    public function get_translated_posts() {
        try {
            $this->authorize();

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $post_type = isset($_POST['post_type']) ? sanitize_text_field(wp_unslash($_POST['post_type'])) : '';
            $page      = isset($_POST['page']) ? max(1, intval($_POST['page'])) : 1;
            $per_page  = isset($_POST['per_page']) ? intval($_POST['per_page']) : 20;
            $per_page  = in_array($per_page, self::RETRANSLATE_PAGE_SIZES, true) ? $per_page : 20;
            $search    = isset($_POST['search']) ? sanitize_text_field(wp_unslash($_POST['search'])) : '';
            // "Select all that match": every matching id instead of a page.
            $ids_only  = isset($_POST['ids_only']) && absint(wp_unslash($_POST['ids_only'])) === 1;
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            if ($post_type === '' || !LATWAITT_TRP_Service::is_translated_post_type($post_type)) {
                throw new Exception(esc_html__('Invalid post type', 'latw-ai-translation-for-translatepress'));
            }

            $target_languages = get_option('latwaitt_target_languages', array());

            if (empty($target_languages)) {
                throw new Exception(esc_html__('No target languages configured', 'latw-ai-translation-for-translatepress'));
            }

            if ($ids_only) {
                wp_send_json_success(LATWAITT()->admin->get_translated_post_ids_for_modal($post_type, $target_languages, $search, self::RETRANSLATE_SELECT_LIMIT));
            }

            $result = LATWAITT()->admin->get_translated_posts_for_modal($post_type, $target_languages, $page, $per_page, $search);

            wp_send_json_success(array_merge($result, array(
                'active_languages' => LATWAITT_TRP_Service::get_active_languages(),
            )));

        } catch (Throwable $e) {
            $this->bail($e, 'get_translated_posts');
        }
    }

    /* ------------------------------------------------------------------
     * Taxonomies
     * ------------------------------------------------------------------ */

    /**
     * Queue taxonomy term translations (single or bulk, normal or Translate Again).
     */
    public function queue_term_translations() {
        try {
            $this->authorize();

            if (!LATWAITT_LLM_Factory::has_api_key()) {
                throw new Exception(esc_html(LATWAITT_LLM_Factory::missing_api_key_message()));
            }

            if (!LATWAITT_TRP_Service::is_trp_active()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $taxonomy         = isset($_POST['taxonomy']) ? sanitize_key(wp_unslash($_POST['taxonomy'])) : '';
            $term_ids         = array_values(array_unique(array_filter($this->posted_ids('term_ids'))));
            $target_languages = isset($_POST['target_languages']) ? array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) wp_unslash($_POST['target_languages']))))) : array();
            $force_full       = isset($_POST['force_full']) && absint(wp_unslash($_POST['force_full'])) === 1;
            $again_scope      = isset($_POST['again_scope']) ? sanitize_key(wp_unslash($_POST['again_scope'])) : '';
            $keep_corrections = $force_full && $again_scope !== 'all';
            $keep_latw        = $keep_corrections && $again_scope === 'keep_latw';
            $include_children = isset($_POST['include_children']) && absint(wp_unslash($_POST['include_children'])) === 1;
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            $taxonomies = LATWAITT_Term_Strings::get_translatable_taxonomies();
            if ($taxonomy === '' || !isset($taxonomies[$taxonomy])) {
                throw new Exception(esc_html__('Invalid taxonomy', 'latw-ai-translation-for-translatepress'));
            }

            // "Include subcategories" in the translate window: every
            // descendant, also those not on the screen's page, in the same
            // languages. Only for a hierarchical taxonomy.
            if ($include_children && !empty($term_ids) && is_taxonomy_hierarchical($taxonomy)) {
                $with_children = $term_ids;
                foreach ($term_ids as $term_id) {
                    $children = get_term_children($term_id, $taxonomy);
                    if (is_array($children)) {
                        $with_children = array_merge($with_children, array_map('absint', $children));
                    }
                }
                $term_ids = array_values(array_unique(array_filter($with_children)));
            }

            if (empty($term_ids) || empty($target_languages)) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            if ($keep_latw) {
                $this->require_registry_ready();
            }

            $source_lang = LATWAITT_TRP_Service::get_default_language();
            $errors      = array();

            $languages = array();
            foreach ($target_languages as $target_lang) {
                if ($target_lang === $source_lang) {
                    continue;
                }
                if (!LATWAITT_TRP_Service::is_translation_language($target_lang)) {
                    $errors[] = $this->language_not_configured_message($target_lang);
                    continue;
                }
                $languages[] = $target_lang;
            }

            // Terms that no longer exist are left out, as the dispatcher would.
            $existing_terms = array();
            foreach ($term_ids as $term_id) {
                if (get_term($term_id, $taxonomy) instanceof WP_Term) {
                    $existing_terms[] = $term_id;
                }
            }
            if (count($existing_terms) < count($term_ids)) {
                $errors[] = __('Term not found.', 'latw-ai-translation-for-translatepress');
            }

            // Recorded here, prepared by the cron (LATWAITT_Request_Queue).
            $again_mode = !$force_full ? '' : (!$keep_corrections ? LATWAITT_TRP_Service::MODE_AGAIN : ($keep_latw ? LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW : LATWAITT_TRP_Service::MODE_AGAIN_MACHINE));
            $staged     = LATWAITT_Request_Queue::stage('trp_term_job', $existing_terms, $languages, $again_mode, $taxonomy);

            $this->respond_requested($staged, $errors, 'queue_term_translations');

        } catch (Throwable $e) {
            $this->bail($e, 'queue_term_translations');
        }
    }

    /**
     * All term IDs matching the Taxonomy Translation screen's active filters
     * (capped at RETRANSLATE_SELECT_LIMIT) for "Select all matching terms".
     */
    public function get_matching_term_ids() {
        try {
            $this->authorize();

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $taxonomy      = isset($_POST['taxonomy']) ? sanitize_key(wp_unslash($_POST['taxonomy'])) : '';
            $status_filter = isset($_POST['status_filter']) ? sanitize_key(wp_unslash($_POST['status_filter'])) : '';
            $search        = isset($_POST['s']) ? sanitize_text_field(wp_unslash($_POST['s'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            $taxonomies = LATWAITT_Term_Strings::get_translatable_taxonomies();
            if ($taxonomy === '' || !isset($taxonomies[$taxonomy])) {
                throw new Exception(esc_html__('Invalid taxonomy', 'latw-ai-translation-for-translatepress'));
            }

            if (!in_array($status_filter, array('', 'untranslated_any', 'translated_all'), true)) {
                $status_filter = '';
            }

            $target_languages = get_option('latwaitt_target_languages', array());

            wp_send_json_success(
                LATWAITT()->admin->get_matching_term_ids($taxonomy, (array) $target_languages, $status_filter, $search, self::RETRANSLATE_SELECT_LIMIT)
            );
        } catch (Throwable $e) {
            $this->bail($e, 'get_matching_term_ids');
        }
    }

    /* ------------------------------------------------------------------
     * Strings preview (Pages and Taxonomy Translation)
     * ------------------------------------------------------------------ */

    /**
     * The strings of one post or term in one language, with their
     * translations, their status and what a job would send in each mode.
     *
     * Read-only: it writes nothing, not even the dictionary rows or the
     * page read a job would make (LATWAITT_TRP_Service::preview_post_strings()).
     */
    public function preview_strings() {
        try {
            $this->authorize();

            if (!LATWAITT_TRP_Service::is_trp_active()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $object_type = isset($_POST['object_type']) ? sanitize_key(wp_unslash($_POST['object_type'])) : '';
            $object_id   = isset($_POST['object_id']) ? absint(wp_unslash($_POST['object_id'])) : 0;
            $taxonomy    = isset($_POST['taxonomy']) ? sanitize_key(wp_unslash($_POST['taxonomy'])) : '';
            $target_lang = isset($_POST['target_lang']) ? sanitize_text_field(wp_unslash($_POST['target_lang'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            if ($object_id <= 0 || !LATWAITT_TRP_Service::is_translation_language($target_lang)) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            $notes = array();

            if ($object_type === 'term') {
                $taxonomies = LATWAITT_Term_Strings::get_translatable_taxonomies();
                if ($taxonomy === '' || !isset($taxonomies[$taxonomy])) {
                    throw new Exception(esc_html__('Invalid taxonomy', 'latw-ai-translation-for-translatepress'));
                }

                $term = get_term($object_id, $taxonomy);
                if (!$term instanceof WP_Term) {
                    throw new Exception(esc_html__('Term not found.', 'latw-ai-translation-for-translatepress'));
                }

                $title  = $term->name;
                $result = LATWAITT_TRP_Service::preview_term_strings($term, $target_lang);

                if (get_term_meta($term->term_id, LATWAITT_Term_Strings::DIRTY_META, true) === '1') {
                    $notes[] = __('This term has changed since TranslatePress last read it. LATW reads it again when you translate it, so the list may change.', 'latw-ai-translation-for-translatepress');
                }
            } elseif ($object_type === 'post') {
                $post = get_post($object_id);
                if (!$post instanceof WP_Post) {
                    throw new Exception(esc_html__('Post not found.', 'latw-ai-translation-for-translatepress'));
                }

                $title  = get_the_title($post);
                $result = LATWAITT_TRP_Service::preview_post_strings($post->ID, $target_lang);
            } else {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            if (is_wp_error($result)) {
                throw new Exception(esc_html($result->get_error_message()));
            }

            if (empty($result['items'])) {
                $notes[] = $object_type === 'term'
                    ? __('TranslatePress has not read this term yet, so there are no strings to show. LATW opens its page once when you translate it.', 'latw-ai-translation-for-translatepress')
                    : __('TranslatePress has not read this page yet, so there are no strings to show. LATW opens it once when you translate it.', 'latw-ai-translation-for-translatepress');
            }

            $registry_ready = LATWAITT_String_Registry::is_ready();
            if (!$registry_ready && !empty($result['items'])) {
                $notes[] = __('LATW is still reading which translations it made earlier, so some of them may show as machine translations from another engine.', 'latw-ai-translation-for-translatepress');
            }

            // Read-only line about the translated URL slug, only with SEO Pack.
            $slug = null;
            if (LATWAITT_Slug_Strings::is_available()) {
                $slug_plan = LATWAITT_Slug_Strings::preview($object_type === 'term' ? 'term' : 'post', $object_id, $target_lang);
                $slug      = array(
                    'summary'  => (string) $slug_plan['summary'],
                    'current'  => rawurldecode((string) $slug_plan['current']),
                    'new_slug' => rawurldecode((string) $slug_plan['new_slug']),
                    'action'   => (string) $slug_plan['action'],
                    'enabled'  => (bool) $slug_plan['enabled'],
                );
            }

            wp_send_json_success(array(
                // Term names are stored HTML-encoded ("Audio &amp; Radio"); the
                // screen puts the title in as text, so it is decoded here.
                'title'          => html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES, 'UTF-8'),
                'target_lang'    => $target_lang,
                'items'          => $result['items'],
                'counts'         => $result['counts'],
                'registry_ready' => $registry_ready,
                'notes'          => $notes,
                'slug'           => $slug,
            ));
        } catch (Throwable $e) {
            $this->bail($e, 'preview_strings');
        }
    }

    /* ------------------------------------------------------------------
     * Media (images' texts)
     * ------------------------------------------------------------------ */

    /**
     * Queue the texts of Media Library images for translation.
     *
     * The images are either the ones ticked (attachment_ids) or — select_all —
     * every image the screen's filters match, listed again here from those
     * filters (never from a client-sent list), at most
     * LATWAITT_String_Translator::BULK_LIMIT images per request. Their texts
     * are looked up among the originals TranslatePress has collected, the
     * originals are de-duplicated (one text shared by a hundred images is one
     * string) and queued as ordinary string jobs per language, so the
     * status guards and every Translate Again width are the String
     * Translation screen's. A text TranslatePress has not collected is not
     * sent.
     */
    public function queue_media_translations() {
        try {
            $this->authorize();

            if (!LATWAITT_Media_Translation::is_available()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // The active engine's key, as for strings.
            if (!LATWAITT_LLM_Factory::has_api_key()) {
                throw new Exception(esc_html(LATWAITT_LLM_Factory::missing_api_key_message()));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $attachment_ids = isset($_POST['attachment_ids']) ? array_map('absint', (array) wp_unslash($_POST['attachment_ids'])) : array();
            $raw_langs      = isset($_POST['target_langs']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['target_langs'])) : array();
            $select_all     = isset($_POST['select_all']) && absint(wp_unslash($_POST['select_all'])) === 1;
            $filters        = isset($_POST['filters']) && is_array($_POST['filters'])
                ? array_map('sanitize_text_field', array_filter((array) wp_unslash($_POST['filters']), 'is_scalar'))
                : array();
            $force_full     = isset($_POST['force_full']) && absint(wp_unslash($_POST['force_full'])) === 1;
            $again_scope    = isset($_POST['again_scope']) ? sanitize_key(wp_unslash($_POST['again_scope'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            $again_mode = '';
            if ($force_full) {
                $again_mode = $again_scope === 'all'
                    ? LATWAITT_TRP_Service::MODE_AGAIN
                    : ($again_scope === 'keep_latw' ? LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW : LATWAITT_TRP_Service::MODE_AGAIN_MACHINE);
            }

            if ($again_mode === LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW) {
                $this->require_registry_ready();
            }

            // Only languages the site translates into.
            $languages    = LATWAITT_Media_Translation::target_languages();
            $target_langs = array_values(array_intersect(array_unique($raw_langs), $languages));

            if (empty($target_langs)) {
                throw new Exception(esc_html__('Select at least one target language.', 'latw-ai-translation-for-translatepress'));
            }

            $limit     = LATWAITT_String_Translator::BULK_LIMIT;
            $remaining = 0;

            if ($select_all) {
                $args      = LATWAITT_Media_Translation::normalize_args($filters, $languages);
                $total     = LATWAITT_Media_Translation::count_matching($args, $languages);
                $ids       = LATWAITT_Media_Translation::matching_ids($args, $languages, $limit);
                $remaining = max(0, $total - count($ids));
            } else {
                // The ids are checked: they must be images of the Media Library.
                $ids = LATWAITT_Media_Translation::image_ids($attachment_ids);
                if (count($ids) > $limit) {
                    $remaining = count($ids) - $limit;
                    $ids       = array_slice($ids, 0, $limit);
                }
            }

            if (empty($ids)) {
                throw new Exception(esc_html__('Select at least one image.', 'latw-ai-translation-for-translatepress'));
            }

            // original id => text, each original once however many images use it.
            $originals = LATWAITT_Media_Translation::originals_for_attachments($ids);

            if (empty($originals)) {
                throw new Exception(esc_html__('None of the selected images has text TranslatePress collected. Open a page that shows them first.', 'latw-ai-translation-for-translatepress'));
            }

            $string_ids = array();
            foreach (array_keys($originals) as $original_id) {
                $string_ids[] = LATWAITT_String_Translator::make_id(LATWAITT_String_Translator::TYPE_REGULAR, $original_id);
            }
            $string_ids = array_values(array_unique($string_ids));

            $this->logger->info('queue_media_translations called', array(
                'images'       => count($ids),
                'strings'      => count($string_ids),
                'target_langs' => $target_langs,
                'select_all'   => $select_all,
                'again'        => $again_mode,
            ));

            $created = array();
            $errors  = array();
            $nothing = 0;

            foreach ($target_langs as $target_lang) {
                $result = LATWAITT_String_Translator::dispatch_string_translation($string_ids, '', $target_lang, $again_mode);

                if (is_wp_error($result)) {
                    if ($result->get_error_code() === 'empty_batch') {
                        $nothing++;
                    }
                    $errors[] = $result->get_error_message();
                    continue;
                }

                foreach ($result as $queue_id) {
                    $created[] = (int) $queue_id;
                }
            }

            if (empty($created)) {
                if ($again_mode === '' && $nothing === count($target_langs)) {
                    throw new Exception(esc_html__('Everything TranslatePress collected for the selected images is already translated, or already queued, in the selected languages.', 'latw-ai-translation-for-translatepress'));
                }

                throw new Exception(esc_html(
                    !empty($errors) ? implode('; ', array_unique($errors)) : __('Nothing was queued.', 'latw-ai-translation-for-translatepress')
                ));
            }

            $message = sprintf(
                /* translators: 1: number of batches queued, 2: number of distinct texts, 3: number of images the texts come from */
                __('%1$d batch(es) queued: %2$d distinct text(s) from %3$d image(s), each sent once.', 'latw-ai-translation-for-translatepress'),
                count($created),
                count($string_ids),
                count($ids)
            );

            if ($remaining > 0) {
                $message .= ' ' . sprintf(
                    /* translators: 1: number of images queued in this run, 2: number of further images that match */
                    __('The first %1$d images were queued; %2$d more match. Narrow the filters or run it again when these have finished.', 'latw-ai-translation-for-translatepress'),
                    count($ids),
                    $remaining
                );
            }

            wp_send_json_success(array(
                'message'         => $this->with_cloud_job($message),
                'translation_ids' => $created,
                'errors'          => array_values(array_unique($errors)),
            ));
        } catch (Throwable $e) {
            $this->bail($e, 'queue_media_translations');
        }
    }

    /**
     * One image's texts with their translations, for the Media screen's
     * read-only preview window. Writes nothing.
     */
    public function preview_media() {
        try {
            $this->authorize();

            if (!LATWAITT_Media_Translation::is_available()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $attachment_id = isset($_POST['attachment_id']) ? absint(wp_unslash($_POST['attachment_id'])) : 0;

            $result = $attachment_id > 0
                ? LATWAITT_Media_Translation::preview($attachment_id, LATWAITT_Media_Translation::target_languages(), LATWAITT_TRP_Service::get_active_languages())
                : null;

            if ($result === null) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            $registry_ready = LATWAITT_String_Registry::is_ready();

            wp_send_json_success(array_merge($result, array(
                'registry_ready' => $registry_ready,
            )));
        } catch (Throwable $e) {
            $this->bail($e, 'preview_media');
        }
    }

    /* ------------------------------------------------------------------
     * Strings
     * ------------------------------------------------------------------ */

    /**
     * Enqueue string batches per target language.
     *
     * Either the strings ticked on the screen (string_ids), or — select_all —
     * every string the screen's filters match, read again here from those
     * filters, at most LATWAITT_String_Translator::BULK_LIMIT per request.
     * force_full and again_scope work as on the Pages screen: Translate Again
     * replaces machine translations, keeps LATW's own with again_scope
     * 'keep_latw', and replaces hand corrections too only with 'all'.
     */
    public function queue_string_translations() {
        try {
            $this->authorize();

            if (!LATWAITT_String_Translator::is_st_active()) {
                throw new Exception(esc_html__('TranslatePress is not active.', 'latw-ai-translation-for-translatepress'));
            }

            // The active engine's key, not OpenAI's: Gemini, DeepL or MyMemory
            // may be the one selected.
            if (!LATWAITT_LLM_Factory::has_api_key()) {
                throw new Exception(esc_html(LATWAITT_LLM_Factory::missing_api_key_message()));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $string_ids = isset($_POST['string_ids']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['string_ids'])) : array();
            $raw_langs  = isset($_POST['target_langs'])
                ? array_map('sanitize_text_field', (array) wp_unslash($_POST['target_langs']))
                : (isset($_POST['target_languages']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['target_languages'])) : array());
            $select_all = isset($_POST['select_all']) && absint(wp_unslash($_POST['select_all'])) === 1;
            $filters    = isset($_POST['filters']) && is_array($_POST['filters'])
                ? array_map('sanitize_text_field', array_filter((array) wp_unslash($_POST['filters']), 'is_scalar'))
                : array();
            // Translate Again, as on the Pages screen: 'all' replaces hand
            // corrections too; anything else — a missing field included — keeps
            // them. Without force_full only untranslated strings are sent.
            $force_full  = isset($_POST['force_full']) && absint(wp_unslash($_POST['force_full'])) === 1;
            $again_scope = isset($_POST['again_scope']) ? sanitize_key(wp_unslash($_POST['again_scope'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            $again_mode = '';
            if ($force_full) {
                $again_mode = $again_scope === 'all'
                    ? LATWAITT_TRP_Service::MODE_AGAIN
                    : ($again_scope === 'keep_latw' ? LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW : LATWAITT_TRP_Service::MODE_AGAIN_MACHINE);
            }

            if ($again_mode === LATWAITT_TRP_Service::MODE_AGAIN_KEEP_LATW) {
                $this->require_registry_ready();
            }

            $target_langs = array_values(array_unique($raw_langs));
            $string_ids   = array_values(array_unique(array_filter($string_ids)));
            $remaining    = 0;

            if ($select_all) {
                list($string_ids, $remaining) = $this->matching_string_ids($filters, $target_langs);

                if (empty($string_ids) && !empty($target_langs)) {
                    throw new Exception(esc_html__('No string that matches the filters is left to queue: they are already queued or being translated in the selected languages.', 'latw-ai-translation-for-translatepress'));
                }
            }

            $this->logger->info('queue_string_translations called', array(
                'string_ids_count' => count($string_ids),
                'target_langs'     => $target_langs,
                'select_all'       => $select_all,
                'again'            => $again_mode,
            ));

            if (empty($string_ids) || empty($target_langs)) {
                throw new Exception(esc_html__('No strings or target languages selected.', 'latw-ai-translation-for-translatepress'));
            }

            $strings = LATWAITT_String_Translator::get_strings_by_ids($string_ids);
            if (empty($strings)) {
                throw new Exception(esc_html__('No matching strings found.', 'latw-ai-translation-for-translatepress'));
            }

            // The source language depends on the kind of string (the default
            // language for page strings, en_US for gettext); the translator
            // works it out per string and skips a target equal to it.
            $created = array();
            $errors  = array();

            foreach ($target_langs as $target_lang) {
                $result = LATWAITT_String_Translator::dispatch_string_translation(
                    array_keys($strings),
                    '',
                    $target_lang,
                    $again_mode
                );

                if (is_wp_error($result)) {
                    $this->logger->error('Error dispatching string batch', array(
                        'target_lang' => $target_lang,
                        'error'       => $result->get_error_message(),
                    ));
                    $errors[] = $result->get_error_message();
                    continue;
                }

                foreach ($result as $queue_id) {
                    $created[] = (int) $queue_id;
                }
            }

            if (empty($created)) {
                throw new Exception(esc_html(
                    !empty($errors) ? implode('; ', array_unique($errors)) : __('Nothing was queued.', 'latw-ai-translation-for-translatepress')
                ));
            }

            $message = sprintf(
                /* translators: %d: number of batches */
                _n('%d batch queued.', '%d batches queued.', count($created), 'latw-ai-translation-for-translatepress'),
                count($created)
            );

            if ($remaining > 0) {
                $message .= ' ' . sprintf(
                    /* translators: 1: number of strings queued in this run, 2: number of matching strings left for the next run */
                    _n(
                        'The first %1$d strings were queued; %2$d more matches the filters. Run it again to queue it.',
                        'The first %1$d strings were queued; %2$d more match the filters. Run it again to queue them.',
                        $remaining,
                        'latw-ai-translation-for-translatepress'
                    ),
                    count($string_ids),
                    $remaining
                );
            }

            wp_send_json_success(array(
                'message'         => $this->with_cloud_job($message),
                'translation_ids' => $created,
                'errors'          => array_values(array_unique($errors)),
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'queue_string_translations');
        }
    }

    /**
     * The string ids "select all that match" stands for: the String
     * Translation screen's filters run again on the server, less the strings
     * already in a job in every one of the chosen languages — those would
     * only be skipped by the dispatch, and would otherwise hold places under
     * the limit run after run.
     *
     * @param array    $filters      string_type, domain, language, status_filter, s, placement.
     * @param string[] $target_langs
     * @return array{0:string[],1:int} The ids to queue (at most
     *         LATWAITT_String_Translator::BULK_LIMIT), and how many more match.
     */
    private function matching_string_ids(array $filters, array $target_langs) {
        $type = isset($filters['string_type']) && $filters['string_type'] === LATWAITT_String_Translator::TYPE_GETTEXT
            ? LATWAITT_String_Translator::TYPE_GETTEXT
            : LATWAITT_String_Translator::TYPE_REGULAR;

        $status = isset($filters['status_filter']) ? (string) $filters['status_filter'] : 'untranslated_any';
        if (!in_array($status, array('untranslated_any', 'translated_all', 'not_translated', 'machine', 'human', ''), true)) {
            $status = 'untranslated_any';
        }

        // Read past the limit, so the strings dropped below still leave a
        // full run, and the count of what is left is right.
        $ids = LATWAITT_String_Translator::get_matching_ids(array(
            'type'         => $type,
            'domain'       => isset($filters['domain']) ? (string) $filters['domain'] : '',
            'language'     => isset($filters['language']) ? (string) $filters['language'] : '',
            'status'       => $status,
            'search'       => isset($filters['s']) ? (string) $filters['s'] : '',
            'placement'    => isset($filters['placement']) ? (string) $filters['placement'] : '',
            'show_noise'   => !empty($filters['show_noise']),
            'target_langs' => get_option('latwaitt_target_languages', array()),
        ), LATWAITT_String_Translator::BULK_LIMIT * 20);

        $active = LATWAITT_String_Translator::get_active_refs($type === LATWAITT_String_Translator::TYPE_GETTEXT ? 'trp_gettext_job' : 'trp_string_job');

        $ids = array_values(array_filter($ids, function ($id) use ($active, $target_langs) {
            foreach ($target_langs as $lang) {
                if (!isset($active[$id][$lang])) {
                    return true;
                }
            }
            return false;
        }));

        return array(
            array_slice($ids, 0, LATWAITT_String_Translator::BULK_LIMIT),
            max(0, count($ids) - LATWAITT_String_Translator::BULK_LIMIT),
        );
    }

    /**
     * Contents of one string batch, for the details modal.
     */
    public function get_string_batch_details() {
        try {
            $this->authorize('REQUEST');

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in authorize()
            $translation_id = isset($_REQUEST['translation_id']) ? intval(wp_unslash($_REQUEST['translation_id'])) : 0;
            if ($translation_id <= 0) {
                throw new Exception(esc_html__('Invalid translation ID', 'latw-ai-translation-for-translatepress'));
            }

            $row = LATWAITT_Database::get_translation($translation_id);
            if (!$row || !LATWAITT_Queue::is_string_job($row['element_type'] ?? '')) {
                throw new Exception(esc_html__('Translation not found or not a string batch', 'latw-ai-translation-for-translatepress'));
            }

            $source_strings = array();
            if (!empty($row['source_strings_json'])) {
                $decoded = json_decode($row['source_strings_json'], true);
                if (is_array($decoded)) {
                    $source_strings = $decoded;
                }
            }

            $response = array();
            if (!empty($row['response_data'])) {
                $decoded = json_decode($row['response_data'], true);
                if (is_array($decoded)) {
                    $response = $decoded;
                }
            }

            $target_lang = $row['target_lang'];
            $type        = $row['element_type'] === 'trp_gettext_job' ? LATWAITT_String_Translator::TYPE_GETTEXT : LATWAITT_String_Translator::TYPE_REGULAR;
            $items       = array();

            foreach ($source_strings as $key => $descriptor) {
                $id     = isset($descriptor['ref']) ? (string) $descriptor['ref'] : (string) $key;
                $source = isset($descriptor['data']) ? (string) $descriptor['data'] : (is_scalar($descriptor) ? (string) $descriptor : '');
                $hint   = isset($descriptor['hint']) ? (string) $descriptor['hint'] : '';

                // Prefer the model's answer; fall back to what TranslatePress has.
                $translated = null;
                if (isset($response[$key]) && is_scalar($response[$key])) {
                    $translated = (string) $response[$key];
                } elseif ($source !== '') {
                    $stored = LATWAITT_String_Translator::get_translation($source, $target_lang, $type);
                    if ($stored !== '') {
                        $translated = $stored;
                    }
                }

                $items[] = array(
                    'id'               => $id,
                    'name'             => $hint,
                    'context'          => $type === LATWAITT_String_Translator::TYPE_GETTEXT ? __('Gettext', 'latw-ai-translation-for-translatepress') : __('Page content', 'latw-ai-translation-for-translatepress'),
                    'source_language'  => $row['source_lang'],
                    'source_value'     => $source,
                    'translated_value' => $translated,
                );
            }

            wp_send_json_success(array(
                'translation_id' => $translation_id,
                'status'         => $row['status'],
                'source_lang'    => $row['source_lang'],
                'target_lang'    => $target_lang,
                'items'          => $items,
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'get_string_batch_details');
        }
    }

    /* ------------------------------------------------------------------
     * Queue control & stats
     * ------------------------------------------------------------------ */

    public function get_translation_status() {
        try {
            $this->authorize('GET');

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in authorize()
            $translation_id = isset($_GET['translation_id']) ? intval(wp_unslash($_GET['translation_id'])) : 0;
            if (empty($translation_id)) {
                throw new Exception(esc_html__('Invalid translation ID', 'latw-ai-translation-for-translatepress'));
            }

            $translation = LATWAITT_Database::get_translation($translation_id);
            if (!$translation) {
                throw new Exception(esc_html__('Translation not found', 'latw-ai-translation-for-translatepress'));
            }

            wp_send_json_success($translation);

        } catch (Throwable $e) {
            $this->bail($e, 'get_translation_status');
        }
    }

    public function get_stats() {
        try {
            $this->authorize('GET');

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in authorize()
            $days = isset($_GET['days']) ? intval(wp_unslash($_GET['days'])) : 30;

            wp_send_json_success(LATWAITT_Database::get_stats($days));

        } catch (Throwable $e) {
            $this->bail($e, 'get_stats');
        }
    }

    /**
     * A small fingerprint of the work still in flight, for the screens'
     * self-refresh (admin.js, latwaittStartActivityPolling).
     *
     * Covers every active row (the same statuses the Active Translation Queue
     * lists, every element type: the queue section shows them all). The
     * fingerprint changes when a job starts, moves to the next status,
     * finishes, fails, is cancelled or a new one appears. One indexed
     * `status` read, no joins and nothing from the row bodies, so a screen
     * can ask every few seconds.
     *
     * Response: { active: bool, count: int, fingerprint: string } — the
     * fingerprint is '' when nothing is active.
     */
    public function queue_activity() {
        try {
            $this->authorize('POST');

            // A site whose WP-Cron does not run still prepares what the
            // screens requested while one of them is open.
            LATWAITT_Request_Queue::run_if_overdue();

            global $wpdb;
            $table_name = LATWAITT_Database::get_table_name();

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be live: the point is to see a job finish
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, status FROM %i WHERE status IN (%s, %s, %s, %s, %s, %s) ORDER BY id ASC LIMIT 5000',
                    $table_name,
                    'requested',
                    'pending',
                    'preparing',
                    'queued',
                    'in_progress',
                    'cloud'
                ),
                ARRAY_A
            );

            $parts = array();
            foreach ((array) $rows as $row) {
                $parts[] = (int) $row['id'] . ':' . $row['status'];
            }

            wp_send_json_success(array(
                'active'      => !empty($parts),
                'count'       => count($parts),
                'fingerprint' => empty($parts) ? '' : md5(implode(',', $parts)),
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'queue_activity');
        }
    }

    /**
     * Run the response checker on demand (for hosts without a working cron).
     */
    public function check_responses() {
        try {
            $this->authorize();

            $this->logger->info('Manual check responses triggered by user');

            LATWAITT()->response_checker->check_all_pending_responses();

            $still_pending = LATWAITT_Database::get_translations_by_response_status(
                array('queued', 'in_progress'),
                1000
            );
            $pending_count = count($still_pending);

            wp_send_json_success(array(
                'message' => $pending_count > 0
                    ? sprintf(
                        /* translators: %d: number of responses still pending */
                        __('Check completed. %d response(s) still pending.', 'latw-ai-translation-for-translatepress'),
                        $pending_count
                    )
                    : __('Check completed. No pending responses.', 'latw-ai-translation-for-translatepress'),
                'pending_count' => $pending_count,
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'check_responses');
        }
    }

    /**
     * Cancel a queued translation.
     *
     * There is no external job to cancel — TranslatePress has no job
     * pipeline — so this only has to flip our own row. A row waiting for
     * LATW Cloud is the exception: LATW Cloud is told first.
     */
    public function cancel_translation() {
        try {
            $this->authorize();

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $translation_id = isset($_POST['translation_id']) ? intval(wp_unslash($_POST['translation_id'])) : 0;
            if ($translation_id <= 0) {
                throw new Exception(esc_html__('Invalid translation ID', 'latw-ai-translation-for-translatepress'));
            }

            $translation = LATWAITT_Database::get_translation($translation_id);
            if (!$translation) {
                throw new Exception(esc_html__('Translation not found', 'latw-ai-translation-for-translatepress'));
            }

            $status = $translation['status'];

            if (in_array($status, array('checking', 'saving'), true)) {
                throw new Exception(esc_html__('Translation is already being processed and cannot be cancelled', 'latw-ai-translation-for-translatepress'));
            }

            if (in_array($status, array('completed', 'failed'), true)) {
                throw new Exception(esc_html__('Translation has already finished', 'latw-ai-translation-for-translatepress'));
            }

            // A request nobody has started preparing: cancelled in one atomic
            // step, so it cannot become a job in the same moment. Once the
            // worker has taken it, it is a job a moment later and is
            // cancelled as a job then.
            if ($status === LATWAITT_Request_Queue::STATUS) {
                if (!LATWAITT_Request_Queue::cancel($translation_id)) {
                    throw new Exception(esc_html__('This translation is being prepared right now. Cancel it from the queue in a moment.', 'latw-ai-translation-for-translatepress'));
                }

                $this->logger->info('Requested translation cancelled', array('translation_id' => $translation_id));

                wp_send_json_success(array(
                    'message' => __('Translation cancelled', 'latw-ai-translation-for-translatepress'),
                ));
            }

            // Waiting for LATW Cloud: it is told first — otherwise it would ask
            // for the item again and this site would prepare it anew. Only when
            // LATW Cloud no longer works for this site is the row cancelled
            // here alone.
            if ($status === 'cloud' && LATWAITT_Response_Checker::is_cloud_row($translation)) {
                $pair = LATWAITT_Cloud_TRP::pair_of_row($translation);
                $sent = $pair ? LATWAITT()->cloud->client->cancel_items(array($pair)) : null;
                // LATW Cloud refuses a translation it already sends to the AI: it is finished,
                // written here and billed, so the row stays and its message says why.
                if (is_wp_error($sent) && $sent->get_error_code() === 'item_in_progress') {
                    throw new Exception(esc_html($sent->get_error_message()));
                }
                if (is_wp_error($sent) && !in_array($sent->get_error_code(), array('not_connected', 'secret_unreadable', 'unknown_key', 'site_disconnected', 'http_404'), true)) {
                    throw new Exception(esc_html(sprintf(
                        /* translators: %s: reason given by LATW Cloud */
                        __('LATW Cloud could not be told to stop this translation, so it was not cancelled: %s', 'latw-ai-translation-for-translatepress'),
                        $sent->get_error_message()
                    )));
                }
                $this->logger->info('Cancel sent to LATW Cloud', array(
                    'translation_id' => $translation_id,
                    'cancelled'      => is_array($sent) && isset($sent['cancelled']) ? (int) $sent['cancelled'] : 0,
                    'error'          => is_wp_error($sent) ? $sent->get_error_code() : null,
                ));
            }

            // Only from the status read above: a job that moved on in the
            // meantime (its answer is being written, or it finished) is not
            // marked cancelled after the fact. The queue's own writes are
            // conditional the same way (LATWAITT_Database::update_translation_if_status()),
            // so whichever comes first wins.
            $cancelled = LATWAITT_Database::update_translation_if_status($translation_id, array(
                'status'        => 'cancelled',
                'error_message' => 'Cancelled by user',
            ), $status);

            if (!$cancelled) {
                throw new Exception(esc_html__('This translation has just moved on and can no longer be cancelled. Reload the page to see its status.', 'latw-ai-translation-for-translatepress'));
            }

            $this->logger->info('Translation cancelled', array('translation_id' => $translation_id, 'was' => $status));

            wp_send_json_success(array(
                // 'preparing' is a job this site is sending to the AI engine
                // right now: the engine may already be working on it.
                'message' => $status === 'preparing'
                    ? __('Translation cancelled. It was already being sent to the AI engine, which may still charge for it; its answer will not be saved.', 'latw-ai-translation-for-translatepress')
                    : __('Translation cancelled', 'latw-ai-translation-for-translatepress'),
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'cancel_translation');
        }
    }

    public function dismiss_upgrade_banner() {
        try {
            $this->authorize();

            update_option('latwaitt_upgrade_banner_dismissed_at', time());

            wp_send_json_success(array(
                'message' => __('Banner dismissed', 'latw-ai-translation-for-translatepress'),
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'dismiss_upgrade_banner');
        }
    }

    /**
     * Record a review-notice dismissal.
     *
     * 'later' hides the current milestone until the next one falls due;
     * 'never' stops the notices for good.
     */
    public function dismiss_review_notice() {
        try {
            $this->authorize();

            if (!class_exists('LATWAITT_Review_Notice')) {
                throw new Exception(esc_html('Review notice is not available.'));
            }

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in authorize()
            $stage = isset($_POST['stage']) ? absint(wp_unslash($_POST['stage'])) : 0;
            $mode  = isset($_POST['mode']) ? sanitize_text_field(wp_unslash($_POST['mode'])) : 'later';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            if (!in_array($mode, array('later', 'never'), true)) {
                $mode = 'later';
            }

            LATWAITT_Review_Notice::dismiss($stage, $mode);

            wp_send_json_success(array(
                'message' => __('Notice dismissed', 'latw-ai-translation-for-translatepress'),
            ));

        } catch (Throwable $e) {
            $this->bail($e, 'dismiss_review_notice');
        }
    }
}
