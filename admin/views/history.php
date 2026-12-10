<?php
if (!defined('ABSPATH')) exit;

$latwaitt_rows        = $latwaitt_history['rows'];
$latwaitt_total       = $latwaitt_history['total'];
$latwaitt_total_pages = $latwaitt_history['total_pages'];
$latwaitt_cur_page    = $latwaitt_history['current_page'];

$latwaitt_base_args = array('page' => 'latwaitt-history');
$latwaitt_first_url = add_query_arg(array_merge($latwaitt_base_args, array('paged' => 1)), admin_url('admin.php'));
$latwaitt_prev_url  = add_query_arg(array_merge($latwaitt_base_args, array('paged' => max(1, $latwaitt_cur_page - 1))), admin_url('admin.php'));
$latwaitt_next_url  = add_query_arg(array_merge($latwaitt_base_args, array('paged' => min($latwaitt_total_pages, $latwaitt_cur_page + 1))), admin_url('admin.php'));
$latwaitt_last_url  = add_query_arg(array_merge($latwaitt_base_args, array('paged' => $latwaitt_total_pages)), admin_url('admin.php'));
?>
<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Translation History', 'latw-ai-translation-for-translatepress')); ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <?php if (empty($latwaitt_rows)): ?>
        <div class="notice notice-info"><p><?php esc_html_e('No translation records found.', 'latw-ai-translation-for-translatepress'); ?></p></div>
    <?php else: ?>

    <!-- Pagination Top -->
    <?php if ($latwaitt_total_pages > 1): ?>
    <div class="tablenav top">
        <div class="tablenav-pages">
            <span class="displaying-num">
                <?php echo esc_html(sprintf(
                    /* translators: %d: number of items */
                    _n('%d item', '%d items', $latwaitt_total, 'latw-ai-translation-for-translatepress'),
                    $latwaitt_total
                )); ?>
            </span>
            <span class="pagination-links">
                <?php if ($latwaitt_cur_page > 1): ?>
                    <a class="first-page button" href="<?php echo esc_url($latwaitt_first_url); ?>"><span aria-hidden="true">«</span></a>
                    <a class="prev-page button" href="<?php echo esc_url($latwaitt_prev_url); ?>"><span aria-hidden="true">‹</span></a>
                <?php else: ?>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>
                <?php endif; ?>
                <span class="paging-input">
                    <span class="tablenav-paging-text">
                        <?php echo esc_html($latwaitt_cur_page); ?> <?php esc_html_e('of', 'latw-ai-translation-for-translatepress'); ?>
                        <span class="total-pages"><?php echo esc_html($latwaitt_total_pages); ?></span>
                    </span>
                </span>
                <?php if ($latwaitt_cur_page < $latwaitt_total_pages): ?>
                    <a class="next-page button" href="<?php echo esc_url($latwaitt_next_url); ?>"><span aria-hidden="true">›</span></a>
                    <a class="last-page button" href="<?php echo esc_url($latwaitt_last_url); ?>"><span aria-hidden="true">»</span></a>
                <?php else: ?>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>
                <?php endif; ?>
            </span>
        </div>
        <br class="clear">
    </div>
    <?php endif; ?>

    <div class="latwaitt-table-scroll">
    <table id="latwaitt-history-table" class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th style="width:50px"><?php esc_html_e('ID', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:160px"><?php esc_html_e('Page', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:90px"><?php esc_html_e('Type', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:90px"><?php esc_html_e('Langs', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:90px"><?php esc_html_e('Status', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="min-width:70px"><?php esc_html_e('Model', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:100px"><?php esc_html_e('Tokens / Characters', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:80px"><?php esc_html_e('Cost', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="min-width:70px"><?php esc_html_e('Error', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:130px"><?php esc_html_e('Date', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:70px"><?php esc_html_e('Request', 'latw-ai-translation-for-translatepress'); ?></th>
                <th style="width:70px"><?php esc_html_e('Response', 'latw-ai-translation-for-translatepress'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($latwaitt_rows as $latwaitt_row): ?>
            <tr>
                <td class="latwaitt-num"><?php echo esc_html($latwaitt_row['id']); ?></td>
                <td>
                    <?php
                    if (LATWAITT_Queue::is_string_job($latwaitt_row['element_type'] ?? '')) {
                        // The batch contents live in source_strings_json, one entry per string.
                        $latwaitt_sb_count = 0;
                        if (!empty($latwaitt_row['source_strings_json'])) {
                            $latwaitt_sb_decoded = json_decode($latwaitt_row['source_strings_json'], true);
                            if (is_array($latwaitt_sb_decoded)) {
                                $latwaitt_sb_count = count($latwaitt_sb_decoded);
                            }
                        }
                        ?>
                        <button type="button" class="button button-small latwaitt-string-batch-link"
                                data-translation-id="<?php echo (int) $latwaitt_row['id']; ?>">
                            <?php echo esc_html(sprintf(
                                /* translators: %d: number of strings */
                                _n('%d string', '%d strings', $latwaitt_sb_count, 'latw-ai-translation-for-translatepress'),
                                $latwaitt_sb_count
                            )); ?>
                        </button>
                        <?php
                    } elseif (($latwaitt_row['element_type'] ?? '') === 'trp_term_job') {
                        $latwaitt_term_id   = (int) $latwaitt_row['post_id'];
                        $latwaitt_raw_meta  = isset($latwaitt_row['fields_translated']) ? $latwaitt_row['fields_translated'] : null;
                        $latwaitt_term_meta = is_array($latwaitt_raw_meta) ? $latwaitt_raw_meta : (!empty($latwaitt_raw_meta) ? json_decode((string) $latwaitt_raw_meta, true) : array());
                        $latwaitt_term_tax  = is_array($latwaitt_term_meta) && !empty($latwaitt_term_meta['taxonomy']) ? (string) $latwaitt_term_meta['taxonomy'] : '';
                        $latwaitt_term_obj  = ($latwaitt_term_id > 0 && $latwaitt_term_tax !== '') ? get_term($latwaitt_term_id, $latwaitt_term_tax) : null;
                        $latwaitt_term_name = ($latwaitt_term_obj instanceof WP_Term)
                            ? $latwaitt_term_obj->name
                            : (is_array($latwaitt_term_meta) && !empty($latwaitt_term_meta['term_name']) ? (string) $latwaitt_term_meta['term_name'] : '#' . $latwaitt_term_id);
                        $latwaitt_term_link = ($latwaitt_term_obj instanceof WP_Term) ? get_edit_term_link($latwaitt_term_obj) : '';
                        if ($latwaitt_term_link) {
                            echo '<a href="' . esc_url($latwaitt_term_link) . '">' . esc_html($latwaitt_term_name) . '</a>';
                        } else {
                            echo esc_html($latwaitt_term_name);
                        }
                    } else {
                        // TranslatePress translates a page in place, so the
                        // job's post is both its source and its target.
                        $latwaitt_post_id = (int) $latwaitt_row['post_id'];
                        if ($latwaitt_post_id && get_post($latwaitt_post_id)) {
                            echo '<a href="' . esc_url(get_edit_post_link($latwaitt_post_id)) . '">' . esc_html(get_the_title($latwaitt_post_id) ?: '#' . $latwaitt_post_id) . '</a>';
                        } else {
                            echo esc_html($latwaitt_post_id ? '#' . $latwaitt_post_id : '—');
                        }
                    }
                    ?>
                </td>
                <td>
                    <?php
                    $latwaitt_type_labels = array(
                        'trp_page_job'    => __('Page', 'latw-ai-translation-for-translatepress'),
                        'trp_term_job'    => __('Taxonomy', 'latw-ai-translation-for-translatepress'),
                        'trp_string_job'  => __('Page strings', 'latw-ai-translation-for-translatepress'),
                        'trp_gettext_job' => __('Gettext', 'latw-ai-translation-for-translatepress'),
                    );
                    echo esc_html(isset($latwaitt_type_labels[$latwaitt_row['element_type']]) ? $latwaitt_type_labels[$latwaitt_row['element_type']] : $latwaitt_row['element_type']);
                    ?>
                </td>
                <td><?php echo esc_html($latwaitt_row['source_lang'] . ' → ' . $latwaitt_row['target_lang']); ?></td>
                <td>
                    <?php
                    $latwaitt_status = $latwaitt_row['status'];
                    $latwaitt_status_class = 'latwaitt-status latwaitt-status-' . sanitize_html_class($latwaitt_status);
                    ?>
                    <span class="<?php echo esc_attr($latwaitt_status_class); ?>"><?php echo esc_html($latwaitt_status); ?></span>
                </td>
                <?php
                // Machine-translation engines bill characters, which the
                // token columns carry for them, and have no reasoning effort.
                // Rows saved before the effort stopped being recorded for
                // them still have one, so the check is on the engine.
                $latwaitt_is_mt = LATWAITT_LLM_Factory::is_mt_provider((string) ($latwaitt_row['provider'] ?? ''));
                ?>
                <td>
                    <?php echo esc_html($latwaitt_row['model'] ?? '—'); ?>
                    <?php if (!$latwaitt_is_mt && !empty($latwaitt_row['reasoning_effort'])): ?>
                        <br><small class="latwaitt-mono-meta"><?php echo esc_html($latwaitt_row['reasoning_effort']); ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php
                    $latwaitt_in  = (int) $latwaitt_row['input_tokens_used'];
                    $latwaitt_out = (int) $latwaitt_row['output_tokens_used'];
                    if ($latwaitt_is_mt && $latwaitt_in) {
                        echo esc_html(sprintf(
                            /* translators: %s: number of characters sent to a machine-translation engine */
                            _n('%s character', '%s characters', $latwaitt_in, 'latw-ai-translation-for-translatepress'),
                            number_format_i18n($latwaitt_in)
                        ));
                    } elseif ($latwaitt_in || $latwaitt_out) {
                        echo esc_html($latwaitt_in . ' / ' . $latwaitt_out);
                    } else {
                        echo '—';
                    }
                    ?>
                </td>
                <td>
                    <?php
                    $latwaitt_cost = (float) $latwaitt_row['actual_cost'];
                    if (($latwaitt_row['provider'] ?? '') === LATWAITT_Cloud::PROVIDER) {
                        // Billed in LATW Cloud, not here.
                        echo '<span title="' . esc_attr__('Billed in LATW Cloud — see the job there', 'latw-ai-translation-for-translatepress') . '">' . esc_html__('LATW Cloud', 'latw-ai-translation-for-translatepress') . '</span>';
                    } else {
                        echo $latwaitt_cost > 0 ? esc_html('$' . number_format($latwaitt_cost, 6)) : '—';
                    }
                    ?>
                </td>
                <td>
                    <?php if (!empty($latwaitt_row['error_message'])): ?>
                        <span class="latwaitt-error-text" title="<?php echo esc_attr($latwaitt_row['error_message']); ?>">
                            <?php echo esc_html(mb_strimwidth($latwaitt_row['error_message'], 0, 60, '…')); ?>
                        </span>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
                <td>
                    <?php
                    // Stored in UTC; shown in the site's time zone and format.
                    $latwaitt_created = isset($latwaitt_row['created_at']) ? (string) $latwaitt_row['created_at'] : '';
                    echo ($latwaitt_created === '' || strpos($latwaitt_created, '0000-00-00') === 0)
                        ? '—'
                        : esc_html(get_date_from_gmt($latwaitt_created, get_option('date_format') . ' ' . get_option('time_format')));
                    ?>
                </td>
                <td>
                    <?php if (!empty($latwaitt_row['request_data'])): ?>
                        <?php // The textarea's value is entity-decoded by the browser, so admin.js reads back the exact JSON. ?>
                        <textarea hidden readonly id="latwaitt-req-<?php echo (int) $latwaitt_row['id']; ?>"><?php echo esc_textarea($latwaitt_row['request_data']); ?></textarea>
                        <button type="button"
                            class="button button-small latwaitt-data-view-btn"
                            data-row-id="<?php echo (int) $latwaitt_row['id']; ?>"
                            data-type="req"
                            data-title="<?php echo esc_attr('Request Data — ID ' . $latwaitt_row['id']); ?>">
                            <?php esc_html_e('View', 'latw-ai-translation-for-translatepress'); ?>
                        </button>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td>
                    <?php if (!empty($latwaitt_row['response_data'])): ?>
                        <textarea hidden readonly id="latwaitt-res-<?php echo (int) $latwaitt_row['id']; ?>"><?php echo esc_textarea($latwaitt_row['response_data']); ?></textarea>
                        <button type="button"
                            class="button button-small latwaitt-data-view-btn"
                            data-row-id="<?php echo (int) $latwaitt_row['id']; ?>"
                            data-type="res"
                            data-title="<?php echo esc_attr('Response Data — ID ' . $latwaitt_row['id']); ?>">
                            <?php esc_html_e('View', 'latw-ai-translation-for-translatepress'); ?>
                        </button>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>

    <!-- Pagination Bottom -->
    <?php if ($latwaitt_total_pages > 1): ?>
    <div class="tablenav bottom">
        <div class="tablenav-pages">
            <span class="displaying-num">
                <?php echo esc_html(sprintf(
                    /* translators: %d: number of items */
                    _n('%d item', '%d items', $latwaitt_total, 'latw-ai-translation-for-translatepress'),
                    $latwaitt_total
                )); ?>
            </span>
            <span class="pagination-links">
                <?php if ($latwaitt_cur_page > 1): ?>
                    <a class="first-page button" href="<?php echo esc_url($latwaitt_first_url); ?>"><span aria-hidden="true">«</span></a>
                    <a class="prev-page button" href="<?php echo esc_url($latwaitt_prev_url); ?>"><span aria-hidden="true">‹</span></a>
                <?php else: ?>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">«</span>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">‹</span>
                <?php endif; ?>
                <span class="paging-input">
                    <span class="tablenav-paging-text">
                        <?php echo esc_html($latwaitt_cur_page); ?> <?php esc_html_e('of', 'latw-ai-translation-for-translatepress'); ?>
                        <span class="total-pages"><?php echo esc_html($latwaitt_total_pages); ?></span>
                    </span>
                </span>
                <?php if ($latwaitt_cur_page < $latwaitt_total_pages): ?>
                    <a class="next-page button" href="<?php echo esc_url($latwaitt_next_url); ?>"><span aria-hidden="true">›</span></a>
                    <a class="last-page button" href="<?php echo esc_url($latwaitt_last_url); ?>"><span aria-hidden="true">»</span></a>
                <?php else: ?>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">›</span>
                    <span class="tablenav-pages-navspan button disabled" aria-hidden="true">»</span>
                <?php endif; ?>
            </span>
        </div>
        <br class="clear">
    </div>
    <?php endif; ?>

    <?php endif; ?>
</div>

<!-- Data Modal -->
<div id="latwaitt-data-modal" class="latwaitt-modal" style="display:none;">
    <div class="latwaitt-modal-overlay"></div>
    <div class="latwaitt-modal-content">
        <div class="latwaitt-modal-header">
            <h2 id="latwaitt-data-modal-title"></h2>
            <button type="button" class="latwaitt-modal-close" aria-label="<?php esc_attr_e('Close', 'latw-ai-translation-for-translatepress'); ?>">×</button>
        </div>
        <div class="latwaitt-modal-body">
            <pre id="latwaitt-data-modal-content" class="latwaitt-history-modal-body"></pre>
        </div>
    </div>
</div>
