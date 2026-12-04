<?php
/**
 * Review request notices for LATWAITT.
 *
 * Shows an admin notice on the plugin's Dashboard at three milestones
 * (day 2, 16 and 65 after the plugin started running here), asking for a
 * wordpress.org review and backing the ask with the site's real usage
 * numbers.
 *
 * Rules:
 * - A notice only appears once the site has at least MIN_COMPLETED
 *   successful translations in the history table and MIN_STRINGS strings
 *   translated.
 * - Once due, a milestone keeps showing on the Dashboard until the
 *   admin dismisses it ("Maybe later" or the X), or opts out permanently
 *   ("Don't show again"). Following the review link changes nothing on its
 *   own - we cannot tell whether a review was left, so stopping the notices
 *   stays an explicit choice.
 * - Milestones replace each other: when day 16 falls due it takes over from
 *   day 2 whether or not day 2 was ever dismissed.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Review_Notice {

    /** Timestamp the milestone clock starts from. */
    const OPT_FIRST_SEEN = 'latwaitt_review_first_seen';

    /** Highest milestone the admin has dismissed with "Maybe later" / X. */
    const OPT_DISMISSED = 'latwaitt_review_dismissed_stage';

    /** 'yes' once the admin opted out for good. */
    const OPT_DONE = 'latwaitt_review_done';

    /** Rolling counter of translated strings (total + per-day buckets). */
    const OPT_STATS = 'latwaitt_review_stats';

    /** Where "Leave a review" points: this plugin's wordpress.org listing. */
    const REVIEW_URL = 'https://wordpress.org/support/plugin/latw-ai-translation-for-translatepress/reviews/#new-post';

    /** Days after which each notice becomes due. */
    const MILESTONES = array(2, 16, 65);

    /**
     * Successful translations the site needs before any notice appears.
     *
     * One lucky run says nothing about whether the plugin works for someone;
     * asking for a review off the back of it is asking too early.
     */
    const MIN_COMPLETED = 3;

    /**
     * Strings translated before any notice appears. Three runs of a few
     * strings each is someone trying the plugin out, not using it.
     */
    const MIN_STRINGS = 50;

    /** How many daily string buckets to keep around. */
    const DAILY_KEEP = 90;

    /**
     * How far back the day-16 notice looks when reporting recent usage.
     *
     * Two whole weeks, so the chart, its axis labels and the "in the last
     * 2 weeks" wording all describe the same span. Everything about the
     * recent-usage block derives from this, so changing it here is enough.
     */
    const RECENT_WINDOW_DAYS = 14;

    /**
     * Constructor.
     */
    public function __construct() {
        add_action('admin_notices', array($this, 'render'));
        add_action('latwaitt_translation_saved', array(__CLASS__, 'record_completion'));
    }

    /* ---------------------------------------------------------------------
     * Milestone state
     * ------------------------------------------------------------------ */

    /**
     * Start the milestone clock. Called on activation; existing installs pick
     * this up lazily on their first admin request after the update, so nobody
     * is dropped straight into the day-65 "last time I ask" notice.
     */
    public static function install() {
        if (!get_option(self::OPT_FIRST_SEEN)) {
            add_option(self::OPT_FIRST_SEEN, time(), '', true);
        }
    }

    /**
     * Timestamp the milestone clock runs from.
     *
     * @return int
     */
    public static function first_seen() {
        $timestamp = (int) get_option(self::OPT_FIRST_SEEN, 0);

        if (!$timestamp) {
            $timestamp = time();
            update_option(self::OPT_FIRST_SEEN, $timestamp, true);
        }

        return $timestamp;
    }

    /**
     * How long the plugin has been running here, as a localized phrase
     * ("2 days", "3 weeks", "5 months", "2 years").
     *
     * The copy has to read correctly whenever the notice is looked at, not
     * only on the day its milestone fell due - someone who ignores the day-65
     * notice for half a year should not be told it has been "two months".
     *
     * @return string
     */
    public static function elapsed_phrase() {
        return human_time_diff(self::first_seen(), time());
    }

    /**
     * The span the "recent usage" figures cover, as a localized phrase.
     *
     * @return string
     */
    public static function window_phrase() {
        $now = time();

        return human_time_diff($now - (self::RECENT_WINDOW_DAYS * DAY_IN_SECONDS), $now);
    }

    /**
     * The milestone that should be on screen right now, or 0 for none.
     *
     * @return int One of self::MILESTONES.
     */
    public static function due_stage() {
        if (get_option(self::OPT_DONE) === 'yes') {
            return 0;
        }

        $elapsed_days = (int) floor((time() - self::first_seen()) / DAY_IN_SECONDS);

        $stage = 0;
        foreach (self::MILESTONES as $milestone) {
            if ($elapsed_days >= $milestone) {
                $stage = $milestone;
            }
        }

        // A newly due milestone replaces (and outranks) any earlier dismissal.
        if ($stage <= (int) get_option(self::OPT_DISMISSED, 0)) {
            return 0;
        }

        return $stage;
    }

    /**
     * Record a dismissal.
     *
     * @param int    $stage Milestone being dismissed.
     * @param string $mode  'later' hides this milestone only, 'never' opts out.
     */
    public static function dismiss($stage, $mode) {
        if ($mode === 'never') {
            update_option(self::OPT_DONE, 'yes', true);
            return;
        }

        $stage = (int) $stage;
        if (!in_array($stage, self::MILESTONES, true)) {
            return;
        }

        if ($stage > (int) get_option(self::OPT_DISMISSED, 0)) {
            update_option(self::OPT_DISMISSED, $stage, true);
        }
    }

    /* ---------------------------------------------------------------------
     * Usage figures
     * ------------------------------------------------------------------ */

    /**
     * Count the strings a freshly completed translation carried.
     *
     * Hooked to latwaitt_translation_saved, which the response checker fires
     * once a completed post, term or string batch has been written. Counting
     * here keeps the notices off the (long) source/translation JSON columns at
     * render time - they only ever read the accumulated totals.
     *
     * The action hands over the queue row itself. A row that arrives without
     * the columns we count (or as a bare id) is re-read once.
     *
     * @param array|int $translation The queue row, or its id.
     */
    public static function record_completion($translation) {
        global $wpdb;

        if (!class_exists('LATWAITT_Database')) {
            return;
        }

        $row = is_array($translation) ? $translation : array();

        if (!isset($row['fields_translated']) && !isset($row['source_strings_json'])) {
            $translation_id = is_array($translation)
                ? (int) (isset($translation['id']) ? $translation['id'] : 0)
                : (int) $translation;

            if (!$translation_id) {
                return;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT fields_translated, source_strings_json FROM %i WHERE id = %d',
                    LATWAITT_Database::get_table_name(),
                    $translation_id
                ),
                ARRAY_A
            );

            if (!$row) {
                return;
            }
        }

        $units = self::count_units($row);
        $today = gmdate('Y-m-d');

        $stats = get_option(self::OPT_STATS, array());
        if (!is_array($stats)) {
            $stats = array();
        }
        $daily = isset($stats['daily']) && is_array($stats['daily']) ? $stats['daily'] : array();

        $stats['total']  = (int) (isset($stats['total']) ? $stats['total'] : 0) + $units;
        $daily[$today]   = (int) (isset($daily[$today]) ? $daily[$today] : 0) + $units;

        if (count($daily) > self::DAILY_KEEP) {
            krsort($daily);
            $daily = array_slice($daily, 0, self::DAILY_KEEP, true);
        }
        ksort($daily);

        $stats['daily'] = $daily;

        update_option(self::OPT_STATS, $stats, false);
    }

    /**
     * How many individual strings/fields a translation row covered.
     *
     * @param array $row Row with fields_translated / source_strings_json.
     * @return int Always at least 1, so a row never counts as nothing.
     */
    private static function count_units($row) {
        $columns = (isset($row['element_type']) && $row['element_type'] === 'trp_term_job')
            ? array('source_strings_json')
            : array('fields_translated', 'source_strings_json');

        foreach ($columns as $column) {
            if (empty($row[$column])) {
                continue;
            }

            $decoded = is_array($row[$column]) ? $row[$column] : json_decode((string) $row[$column], true);
            if (is_array($decoded) && $decoded) {
                return count($decoded);
            }
        }

        return 1;
    }

    /**
     * Aggregate the history table for the notice.
     *
     * @param int $days Window in days, or 0 for "everything since install".
     * @return array{runs:int,posts:int,languages:int,strings:int}
     */
    public static function get_usage($days = 0) {
        global $wpdb;

        $since = $days > 0
            ? gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS))
            : gmdate('Y-m-d H:i:s', self::first_seen());

        $last_changed = LATWAITT_Database::get_last_changed();
        $cache_key    = "review_usage:{$since}:{$last_changed}";
        $usage        = wp_cache_get($cache_key, LATWAITT_Database::CACHE_GROUP);

        if (false === $usage) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) AS runs,
                            COUNT(DISTINCT CASE WHEN source_post_id > 0 THEN source_post_id END) AS posts,
                            COUNT(DISTINCT target_lang) AS languages
                     FROM %i
                     WHERE status = 'completed' AND COALESCE(completed_at, updated_at) >= %s",
                    LATWAITT_Database::get_table_name(),
                    $since
                ),
                ARRAY_A
            );

            $usage = array(
                'runs'      => (int) (isset($row['runs']) ? $row['runs'] : 0),
                'posts'     => (int) (isset($row['posts']) ? $row['posts'] : 0),
                'languages' => (int) (isset($row['languages']) ? $row['languages'] : 0),
            );

            wp_cache_set($cache_key, $usage, LATWAITT_Database::CACHE_GROUP, HOUR_IN_SECONDS);
        }

        $usage['strings'] = self::strings_translated($days);

        return $usage;
    }

    /**
     * Strings translated in the given window (0 = since install).
     *
     * @param int $days
     * @return int
     */
    private static function strings_translated($days = 0) {
        $stats = get_option(self::OPT_STATS, array());

        if ($days <= 0) {
            return (int) (isset($stats['total']) ? $stats['total'] : 0);
        }

        $total = 0;
        foreach (self::daily_strings($days) as $count) {
            $total += $count;
        }

        return $total;
    }

    /**
     * Per-day counts of completed translations for the last $days days,
     * oldest first. Read straight from the history table, so the chart shows
     * real activity even on sites that never touch String Translation.
     *
     * @param int $days
     * @return array<string,int> Date (Y-m-d) => count, one entry per day.
     */
    public static function daily_runs($days) {
        global $wpdb;

        $first_day = gmdate('Y-m-d', time() - (($days - 1) * DAY_IN_SECONDS));

        $last_changed = LATWAITT_Database::get_last_changed();
        $cache_key    = "review_daily_runs:{$first_day}:{$days}:{$last_changed}";
        $counts       = wp_cache_get($cache_key, LATWAITT_Database::CACHE_GROUP);

        if (false === $counts) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT DATE(COALESCE(completed_at, updated_at)) AS day, COUNT(*) AS total
                     FROM %i
                     WHERE status = 'completed' AND COALESCE(completed_at, updated_at) >= %s
                     GROUP BY day",
                    LATWAITT_Database::get_table_name(),
                    $first_day . ' 00:00:00'
                ),
                ARRAY_A
            );

            $counts = array();
            foreach ((array) $rows as $row) {
                $counts[$row['day']] = (int) $row['total'];
            }

            wp_cache_set($cache_key, $counts, LATWAITT_Database::CACHE_GROUP, HOUR_IN_SECONDS);
        }

        $series = array();
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $day          = gmdate('Y-m-d', time() - ($offset * DAY_IN_SECONDS));
            $series[$day] = isset($counts[$day]) ? (int) $counts[$day] : 0;
        }

        return $series;
    }

    /**
     * Per-day string counts for the last $days days, oldest first.
     *
     * @param int $days
     * @return array<string,int> Date (Y-m-d) => count, one entry per day.
     */
    public static function daily_strings($days) {
        $stats = get_option(self::OPT_STATS, array());
        $daily = isset($stats['daily']) && is_array($stats['daily']) ? $stats['daily'] : array();

        $series = array();
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $day          = gmdate('Y-m-d', time() - ($offset * DAY_IN_SECONDS));
            $series[$day] = (int) (isset($daily[$day]) ? $daily[$day] : 0);
        }

        return $series;
    }

    /* ---------------------------------------------------------------------
     * Metric presentation
     * ------------------------------------------------------------------ */

    /**
     * The figure the copy leads with.
     *
     * Posts are what people recognise as "work done", so they come first.
     * A site that only ran string or gettext batches has no posts to show,
     * and falls back to the number of completed translations rather than
     * putting a bare 0 on screen.
     *
     * @param array $usage
     * @return array{value:int,label:string,phrase:string}
     */
    private static function primary_metric($usage) {
        if ($usage['posts'] > 0) {
            $label = _n('post translated', 'posts translated', $usage['posts'], 'latw-ai-translation-for-translatepress');
            $value = $usage['posts'];
        } else {
            $label = _n('translation completed', 'translations completed', $usage['runs'], 'latw-ai-translation-for-translatepress');
            $value = $usage['runs'];
        }

        return array(
            'value'  => $value,
            'label'  => $label,
            'phrase' => number_format_i18n($value) . ' ' . $label,
        );
    }

    /**
     * The supporting figures, with anything empty left out entirely - a site
     * that never translated a string should not be shown "0 strings".
     *
     * @param array $usage
     * @return array<int,array{value:int,label:string,short:string}>
     */
    private static function secondary_metrics($usage) {
        $metrics = array();

        // Only meaningful next to a post count; otherwise it is the headline.
        // The gate above guarantees at least MIN_COMPLETED of these.
        if ($usage['posts'] > 0) {
            $metrics[] = array(
                'value' => $usage['runs'],
                'label' => _n('translation run', 'translation runs', $usage['runs'], 'latw-ai-translation-for-translatepress'),
                'short' => _n('translation run', 'translation runs', $usage['runs'], 'latw-ai-translation-for-translatepress'),
            );
        }

        if ($usage['strings'] > 0) {
            $metrics[] = array(
                'value' => $usage['strings'],
                'label' => _n('string translated', 'strings translated', $usage['strings'], 'latw-ai-translation-for-translatepress'),
                'short' => _n('string', 'strings', $usage['strings'], 'latw-ai-translation-for-translatepress'),
            );
        }

        if ($usage['languages'] > 1) {
            $metrics[] = array(
                'value' => $usage['languages'],
                'label' => _n('target language', 'target languages', $usage['languages'], 'latw-ai-translation-for-translatepress'),
                'short' => _n('language', 'languages', $usage['languages'], 'latw-ai-translation-for-translatepress'),
            );
        }

        return $metrics;
    }

    /**
     * Supporting figures as a comma-separated clause, e.g. "412 translation
     * runs, 12,480 strings". Empty when there is nothing worth adding.
     *
     * @param array $usage
     * @return string
     */
    private static function secondary_clause($usage) {
        $parts = array();

        foreach (self::secondary_metrics($usage) as $metric) {
            $parts[] = number_format_i18n($metric['value']) . ' ' . $metric['short'];
        }

        return implode(', ', $parts);
    }

    /* ---------------------------------------------------------------------
     * Rendering
     * ------------------------------------------------------------------ */

    /**
     * A standing review invitation for the dashboard grid.
     *
     * Deliberately unconditional: no milestones, no usage threshold, no X and
     * no opt-out. It is a permanent part of the dashboard rather than a
     * prompt, so it never interrupts anyone and needs no dismissing. The
     * milestone notices carry all the timing and opt-out rules instead.
     */
    public static function render_dashboard_card() {
        ?>
        <div class="latwaitt-card latwaitt-review-card">
            <div class="latwaitt-review-card-stars" aria-hidden="true">
                <?php for ($star = 0; $star < 5; $star++) : ?>
                    <span class="dashicons dashicons-star-filled"></span>
                <?php endfor; ?>
            </div>
            <h2 class="latwaitt-review-card-title"><?php esc_html_e('Enjoying LATW AI Translation for TranslatePress?', 'latw-ai-translation-for-translatepress'); ?></h2>
            <p class="latwaitt-review-card-text">
                <?php
                printf(
                    wp_kses(
                        /* translators: %s: link to the review form on wordpress.org */
                        __('A short review on wordpress.org takes a minute and helps other people find the plugin. <a href="%s" target="_blank" rel="noopener noreferrer">Write a review.</a>', 'latw-ai-translation-for-translatepress'),
                        array('a' => array('href' => array(), 'target' => array(), 'rel' => array()))
                    ),
                    esc_url(self::REVIEW_URL)
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
     * Only the plugin's Dashboard carries the notice — not every screen of
     * the plugin, where it would follow the admin through the actual work.
     *
     * @return bool
     */
    private function is_plugin_screen() {
        if (!function_exists('get_current_screen')) {
            return false;
        }

        $screen = get_current_screen();

        return $screen && substr($screen->id, -strlen('latwaitt-dashboard')) === 'latwaitt-dashboard';
    }

    /**
     * Print the due notice, if any.
     */
    public function render() {
        if (!current_user_can('manage_options') || !$this->is_plugin_screen()) {
            return;
        }

        $stage = self::due_stage();
        if (!$stage) {
            return;
        }

        // Hard requirement: enough translations that actually worked.
        $usage = self::get_usage();

        if ($usage['runs'] < self::MIN_COMPLETED || $usage['strings'] < self::MIN_STRINGS) {
            return;
        }

        switch ($stage) {
            case 2:
                $this->render_stage_2($usage);
                break;
            case 16:
                // The two-week framing only holds while the window clears the
                // same bar as the notice itself; otherwise it would show
                // "2 translation runs" to a site that qualified on older
                // work. A site that translated in bursts gets its totals.
                $recent = self::get_usage(self::RECENT_WINDOW_DAYS);
                if ($recent['runs'] >= self::MIN_COMPLETED && $recent['strings'] >= self::MIN_STRINGS) {
                    $this->render_stage_16($recent, true);
                } else {
                    $this->render_stage_16($usage, false);
                }
                break;
            case 65:
                $this->render_stage_65($usage);
                break;
        }
    }

    /**
     * Open the notice wrapper.
     *
     * @param int $stage
     */
    private function open_notice($stage) {
        printf(
            '<div class="notice latwaitt-review-notice latwaitt-review-notice--stage-%1$d" data-stage="%1$d">',
            (int) $stage
        );
    }

    /**
     * The X in the corner. Behaves like "Maybe later": hides this milestone
     * until the next one falls due.
     */
    private function dismiss_button() {
        ?>
        <button type="button" class="notice-dismiss latwaitt-review-later">
            <span class="screen-reader-text"><?php esc_html_e('Dismiss this notice', 'latw-ai-translation-for-translatepress'); ?></span>
        </button>
        <?php
    }

    /**
     * Primary call to action. Opens wordpress.org in a new tab and nothing
     * else - dismissing is always the admin's separate, explicit choice.
     *
     * @param string $label
     */
    private function cta_button($label) {
        ?>
        <a class="button button-primary latwaitt-review-cta"
           href="<?php echo esc_url(self::REVIEW_URL); ?>"
           target="_blank" rel="noopener noreferrer"><?php echo esc_html($label); ?></a>
        <?php
    }

    /**
     * Permanent opt-out link.
     */
    private function never_link() {
        ?>
        <a href="#" class="latwaitt-review-never"><?php esc_html_e("Don't show again", 'latw-ai-translation-for-translatepress'); ?></a>
        <?php
    }

    /**
     * Day 2 - slim notice, first numbers on the counter.
     *
     * @param array $usage
     */
    private function render_stage_2($usage) {
        $metric = self::primary_metric($usage);

        if ($usage['languages'] > 1) {
            $headline = sprintf(
                /* translators: 1: how long the plugin has been running, e.g. "2 days", 2: leading figure, e.g. "6 posts translated", 3: number of target languages */
                __('%1$s, %2$s into %3$s languages.', 'latw-ai-translation-for-translatepress'),
                self::elapsed_phrase(),
                $metric['phrase'],
                number_format_i18n($usage['languages'])
            );
        } else {
            $headline = sprintf(
                /* translators: 1: how long the plugin has been running, e.g. "2 days", 2: leading figure, e.g. "6 posts translated" */
                __('%1$s, %2$s on this site.', 'latw-ai-translation-for-translatepress'),
                self::elapsed_phrase(),
                $metric['phrase']
            );
        }

        $this->open_notice(2);
        ?>
        <div class="latwaitt-review-body">
            <div class="latwaitt-review-counter">
                <span class="latwaitt-review-counter-value"><?php echo esc_html(number_format_i18n($metric['value'])); ?></span>
                <span class="latwaitt-review-counter-label"><?php echo esc_html($metric['label']); ?></span>
            </div>
            <div class="latwaitt-review-copy">
                <p class="latwaitt-review-headline"><?php echo esc_html($headline); ?></p>
                <p class="latwaitt-review-text">
                    <?php esc_html_e('That is a decent start. If it is doing what you hoped, a review on wordpress.org helps other TranslatePress users find the plugin. - Szymon, the developer', 'latw-ai-translation-for-translatepress'); ?>
                </p>
                <div class="latwaitt-review-actions">
                    <?php
                    $this->cta_button(__('Leave a review on WordPress.org', 'latw-ai-translation-for-translatepress'));
                    $this->never_link();
                    ?>
                </div>
            </div>
        </div>
        <?php
        $this->dismiss_button();
        echo '</div>';
    }

    /**
     * Day 16 - usage bars across the two weeks.
     *
     * @param array $usage
     * @param bool  $windowed Whether the figures cover the recent window or all time.
     */
    private function render_stage_16($usage, $windowed = true) {
        $metric = self::primary_metric($usage);

        if ($windowed) {
            $headline = sprintf(
                /* translators: 1: leading figure, e.g. "12 posts translated", 2: the span covered, e.g. "2 weeks" */
                __('%1$s in the last %2$s', 'latw-ai-translation-for-translatepress'),
                $metric['phrase'],
                self::window_phrase()
            );
        } else {
            $headline = sprintf(
                /* translators: %s: leading figure, e.g. "12 posts translated" */
                __('%s with this plugin so far', 'latw-ai-translation-for-translatepress'),
                $metric['phrase']
            );
        }

        $facts   = self::secondary_clause($usage);
        $summary = $facts
            ? sprintf(
                /* translators: %s: comma-separated usage figures, e.g. "412 translation runs, 12,480 strings" */
                __('%s, no manual copy-pasting. If that matches your experience, would you write it down on wordpress.org? Reviews are the main reason people try this plugin at all.', 'latw-ai-translation-for-translatepress'),
                $facts
            )
            : __('All of it handled in the background, with no manual copy-pasting. If that matches your experience, would you write it down on wordpress.org? Reviews are the main reason people try this plugin at all.', 'latw-ai-translation-for-translatepress');

        $series = $windowed ? self::daily_runs(self::RECENT_WINDOW_DAYS) : array();
        $peak   = $series ? max(1, max($series)) : 1;

        $this->open_notice(16);
        ?>
        <div class="latwaitt-review-body latwaitt-review-body--stacked">
            <div class="latwaitt-review-copy">
                <p class="latwaitt-review-headline"><?php echo esc_html($headline); ?></p>
                <p class="latwaitt-review-text"><?php echo esc_html($summary); ?></p>
            </div>
            <?php if (array_sum($series) > 0) : ?>
                <div class="latwaitt-review-chart" role="img" aria-label="<?php echo esc_attr(sprintf(
                    /* translators: %d: number of days the chart covers */
                    __('Translations per day over the last %d days', 'latw-ai-translation-for-translatepress'),
                    self::RECENT_WINDOW_DAYS
                )); ?>">
                    <?php foreach ($series as $day => $count) : ?>
                        <span class="latwaitt-review-bar"
                              style="height:<?php echo esc_attr(max(4, round(($count / $peak) * 100))); ?>%"
                              title="<?php echo esc_attr(sprintf(
                                  /* translators: 1: date, 2: number of completed translations */
                                  _n('%1$s - %2$s translation', '%1$s - %2$s translations', $count, 'latw-ai-translation-for-translatepress'),
                                  $day,
                                  number_format_i18n($count)
                              )); ?>"></span>
                    <?php endforeach; ?>
                </div>
                <div class="latwaitt-review-chart-legend">
                    <?php /* translators: %d: day number on the chart axis */ ?>
                    <span><?php echo esc_html(sprintf(__('day %d', 'latw-ai-translation-for-translatepress'), 1)); ?></span>
                    <span><?php esc_html_e('translations per day', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php /* translators: %d: day number on the chart axis */ ?>
                    <span><?php echo esc_html(sprintf(__('day %d', 'latw-ai-translation-for-translatepress'), self::RECENT_WINDOW_DAYS)); ?></span>
                </div>
            <?php endif; ?>
            <div class="latwaitt-review-actions latwaitt-review-actions--footer">
                <?php $this->cta_button(__('Leave a review on WordPress.org', 'latw-ai-translation-for-translatepress')); ?>
                <button type="button" class="button latwaitt-review-later"><?php esc_html_e('Maybe later', 'latw-ai-translation-for-translatepress'); ?></button>
                <?php $this->never_link(); ?>
            </div>
        </div>
        <?php
        $this->dismiss_button();
        echo '</div>';
    }

    /**
     * Day 65 - long-run totals, final ask.
     *
     * @param array $usage
     */
    private function render_stage_65($usage) {
        $metric = self::primary_metric($usage);

        $headline = sprintf(
            /* translators: 1: how long the plugin has been running, e.g. "3 months", 2: leading figure, e.g. "214 posts translated" */
            __('%1$s, %2$s. Worth a minute of your time?', 'latw-ai-translation-for-translatepress'),
            self::elapsed_phrase(),
            $metric['phrase']
        );

        // The leading figure plus whatever else this site actually has.
        $tiles = array_merge(
            array(array('value' => $metric['value'], 'label' => $metric['label'])),
            self::secondary_metrics($usage)
        );

        $this->open_notice(65);
        ?>
        <div class="latwaitt-review-body">
            <div class="latwaitt-review-tiles">
                <?php foreach ($tiles as $tile) : ?>
                    <div class="latwaitt-review-tile">
                        <span class="latwaitt-review-tile-value"><?php echo esc_html(number_format_i18n($tile['value'])); ?></span>
                        <span class="latwaitt-review-tile-label"><?php echo esc_html($tile['label']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="latwaitt-review-copy">
                <p class="latwaitt-review-headline latwaitt-review-headline--large"><?php echo esc_html($headline); ?></p>
                <p class="latwaitt-review-text">
                    <?php esc_html_e('You have used the plugin long enough to know where it shines and where it annoys you. Both belong in a review on wordpress.org - one helps other people find it, the other tells me what to fix next.', 'latw-ai-translation-for-translatepress'); ?>
                </p>
                <p class="latwaitt-review-text">
                    <?php esc_html_e('This is the last time this notice appears. - Szymon', 'latw-ai-translation-for-translatepress'); ?>
                </p>
                <div class="latwaitt-review-actions">
                    <?php
                    $this->cta_button(__('Write my review', 'latw-ai-translation-for-translatepress'));
                    $this->never_link();
                    ?>
                </div>
            </div>
        </div>
        <?php
        $this->dismiss_button();
        echo '</div>';
    }
}
