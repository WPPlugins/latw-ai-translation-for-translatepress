<?php
/**
 * Settings -> Logs tab (LATWAITT_Admin::render_logs_tab()), inside the
 * settings screen's .wrap.
 */
if (!defined('ABSPATH')) exit;
?>
    <p class="latwaitt-lead"><?php esc_html_e('Recent translation logs and debug information', 'latw-ai-translation-for-translatepress'); ?></p>

    <div class="latwaitt-card latwaitt-logs-container">
        <div class="latwaitt-logs-file">
            <span class="latwaitt-eyebrow"><?php esc_html_e('Log File:', 'latw-ai-translation-for-translatepress'); ?></span>
            <code><?php echo esc_html($latwaitt_logger->get_log_file()); ?></code>
        </div>

        <?php if (!empty($latwaitt_logs)): ?>
            <div class="latwaitt-log">
                <?php foreach ($latwaitt_logs as $latwaitt_log_line): ?>
                    <?php
                    // Colour by log level.
                    $latwaitt_level = '';
                    if (stripos($latwaitt_log_line, '[ERROR]') !== false) {
                        $latwaitt_level = 'is-error';
                    } elseif (stripos($latwaitt_log_line, '[WARNING]') !== false) {
                        $latwaitt_level = 'is-warning';
                    } elseif (stripos($latwaitt_log_line, '[INFO]') !== false) {
                        $latwaitt_level = 'is-info';
                    } elseif (stripos($latwaitt_log_line, '[DEBUG]') !== false) {
                        $latwaitt_level = 'is-debug';
                    }
                    ?>
                    <div class="latwaitt-log-line <?php echo esc_attr($latwaitt_level); ?>"><?php echo esc_html($latwaitt_log_line); ?></div>
                <?php endforeach; ?>
            </div>

            <p class="description">
                <?php
                /* translators: %d: Number of log entries */
                printf(esc_html__('Showing last %d log entries', 'latw-ai-translation-for-translatepress'), count($latwaitt_logs));
                ?>
            </p>
        <?php else: ?>
            <p class="latwaitt-empty">
                <?php esc_html_e('No logs found. Logs will appear here after translation operations.', 'latw-ai-translation-for-translatepress'); ?>
            </p>
        <?php endif; ?>
    </div>
