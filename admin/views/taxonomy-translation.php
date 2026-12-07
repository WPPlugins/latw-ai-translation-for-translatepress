<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Taxonomy Translation screen.
 *
 * Expected locals (from LATWAITT_Admin::render_taxonomy_translation()):
 * @var array  $latwaitt_taxonomies
 * @var string $latwaitt_current_tax
 * @var array  $latwaitt_current_tax_info
 * @var array  $latwaitt_terms_data
 * @var array  $latwaitt_target_languages
 * @var array  $latwaitt_active_languages
 * @var bool   $latwaitt_trp_active
 * @var string $latwaitt_status_filter
 * @var string $latwaitt_search
 * @var int    $latwaitt_paged
 * @var int    $latwaitt_per_page
 * @var array  $latwaitt_queue_data
 * @var array  $latwaitt_queue_items
 * @var int    $latwaitt_queue_paged
 * @var string $latwaitt_queue_base_url
 * @var string $latwaitt_base_url
 */

$latwaitt_freemium       = LATWAITT()->freemium;
$latwaitt_total          = isset($latwaitt_terms_data['total']) ? (int) $latwaitt_terms_data['total'] : 0;
$latwaitt_total_pages    = isset($latwaitt_terms_data['total_pages']) ? (int) $latwaitt_terms_data['total_pages'] : 0;
$latwaitt_items          = isset($latwaitt_terms_data['items']) ? (array) $latwaitt_terms_data['items'] : array();
$latwaitt_is_hierarchical = !empty($latwaitt_current_tax_info['hierarchical']);
$latwaitt_has_filters    = $latwaitt_status_filter !== '' || $latwaitt_search !== '';

$latwaitt_clear_url = add_query_arg(array(
    'page'     => 'latwaitt-taxonomy-translation',
    'taxonomy' => $latwaitt_current_tax,
), admin_url('admin.php'));

$latwaitt_pag_base = add_query_arg(array(
    'page'          => 'latwaitt-taxonomy-translation',
    'taxonomy'      => $latwaitt_current_tax,
    'status_filter' => $latwaitt_status_filter,
    's'             => $latwaitt_search,
    'per_page'      => $latwaitt_per_page,
), admin_url('admin.php'));

$latwaitt_filter_args = array(
    'taxonomy'      => $latwaitt_current_tax,
    'status_filter' => $latwaitt_status_filter,
    's'             => $latwaitt_search,
);

$latwaitt_page_url = function ($latwaitt_target_page) use ($latwaitt_pag_base) {
    return add_query_arg('paged', (int) $latwaitt_target_page, $latwaitt_pag_base);
};

