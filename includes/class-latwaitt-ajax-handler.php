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

        // String translation
        add_action('wp_ajax_latwaitt_queue_string_translations', array($this, 'queue_string_translations'));
        add_action('wp_ajax_latwaitt_get_string_batch_details', array($this, 'get_string_batch_details'));

        // Taxonomy translation
        add_action('wp_ajax_latwaitt_queue_term_translations', array($this, 'queue_term_translations'));
        add_action('wp_ajax_latwaitt_get_matching_term_ids', array($this, 'get_matching_term_ids'));

        // Strings preview, from the Pages and Taxonomy Translation screens
        add_action('wp_ajax_latwaitt_preview_strings', array($this, 'preview_strings'));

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
     * Enqueue post translations.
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
            $post_ids         = isset($_POST['post_ids']) ? array_map('intval', (array) wp_unslash($_POST['post_ids'])) : array();
            $target_languages = isset($_POST['target_languages']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['target_languages'])) : array();
            // Translate Again: the page's existing translations are replaced
            // too (which ones: again_scope, below). Without it only strings
            // with no translation are sent, and a page with nothing left is
            // reported as complete, not re-sent.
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

            if (empty($post_ids) || empty($target_languages)) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            if ($keep_latw) {
                $this->require_registry_ready();
            }

            $this->logger->info('queue_translations: request received', array(
                'posts'            => count($post_ids),
                'languages'        => count($target_languages),
                'force_full'       => $force_full,
                'keep_corrections' => $keep_corrections,
                'keep_latw'        => $keep_latw,
            ));

            $queued_count     = 0;
            $up_to_date_count = 0;
            $errors           = array();

            // TranslatePress keeps every page in the default language and
            // translates it in place.
            $source_lang = LATWAITT_TRP_Service::get_default_language();

            $pairs = array();
            foreach ($post_ids as $post_id) {
                foreach ($target_languages as $target_lang) {
                    if ($target_lang !== $source_lang) {
                        $pairs[] = array('type' => (string) get_post_type($post_id), 'id' => (string) $post_id, 'locale' => $target_lang, 'label' => get_the_title($post_id));
                    }
                }
            }
            $this->refuse_items_in_cloud($pairs);

            foreach ($post_ids as $post_id) {
                foreach ($target_languages as $target_lang) {
                    if ($target_lang === $source_lang) {
                        continue;
                    }

                    $queue_ids = LATWAITT_TRP_Service::dispatch_page_translation($post_id, $target_lang, $source_lang, 'on-demand', $force_full, $keep_corrections, $keep_latw);

                    if (is_wp_error($queue_ids)) {
                        $code = $queue_ids->get_error_code();
                        $this->logger->error('Error dispatching ' . $post_id . ' -> ' . $target_lang . ': [' . $code . '] ' . $queue_ids->get_error_message());

                        if ($code === 'trp_missing') {
                            throw new Exception(esc_html($queue_ids->get_error_message()));
                        }

                        $errors[] = $queue_ids->get_error_message();
                        continue;
                    }

                    if (LATWAITT_TRP_Service::$last_up_to_date) {
                        $up_to_date_count++;
                        continue;
                    }

                    $queued_count += count($queue_ids);
                }
            }

            if ($queued_count === 0 && $up_to_date_count > 0) {
                // Nothing was prepared for LATW Cloud, but a page that failed
                // further down may still have left a row in the outbox.
                $this->with_cloud_job('');

                // Translate Again keeping hand corrections finds nothing only
                // when every string left is one: say that, not "complete".
                wp_send_json_success(array(
                    'message' => $keep_latw
                        ? sprintf(
                            /* translators: %d: Number of translations in which every string was translated with LATW or corrected by hand */
                            _n('%d translation has no machine translations to replace — every string in it was translated with LATW or corrected by hand, and those were kept.', '%d translations have no machine translations to replace — every string in them was translated with LATW or corrected by hand, and those were kept.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )
                        : ($keep_corrections
                        ? sprintf(
                            /* translators: %d: Number of translations in which every string was corrected by hand */
                            _n('%d translation has no machine translations to replace — every string in it was corrected by hand, and those were kept.', '%d translations have no machine translations to replace — every string in them was corrected by hand, and those were kept.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )
                        : sprintf(
                            /* translators: %d: Number of translations that needed no update */
                            _n('%d translation was already complete — nothing was left to translate.', '%d translations were already complete — nothing was left to translate.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )),
                    'queued_count'     => 0,
                    'up_to_date_count' => $up_to_date_count,
                    'errors'           => array_values(array_unique($errors)),
                ));
            }

            if ($queued_count === 0) {
                throw new Exception(esc_html(
                    !empty($errors)
                        ? implode('; ', array_unique($errors))
                        : __('No translations were queued. Please check the logs for details.', 'latw-ai-translation-for-translatepress')
                ));
            }

            $this->logger->info('Total queued: ' . $queued_count . ', already up to date: ' . $up_to_date_count);

            $message = sprintf(
                /* translators: %d: Number of translations added to queue */
                _n('%d translation added to queue.', '%d translations added to queue.', $queued_count, 'latw-ai-translation-for-translatepress'),
                $queued_count
            );

            if ($up_to_date_count > 0) {
                $message .= ' ' . ($keep_latw
                    ? sprintf(
                        /* translators: %d: Number of translations skipped because every string in them was translated with LATW or corrected by hand */
                        _n('%d had only LATW translations and hand corrections, which were kept, and was skipped.', '%d had only LATW translations and hand corrections, which were kept, and were skipped.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                        $up_to_date_count
                    )
                    : ($keep_corrections
                    ? sprintf(
                        /* translators: %d: Number of translations skipped because every string in them was corrected by hand */
                        _n('%d had only hand corrections, which were kept, and was skipped.', '%d had only hand corrections, which were kept, and were skipped.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                        $up_to_date_count
                    )
                    : sprintf(
                        /* translators: %d: Number of translations that needed no update */
                        _n('%d was already complete and was skipped.', '%d were already complete and were skipped.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                        $up_to_date_count
                    )));
            }

            $message = $this->with_cloud_job($message);

            wp_send_json_success(array(
                'message'          => $message,
                'queued_count'     => $queued_count,
                'up_to_date_count' => $up_to_date_count,
                'errors'           => array_values(array_unique($errors)),
            ));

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
            $term_ids         = isset($_POST['term_ids']) ? array_values(array_unique(array_filter(array_map('intval', (array) wp_unslash($_POST['term_ids']))))) : array();
            $target_languages = isset($_POST['target_languages']) ? array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) wp_unslash($_POST['target_languages']))))) : array();
            $force_full       = isset($_POST['force_full']) && absint(wp_unslash($_POST['force_full'])) === 1;
            $again_scope      = isset($_POST['again_scope']) ? sanitize_key(wp_unslash($_POST['again_scope'])) : '';
            $keep_corrections = $force_full && $again_scope !== 'all';
            $keep_latw        = $keep_corrections && $again_scope === 'keep_latw';
            // phpcs:enable WordPress.Security.NonceVerification.Missing

            $taxonomies = LATWAITT_Term_Strings::get_translatable_taxonomies();
            if ($taxonomy === '' || !isset($taxonomies[$taxonomy])) {
                throw new Exception(esc_html__('Invalid taxonomy', 'latw-ai-translation-for-translatepress'));
            }

            if (empty($term_ids) || empty($target_languages)) {
                throw new Exception(esc_html__('Invalid parameters', 'latw-ai-translation-for-translatepress'));
            }

            if ($keep_latw) {
                $this->require_registry_ready();
            }

            $source_lang      = LATWAITT_TRP_Service::get_default_language();
            $active_jobs      = LATWAITT()->queue->get_active_jobs_for('trp_term_job', $term_ids);
            $queued_count     = 0;
            $up_to_date_count = 0;
            $errors           = array();

            foreach ($term_ids as $term_id) {
                foreach ($target_languages as $target_lang) {
                    if ($target_lang === $source_lang) {
                        continue;
                    }

                    // Skip pairs that already have an in-flight job.
                    if (!empty($active_jobs[$term_id][$target_lang])) {
                        continue;
                    }

                    $queue_ids = LATWAITT_TRP_Service::dispatch_term_translation(
                        $term_id,
                        $taxonomy,
                        $target_lang,
                        'on-demand',
                        $force_full,
                        $keep_corrections,
                        $keep_latw
                    );

                    if (is_wp_error($queue_ids)) {
                        $code = $queue_ids->get_error_code();
                        $this->logger->error('Error dispatching term ' . $term_id . ' (' . $taxonomy . ') -> ' . $target_lang . ': [' . $code . '] ' . $queue_ids->get_error_message());

                        if ($code === 'trp_missing') {
                            throw new Exception(esc_html($queue_ids->get_error_message()));
                        }

                        $errors[] = $queue_ids->get_error_message();
                        continue;
                    }

                    if (LATWAITT_TRP_Service::$last_up_to_date) {
                        $up_to_date_count++;
                        continue;
                    }

                    $queued_count += count($queue_ids);
                }
            }

            if ($queued_count === 0 && $up_to_date_count > 0) {
                wp_send_json_success(array(
                    'message' => $keep_latw
                        ? sprintf(
                            /* translators: %d: Number of translations in which every string was translated with LATW or corrected by hand */
                            _n('%d translation has no machine translations to replace — every string in it was translated with LATW or corrected by hand, and those were kept.', '%d translations have no machine translations to replace — every string in them was translated with LATW or corrected by hand, and those were kept.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )
                        : ($keep_corrections
                        ? sprintf(
                            /* translators: %d: Number of translations in which every string was corrected by hand */
                            _n('%d translation has no machine translations to replace — every string in it was corrected by hand, and those were kept.', '%d translations have no machine translations to replace — every string in them was corrected by hand, and those were kept.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )
                        : sprintf(
                            /* translators: %d: Number of translations that needed no update */
                            _n('%d translation was already complete — nothing was left to translate.', '%d translations were already complete — nothing was left to translate.', $up_to_date_count, 'latw-ai-translation-for-translatepress'),
                            $up_to_date_count
                        )),
                    'queued_count'     => 0,
                    'up_to_date_count' => $up_to_date_count,
                    'errors'           => array_values(array_unique($errors)),
                ));
            }

            if ($queued_count === 0) {
                throw new Exception(esc_html(
                    !empty($errors)
                        ? implode('; ', array_unique($errors))
                        : __('No translations were queued. Please check the logs for details.', 'latw-ai-translation-for-translatepress')
                ));
            }

            $message = sprintf(
                /* translators: %d: Number of translations added to queue */
                _n('%d translation added to queue.', '%d translations added to queue.', $queued_count, 'latw-ai-translation-for-translatepress'),
                $queued_count
            );

            wp_send_json_success(array(
                'message'          => $message,
                'queued_count'     => $queued_count,
                'up_to_date_count' => $up_to_date_count,
                'errors'           => array_values(array_unique($errors)),
            ));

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

            wp_send_json_success(array(
                // Term names are stored HTML-encoded ("Audio &amp; Radio"); the
                // screen puts the title in as text, so it is decoded here.
                'title'          => html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES, 'UTF-8'),
                'target_lang'    => $target_lang,
                'items'          => $result['items'],
                'counts'         => $result['counts'],
                'registry_ready' => $registry_ready,
                'notes'          => $notes,
            ));
        } catch (Throwable $e) {
            $this->bail($e, 'preview_strings');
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

            LATWAITT_Database::update_translation($translation_id, array(
                'status'        => 'cancelled',
                'error_message' => 'Cancelled by user',
            ));

            $this->logger->info('Translation cancelled', array('translation_id' => $translation_id));

            wp_send_json_success(array(
                'message' => __('Translation cancelled', 'latw-ai-translation-for-translatepress'),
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
