<?php
/**
 * Pages screen: one tab per post type, listing every post TranslatePress has
 * collected strings from, with how many are still untranslated per language.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_freemium = LATWAITT()->freemium;

/**
 * How many columns the table below has.
 *
 * Only the empty-state row needs the number, to span the whole width. An
 * extension that adds a column through latwaitt_translations_table_header
 * adds one here too, or the "no posts found" row comes up short.
 *
 * @param int $count
 */
$latwaitt_colspan = (int) apply_filters('latwaitt_translations_column_count', 6);

$latwaitt_tab_data    = $latwaitt_current_tab_data;
$latwaitt_rows        = ($latwaitt_tab_data && !empty($latwaitt_tab_data['posts'])) ? $latwaitt_tab_data['posts'] : array();
$latwaitt_total       = $latwaitt_tab_data ? (int) $latwaitt_tab_data['total_posts'] : 0;
$latwaitt_total_pages = $latwaitt_tab_data ? max(1, (int) $latwaitt_tab_data['total_pages']) : 1;

// What the controller read from the request: the filters and the sort order.
$latwaitt_filters      = isset($latwaitt_filters) ? $latwaitt_filters : array();
$latwaitt_filter_lang  = isset($latwaitt_filter_lang) ? $latwaitt_filter_lang : '';
$latwaitt_filter_state = isset($latwaitt_filter_state) ? $latwaitt_filter_state : '';
$latwaitt_orderby      = isset($latwaitt_orderby) ? $latwaitt_orderby : '';
$latwaitt_order        = isset($latwaitt_order) ? $latwaitt_order : 'desc';

// The filters and the sort order as query arguments, so every link and form
// on the page hands them on to the next request. Empty means "not set".
$latwaitt_filter_args = array();
foreach (array('filter_status', 'filter_author', 'filter_cat', 'filter_tag', 'filter_lang', 'filter_state') as $latwaitt_fkey) {
    if (!empty($latwaitt_filters[$latwaitt_fkey])) {
        $latwaitt_filter_args[$latwaitt_fkey] = $latwaitt_filters[$latwaitt_fkey];
    }
}
$latwaitt_sort_args = $latwaitt_orderby !== '' ? array('orderby' => $latwaitt_orderby, 'order' => $latwaitt_order) : array();
$latwaitt_keep_args = array_merge($latwaitt_filter_args, $latwaitt_sort_args);

$latwaitt_has_filters = !empty($latwaitt_filter_args);

// Every pagination link keeps the current tab, page size, filters and sort order.
$latwaitt_page_url = function ($latwaitt_target_page) use (
    $latwaitt_current_tab, $latwaitt_per_page, $latwaitt_search_query, $latwaitt_keep_args
) {
    $args = array(
        'page'     => 'latwaitt-translations',
        'tab'      => $latwaitt_current_tab,
        'per_page' => $latwaitt_per_page,
        'paged'    => (int) $latwaitt_target_page,
    );
    if ($latwaitt_search_query !== '') $args['s'] = $latwaitt_search_query;

    return add_query_arg(array_merge($args, $latwaitt_keep_args), admin_url('admin.php'));
};

// Column header that sorts the list. The column in use shows its direction;
// the first click on a column sorts it the way people expect (titles A to Z,
// dates newest first), the next click reverses it.
$latwaitt_sort_header = function ($latwaitt_key, $latwaitt_label, $latwaitt_class, $latwaitt_first_order) use (
    $latwaitt_orderby, $latwaitt_order, $latwaitt_current_tab, $latwaitt_per_page, $latwaitt_search_query, $latwaitt_filter_args
) {
    $latwaitt_active_key   = $latwaitt_orderby !== '' ? $latwaitt_orderby : 'date';
    $latwaitt_active_order = $latwaitt_orderby !== '' ? $latwaitt_order : 'desc';
    $latwaitt_is_active    = $latwaitt_active_key === $latwaitt_key;
    $latwaitt_next_order   = $latwaitt_is_active ? ($latwaitt_active_order === 'asc' ? 'desc' : 'asc') : $latwaitt_first_order;

    $latwaitt_args = array_merge(
        array('page' => 'latwaitt-translations', 'tab' => $latwaitt_current_tab, 'per_page' => $latwaitt_per_page),
        $latwaitt_search_query !== '' ? array('s' => $latwaitt_search_query) : array(),
        $latwaitt_filter_args,
        array('orderby' => $latwaitt_key, 'order' => $latwaitt_next_order)
    );
    $latwaitt_th_class = $latwaitt_class . ' ' . ($latwaitt_is_active ? 'sorted ' . $latwaitt_active_order : 'sortable ' . $latwaitt_first_order);
    $latwaitt_aria     = $latwaitt_is_active ? ($latwaitt_active_order === 'asc' ? 'ascending' : 'descending') : 'none';
    ?>
    <th scope="col" class="manage-column <?php echo esc_attr($latwaitt_th_class); ?>" aria-sort="<?php echo esc_attr($latwaitt_aria); ?>">
        <a href="<?php echo esc_url(add_query_arg($latwaitt_args, admin_url('admin.php'))); ?>">
            <span><?php echo esc_html($latwaitt_label); ?></span>
            <span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span>
        </a>
    </th>
    <?php
};

