<?php
/**
 * Shared "Active Translation Queue" table partial.
 *
 * Expected variables (set by the including view):
 *  - $latwaitt_queue_items       array
 *  - $latwaitt_queue_data        array { total, total_pages, current_page, per_page }
 *  - $latwaitt_active_languages  array<string,array{native_name:string,...}>
 *  - $latwaitt_queue_paged       int
 *  - $latwaitt_queue_base_url    string   Pagination base URL (already filtered).
 */
if (!defined('ABSPATH')) exit;

if (empty($latwaitt_queue_items)) {
    return;
}
?>
<div class="latwaitt-queue-section">
    <div class="latwaitt-section-head">
        <span class="latwaitt-dot latwaitt-dot-processing is-live"></span>
        <h2><?php esc_html_e('Active Translation Queue', 'latw-ai-translation-for-translatepress'); ?></h2>
        <span class="latwaitt-count"><?php echo esc_html(number_format_i18n(isset($latwaitt_queue_data['total']) ? (int) $latwaitt_queue_data['total'] : count($latwaitt_queue_items))); ?></span>
    </div>
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th><?php esc_html_e('Item', 'latw-ai-translation-for-translatepress'); ?></th>
                <th><?php esc_html_e('Type', 'latw-ai-translation-for-translatepress'); ?></th>
                <th><?php esc_html_e('Target Language', 'latw-ai-translation-for-translatepress'); ?></th>
                <th><?php esc_html_e('Status', 'latw-ai-translation-for-translatepress'); ?></th>
                <th><?php esc_html_e('Scheduled', 'latw-ai-translation-for-translatepress'); ?></th>
                <th><?php esc_html_e('Actions', 'latw-ai-translation-for-translatepress'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($latwaitt_queue_items as $latwaitt_item):
                $latwaitt_el_type = isset($latwaitt_item['element_type']) ? $latwaitt_item['element_type'] : 'trp_page_job';
                $latwaitt_type_label = $latwaitt_item['post_type'];
                if ($latwaitt_el_type === 'trp_gettext_job') {
                    $latwaitt_type_label = __('Gettext batch', 'latw-ai-translation-for-translatepress');
                } elseif ($latwaitt_el_type === 'trp_string_job') {
                    $latwaitt_type_label = __('String batch', 'latw-ai-translation-for-translatepress');
                }
            ?>
            <tr>
                <td>
                    <?php if (LATWAITT_Queue::is_string_job($latwaitt_el_type)): ?>
                        <button type="button" class="button button-small latwaitt-string-batch-link"
                                data-translation-id="<?php echo (int) $latwaitt_item['translation_id']; ?>">
                            <strong><?php echo esc_html($latwaitt_item['post_title']); ?></strong>
                        </button>
                    <?php else: ?>
                        <strong><?php echo esc_html($latwaitt_item['post_title']); ?></strong>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html($latwaitt_type_label); ?></td>
                <td>
                    <?php
                    $latwaitt_lang_name = isset($latwaitt_active_languages[$latwaitt_item['target_lang']])
                        ? $latwaitt_active_languages[$latwaitt_item['target_lang']]['display_name']
                        : $latwaitt_item['target_lang'];
                    echo esc_html($latwaitt_lang_name);
                    ?>
                </td>
                <td>
                    <?php if ($latwaitt_item['status'] === 'requested'): ?>
                        <span class="latwaitt-status latwaitt-status-waiting"><?php esc_html_e('Waiting to be prepared', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php elseif ($latwaitt_item['status'] === 'pending'): ?>
                        <span class="latwaitt-status latwaitt-status-waiting"><?php esc_html_e('Waiting...', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php elseif ($latwaitt_item['status'] === 'preparing'): ?>
                        <span class="latwaitt-status latwaitt-status-waiting"><?php esc_html_e('Preparing...', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php elseif ($latwaitt_item['status'] === 'queued'): ?>
                        <span class="latwaitt-status latwaitt-status-pending"><?php esc_html_e('Queued', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php elseif ($latwaitt_item['status'] === 'in_progress'): ?>
                        <span class="latwaitt-status latwaitt-status-processing"><?php esc_html_e('Translating...', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php elseif ($latwaitt_item['status'] === 'cloud'): ?>
                        <span class="latwaitt-status latwaitt-status-processing"><?php esc_html_e('In LATW Cloud', 'latw-ai-translation-for-translatepress'); ?></span>
                    <?php else: ?>
                        <span class="latwaitt-status"><?php echo esc_html($latwaitt_item['status']); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html(wp_date('Y-m-d H:i:s', $latwaitt_item['scheduled'])); ?></td>
                <td>
                    <?php if (in_array($latwaitt_item['status'], array('requested', 'pending', 'preparing', 'queued', 'in_progress', 'cloud'), true)): ?>
                        <button class="button button-small latwaitt-cancel-translation"
                                data-translation-id="<?php echo esc_attr($latwaitt_item['translation_id']); ?>"
                                data-cloud="<?php echo $latwaitt_item['status'] === 'cloud' ? '1' : '0'; ?>">
                            <?php esc_html_e('Cancel', 'latw-ai-translation-for-translatepress'); ?>
                        </button>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!empty($latwaitt_queue_data['total_pages']) && $latwaitt_queue_data['total_pages'] > 1): ?>
    <div class="tablenav bottom">
        <div class="tablenav-pages">
            <?php
            $latwaitt_qtotal_pages = (int) $latwaitt_queue_data['total_pages'];
            $latwaitt_qcurrent     = (int) $latwaitt_queue_paged;
            $latwaitt_qbase        = isset($latwaitt_queue_base_url) ? $latwaitt_queue_base_url : add_query_arg(array(), '');
            ?>
            <span class="displaying-num">
                <?php echo esc_html(sprintf(
                    /* translators: %d: number of items */
                    _n('%d item', '%d items', $latwaitt_queue_data['total'], 'latw-ai-translation-for-translatepress'),
                    $latwaitt_queue_data['total']
                )); ?>
            </span>
            <span class="pagination-links">
                <?php if ($latwaitt_qcurrent > 1): ?>
                    <a class="first-page button" href="<?php echo esc_url(add_query_arg('queue_paged', 1, $latwaitt_qbase)); ?>">«</a>
                    <a class="prev-page button" href="<?php echo esc_url(add_query_arg('queue_paged', $latwaitt_qcurrent - 1, $latwaitt_qbase)); ?>">‹</a>
                <?php else: ?>
                    <span class="first-page button disabled">«</span>
                    <span class="prev-page button disabled">‹</span>
                <?php endif; ?>
                <span class="paging-input">
                    <?php echo esc_html($latwaitt_qcurrent); ?> <?php esc_html_e('of', 'latw-ai-translation-for-translatepress'); ?> <span class="total-pages"><?php echo esc_html($latwaitt_qtotal_pages); ?></span>
                </span>
                <?php if ($latwaitt_qcurrent < $latwaitt_qtotal_pages): ?>
                    <a class="next-page button" href="<?php echo esc_url(add_query_arg('queue_paged', $latwaitt_qcurrent + 1, $latwaitt_qbase)); ?>">›</a>
                    <a class="last-page button" href="<?php echo esc_url(add_query_arg('queue_paged', $latwaitt_qtotal_pages, $latwaitt_qbase)); ?>">»</a>
                <?php else: ?>
                    <span class="next-page button disabled">›</span>
                    <span class="last-page button disabled">»</span>
                <?php endif; ?>
            </span>
        </div>
    </div>
    <?php endif; ?>
</div>