$latwaitt_render_pagination = function ($latwaitt_show_size = true) use (
    $latwaitt_total, $latwaitt_total_pages, $latwaitt_paged, $latwaitt_per_page, $latwaitt_page_url
) {
    $latwaitt_pg_total       = $latwaitt_total;
    $latwaitt_pg_total_pages = max(1, $latwaitt_total_pages);
    $latwaitt_pg_paged       = $latwaitt_paged;
    $latwaitt_pg_per_page    = $latwaitt_per_page;
    $latwaitt_pg_url         = $latwaitt_page_url;
    $latwaitt_pg_show_size   = $latwaitt_show_size;
    $latwaitt_pg_form_id     = 'latwaitt-tax-filter-form';
    $latwaitt_pg_sizes       = array(20, 50, 100, 200);

    include LATWAITT_PLUGIN_DIR . 'admin/views/partials/pagination.php';
};
?>
<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Taxonomy Translation', 'latw-ai-translation-for-translatepress')); ?>

    <?php if (LATWAITT_Admin::show_check_responses_button()): ?>
    <button type="button" class="button latwaitt-check-responses-btn" id="latwaitt-check-responses-btn">
        <span class="dashicons dashicons-search"></span>
        <?php esc_html_e('Check Responses', 'latw-ai-translation-for-translatepress'); ?>
    </button>
    <?php endif; ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <?php echo wp_kses_post($latwaitt_freemium->get_upgrade_banner_html()); ?>

    <?php if (!$latwaitt_trp_active): ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('Taxonomy translation needs TranslatePress. Install and activate TranslatePress, then try again.', 'latw-ai-translation-for-translatepress'); ?></p>
        </div>
        </div>
        <?php return; ?>
    <?php endif; ?>

    <!-- Shared Active Queue -->
    <?php include LATWAITT_PLUGIN_DIR . 'admin/views/partials/queue-table.php'; ?>

    <?php if (empty($latwaitt_target_languages)): ?>
        <div class="notice notice-warning">
            <p>
                <?php esc_html_e('No target languages configured. Please configure target languages in', 'latw-ai-translation-for-translatepress'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=latwaitt-settings')); ?>"><?php esc_html_e('Settings', 'latw-ai-translation-for-translatepress'); ?></a>
            </p>
        </div>
    <?php elseif (empty($latwaitt_taxonomies)): ?>
        <div class="notice notice-info">
            <p><?php esc_html_e('No public taxonomies found.', 'latw-ai-translation-for-translatepress'); ?></p>
        </div>
    <?php else: ?>

    <div class="latwaitt-translations-panel" data-taxonomy="<?php echo esc_attr($latwaitt_current_tax); ?>">

        <?php
        // Hidden fields carried by the search form so filters stay intact.
        // status_filter is always emitted — even when '' ("All").
        $latwaitt_hidden_filters = array(
            'taxonomy'      => $latwaitt_current_tax,
            'status_filter' => $latwaitt_status_filter,
        );
        ?>

        <!-- Filter Bar -->
        <div class="latwaitt-filter-bar" data-tab="taxonomy-translation">
            <form method="get" id="latwaitt-tax-filter-form">
                <input type="hidden" name="page" value="latwaitt-taxonomy-translation">
                <?php if ($latwaitt_search !== ''): ?>
                <input type="hidden" name="s" value="<?php echo esc_attr($latwaitt_search); ?>">
                <?php endif; ?>

                <label class="latwaitt-filter-label" for="latwaitt-filter-taxonomy"><?php esc_html_e('Taxonomy:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="taxonomy" id="latwaitt-filter-taxonomy" onchange="this.form.submit()">
                        <?php foreach ($latwaitt_taxonomies as $latwaitt_tax_slug => $latwaitt_tax): ?>
                            <?php
                            $latwaitt_tax_option_label = !empty($latwaitt_tax['is_attribute'])
                                ? sprintf(
                                    /* translators: 1: attribute label, 2: taxonomy slug */
                                    __('%1$s — WooCommerce attribute (%2$s)', 'latw-ai-translation-for-translatepress'),
                                    $latwaitt_tax['label'],
                                    $latwaitt_tax_slug
                                )
                                : sprintf(
                                    /* translators: 1: taxonomy label, 2: taxonomy slug */
                                    __('%1$s (%2$s)', 'latw-ai-translation-for-translatepress'),
                                    $latwaitt_tax['label'],
                                    $latwaitt_tax_slug
                                );
                            ?>
                            <option value="<?php echo esc_attr($latwaitt_tax_slug); ?>" <?php selected($latwaitt_current_tax, $latwaitt_tax_slug); ?>>
                                <?php echo esc_html($latwaitt_tax_option_label); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="latwaitt-filter-label" for="latwaitt-tax-filter-status"><?php esc_html_e('Status:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="status_filter" id="latwaitt-tax-filter-status">
                        <option value=""                 <?php selected($latwaitt_status_filter, ''); ?>><?php esc_html_e('All', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="untranslated_any" <?php selected($latwaitt_status_filter, 'untranslated_any'); ?>><?php esc_html_e('Missing any target', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="translated_all"   <?php selected($latwaitt_status_filter, 'translated_all'); ?>><?php esc_html_e('Translated to all targets', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>

                <input type="submit" class="button" value="<?php esc_attr_e('Filter', 'latw-ai-translation-for-translatepress'); ?>">

                <?php if ($latwaitt_has_filters): ?>
                <a href="<?php echo esc_url($latwaitt_clear_url); ?>" class="button latwaitt-clear-filters">
                    <?php esc_html_e('Clear Filters', 'latw-ai-translation-for-translatepress'); ?>
                </a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Top tablenav -->
        <div class="tablenav top">
            <div class="alignleft actions bulkactions">
                <label class="screen-reader-text" for="latwaitt-tax-mode"><?php esc_html_e('What to translate', 'latw-ai-translation-for-translatepress'); ?></label>
                <select id="latwaitt-tax-mode">
                    <option value=""><?php esc_html_e('Missing translations only', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="machine"><?php esc_html_e('Translate again: machine translations only', 'latw-ai-translation-for-translatepress'); ?></option>
                    <?php // Disabled until LATW has read its earlier translations; LATWAITT_AJAX_Handler refuses it until then too. ?>
                    <option value="keep_latw" <?php disabled(!LATWAITT_String_Registry::is_ready()); ?>><?php esc_html_e('Translate again: machine translations, except those made with LATW', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="all"><?php esc_html_e('Translate again: everything, from scratch', 'latw-ai-translation-for-translatepress'); ?></option>
                </select>
                <button type="button" class="button button-primary" id="latwaitt-translate-terms-btn">
                    <span class="latwaitt-mark" aria-hidden="true"></span>
                    <?php esc_html_e('Translate Selected', 'latw-ai-translation-for-translatepress'); ?>
                </button>
                <?php if ($latwaitt_is_hierarchical): ?>
                <label class="latwaitt-filter-label latwaitt-tax-children-toggle" for="latwaitt-tax-include-children">
                    <input type="checkbox" id="latwaitt-tax-include-children" value="1">
                    <?php esc_html_e('Include subcategories when selecting a parent', 'latw-ai-translation-for-translatepress'); ?>
                </label>
                <?php endif; ?>
                <span id="latwaitt-tax-status" class="latwaitt-inline-status"></span>
            </div>

            <!-- Search -->
            <form method="get" class="search-box">
                <input type="hidden" name="page" value="latwaitt-taxonomy-translation">
                <input type="hidden" name="per_page" value="<?php echo esc_attr($latwaitt_per_page); ?>">
                <?php foreach ($latwaitt_hidden_filters as $latwaitt_hf_name => $latwaitt_hf_value): ?>
                <input type="hidden" name="<?php echo esc_attr($latwaitt_hf_name); ?>" value="<?php echo esc_attr($latwaitt_hf_value); ?>">
                <?php endforeach; ?>
                <label class="screen-reader-text" for="latwaitt-tax-search-input"><?php esc_html_e('Search', 'latw-ai-translation-for-translatepress'); ?></label>
                <input type="search" id="latwaitt-tax-search-input" name="s" value="<?php echo esc_attr($latwaitt_search); ?>" placeholder="<?php esc_attr_e('Search terms…', 'latw-ai-translation-for-translatepress'); ?>">
                <input type="submit" class="button" value="<?php esc_attr_e('Search', 'latw-ai-translation-for-translatepress'); ?>">
                <?php if ($latwaitt_search !== ''): ?>
                    <a href="<?php echo esc_url(remove_query_arg('s', $latwaitt_pag_base)); ?>" class="button"><?php esc_html_e('Clear', 'latw-ai-translation-for-translatepress'); ?></a>
                <?php endif; ?>
            </form>

            <?php $latwaitt_render_pagination(); ?>
            <br class="clear">
        </div>

        <ul class="latwaitt-lang-legend" aria-hidden="true">
            <li><span class="latwaitt-lang-state is-missing"></span> <?php esc_html_e('Not translated', 'latw-ai-translation-for-translatepress'); ?></li>
            <li><span class="latwaitt-lang-state is-outdated"></span> <?php esc_html_e('Partly translated', 'latw-ai-translation-for-translatepress'); ?></li>
            <li><span class="latwaitt-lang-state is-current"></span> <?php esc_html_e('Translated', 'latw-ai-translation-for-translatepress'); ?></li>
            <li><span class="latwaitt-lang-state is-queued"></span> <?php esc_html_e('Queued', 'latw-ai-translation-for-translatepress'); ?></li>
            <li><span class="latwaitt-lang-state is-progress"></span> <?php esc_html_e('Translating', 'latw-ai-translation-for-translatepress'); ?></li>
        </ul>

        <?php if (empty($latwaitt_items)): ?>
            <div class="notice notice-info"><p><?php esc_html_e('No terms match your filters.', 'latw-ai-translation-for-translatepress'); ?></p></div>
        <?php else: ?>

        <?php if ($latwaitt_total > count($latwaitt_items)): ?>
        <div id="latwaitt-terms-select-matching" class="latwaitt-select-matching" style="display:none;"
             data-total="<?php echo esc_attr($latwaitt_total); ?>"
             data-filters="<?php echo esc_attr(wp_json_encode($latwaitt_filter_args)); ?>">
            <p class="latwaitt-select-matching-page">
                <?php
                echo esc_html(sprintf(
                    /* translators: %d: number of terms shown on this page */
                    _n('The %d term on this page is selected.', 'All %d terms on this page are selected.', count($latwaitt_items), 'latw-ai-translation-for-translatepress'),
                    count($latwaitt_items)
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-terms-select-matching-btn">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: total number of terms matching the current filters */
                        __('Select all %s terms that match the filters', 'latw-ai-translation-for-translatepress'),
                        number_format_i18n($latwaitt_total)
                    ));
                    ?>
                </button>
            </p>
            <p class="latwaitt-select-matching-all" style="display:none;">
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: total number of matching terms, 2: maximum terms queued per run */
                    __('All %1$s terms that match the filters are selected, in the languages ticked on this page. Up to %2$s are queued per run.', 'latw-ai-translation-for-translatepress'),
                    number_format_i18n($latwaitt_total),
                    number_format_i18n(LATWAITT_AJAX_Handler::RETRANSLATE_SELECT_LIMIT)
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-terms-select-matching-clear">
                    <?php esc_html_e('Clear selection', 'latw-ai-translation-for-translatepress'); ?>
                </button>
            </p>
        </div>
        <?php endif; ?>

        <form id="latwaitt-terms-form" method="post" onsubmit="return false;">
            <table class="wp-list-table widefat fixed striped" id="latwaitt-terms-table">
                <thead>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-terms-select-all">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('Name', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column" style="width:18%;"><?php esc_html_e('Slug', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column" style="width:70px;"><?php esc_html_e('Items', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column" style="width:30%;"><?php esc_html_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-actions" style="width:120px;"><?php esc_html_e('Actions', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($latwaitt_items as $latwaitt_item): ?>
                    <?php
                    $latwaitt_term       = $latwaitt_item['term'];
                    $latwaitt_term_id    = (int) $latwaitt_term->term_id;
                    $latwaitt_depth      = (int) $latwaitt_item['depth'];
                    $latwaitt_ancestors  = implode(',', array_map('intval', (array) $latwaitt_item['ancestor_ids']));
                    $latwaitt_edit_link  = get_edit_term_link($latwaitt_term);
                    $latwaitt_view_link  = get_term_link($latwaitt_term);
                    $latwaitt_desc_plain = wp_strip_all_tags((string) $latwaitt_term->description);
                    if (strlen($latwaitt_desc_plain) > 140) {
                        $latwaitt_desc_plain = function_exists('mb_substr') ? mb_substr($latwaitt_desc_plain, 0, 140) . '…' : substr($latwaitt_desc_plain, 0, 140) . '…';
                    }
                    $latwaitt_has_work = false;
                    foreach ($latwaitt_item['langs'] as $latwaitt_row_lang) {
                        if ($latwaitt_row_lang['queue_status'] === '') {
                            $latwaitt_has_work = true;
                            break;
                        }
                    }
                    ?>
                    <tr data-term-id="<?php echo esc_attr($latwaitt_term_id); ?>"
                        data-parent-id="<?php echo esc_attr((int) $latwaitt_term->parent); ?>"
                        data-ancestors="<?php echo esc_attr($latwaitt_ancestors); ?>"
                        data-depth="<?php echo esc_attr($latwaitt_depth); ?>">
                        <th scope="row" class="check-column">
                            <input type="checkbox" class="latwaitt-term-cb" value="<?php echo esc_attr($latwaitt_term_id); ?>">
                        </th>
                        <td class="column-primary" data-colname="<?php esc_attr_e('Name', 'latw-ai-translation-for-translatepress'); ?>">
                            <strong>
                                <?php if ($latwaitt_depth > 0): ?>
                                    <span class="latwaitt-term-indent"><?php echo esc_html(str_repeat('— ', $latwaitt_depth)); ?></span>
                                <?php endif; ?>
                                <?php if ($latwaitt_edit_link): ?>
                                    <a href="<?php echo esc_url($latwaitt_edit_link); ?>"><?php echo esc_html($latwaitt_term->name); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html($latwaitt_term->name); ?>
                                <?php endif; ?>
                            </strong>
                            <?php if ($latwaitt_desc_plain !== ''): ?>
                                <div class="latwaitt-term-desc"><?php echo esc_html($latwaitt_desc_plain); ?></div>
                            <?php endif; ?>
                            <?php if (!is_wp_error($latwaitt_view_link) && is_string($latwaitt_view_link)): ?>
                                <div class="row-actions">
                                    <?php if ($latwaitt_edit_link): ?>
                                        <span class="edit"><a href="<?php echo esc_url($latwaitt_edit_link); ?>"><?php esc_html_e('Edit', 'latw-ai-translation-for-translatepress'); ?></a> | </span>
                                    <?php endif; ?>
                                    <span class="view"><a href="<?php echo esc_url($latwaitt_view_link); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View', 'latw-ai-translation-for-translatepress'); ?></a></span>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td data-colname="<?php esc_attr_e('Slug', 'latw-ai-translation-for-translatepress'); ?>">
                            <code><?php echo esc_html($latwaitt_term->slug); ?></code>
                        </td>
                        <td class="latwaitt-num" data-colname="<?php esc_attr_e('Items', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php echo esc_html(number_format_i18n((int) $latwaitt_term->count)); ?>
                        </td>
                        <td data-colname="<?php esc_attr_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            $latwaitt_lc_id_attr   = 'data-term-id';
                            $latwaitt_lc_object_id = $latwaitt_term_id;
                            $latwaitt_lc_langs     = $latwaitt_item['langs'];
                            $latwaitt_lc_cb_class  = 'latwaitt-term-lang-cb';
                            $latwaitt_lc_all_class = 'latwaitt-term-select-all-langs';
                            $latwaitt_lc_preview   = array('type' => 'term', 'taxonomy' => $latwaitt_current_tax);
                            unset($latwaitt_lc_string_id);
                            include LATWAITT_PLUGIN_DIR . 'admin/views/partials/language-cell.php';
                            ?>
                        </td>
                        <td class="column-actions" data-colname="<?php esc_attr_e('Actions', 'latw-ai-translation-for-translatepress'); ?>">
                            <button type="button"
                                    class="button button-primary button-small latwaitt-translate-term-btn"
                                    data-term-id="<?php echo esc_attr($latwaitt_term_id); ?>"
                                    <?php disabled(!$latwaitt_has_work); ?>>
                                <span class="latwaitt-mark" aria-hidden="true"></span>
                                <?php esc_html_e('Translate', 'latw-ai-translation-for-translatepress'); ?>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-terms-select-all-foot">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('Name', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Slug', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Items', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-actions"><?php esc_html_e('Actions', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </tfoot>
            </table>
        </form>

        <!-- Bottom tablenav -->
        <div class="tablenav bottom">
            <?php $latwaitt_render_pagination(false); ?>
            <br class="clear">
        </div>

        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
