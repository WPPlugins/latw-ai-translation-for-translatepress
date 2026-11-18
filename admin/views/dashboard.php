<?php
/**
 * Dashboard View
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}
?>

<div class="wrap">
    <h1><?php echo wp_kses_post(LATWAITT_Admin::logo_html()); ?><?php esc_html_e('LATW AI Translation for TranslatePress', 'latw-ai-translation-for-translatepress'); ?></h1>

    <div class="latwaitt-dashboard">
        <div class="latwaitt-dashboard-grid">
            <!-- Tier / upsell. The Pro add-on adds its own License Status card. -->
            <?php
            $latwaitt_freemium = LATWAITT()->freemium;
            $latwaitt_is_pro   = $latwaitt_freemium->is_pro();
            ?>
            <?php if (!$latwaitt_is_pro): ?>
            <div class="latwaitt-card latwaitt-card-free">
                <h2><?php esc_html_e('Your Plan', 'latw-ai-translation-for-translatepress'); ?></h2>
                <p class="latwaitt-status-free">
                    <span class="dashicons dashicons-info"></span>
                    <?php esc_html_e('Free Version', 'latw-ai-translation-for-translatepress'); ?>
                </p>
                <div class="latwaitt-free-info">
                    <p><?php esc_html_e('Every language your site has is translatable in the free version.', 'latw-ai-translation-for-translatepress'); ?></p>
                    <p><strong><?php esc_html_e('The Pro add-on adds bulk translation, a glossary, a prompt of your own and the newest models from OpenAI, Claude, Gemini and DeepL.', 'latw-ai-translation-for-translatepress'); ?></strong></p>
                </div>
                <p>
                    <a href="<?php echo esc_url($latwaitt_freemium->get_upgrade_url()); ?>" target="_blank" class="button button-primary"><?php esc_html_e('Upgrade to Pro', 'latw-ai-translation-for-translatepress'); ?></a>
                </p>
            </div>
            <?php endif; ?>

            <!-- Translation Stats -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Translation Statistics (Last 30 Days)', 'latw-ai-translation-for-translatepress'); ?></h2>
                <table class="widefat">
                    <tr>
                        <td><?php esc_html_e('Total Translations:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['total'])); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Completed:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['completed'])); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Failed:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['failed'])); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Pending:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['queued'])); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('In progress:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['in-progress'])); ?></strong></td>
                    </tr>
                </table>
            </div>

            <!-- Cost Stats -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Cost Statistics', 'latw-ai-translation-for-translatepress'); ?></h2>
                <?php if (LATWAITT_Cloud_Connection::is_connected()): ?>
                    <?php echo wp_kses_post(LATWAITT_Cloud::managed_notice_html(__('Translations by LATW Cloud are billed in LATW Cloud and are not counted here. Their costs and the budget limits are in LATW Cloud.', 'latw-ai-translation-for-translatepress'), 'overview')); ?>
                <?php endif; ?>
                <?php // A job costs fractions of a cent, so anything under $0.01 gets four decimals instead of reading $0.00. ?>
                <table class="widefat">
                    <tr>
                        <td><?php esc_html_e('This Month:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong>$<?php echo esc_html(number_format_i18n($latwaitt_monthly_cost, ($latwaitt_monthly_cost > 0 && $latwaitt_monthly_cost < 0.01) ? 4 : 2)); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Last 30 Days:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong>$<?php echo esc_html(number_format_i18n($latwaitt_stats['total_cost'], ($latwaitt_stats['total_cost'] > 0 && $latwaitt_stats['total_cost'] < 0.01) ? 4 : 2)); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Total Tokens Used:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['total_tokens'])); ?></strong></td>
                    </tr>
                    <?php if (!empty($latwaitt_stats['total_characters'])): ?>
                    <tr>
                        <td><?php esc_html_e('Characters Machine-Translated:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_stats['total_characters'])); ?></strong></td>
                    </tr>
                    <?php endif; ?>
                </table>
            </div>

            <!-- Queue Status -->
            <div class="latwaitt-card">
                <h2><?php esc_html_e('Queue Status', 'latw-ai-translation-for-translatepress'); ?></h2>
                <table class="widefat">
                    <tr>
                        <td><?php esc_html_e('Pending:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_queue_status['pending'])); ?></strong></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('In Progress:', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td><strong><?php echo esc_html(number_format_i18n($latwaitt_queue_status['in_progress'])); ?></strong></td>
                    </tr>
                </table>
            </div>

        <!-- WP Cron Health -->
        <?php if (!$latwaitt_cron_health['needed']) : ?>
        <div class="latwaitt-card">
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
            'warning' => 'latwaitt-status-warning',
            'error'   => 'latwaitt-status-error',
        );
        $latwaitt_cron_dashicon = array(
            'ok'      => 'dashicons-yes-alt',
            'warning' => 'dashicons-warning',
            'error'   => 'dashicons-dismiss',
        );
        $latwaitt_cron_s = $latwaitt_cron_health['status'];
        ?>
        <div class="latwaitt-card">
            <h2><?php esc_html_e('WP-Cron Health', 'latw-ai-translation-for-translatepress'); ?></h2>
            <p class="<?php echo esc_attr( $latwaitt_cron_status_class[ $latwaitt_cron_s ] ); ?>">
                <span class="dashicons <?php echo esc_attr( $latwaitt_cron_dashicon[ $latwaitt_cron_s ] ); ?>"></span>
                <?php
                if ( $latwaitt_cron_s === 'ok' ) {
                    esc_html_e( 'Cron is working correctly', 'latw-ai-translation-for-translatepress' );
                } elseif ( $latwaitt_cron_s === 'warning' ) {
                    esc_html_e( 'Cron may be restricted on this host', 'latw-ai-translation-for-translatepress' );
                } else {
                    esc_html_e( 'Cron is not scheduled or not running', 'latw-ai-translation-for-translatepress' );
                }
                ?>
            </p>
            <table class="widefat">
                <tr>
                    <td><?php esc_html_e( 'DISABLE_WP_CRON:', 'latw-ai-translation-for-translatepress' ); ?></td>
                    <td>
                        <?php if ( $latwaitt_cron_health['disabled_wp_cron'] ) : ?>
                            <strong style="color:#d63638;"><?php esc_html_e( 'Yes — WP-Cron disabled in wp-config.php', 'latw-ai-translation-for-translatepress' ); ?></strong>
                        <?php else : ?>
                            <?php esc_html_e( 'No', 'latw-ai-translation-for-translatepress' ); ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'ALTERNATE_WP_CRON:', 'latw-ai-translation-for-translatepress' ); ?></td>
                    <td>
                        <?php echo $latwaitt_cron_health['alternate_wp_cron']
                            ? esc_html__( 'Yes', 'latw-ai-translation-for-translatepress' )
                            : esc_html__( 'No', 'latw-ai-translation-for-translatepress' ); ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Next scheduled run:', 'latw-ai-translation-for-translatepress' ); ?></td>
                    <td>
                        <?php if ( $latwaitt_cron_health['next_scheduled'] ) : ?>
                            <?php echo esc_html( human_time_diff( $latwaitt_cron_health['next_scheduled'], time() ) ); ?>
                            <?php if ( $latwaitt_cron_health['next_scheduled'] < time() ) : ?>
                                <strong style="color:#d63638;"> (<?php esc_html_e( 'overdue!', 'latw-ai-translation-for-translatepress' ); ?>)</strong>
                            <?php else : ?>
                                (<?php esc_html_e( 'from now', 'latw-ai-translation-for-translatepress' ); ?>)
                            <?php endif; ?>
                        <?php else : ?>
                            <strong style="color:#d63638;"><?php esc_html_e( 'Not scheduled!', 'latw-ai-translation-for-translatepress' ); ?></strong>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td><?php esc_html_e( 'Last ran:', 'latw-ai-translation-for-translatepress' ); ?></td>
                    <td>
                        <?php if ( $latwaitt_cron_health['last_ran'] ) : ?>
                            <?php echo esc_html( human_time_diff( $latwaitt_cron_health['last_ran'], time() ) ); ?>
                            <?php esc_html_e( 'ago', 'latw-ai-translation-for-translatepress' ); ?>
                            <?php if ( ( time() - $latwaitt_cron_health['last_ran'] ) > 10 * MINUTE_IN_SECONDS ) : ?>
                                <strong style="color:#d63638;"> (<?php esc_html_e( 'too long ago', 'latw-ai-translation-for-translatepress' ); ?>)</strong>
                            <?php endif; ?>
                        <?php else : ?>
                            <em><?php esc_html_e( 'Never recorded (cron has not fired yet)', 'latw-ai-translation-for-translatepress' ); ?></em>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>

            <!-- Server cron setup -->
            <?php
            $latwaitt_cli_cmd = 'wp latwaitt run';
            ?>
            <div class="latwaitt-cron-setup" style="margin-top:14px;padding-top:12px;border-top:1px solid #e2e4e7;">
                <h3 style="margin:0 0 4px;"><?php esc_html_e( 'Run the queue from a server cron job', 'latw-ai-translation-for-translatepress' ); ?></h3>
                <p class="description" style="margin:0 0 10px;">
                    <?php esc_html_e( 'You can manually process the translation queue by running the WP-CLI command below.', 'latw-ai-translation-for-translatepress' ); ?>
                </p>

                <p style="margin:0 0 4px;"><strong><?php esc_html_e( 'WP-CLI:', 'latw-ai-translation-for-translatepress' ); ?></strong></p>
                <div class="latwaitt-copy-row" style="display:flex;gap:6px;align-items:center;margin-bottom:6px;">
                    <code class="latwaitt-copy-target" style="flex:1;padding:8px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:3px;overflow-x:auto;white-space:nowrap;"><?php echo esc_html( $latwaitt_cli_cmd ); ?></code>
                    <button type="button" class="button latwaitt-copy-btn"><?php esc_html_e( 'Copy', 'latw-ai-translation-for-translatepress' ); ?></button>
                </div>
            </div>

            <?php if ( $latwaitt_cron_s !== 'ok' ) : ?>
                <?php $latwaitt_advanced_url = admin_url( 'admin.php?page=latwaitt-settings&tab=advanced' ); ?>
                <div class="latwaitt-notice-box" style="margin-top:10px;padding:10px;background:#fff3cd;border-left:4px solid #ffc107;">
                    <?php if ( $latwaitt_cron_health['disabled_wp_cron'] ) : ?>
                        <p><strong><?php esc_html_e( 'What this means:', 'latw-ai-translation-for-translatepress' ); ?></strong>
                        <?php esc_html_e( 'DISABLE_WP_CRON is set to true in your wp-config.php. This is common on hosts like GoDaddy that restrict WP-Cron. Automatic response checking will not work unless you have a real server cron job running wp-cron.php (e.g. every minute).', 'latw-ai-translation-for-translatepress' ); ?></p>
                    <?php elseif ( $latwaitt_cron_health['is_overdue'] ) : ?>
                        <p><strong><?php esc_html_e( 'What this means:', 'latw-ai-translation-for-translatepress' ); ?></strong>
                        <?php esc_html_e( 'WP-Cron is scheduled but appears to be overdue. This can happen on low-traffic sites (WP-Cron only fires when someone visits the site) or when the host limits cron execution frequency.', 'latw-ai-translation-for-translatepress' ); ?></p>
                        <p><?php esc_html_e( 'Solution: configure a real server cron job to trigger wp-cron.php every minute, or increase site traffic.', 'latw-ai-translation-for-translatepress' ); ?></p>
                    <?php else : ?>
                        <p><?php esc_html_e( 'WP-Cron appears to be disabled. Automatic background translation checking may not work.', 'latw-ai-translation-for-translatepress' ); ?></p>
                    <?php endif; ?>
                    <p style="margin-top:8px;padding-top:8px;border-top:1px solid #e0c050;">
                        <strong><?php esc_html_e( 'Workaround:', 'latw-ai-translation-for-translatepress' ); ?></strong>
                        <?php
                        printf(
                            wp_kses(
                                /* translators: %s: link to Settings > Advanced */
                                __( 'Enable <a href="%s"><strong>Manual Check Responses</strong></a> in Settings &rarr; Advanced. This adds a button on the Pages screen so you can manually trigger response checking whenever you need it — no cron required.', 'latw-ai-translation-for-translatepress' ),
                                array( 'a' => array( 'href' => array() ), 'strong' => array() )
                            ),
                            esc_url( $latwaitt_advanced_url )
                        );
                        ?>
                    </p>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php
        if (class_exists('LATWAITT_Review_Notice')) {
            LATWAITT_Review_Notice::render_dashboard_card();
        }

        /**
         * Fires at the end of the dashboard card grid.
         *
         * Add-ons append their own cards here — the Pro add-on puts its
         * License Status card back this way.
         */
        do_action('latwaitt_dashboard_cards');
        ?>
        </div>
    </div>
</div>
