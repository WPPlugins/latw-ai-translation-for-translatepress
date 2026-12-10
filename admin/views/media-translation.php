<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Media screen: the Media Library's images and the translation state of
 * their texts.
 *
 * Expected locals (from LATWAITT_Admin::render_media_translation()):
 * @var bool   $latwaitt_trp_active
 * @var array  $latwaitt_target_languages
 * @var array  $latwaitt_active_languages
 * @var array  $latwaitt_args            used, status, language, s, sort, paged, per_page
 * @var array  $latwaitt_media_data      items, total, total_pages, current_page, per_page
 * @var array  $latwaitt_queue_data
 * @var array  $latwaitt_queue_items
 * @var int    $latwaitt_queue_paged
 * @var string $latwaitt_queue_base_url
 * @var string $latwaitt_base_url
 */

$latwaitt_freemium    = LATWAITT()->freemium;
$latwaitt_total       = (int) $latwaitt_media_data['total'];
$latwaitt_total_pages = (int) $latwaitt_media_data['total_pages'];
$latwaitt_items       = (array) $latwaitt_media_data['items'];
$latwaitt_paged       = (int) $latwaitt_args['paged'];
$latwaitt_per_page    = (int) $latwaitt_args['per_page'];
$latwaitt_search      = (string) $latwaitt_args['s'];
$latwaitt_has_filters = $latwaitt_args['used'] !== '' || $latwaitt_args['status'] !== '' || $latwaitt_args['language'] !== '' || $latwaitt_args['sort'] !== 'newest';

$latwaitt_clear_url = add_query_arg(array('page' => 'latwaitt-media-translation'), admin_url('admin.php'));

$latwaitt_pag_base = add_query_arg(array(
    'page'          => 'latwaitt-media-translation',
    'used'          => $latwaitt_args['used'],
    'status_filter' => $latwaitt_args['status'],
    'language'      => $latwaitt_args['language'],
    's'             => $latwaitt_search,
    'sort'          => $latwaitt_args['sort'],
    'per_page'      => $latwaitt_per_page,
), admin_url('admin.php'));

// The filters as the queue handler reads them back for "select all that
// match" (LATWAITT_AJAX_Handler::queue_media_translations()); it lists the
// images again from these, never from ids the browser sends.
$latwaitt_filter_args = array(
    'used'     => $latwaitt_args['used'],
    'status'   => $latwaitt_args['status'],
    'language' => $latwaitt_args['language'],
    's'        => $latwaitt_search,
    'sort'     => $latwaitt_args['sort'],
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
    $latwaitt_pg_form_id     = 'latwaitt-media-filter-form';
    $latwaitt_pg_sizes       = LATWAITT_Media_Translation::PAGE_SIZES;

    include LATWAITT_PLUGIN_DIR . 'admin/views/partials/pagination.php';
};