$latwaitt_render_pagination = function ($latwaitt_show_size = true) use (
    $latwaitt_total, $latwaitt_total_pages, $latwaitt_current_page, $latwaitt_per_page, $latwaitt_page_url
) {
    $latwaitt_pg_total       = $latwaitt_total;
    $latwaitt_pg_total_pages = $latwaitt_total_pages;
    $latwaitt_pg_paged       = $latwaitt_current_page;
    $latwaitt_pg_per_page    = $latwaitt_per_page;
    $latwaitt_pg_url         = $latwaitt_page_url;
    $latwaitt_pg_show_size   = $latwaitt_show_size;
    $latwaitt_pg_form_id     = 'latwaitt-filter-form';

    include LATWAITT_PLUGIN_DIR . 'admin/views/partials/pagination.php';
};
?>
<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Pages', 'latw-ai-translation-for-translatepress')); ?>

    <button type="button" class="button" id="latwaitt-translate-again-btn">
        <span class="dashicons dashicons-update"></span>
        <?php esc_html_e('Translate Again', 'latw-ai-translation-for-translatepress'); ?>
    </button>

    <?php if (LATWAITT_Admin::show_check_responses_button()): ?>
    <button type="button" class="button latwaitt-check-responses-btn" id="latwaitt-check-responses-btn">
        <span class="dashicons dashicons-search"></span>
        <?php esc_html_e('Check Responses', 'latw-ai-translation-for-translatepress'); ?>
    </button>
    <?php endif; ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <?php echo wp_kses_post($latwaitt_freemium->get_upgrade_banner_html()); ?>

    <?php if (empty($latwaitt_target_languages)): ?>
        <div class="notice notice-warning">
            <p>
                <?php esc_html_e('No target languages configured. Please configure target languages in', 'latw-ai-translation-for-translatepress'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=latwaitt-settings')); ?>"><?php esc_html_e('Settings', 'latw-ai-translation-for-translatepress'); ?></a>
            </p>
        </div>
    <?php else: ?>

        <!-- Active Queue (shared partial) -->
        <?php
        $latwaitt_queue_base_url = add_query_arg(array(
            'tab'      => $latwaitt_current_tab,
            'paged'    => $latwaitt_current_page,
            'per_page' => $latwaitt_per_page,
            's'        => $latwaitt_search_query,
        ), $latwaitt_base_url);
        include LATWAITT_PLUGIN_DIR . 'admin/views/partials/queue-table.php';
        ?>

        <?php if (empty($latwaitt_post_types)): ?>
        <div class="notice notice-info">
            <p><?php esc_html_e('No translatable content found.', 'latw-ai-translation-for-translatepress'); ?></p>
        </div>
        <?php else: ?>

        <!-- Tabs Navigation -->
        <nav class="nav-tab-wrapper wp-clearfix">
            <?php foreach ($latwaitt_post_types as $latwaitt_pt): ?>
                <a href="<?php echo esc_url(add_query_arg(array('page' => 'latwaitt-translations', 'tab' => $latwaitt_pt['name']), admin_url('admin.php'))); ?>"
                   class="nav-tab <?php echo ($latwaitt_current_tab === $latwaitt_pt['name']) ? 'nav-tab-active' : ''; ?>">
                    <?php echo esc_html($latwaitt_pt['label']); ?>
                    <span class="count">(<?php echo esc_html(number_format_i18n($latwaitt_pt['count'])); ?>)</span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="latwaitt-translations-panel">

            <?php
            // Clear Filters drops the search too: both live in the one form.
            $latwaitt_clear_filters_url = add_query_arg(
                array_merge(array('page' => 'latwaitt-translations', 'tab' => $latwaitt_current_tab, 'per_page' => $latwaitt_per_page), $latwaitt_sort_args),
                admin_url('admin.php')
            );
            ?>

            <!-- Filter Bar -->
            <div class="latwaitt-filter-bar" data-tab="<?php echo esc_attr($latwaitt_current_tab); ?>">
                <form method="get" id="latwaitt-filter-form">
                    <input type="hidden" name="page" value="latwaitt-translations">
                    <input type="hidden" name="tab" value="<?php echo esc_attr($latwaitt_current_tab); ?>">
                    <?php foreach ($latwaitt_sort_args as $latwaitt_sort_key => $latwaitt_sort_value): ?>
                    <input type="hidden" name="<?php echo esc_attr($latwaitt_sort_key); ?>" value="<?php echo esc_attr($latwaitt_sort_value); ?>">
                    <?php endforeach; ?>

                    <label class="screen-reader-text" for="latwaitt-post-search"><?php esc_html_e('Search', 'latw-ai-translation-for-translatepress'); ?></label>
                    <input type="search" class="latwaitt-filter-search" id="latwaitt-post-search" name="s" value="<?php echo esc_attr($latwaitt_search_query); ?>" placeholder="<?php esc_attr_e('Search by title…', 'latw-ai-translation-for-translatepress'); ?>">

                    <?php
                    // Which target language, and which state of it, to list. "Status"
                    // below is the post's own publish status, not its translation.
                    ?>
                    <label class="latwaitt-filter-label" for="latwaitt-filter-lang"><?php esc_html_e('Language:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_lang" id="latwaitt-filter-lang">
                            <option value=""><?php esc_html_e('All Languages', 'latw-ai-translation-for-translatepress'); ?></option>
                            <?php foreach ($latwaitt_target_languages as $latwaitt_flang): ?>
                            <option value="<?php echo esc_attr($latwaitt_flang); ?>" <?php selected($latwaitt_filter_lang, $latwaitt_flang); ?>>
                                <?php echo esc_html(isset($latwaitt_active_languages[$latwaitt_flang]) ? $latwaitt_active_languages[$latwaitt_flang]['display_name'] : $latwaitt_flang); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="latwaitt-filter-label" for="latwaitt-filter-state"><?php esc_html_e('Translation state:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_state" id="latwaitt-filter-state">
                            <option value=""><?php esc_html_e('Any state', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="missing" <?php selected($latwaitt_filter_state, 'missing'); ?>><?php esc_html_e('Not translated yet', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="outdated" <?php selected($latwaitt_filter_state, 'outdated'); ?>><?php esc_html_e('Outdated', 'latw-ai-translation-for-translatepress'); ?></option>
                        </select>
                    </label>

                    <label class="latwaitt-filter-label" for="latwaitt-filter-status"><?php esc_html_e('Status:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_status" id="latwaitt-filter-status">
                            <option value=""><?php esc_html_e('All Statuses', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="publish" <?php selected($latwaitt_filter_status, 'publish'); ?>><?php esc_html_e('Published', 'latw-ai-translation-for-translatepress'); ?></option>
                            <option value="draft" <?php selected($latwaitt_filter_status, 'draft'); ?>><?php esc_html_e('Draft', 'latw-ai-translation-for-translatepress'); ?></option>
                        </select>
                    </label>

                    <?php if (!empty($latwaitt_filter_authors)): ?>
                    <label class="latwaitt-filter-label" for="latwaitt-filter-author"><?php esc_html_e('Author:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_author" id="latwaitt-filter-author">
                            <option value=""><?php esc_html_e('All Authors', 'latw-ai-translation-for-translatepress'); ?></option>
                            <?php foreach ($latwaitt_filter_authors as $latwaitt_fauthor): ?>
                            <option value="<?php echo esc_attr($latwaitt_fauthor->ID); ?>" <?php selected($latwaitt_filter_author, $latwaitt_fauthor->ID); ?>>
                                <?php echo esc_html($latwaitt_fauthor->display_name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php endif; ?>

                    <?php if ($latwaitt_pt_supports_cat && !empty($latwaitt_filter_categories)): ?>
                    <label class="latwaitt-filter-label" for="latwaitt-filter-cat"><?php esc_html_e('Category:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_cat" id="latwaitt-filter-cat">
                            <option value=""><?php esc_html_e('All Categories', 'latw-ai-translation-for-translatepress'); ?></option>
                            <?php foreach ($latwaitt_filter_categories as $latwaitt_fcat): ?>
                            <option value="<?php echo esc_attr($latwaitt_fcat->term_id); ?>" <?php selected($latwaitt_filter_cat, $latwaitt_fcat->term_id); ?>>
                                <?php echo esc_html($latwaitt_fcat->name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php endif; ?>

                    <?php if ($latwaitt_pt_supports_tag && !empty($latwaitt_filter_tags)): ?>
                    <label class="latwaitt-filter-label" for="latwaitt-filter-tag"><?php esc_html_e('Tag:', 'latw-ai-translation-for-translatepress'); ?>
                        <select name="filter_tag" id="latwaitt-filter-tag">
                            <option value=""><?php esc_html_e('All Tags', 'latw-ai-translation-for-translatepress'); ?></option>
                            <?php foreach ($latwaitt_filter_tags as $latwaitt_ftag): ?>
                            <option value="<?php echo esc_attr($latwaitt_ftag->term_id); ?>" <?php selected($latwaitt_filter_tag, $latwaitt_ftag->term_id); ?>>
                                <?php echo esc_html($latwaitt_ftag->name); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php endif; ?>

                    <input type="submit" class="button" value="<?php esc_attr_e('Filter', 'latw-ai-translation-for-translatepress'); ?>">

                    <?php if ($latwaitt_has_filters || $latwaitt_search_query !== ''): ?>
                    <a href="<?php echo esc_url($latwaitt_clear_filters_url); ?>" class="button latwaitt-clear-filters">
                        <?php esc_html_e('Clear Filters', 'latw-ai-translation-for-translatepress'); ?>
                    </a>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Bulk actions and pagination -->
            <div class="tablenav top">
                <?php
                /**
                 * Buttons that act on the table as a whole, printed after
                 * the bulk actions (LATWAITT_Admin::render_bulk_actions()).
                 *
                 * Empty here: this plugin starts a translation from a
                 * row's own Actions column. Since 1.4.0 the add-on adds its
                 * bulk actions through the latwaitt_bulk_actions filter
                 * instead; this action stays for older add-on versions.
                 *
                 * @param string $post_type The tab being listed.
                 */
                ob_start();
                do_action('latwaitt_translations_table_actions', $latwaitt_current_tab);
                $latwaitt_table_actions = trim((string) ob_get_clean());
                ?>
                <?php LATWAITT_Admin::render_bulk_actions('pages', $latwaitt_current_tab, '', $latwaitt_table_actions); ?>

                <?php $latwaitt_render_pagination(); ?>
                <br class="clear">
            </div>

            <?php include LATWAITT_PLUGIN_DIR . 'admin/views/partials/lang-legend.php'; ?>

            <?php if ($latwaitt_total > count($latwaitt_rows)): ?>
            <?php
            /**
             * Room above the table for an add-on's "select all that match the
             * filters" bar, printed when the filters match more posts than
             * this page lists.
             *
             * The bar's own script decides when to show it. This plugin
             * prints nothing here: ticking rows is the add-on's feature, so
             * there is nothing in the core to switch on.
             *
             * @param array $context {
             *     @type string $post_type Post type of the tab.
             *     @type int    $total     Posts that match the filters, on every page.
             *     @type int    $shown     Posts listed on this page.
             *     @type array  $filters   Query arguments of the filters and the search, to hand back.
             * }
             */
            do_action('latwaitt_translations_selection_bar', array(
                'post_type' => $latwaitt_current_tab,
                'total'     => $latwaitt_total,
                'shown'     => count($latwaitt_rows),
                'filters'   => array_merge($latwaitt_search_query !== '' ? array('s' => $latwaitt_search_query) : array(), $latwaitt_filter_args),
            ));
            ?>
            <?php endif; ?>

            <!-- Posts Table -->
            <table class="wp-list-table widefat fixed striped posts">
                <thead>
                    <tr>
                        <?php
                        /**
                         * Column headers before the core's own.
                         *
                         * Anything printed here needs a matching cell on
                         * latwaitt_translations_table_row and a bump to
                         * latwaitt_translations_column_count, or the table
                         * goes out of step with itself.
                         *
                         * @param string $post_type The tab being listed.
                         */
                        do_action('latwaitt_translations_table_header', $latwaitt_current_tab);
                        ?>
                        <?php $latwaitt_sort_header('title', __('Title', 'latw-ai-translation-for-translatepress'), 'column-title column-primary', 'asc'); ?>
                        <th scope="col" class="manage-column column-status"><?php esc_html_e('Status', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-source-lang"><?php esc_html_e('Source Language', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-langs column-missing-langs"><?php esc_html_e('Languages', 'latw-ai-translation-for-translatepress'); ?></th>
                        <?php $latwaitt_sort_header('date', __('Last Modified', 'latw-ai-translation-for-translatepress'), 'column-date', 'desc'); ?>
                        <th scope="col" class="manage-column column-actions"><?php esc_html_e('Actions', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </thead>
                <tbody id="the-list">
                    <?php if (empty($latwaitt_rows)): ?>
                    <tr class="no-items">
                        <td class="colspanchange" colspan="<?php echo esc_attr($latwaitt_colspan); ?>">
                            <?php if ($latwaitt_search_query !== '' || $latwaitt_has_filters): ?>
                                <?php esc_html_e('No posts found matching the applied filters.', 'latw-ai-translation-for-translatepress'); ?>
                            <?php else: ?>
                                <?php esc_html_e('There is no published content of this type yet.', 'latw-ai-translation-for-translatepress'); ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php foreach ($latwaitt_rows as $latwaitt_post): ?>
                    <?php
                    $latwaitt_blocked = !empty($latwaitt_post['blocked_builder']) ? $latwaitt_post['blocked_builder'] : '';

                    // Something to click: at least one language with no job
                    // already on it. A finished language can be ticked too (the
                    // queue then reports it as already complete).
                    $latwaitt_has_work = false;
                    foreach ($latwaitt_post['langs'] as $latwaitt_row_lang) {
                        if ($latwaitt_row_lang['queue_status'] === '') {
                            $latwaitt_has_work = true;
                            break;
                        }
                    }
                    ?>
                    <tr data-post-id="<?php echo esc_attr($latwaitt_post['id']); ?>"<?php echo $latwaitt_blocked !== '' ? ' class="latwaitt-row-blocked"' : ''; ?>>
                        <?php
                        /**
                         * Cells before the core's own, one per added column.
                         *
                         * $blocked is kept for the add-on, which honours it:
                         * a post the plugin cannot translate. TranslatePress
                         * works on the rendered page, so no page builder is
                         * out of reach and it is always ''.
                         *
                         * @param array  $post      The row being rendered.
                         * @param string $post_type The tab being listed.
                         * @param string $blocked   Unsupported builder, or ''.
                         */
                        do_action('latwaitt_translations_table_row', $latwaitt_post, $latwaitt_current_tab, $latwaitt_blocked);
                        ?>
                        <td class="title column-title column-primary" data-colname="<?php esc_attr_e('Title', 'latw-ai-translation-for-translatepress'); ?>">
                            <strong>
                                <a href="<?php echo esc_url(get_edit_post_link($latwaitt_post['id'])); ?>" class="row-title">
                                    <?php echo esc_html($latwaitt_post['title']); ?>
                                </a>
                            </strong>
                            <div class="row-actions">
                                <span class="edit">
                                    <a href="<?php echo esc_url(get_edit_post_link($latwaitt_post['id'])); ?>"><?php esc_html_e('Edit', 'latw-ai-translation-for-translatepress'); ?></a> |
                                </span>
                                <span class="view">
                                    <a href="<?php echo esc_url(get_permalink($latwaitt_post['id'])); ?>" target="_blank"><?php esc_html_e('View', 'latw-ai-translation-for-translatepress'); ?></a>
                                </span>
                            </div>
                        </td>
                        <td class="status column-status" data-colname="<?php esc_attr_e('Status', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php $latwaitt_post_status_key = ($latwaitt_post['status'] === 'publish') ? 'publish' : 'draft'; ?>
                            <span class="latwaitt-post-status latwaitt-post-status-<?php echo esc_attr($latwaitt_post_status_key); ?>"><span class="latwaitt-dot"></span><?php echo $latwaitt_post_status_key === 'publish' ? esc_html__('Published', 'latw-ai-translation-for-translatepress') : esc_html__('Draft', 'latw-ai-translation-for-translatepress'); ?></span>
                        </td>
                        <td class="source-lang column-source-lang" data-colname="<?php esc_attr_e('Source Language', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            echo esc_html(isset($latwaitt_active_languages[$latwaitt_post['source_lang']])
                                ? $latwaitt_active_languages[$latwaitt_post['source_lang']]['native_name']
                                : $latwaitt_post['source_lang']);
                            ?>
                        </td>
                        <td class="langs column-langs column-missing-langs" data-colname="<?php esc_attr_e('Languages', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            $latwaitt_lc_object_id = $latwaitt_post['id'];
                            $latwaitt_lc_langs     = $latwaitt_post['langs'];
                            $latwaitt_lc_cb_class  = 'latwaitt-select-lang';
                            $latwaitt_lc_all_class = 'latwaitt-select-all-langs';
                            $latwaitt_lc_blocked   = $latwaitt_blocked;
                            $latwaitt_lc_preview   = array('type' => 'post');
                            // The boxes to start ticked: the languages that still need
                            // work, narrowed by the Language and Translation state filters.
                            $latwaitt_lc_wanted    = isset($latwaitt_post['wanted_languages']) ? $latwaitt_post['wanted_languages'] : null;
                            include LATWAITT_PLUGIN_DIR . 'admin/views/partials/language-cell.php';
                            ?>
                        </td>
                        <td class="date column-date" data-colname="<?php esc_attr_e('Last Modified', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php echo esc_html(mysql2date('Y-m-d H:i', $latwaitt_post['modified'])); ?>
                        </td>
                        <td class="actions column-actions" data-colname="<?php esc_attr_e('Actions', 'latw-ai-translation-for-translatepress'); ?>">
                            <button type="button" class="button button-primary latwaitt-translate-single" data-post-id="<?php echo esc_attr($latwaitt_post['id']); ?>"
                                    <?php disabled($latwaitt_blocked !== '' || !$latwaitt_has_work); ?>>
                                <span class="latwaitt-mark" aria-hidden="true"></span>
                                <?php esc_html_e('Translate', 'latw-ai-translation-for-translatepress'); ?>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <div class="tablenav bottom">
                <?php $latwaitt_render_pagination(false); ?>
                <br class="clear">
            </div>

        </div>

        <?php endif; ?>
    <?php endif; ?>

    <?php
    echo wp_kses_post($latwaitt_freemium->get_pro_feature_notice_html(
        __('Make the translation job faster and more effective. The Pro version turns this page into a bulk workflow.', 'latw-ai-translation-for-translatepress'),
        array(
            __('Batch processing — select hundreds of posts at once and let them translate in parallel in the background, instead of going item by item.', 'latw-ai-translation-for-translatepress'),
            __('Automatic translation — new text is translated as TranslatePress collects it, within a daily limit you set, without opening this screen.', 'latw-ai-translation-for-translatepress'),
        )
    ));
    ?>
</div>

<?php
// The bulk translate window. Used only when an add-on adds Translate to the
// bulk actions (latwaitt_bulk_actions); this plugin translates from the rows.
$latwaitt_tm_title  = __('Translate selected pages', 'latw-ai-translation-for-translatepress');
$latwaitt_tm_memory = 'latwaitt_mode_pages';
include LATWAITT_PLUGIN_DIR . 'admin/views/partials/translate-modal.php';
?>

<!-- Translate Again Modal -->
<div id="latwaitt-translate-again-modal" class="latwaitt-modal" style="display: none;">
    <div class="latwaitt-modal-overlay"></div>
    <div class="latwaitt-modal-content">
        <div class="latwaitt-modal-header">
            <h2><?php esc_html_e('Translate Again', 'latw-ai-translation-for-translatepress'); ?></h2>
            <button type="button" class="latwaitt-modal-close" aria-label="<?php esc_attr_e('Close', 'latw-ai-translation-for-translatepress'); ?>">&times;</button>
        </div>
        <div class="latwaitt-modal-body">
            <?php
            // Read by admin.js and sent as again_scope. The handler treats
            // anything but 'all' and 'keep_latw' as 'machine', so hand
            // corrections are replaced only when this says so.
            //
            // 'keep_latw' is disabled until LATW has read which translations
            // it made earlier (LATWAITT_String_Registry::is_ready()). The
            // gate is in two places on purpose: this is presentation, and
            // LATWAITT_Ajax_Handler::require_registry_ready() refuses the
            // request as well.
            $latwaitt_registry_ready = LATWAITT_String_Registry::is_ready();
            ?>
            <div class="latwaitt-field latwaitt-retranslate-scope">
                <label for="latwaitt-retranslate-scope" class="latwaitt-field-label"><?php esc_html_e('What to replace:', 'latw-ai-translation-for-translatepress'); ?></label>
                <select id="latwaitt-retranslate-scope" class="regular-text">
                    <option value="machine" selected><?php esc_html_e('Machine translations only', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="keep_latw" <?php disabled(!$latwaitt_registry_ready); ?>><?php esc_html_e('Machine translations, except those made with LATW', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="all"><?php esc_html_e('Everything, from scratch', 'latw-ai-translation-for-translatepress'); ?></option>
                </select>
                <?php // One note per choice; admin.js shows the one for the selected option. ?>
                <span class="latwaitt-choice-note latwaitt-retranslate-scope-note" data-scope="machine"><?php esc_html_e('Translations you corrected by hand in the TranslatePress editor are kept.', 'latw-ai-translation-for-translatepress'); ?></span>
                <span class="latwaitt-choice-note latwaitt-retranslate-scope-note" data-scope="keep_latw" style="display: none;"><?php esc_html_e('Replaces translations from other engines and fills in what is missing. Text LATW has already translated stays as it is — on this page and on every other page that uses the same text. Hand corrections are kept.', 'latw-ai-translation-for-translatepress'); ?></span>
                <span class="latwaitt-choice-note latwaitt-retranslate-scope-note" data-scope="all" style="display: none;"><?php esc_html_e('Translations you corrected by hand are replaced too. There is no undo.', 'latw-ai-translation-for-translatepress'); ?></span>
                <?php if (!$latwaitt_registry_ready): ?>
                <span class="latwaitt-choice-note"><?php esc_html_e('"Machine translations, except those made with LATW" is available in a few minutes: LATW is reading which translations it made earlier.', 'latw-ai-translation-for-translatepress'); ?></span>
                <?php endif; ?>
            </div>
            <div class="latwaitt-modal-step-1">
                <p><?php esc_html_e('Select a content type:', 'latw-ai-translation-for-translatepress'); ?></p>
                <div class="latwaitt-field">
                    <label for="latwaitt-retranslate-post-type" class="latwaitt-field-label">
                        <?php esc_html_e('Content Type:', 'latw-ai-translation-for-translatepress'); ?>
                    </label>
                    <select id="latwaitt-retranslate-post-type" class="regular-text">
                        <option value=""><?php esc_html_e('-- Select Content Type --', 'latw-ai-translation-for-translatepress'); ?></option>
                        <?php foreach ($latwaitt_post_types as $latwaitt_modal_pt): ?>
                            <option value="<?php echo esc_attr($latwaitt_modal_pt['name']); ?>">
                                <?php echo esc_html($latwaitt_modal_pt['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="button" class="button button-primary" id="latwaitt-load-translated-posts">
                    <?php esc_html_e('Load Pages', 'latw-ai-translation-for-translatepress'); ?>
                </button>
            </div>

            <div class="latwaitt-modal-step-2" style="display: none;">
                <div id="latwaitt-retranslate-posts-container">
                    <p><?php esc_html_e('Loading…', 'latw-ai-translation-for-translatepress'); ?></p>
                </div>
                <div class="latwaitt-modal-actions">
                    <?php
                    /**
                     * Buttons beside the Translate Again modal's Back button.
                     *
                     * The table inside the modal is built in JavaScript, so an
                     * extension adding a column there listens for the
                     * `latwaitt:retranslate-head` and `latwaitt:retranslate-row`
                     * events as well as printing its button here.
                     */
                    do_action('latwaitt_retranslate_modal_actions');
                    ?>
                    <button type="button" class="button" id="latwaitt-retranslate-back">
                        <?php esc_html_e('Back', 'latw-ai-translation-for-translatepress'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
