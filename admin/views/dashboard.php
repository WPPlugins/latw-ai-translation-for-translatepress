<?php
/**
 * Dashboard View
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * Labels of the key/value rows. The strings keep their trailing colon so the
 * existing translations still apply; the colon is dropped only on screen.
 */
$latwaitt_label = function ($text) {
    return preg_replace('/[\s:：]+$/u', '', $text);
};

// Shares of the last 30 days, for the bar under the total.
$latwaitt_stat_parts = array(
    'completed'  => array((int) $latwaitt_stats['completed'], __('Completed:', 'latw-ai-translation-for-translatepress')),
    'failed'     => array((int) $latwaitt_stats['failed'], __('Failed:', 'latw-ai-translation-for-translatepress')),
    'pending'    => array((int) $latwaitt_stats['queued'], __('Pending:', 'latw-ai-translation-for-translatepress')),
    'processing' => array((int) $latwaitt_stats['in-progress'], __('In progress:', 'latw-ai-translation-for-translatepress')),
);
$latwaitt_stat_sum = array_sum(array_map(function ($part) {
    return $part[0];
}, $latwaitt_stat_parts));

$latwaitt_freemium = LATWAITT()->freemium;
$latwaitt_is_pro   = $latwaitt_freemium->is_pro();
?>

<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Dashboard', 'latw-ai-translation-for-translatepress')); ?>
    <?php LATWAITT_Admin::page_help_buttons(); ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <div class="latwaitt-dashboard">
        <div class="latwaitt-dashboard-grid">
            <?php
            /**
             * Fires at the top of the dashboard card grid.
             *
             * Add-ons add their own cards here — the Pro add-on puts its
             * License Status card back this way.
             */
            do_action('latwaitt_dashboard_cards');
            ?>

            <!-- Tier / upsell. The Pro add-on adds its own License Status card. -->
            <?php if (!$latwaitt_is_pro): ?>
            <div class="latwaitt-card latwaitt-card-pro">
                <h2><?php esc_html_e('Your Plan', 'latw-ai-translation-for-translatepress'); ?></h2>
                <p class="latwaitt-card-pro-title"><?php esc_html_e('Free Version', 'latw-ai-translation-for-translatepress'); ?></p>
                <div class="latwaitt-card-pro-text">
                    <p><?php esc_html_e('Every language your site has is translatable in the free version.', 'latw-ai-translation-for-translatepress'); ?></p>
                    <p><strong><?php esc_html_e('The Pro add-on adds bulk translation, a glossary, a prompt of your own and the newest models from OpenAI, Claude, Gemini and DeepL.', 'latw-ai-translation-for-translatepress'); ?></strong></p>
                </div>
                <a href="<?php echo esc_url($latwaitt_freemium->get_upgrade_url()); ?>" target="_blank"
                   class="button button-primary latwaitt-card-pro-btn"><?php esc_html_e('Upgrade to Pro', 'latw-ai-translation-for-translatepress'); ?> <span aria-hidden="true">→</span></a>
            </div>
            <?php endif; ?>

            <!-- Translation Stats -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Translation Statistics (Last 30 Days)', 'latw-ai-translation-for-translatepress'); ?></h2>
                <div class="latwaitt-metric"><?php echo esc_html(number_format_i18n($latwaitt_stats['total'])); ?></div>
                <div class="latwaitt-metric-label"><?php echo esc_html($latwaitt_label(__('Total Translations:', 'latw-ai-translation-for-translatepress'))); ?></div>
                <div class="latwaitt-bar" aria-hidden="true">
                    <?php if ($latwaitt_stat_sum > 0): ?>
                        <?php foreach ($latwaitt_stat_parts as $latwaitt_part_key => $latwaitt_part): ?>
                            <?php if ($latwaitt_part[0] > 0): ?>
                                <span class="latwaitt-bar-<?php echo esc_attr($latwaitt_part_key); ?>" style="flex-grow:<?php echo (int) $latwaitt_part[0]; ?>;"></span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <dl class="latwaitt-kv">
                    <?php foreach ($latwaitt_stat_parts as $latwaitt_part_key => $latwaitt_part): ?>
                    <div>
                        <dt><span class="latwaitt-dot latwaitt-dot-<?php echo esc_attr($latwaitt_part_key); ?>"></span><?php echo esc_html($latwaitt_label($latwaitt_part[1])); ?></dt>
                        <dd><?php echo esc_html(number_format_i18n($latwaitt_part[0])); ?></dd>
                    </div>
                    <?php endforeach; ?>
                </dl>
            </div>

            <!-- Cost Stats -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Cost Statistics', 'latw-ai-translation-for-translatepress'); ?></h2>
                <?php // A job costs fractions of a cent, so anything under $0.01 gets four decimals instead of reading $0.00. ?>
                <div class="latwaitt-metric">$<?php echo esc_html(number_format_i18n($latwaitt_monthly_cost, ($latwaitt_monthly_cost > 0 && $latwaitt_monthly_cost < 0.01) ? 4 : 2)); ?></div>
                <div class="latwaitt-metric-label"><?php echo esc_html($latwaitt_label(__('This Month:', 'latw-ai-translation-for-translatepress'))); ?></div>
                <dl class="latwaitt-kv">
                    <div>
                        <dt><?php echo esc_html($latwaitt_label(__('Last 30 Days:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd>$<?php echo esc_html(number_format_i18n($latwaitt_stats['total_cost'], ($latwaitt_stats['total_cost'] > 0 && $latwaitt_stats['total_cost'] < 0.01) ? 4 : 2)); ?></dd>
                    </div>
                    <div>
                        <dt><?php echo esc_html($latwaitt_label(__('Total Tokens Used:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd><?php echo esc_html(number_format_i18n($latwaitt_stats['total_tokens'])); ?></dd>
                    </div>
                    <?php if (!empty($latwaitt_stats['total_characters'])): ?>
                    <div>
                        <dt><?php echo esc_html($latwaitt_label(__('Characters Machine-Translated:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd><?php echo esc_html(number_format_i18n($latwaitt_stats['total_characters'])); ?></dd>
                    </div>
                    <?php endif; ?>
                </dl>
                <?php if (LATWAITT_Cloud_Connection::is_connected()): ?>
                    <?php echo wp_kses_post(LATWAITT_Cloud::managed_notice_html(__('Translations by LATW Cloud are billed in LATW Cloud and are not counted here. Their costs and the budget limits are in LATW Cloud.', 'latw-ai-translation-for-translatepress'), 'overview')); ?>
                <?php endif; ?>
            </div>

            <!-- Queue Status -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Queue Status', 'latw-ai-translation-for-translatepress'); ?></h2>
                <div class="latwaitt-metric"><?php echo esc_html(number_format_i18n($latwaitt_queue_status['pending'])); ?></div>
                <div class="latwaitt-metric-label"><?php echo esc_html($latwaitt_label(__('Pending:', 'latw-ai-translation-for-translatepress'))); ?></div>
                <dl class="latwaitt-kv">
                    <div>
                        <dt><span class="latwaitt-dot latwaitt-dot-processing<?php echo $latwaitt_queue_status['in_progress'] > 0 ? ' is-live' : ''; ?>"></span><?php echo esc_html($latwaitt_label(__('In Progress:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd><?php echo esc_html(number_format_i18n($latwaitt_queue_status['in_progress'])); ?></dd>
                    </div>
                </dl>
            </div>

            <!-- WP Cron Health -->
            <?php if (!$latwaitt_cron_health['needed']) : ?>
            <div class="latwaitt-card" id="latwaitt-cron-health">
                <h2><?php esc_html_e('WP-Cron Health', 'latw-ai-translation-for-translatepress'); ?></h2>
                <p class="latwaitt-status-active">
                    <span class="dashicons dashicons-yes-alt"></span>
                    <?php esc_html_e('Not needed with LATW Cloud', 'latw-ai-translation-for-translatepress'); ?>
                </p>
                <p class="description"><?php esc_html_e('LATW Cloud translates on its own servers and writes the results back through the WordPress REST API, so this site does not run a background cron for translations.', 'latw-ai-translation-for-translatepress'); ?></p>
            </div>
            <?php else : ?>
            <?php
            $latwaitt_cron_status_class = array(
                'ok'      => 'latwaitt-status-active',
                'waiting' => 'latwaitt-status-free',
                'warning' => 'latwaitt-status-warning',
                'error'   => 'latwaitt-status-error',
            );
            $latwaitt_cron_dashicon = array(
                'ok'      => 'dashicons-yes-alt',
                'waiting' => 'dashicons-clock',
                'warning' => 'dashicons-warning',
                'error'   => 'dashicons-dismiss',
            );
            $latwaitt_cron_s = $latwaitt_cron_health['status'];
            ?>
            <div class="latwaitt-card latwaitt-card-cron" id="latwaitt-cron-health">
                <h2><?php esc_html_e('WP-Cron Health', 'latw-ai-translation-for-translatepress'); ?></h2>
                <p class="<?php echo esc_attr($latwaitt_cron_status_class[$latwaitt_cron_s]); ?>">
                    <span class="dashicons <?php echo esc_attr($latwaitt_cron_dashicon[$latwaitt_cron_s]); ?>"></span>
                    <?php
                    if ($latwaitt_cron_s === 'ok') {
                        esc_html_e('Cron is working correctly', 'latw-ai-translation-for-translatepress');
                    } elseif ($latwaitt_cron_s === 'waiting') {
                        esc_html_e('Waiting for WP-Cron to run', 'latw-ai-translation-for-translatepress');
                    } elseif ($latwaitt_cron_health['stalled']) {
                        esc_html_e('WP-Cron is not running on this site', 'latw-ai-translation-for-translatepress');
                    } elseif ($latwaitt_cron_s === 'warning') {
                        esc_html_e('Cron may be restricted on this host', 'latw-ai-translation-for-translatepress');
                    } else {
                        esc_html_e('Cron is not scheduled or not running', 'latw-ai-translation-for-translatepress');
                    }
                    ?>
                </p>
                <dl class="latwaitt-kv">
                    <div>
                        <dt><code>DISABLE_WP_CRON</code></dt>
                        <dd>
                            <?php if ($latwaitt_cron_health['disabled_wp_cron']) : ?>
                                <strong class="latwaitt-text-error"><?php esc_html_e('Yes — WP-Cron disabled in wp-config.php', 'latw-ai-translation-for-translatepress'); ?></strong>
                            <?php else : ?>
                                <?php esc_html_e('No', 'latw-ai-translation-for-translatepress'); ?>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt><code>ALTERNATE_WP_CRON</code></dt>
                        <dd>
                            <?php echo $latwaitt_cron_health['alternate_wp_cron']
                                ? esc_html__('Yes', 'latw-ai-translation-for-translatepress')
                                : esc_html__('No', 'latw-ai-translation-for-translatepress'); ?>
                        </dd>
                    </div>
                    <div>
                        <dt><?php echo esc_html($latwaitt_label(__('Next scheduled run:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd>
                            <?php if ($latwaitt_cron_health['next_scheduled']) : ?>
                                <?php echo esc_html(human_time_diff($latwaitt_cron_health['next_scheduled'], time())); ?>
                                <?php if ($latwaitt_cron_health['next_scheduled'] < time()) : ?>
                                    <strong class="latwaitt-text-error">
                                        (<?php esc_html_e('overdue!', 'latw-ai-translation-for-translatepress'); ?>)</strong>
                                <?php else : ?>
                                    (<?php esc_html_e('from now', 'latw-ai-translation-for-translatepress'); ?>)
                                <?php endif; ?>
                            <?php else : ?>
                                <strong class="latwaitt-text-error"><?php esc_html_e('Not scheduled!', 'latw-ai-translation-for-translatepress'); ?></strong>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt><?php echo esc_html($latwaitt_label(__('Last ran:', 'latw-ai-translation-for-translatepress'))); ?></dt>
                        <dd>
                            <?php if ($latwaitt_cron_health['last_ran']) : ?>
                                <?php echo esc_html(human_time_diff($latwaitt_cron_health['last_ran'], time())); ?>
                                <?php esc_html_e('ago', 'latw-ai-translation-for-translatepress'); ?>
                                <?php if ((time() - $latwaitt_cron_health['last_ran']) > 10 * MINUTE_IN_SECONDS) : ?>
                                    <strong class="latwaitt-text-error">
                                        (<?php esc_html_e('too long ago', 'latw-ai-translation-for-translatepress'); ?>)</strong>
                                <?php endif; ?>
                            <?php else : ?>
                                <em><?php esc_html_e('Never recorded (cron has not fired yet)', 'latw-ai-translation-for-translatepress'); ?></em>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <?php if ($latwaitt_cron_health['last_manual']) : ?>
                    <div>
                        <dt><?php esc_html_e('Last manual check', 'latw-ai-translation-for-translatepress'); ?></dt>
                        <dd>
                            <?php echo esc_html(human_time_diff($latwaitt_cron_health['last_manual'], time())); ?>
                            <?php esc_html_e('ago', 'latw-ai-translation-for-translatepress'); ?>
                        </dd>
                    </div>
                    <?php endif; ?>
                </dl>
                <?php if ($latwaitt_cron_s === 'waiting') : ?>
                    <p class="description"><?php esc_html_e('WP-Cron has not run the translation queue recently. It runs when someone visits the site, so this usually clears up within a minute. If it does not, this card will say so.', 'latw-ai-translation-for-translatepress'); ?></p>
                <?php endif; ?>

                <!-- Server cron setup -->
                <?php $latwaitt_cli_cmd = 'wp latwaitt run'; ?>
                <div class="latwaitt-cron-setup">
                    <h3><?php esc_html_e('Run the queue from a server cron job', 'latw-ai-translation-for-translatepress'); ?></h3>
                    <p class="description">
                        <?php esc_html_e('You can manually process the translation queue by running the WP-CLI command below.', 'latw-ai-translation-for-translatepress'); ?>
                    </p>

                    <p class="latwaitt-cron-setup-label"><strong><?php esc_html_e('WP-CLI:', 'latw-ai-translation-for-translatepress'); ?></strong></p>
                    <div class="latwaitt-copy-row">
                        <code class="latwaitt-copy-target"><?php echo esc_html($latwaitt_cli_cmd); ?></code>
                        <button type="button" class="button latwaitt-copy-btn"><?php esc_html_e('Copy', 'latw-ai-translation-for-translatepress'); ?></button>
                    </div>
                </div>

                <?php if (in_array($latwaitt_cron_s, array('warning', 'error'), true)) : ?>
                    <?php $latwaitt_advanced_url = admin_url('admin.php?page=latwaitt-settings&tab=advanced'); ?>
                    <div class="latwaitt-callout latwaitt-callout-warning">
                        <?php if ($latwaitt_cron_health['stalled']) : ?>
                            <p><strong><?php esc_html_e('What this means:', 'latw-ai-translation-for-translatepress'); ?></strong>
                                <?php if ($latwaitt_cron_health['disabled_wp_cron']) : ?>
                                    <?php esc_html_e('DISABLE_WP_CRON is set to true in your wp-config.php and no server cron job is running wp-cron.php, so queued translations are not processed on their own.', 'latw-ai-translation-for-translatepress'); ?>
                                <?php else : ?>
                                    <?php esc_html_e('The translation queue has been waiting for WP-Cron for a few minutes, but WP-Cron has not run it. Some hosts and sandboxes (such as WordPress Playground) block the request WordPress uses to start WP-Cron.', 'latw-ai-translation-for-translatepress'); ?>
                                <?php endif; ?>
                            </p>
                            <p><?php esc_html_e('Solution: configure a real server cron job to trigger wp-cron.php every minute.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php elseif ($latwaitt_cron_health['disabled_wp_cron']) : ?>
                            <p><strong><?php esc_html_e('What this means:', 'latw-ai-translation-for-translatepress'); ?></strong>
                                <?php esc_html_e('DISABLE_WP_CRON is set to true in your wp-config.php. This is common on hosts like GoDaddy that restrict WP-Cron. Automatic response checking will not work unless you have a real server cron job running wp-cron.php (e.g. every minute).', 'latw-ai-translation-for-translatepress'); ?>
                            </p>
                        <?php elseif ($latwaitt_cron_health['is_overdue']) : ?>
                            <p><strong><?php esc_html_e('What this means:', 'latw-ai-translation-for-translatepress'); ?></strong>
                                <?php esc_html_e('WP-Cron is scheduled but appears to be overdue. This can happen on low-traffic sites (WP-Cron only fires when someone visits the site) or when the host limits cron execution frequency.', 'latw-ai-translation-for-translatepress'); ?>
                            </p>
                            <p><?php esc_html_e('Solution: configure a real server cron job to trigger wp-cron.php every minute, or increase site traffic.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php else : ?>
                            <p><?php esc_html_e('WP-Cron appears to be disabled. Automatic background translation checking may not work.', 'latw-ai-translation-for-translatepress'); ?></p>
                        <?php endif; ?>
                        <p class="latwaitt-callout-foot">
                            <strong><?php esc_html_e('Workaround:', 'latw-ai-translation-for-translatepress'); ?></strong>
                            <?php if ($latwaitt_cron_health['stalled']) : ?>
                                <?php esc_html_e('Until then, use the "Process queue now" button at the top of every plugin screen to send queued translations and collect the finished ones.', 'latw-ai-translation-for-translatepress'); ?>
                            <?php else : ?>
                            <?php
                            printf(
                                wp_kses(
                                    /* translators: %s: link to Settings > Advanced */
                                    __('Enable <a href="%s"><strong>Manual Check Responses</strong></a> in Settings &rarr; Advanced. This adds a button on the Pages screen so you can manually trigger response checking whenever you need it — no cron required.', 'latw-ai-translation-for-translatepress'),
                                    array('a' => array('href' => array()), 'strong' => array())
                                ),
                                esc_url($latwaitt_advanced_url)
                            );
                            ?>
                            <?php endif; ?>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Review invitation -->
            <?php
            if (class_exists('LATWAITT_Review_Notice')) {
                LATWAITT_Review_Notice::render_dashboard_card();
            }
            ?>
        </div>
    </div>
</div>