$latwaitt_used_tip = __('Counts the products, posts and pages that use the image as their featured image, in a WooCommerce product gallery or as a variation image, or that it is attached to. Images placed by page builders outside the post content are not counted.', 'latw-ai-translation-for-translatepress');
?>
<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('Media Translation', 'latw-ai-translation-for-translatepress')); ?>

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
            <p><?php esc_html_e('Media translation needs TranslatePress. Install and activate TranslatePress, then try again.', 'latw-ai-translation-for-translatepress'); ?></p>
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
    <?php else: ?>

    <p class="description latwaitt-media-note">
        <?php esc_html_e('Only texts TranslatePress has already collected can be translated here. TranslatePress collects alt texts only with its SEO Pack add-on. A text shared by several images is translated once.', 'latw-ai-translation-for-translatepress'); ?>
    </p>

    <div class="latwaitt-translations-panel">

        <!-- Filter Bar -->
        <div class="latwaitt-filter-bar" data-tab="media-translation">
            <form method="get" id="latwaitt-media-filter-form">
                <input type="hidden" name="page" value="latwaitt-media-translation">

                <label class="screen-reader-text" for="latwaitt-media-search-input"><?php esc_html_e('Search', 'latw-ai-translation-for-translatepress'); ?></label>
                <input type="search" class="latwaitt-filter-search" id="latwaitt-media-search-input" name="s" value="<?php echo esc_attr($latwaitt_search); ?>" placeholder="<?php esc_attr_e('Search file name, title, alt text…', 'latw-ai-translation-for-translatepress'); ?>">

                <label class="latwaitt-filter-label" for="latwaitt-media-filter-used"><?php esc_html_e('Used in:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="used" id="latwaitt-media-filter-used">
                        <option value=""         <?php selected($latwaitt_args['used'], ''); ?>><?php esc_html_e('All images', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="products" <?php selected($latwaitt_args['used'], 'products'); ?>><?php esc_html_e('Products', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="posts"    <?php selected($latwaitt_args['used'], 'posts'); ?>><?php esc_html_e('Posts', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="pages"    <?php selected($latwaitt_args['used'], 'pages'); ?>><?php esc_html_e('Pages', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="none"     <?php selected($latwaitt_args['used'], 'none'); ?>><?php esc_html_e('Not used', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>

                <label class="latwaitt-filter-label" for="latwaitt-media-filter-status"><?php esc_html_e('Status:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="status_filter" id="latwaitt-media-filter-status">
                        <option value=""              <?php selected($latwaitt_args['status'], ''); ?>><?php esc_html_e('All', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="untranslated"  <?php selected($latwaitt_args['status'], 'untranslated'); ?>><?php esc_html_e('Missing a translation', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="translated"    <?php selected($latwaitt_args['status'], 'translated'); ?>><?php esc_html_e('Fully translated', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="not_collected" <?php selected($latwaitt_args['status'], 'not_collected'); ?>><?php esc_html_e('Not collected by TranslatePress', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>

                <?php if (count($latwaitt_target_languages) > 1): ?>
                <label class="latwaitt-filter-label" for="latwaitt-media-filter-language"><?php esc_html_e('Language:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="language" id="latwaitt-media-filter-language">
                        <option value=""><?php esc_html_e('All target languages', 'latw-ai-translation-for-translatepress'); ?></option>
                        <?php foreach ($latwaitt_target_languages as $latwaitt_lang_code): ?>
                            <option value="<?php echo esc_attr($latwaitt_lang_code); ?>" <?php selected($latwaitt_args['language'], $latwaitt_lang_code); ?>>
                                <?php echo esc_html(isset($latwaitt_active_languages[$latwaitt_lang_code]['display_name']) ? $latwaitt_active_languages[$latwaitt_lang_code]['display_name'] : $latwaitt_lang_code); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>

                <label class="latwaitt-filter-label" for="latwaitt-media-filter-sort"><?php esc_html_e('Sort:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="sort" id="latwaitt-media-filter-sort">
                        <option value="newest" <?php selected($latwaitt_args['sort'], 'newest'); ?>><?php esc_html_e('Newest first', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="oldest" <?php selected($latwaitt_args['sort'], 'oldest'); ?>><?php esc_html_e('Oldest first', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="id"     <?php selected($latwaitt_args['sort'], 'id'); ?>><?php esc_html_e('ID', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="file"   <?php selected($latwaitt_args['sort'], 'file'); ?>><?php esc_html_e('File name', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>

                <input type="submit" class="button" value="<?php esc_attr_e('Filter', 'latw-ai-translation-for-translatepress'); ?>">

                <?php if ($latwaitt_has_filters || $latwaitt_search !== ''): ?>
                <a href="<?php echo esc_url($latwaitt_clear_url); ?>" class="button latwaitt-clear-filters">
                    <?php esc_html_e('Clear Filters', 'latw-ai-translation-for-translatepress'); ?>
                </a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Bulk actions and pagination -->
        <div class="tablenav top">
            <?php LATWAITT_Admin::render_bulk_actions('media', '', 'latwaitt-media-status'); ?>

            <?php $latwaitt_render_pagination(); ?>
            <br class="clear">
        </div>

        <?php include LATWAITT_PLUGIN_DIR . 'admin/views/partials/lang-legend.php'; ?>

        <?php if (empty($latwaitt_items)): ?>
            <div class="notice notice-info"><p><?php esc_html_e('No images match your filters.', 'latw-ai-translation-for-translatepress'); ?></p></div>
        <?php else: ?>

        <?php if ($latwaitt_total > count($latwaitt_items)): ?>
        <div id="latwaitt-media-select-matching" class="latwaitt-select-matching" style="display:none;"
             data-total="<?php echo esc_attr($latwaitt_total); ?>"
             data-filters="<?php echo esc_attr(wp_json_encode($latwaitt_filter_args)); ?>">
            <p class="latwaitt-select-matching-page">
                <?php
                echo esc_html(sprintf(
                    /* translators: %d: number of images shown on this page */
                    _n('The %d image on this page is selected.', 'All %d images on this page are selected.', count($latwaitt_items), 'latw-ai-translation-for-translatepress'),
                    count($latwaitt_items)
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-media-select-matching-btn">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: total number of images matching the current filters */
                        __('Select all %s images that match the filters', 'latw-ai-translation-for-translatepress'),
                        number_format_i18n($latwaitt_total)
                    ));
                    ?>
                </button>
            </p>
            <p class="latwaitt-select-matching-all" style="display:none;">
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: total number of matching images, 2: maximum images queued per run */
                    __('All %1$s images that match the filters are selected, in the languages ticked on this page. Up to %2$s are queued per run.', 'latw-ai-translation-for-translatepress'),
                    number_format_i18n($latwaitt_total),
                    number_format_i18n(LATWAITT_String_Translator::BULK_LIMIT)
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-media-select-matching-clear">
                    <?php esc_html_e('Clear selection', 'latw-ai-translation-for-translatepress'); ?>
                </button>
            </p>
        </div>
        <?php endif; ?>

        <form id="latwaitt-media-form" method="post" onsubmit="return false;">
            <table class="wp-list-table widefat striped latwaitt-media-table" id="latwaitt-media-table">
                <thead>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-media-select-all">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('Image', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Alt text', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Caption', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column latwaitt-media-used-col">
                            <span title="<?php echo esc_attr($latwaitt_used_tip); ?>"><?php esc_html_e('Used in', 'latw-ai-translation-for-translatepress'); ?> <span class="dashicons dashicons-editor-help" aria-hidden="true"></span></span>
                            <span class="screen-reader-text"><?php echo esc_html($latwaitt_used_tip); ?></span>
                        </th>
                        <?php foreach ($latwaitt_target_languages as $latwaitt_lang_code): ?>
                        <th scope="col" class="manage-column latwaitt-media-lang-col"><?php echo esc_html(isset($latwaitt_active_languages[$latwaitt_lang_code]['display_name']) ? $latwaitt_active_languages[$latwaitt_lang_code]['display_name'] : $latwaitt_lang_code); ?></th>
                        <?php endforeach; ?>
                        <th scope="col" class="manage-column column-actions"><?php esc_html_e('Actions', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($latwaitt_items as $latwaitt_item): ?>
                    <?php
                    $latwaitt_image_id = (int) $latwaitt_item['id'];
                    $latwaitt_alt_view = function_exists('mb_strimwidth') ? mb_strimwidth((string) $latwaitt_item['alt'], 0, 120, '…') : (string) $latwaitt_item['alt'];
                    $latwaitt_cap_view = function_exists('mb_strimwidth') ? mb_strimwidth(wp_strip_all_tags((string) $latwaitt_item['caption']), 0, 120, '…') : wp_strip_all_tags((string) $latwaitt_item['caption']);
                    ?>
                    <tr data-attachment-id="<?php echo esc_attr($latwaitt_image_id); ?>">
                        <th scope="row" class="check-column">
                            <input type="checkbox" class="latwaitt-media-cb" value="<?php echo esc_attr($latwaitt_image_id); ?>">
                        </th>
                        <td class="column-primary latwaitt-media-image" data-colname="<?php esc_attr_e('Image', 'latw-ai-translation-for-translatepress'); ?>">
                            <div class="latwaitt-media-thumb"><?php echo wp_kses_post($latwaitt_item['thumbnail']); ?></div>
                            <div class="latwaitt-media-name">
                                <strong>
                                    <?php if ($latwaitt_item['edit_url'] !== ''): ?>
                                        <a href="<?php echo esc_url($latwaitt_item['edit_url']); ?>" class="row-title"><?php echo esc_html($latwaitt_item['file'] !== '' ? $latwaitt_item['file'] : '#' . $latwaitt_image_id); ?></a>
                                    <?php else: ?>
                                        <?php echo esc_html($latwaitt_item['file'] !== '' ? $latwaitt_item['file'] : '#' . $latwaitt_image_id); ?>
                                    <?php endif; ?>
                                </strong>
                                <?php if (trim((string) $latwaitt_item['title']) !== ''): ?>
                                    <div class="latwaitt-mono-meta"><?php echo esc_html($latwaitt_item['title']); ?></div>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td data-colname="<?php esc_attr_e('Alt text', 'latw-ai-translation-for-translatepress'); ?>"><?php echo $latwaitt_alt_view !== '' ? esc_html($latwaitt_alt_view) : '<span class="latwaitt-muted">—</span>'; ?></td>
                        <td data-colname="<?php esc_attr_e('Caption', 'latw-ai-translation-for-translatepress'); ?>"><?php echo $latwaitt_cap_view !== '' ? esc_html($latwaitt_cap_view) : '<span class="latwaitt-muted">—</span>'; ?></td>
                        <td class="latwaitt-media-used" data-colname="<?php esc_attr_e('Used in', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            $latwaitt_used_parts = array();
                            if ($latwaitt_item['used']['products'] > 0) {
                                $latwaitt_used_parts[] = sprintf(
                                    /* translators: %s: number of products that use the image */
                                    _n('%s product', '%s products', $latwaitt_item['used']['products'], 'latw-ai-translation-for-translatepress'),
                                    number_format_i18n($latwaitt_item['used']['products'])
                                );
                            }
                            if ($latwaitt_item['used']['posts'] > 0) {
                                $latwaitt_used_parts[] = sprintf(
                                    /* translators: %s: number of posts that use the image */
                                    _n('%s post', '%s posts', $latwaitt_item['used']['posts'], 'latw-ai-translation-for-translatepress'),
                                    number_format_i18n($latwaitt_item['used']['posts'])
                                );
                            }
                            if ($latwaitt_item['used']['pages'] > 0) {
                                $latwaitt_used_parts[] = sprintf(
                                    /* translators: %s: number of pages that use the image */
                                    _n('%s page', '%s pages', $latwaitt_item['used']['pages'], 'latw-ai-translation-for-translatepress'),
                                    number_format_i18n($latwaitt_item['used']['pages'])
                                );
                            }
                            echo empty($latwaitt_used_parts) ? '<span class="latwaitt-muted">—</span>' : esc_html(implode(', ', $latwaitt_used_parts));
                            ?>
                        </td>
                        <?php foreach ($latwaitt_item['langs'] as $latwaitt_cell): ?>
                        <?php
                        $latwaitt_state  = $latwaitt_cell['state'];
                        $latwaitt_queue  = (string) $latwaitt_cell['queue_status'];
                        $latwaitt_active = $latwaitt_queue !== '';
                        $latwaitt_running = ($latwaitt_queue === 'in_progress' || $latwaitt_queue === 'cloud');
                        ?>
                        <td class="latwaitt-media-lang" data-colname="<?php echo esc_attr($latwaitt_cell['label']); ?>">
                            <?php if ($latwaitt_state === 'none'): ?>
                                <span class="latwaitt-muted"><?php esc_html_e('Nothing to translate', 'latw-ai-translation-for-translatepress'); ?></span>
                            <?php elseif ($latwaitt_state === 'uncollected'): ?>
                                <span class="latwaitt-muted" title="<?php esc_attr_e('TranslatePress has no original for any of this image’s texts yet, so nothing can be translated. Open a page that shows the image first.', 'latw-ai-translation-for-translatepress'); ?>"><?php esc_html_e('Not collected by TranslatePress', 'latw-ai-translation-for-translatepress'); ?></span>
                            <?php else: ?>
                                <?php
                                if ($latwaitt_active) {
                                    $latwaitt_class = $latwaitt_running ? 'is-progress' : 'is-queued';
                                    $latwaitt_title = $latwaitt_running ? __('Translating…', 'latw-ai-translation-for-translatepress') : __('Queued', 'latw-ai-translation-for-translatepress');
                                } elseif ($latwaitt_state === 'translated') {
                                    $latwaitt_class = 'is-current';
                                    $latwaitt_title = __('Fully translated — nothing left to send', 'latw-ai-translation-for-translatepress');
                                } elseif ($latwaitt_state === 'outdated') {
                                    $latwaitt_class = 'is-outdated';
                                    $latwaitt_title = __('Some of the texts are translated', 'latw-ai-translation-for-translatepress');
                                } else {
                                    $latwaitt_class = 'is-missing';
                                    $latwaitt_title = __('Not translated yet', 'latw-ai-translation-for-translatepress');
                                }
                                ?>
                                <label class="latwaitt-lang-checkbox-label<?php echo $latwaitt_active ? ' latwaitt-lang-disabled' : ''; ?>" title="<?php echo esc_attr($latwaitt_title); ?>">
                                    <input type="checkbox" class="latwaitt-media-lang-cb"
                                           data-attachment-id="<?php echo esc_attr($latwaitt_image_id); ?>"
                                           data-lang-code="<?php echo esc_attr($latwaitt_cell['code']); ?>"
                                           data-state="<?php echo esc_attr($latwaitt_state); ?>"
                                           value="<?php echo esc_attr($latwaitt_cell['code']); ?>"
                                           <?php disabled($latwaitt_active); ?>
                                           <?php checked(!$latwaitt_active && $latwaitt_state !== 'translated'); ?>>
                                    <span class="latwaitt-lang-state <?php echo esc_attr($latwaitt_class); ?>" aria-hidden="true"></span>
                                    <?php
                                    echo esc_html(sprintf(
                                        /* translators: 1: number of the image's texts that are translated in the language, 2: number of its texts TranslatePress collected */
                                        __('%1$d / %2$d', 'latw-ai-translation-for-translatepress'),
                                        (int) $latwaitt_cell['translated'],
                                        (int) $latwaitt_cell['collected']
                                    ));
                                    ?>
                                    <span class="screen-reader-text">(<?php echo esc_html($latwaitt_title); ?>)</span>
                                </label>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                        <td class="column-actions" data-colname="<?php esc_attr_e('Actions', 'latw-ai-translation-for-translatepress'); ?>">
                            <button type="button" class="latwaitt-preview-strings latwaitt-media-preview"
                                    data-attachment-id="<?php echo esc_attr($latwaitt_image_id); ?>"
                                    title="<?php esc_attr_e('See every text of the image, whether TranslatePress collected it, and its translation in each language', 'latw-ai-translation-for-translatepress'); ?>">
                                <svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true" focusable="false"><path d="M1.2 8s2.5-4.6 6.8-4.6S14.8 8 14.8 8s-2.5 4.6-6.8 4.6S1.2 8 1.2 8z" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/><circle cx="8" cy="8" r="2.1" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                                <?php esc_html_e('Preview', 'latw-ai-translation-for-translatepress'); ?>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-media-select-all-foot">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('Image', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Alt text', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Caption', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Used in', 'latw-ai-translation-for-translatepress'); ?></th>
                        <?php foreach ($latwaitt_target_languages as $latwaitt_lang_code): ?>
                        <th scope="col" class="manage-column"><?php echo esc_html(isset($latwaitt_active_languages[$latwaitt_lang_code]['display_name']) ? $latwaitt_active_languages[$latwaitt_lang_code]['display_name'] : $latwaitt_lang_code); ?></th>
                        <?php endforeach; ?>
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

    <?php
    $latwaitt_tm_title  = __('Translate selected images', 'latw-ai-translation-for-translatepress');
    $latwaitt_tm_memory = 'latwaitt_mode_media';
    include LATWAITT_PLUGIN_DIR . 'admin/views/partials/translate-modal.php';
    ?>
</div>
