<?php
if (!defined('ABSPATH')) exit;
?>
<div class="wrap">
    <h1><?php echo wp_kses_post(LATWAITT_Admin::logo_html()); ?><?php esc_html_e('System Logs', 'latw-ai-translation-for-translatepress'); ?></h1>
    <p><?php esc_html_e('Recent translation logs and debug information', 'latw-ai-translation-for-translatepress'); ?></p>

    <div class="latwaitt-logs-container" style="background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; margin-top: 20px;">
        <?php if (!empty($latwaitt_logs)): ?>
            <div style="margin-bottom: 15px;">
                <strong><?php esc_html_e('Log File:', 'latw-ai-translation-for-translatepress'); ?></strong>
                <code><?php echo esc_html($latwaitt_logger->get_log_file()); ?></code>
            </div>

            <div style="background: #23282d; color: #f8f9fa; padding: 15px; font-family: 'Courier New', monospace; font-size: 12px; overflow-x: auto; max-height: 600px; overflow-y: auto; border-radius: 4px;">
                <?php foreach ($latwaitt_logs as $latwaitt_log_line): ?>
                    <?php
                    // Color code log levels
                    $latwaitt_color = '';
                    if (stripos($latwaitt_log_line, '[ERROR]') !== false) {
                        $latwaitt_color = '#ff6b6b';
                    } elseif (stripos($latwaitt_log_line, '[WARNING]') !== false) {
                        $latwaitt_color = '#ffd93d';
                    } elseif (stripos($latwaitt_log_line, '[INFO]') !== false) {
                        $latwaitt_color = '#6bcf7f';
                    } elseif (stripos($latwaitt_log_line, '[DEBUG]') !== false) {
                        $latwaitt_color = '#95a5a6';
                    }
                    ?>
                    <div<?php echo $latwaitt_color !== '' ? ' style="color: ' . esc_attr($latwaitt_color) . ';"' : ''; ?>><?php echo esc_html($latwaitt_log_line); ?></div>
                <?php endforeach; ?>
            </div>

            <div style="margin-top: 15px;">
                <p class="description">
                    <?php
                    /* translators: %d: Number of log entries */
                    printf(esc_html__('Showing last %d log entries', 'latw-ai-translation-for-translatepress'), count($latwaitt_logs));
                    ?>
                </p>
            </div>
        <?php else: ?>
            <p style="color: #666; font-style: italic;">
                <?php esc_html_e('No logs found. Logs will appear here after translation operations.', 'latw-ai-translation-for-translatepress'); ?>
            </p>
            <p class="description">
                <?php esc_html_e('Log File:', 'latw-ai-translation-for-translatepress'); ?>
                <code><?php echo esc_html($latwaitt_logger->get_log_file()); ?></code>
            </p>
        <?php endif; ?>
    </div>
</div>
