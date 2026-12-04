<?php
if (!defined('ABSPATH')) exit;

/**
 * @var array  $latwaitt_target_languages
 * @var array  $latwaitt_active_languages
 * @var bool   $latwaitt_st_active
 * @var array  $latwaitt_domains
 * @var array  $latwaitt_source_languages
 * @var array  $latwaitt_strings_data
 * @var array  $latwaitt_queue_items
 * @var array  $latwaitt_queue_data
 * @var int    $latwaitt_queue_paged
 * @var string $latwaitt_queue_base_url
 * @var string $latwaitt_base_url
 * @var string $latwaitt_domain
 * @var string $latwaitt_source_lang
 * @var string $latwaitt_language
 * @var string $latwaitt_string_type
 * @var array  $latwaitt_string_types
 * @var array  $latwaitt_string_langs
 * @var bool   $latwaitt_is_gettext
 * @var string $latwaitt_status_filter
 * @var string $latwaitt_search
 * @var string $latwaitt_placement
 * @var bool   $latwaitt_show_noise
 * @var int    $latwaitt_paged
 * @var int    $latwaitt_per_page
 */

$latwaitt_freemium = LATWAITT()->freemium;

$latwaitt_has_filters = !empty($latwaitt_domain) || !empty($latwaitt_language) || $latwaitt_placement !== '' || !empty($latwaitt_show_noise) || $latwaitt_status_filter !== 'untranslated_any';
$latwaitt_clear_url   = add_query_arg(array('page' => 'latwaitt-string-translations', 'string_type' => $latwaitt_string_type), admin_url('admin.php'));

$latwaitt_type_labels = array(
    LATWAITT_String_Translator::TYPE_REGULAR => __('Page strings', 'latw-ai-translation-for-translatepress'),
    LATWAITT_String_Translator::TYPE_GETTEXT => __('Theme & plugin strings (gettext)', 'latw-ai-translation-for-translatepress'),
);

$latwaitt_total       = isset($latwaitt_strings_data['total']) ? (int) $latwaitt_strings_data['total'] : 0;
$latwaitt_total_pages = isset($latwaitt_strings_data['total_pages']) ? (int) $latwaitt_strings_data['total_pages'] : 0;

$latwaitt_pag_base = add_query_arg(array(
    'page'          => 'latwaitt-string-translations',
    'string_type'   => $latwaitt_string_type,
    'domain'        => $latwaitt_domain,
    'language'      => $latwaitt_language,
    'status_filter' => $latwaitt_status_filter,
    's'             => $latwaitt_search,
    'placement'     => $latwaitt_placement,
    'show_noise'    => !empty($latwaitt_show_noise) ? '1' : '',
    'per_page'      => $latwaitt_per_page,
), admin_url('admin.php'));

// The filters as the queue handler reads them back for "select all that
// match" (LATWAITT_Ajax_Handler::matching_string_ids()).
$latwaitt_filter_args = array(
    'string_type'   => $latwaitt_string_type,
    'domain'        => $latwaitt_domain,
    'language'      => $latwaitt_language,
    'status_filter' => $latwaitt_status_filter,
    's'             => $latwaitt_search,
    'placement'     => $latwaitt_placement,
    'show_noise'    => !empty($latwaitt_show_noise) ? 1 : 0,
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
    $latwaitt_pg_form_id     = 'latwaitt-filter-form';

    include LATWAITT_PLUGIN_DIR . 'admin/views/partials/pagination.php';
};
?>
<div class="wrap">
    <?php LATWAITT_Admin::page_header_open(__('String Translation', 'latw-ai-translation-for-translatepress')); ?>

    <?php if (LATWAITT_Admin::show_check_responses_button()): ?>
    <button type="button" class="button latwaitt-check-responses-btn" id="latwaitt-check-responses-btn">
        <span class="dashicons dashicons-search"></span>
        <?php esc_html_e('Check Responses', 'latw-ai-translation-for-translatepress'); ?>
    </button>
    <?php endif; ?>
    <?php LATWAITT_Admin::page_header_close(); ?>

    <?php echo wp_kses_post($latwaitt_freemium->get_upgrade_banner_html()); ?>

    <?php if (!$latwaitt_st_active): ?>
        <div class="notice notice-error">
            <p><?php esc_html_e('String translation needs TranslatePress. Install and activate TranslatePress, then open your site in a translated language so it can collect the strings.', 'latw-ai-translation-for-translatepress'); ?></p>
        </div>
        </div>
        <?php return; ?>
    <?php endif; ?>

    <?php
    // One tab per kind of string: page strings from TranslatePress's
    // dictionary, and gettext. latwaitt_string_scope can take either away.
    ?>
    <nav class="nav-tab-wrapper wp-clearfix latwaitt-string-type-tabs">
        <?php foreach ($latwaitt_string_types as $latwaitt_type): ?>
            <a href="<?php echo esc_url(add_query_arg(array('page' => 'latwaitt-string-translations', 'string_type' => $latwaitt_type), admin_url('admin.php'))); ?>"
               class="nav-tab <?php echo $latwaitt_type === $latwaitt_string_type ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html(isset($latwaitt_type_labels[$latwaitt_type]) ? $latwaitt_type_labels[$latwaitt_type] : $latwaitt_type); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- Shared Active Queue -->
    <?php include LATWAITT_PLUGIN_DIR . 'admin/views/partials/queue-table.php'; ?>

    <?php if (empty($latwaitt_target_languages)): ?>
        <div class="notice notice-warning">
            <p>
                <?php esc_html_e('No target languages configured. Please configure target languages in', 'latw-ai-translation-for-translatepress'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=latwaitt-settings')); ?>"><?php esc_html_e('Settings', 'latw-ai-translation-for-translatepress'); ?></a>
            </p>
        </div>
    <?php endif; ?>

    <div class="latwaitt-translations-panel">

        <?php
        // The filters, as hidden fields, for the two small forms below that
        // keep them while the page size or the search changes.
        // status_filter is always emitted — even when '' ("All") — because
        // omitting it falls back to the screen's default ('untranslated_any').
        $latwaitt_hidden_filters = array(
            'string_type'   => $latwaitt_string_type,
            'status_filter' => $latwaitt_status_filter,
        );
        if ($latwaitt_domain !== '')          $latwaitt_hidden_filters['domain']     = $latwaitt_domain;
        if ($latwaitt_language !== '')        $latwaitt_hidden_filters['language']   = $latwaitt_language;
        if ($latwaitt_placement !== '')       $latwaitt_hidden_filters['placement']  = $latwaitt_placement;
        if (!empty($latwaitt_show_noise))     $latwaitt_hidden_filters['show_noise'] = '1';
        ?>

        <!-- Filter Bar -->
        <div class="latwaitt-filter-bar" data-tab="string-translations">
            <form method="get" id="latwaitt-filter-form">
                <input type="hidden" name="page" value="latwaitt-string-translations">
                <input type="hidden" name="string_type" value="<?php echo esc_attr($latwaitt_string_type); ?>">
                <?php if ($latwaitt_search !== ''): ?>
                <input type="hidden" name="s" value="<?php echo esc_attr($latwaitt_search); ?>">
                <?php endif; ?>

                <?php if ($latwaitt_is_gettext): ?>
                <label class="latwaitt-filter-label" for="latwaitt-filter-domain"><?php esc_html_e('Domain:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="domain" id="latwaitt-filter-domain">
                        <option value=""><?php esc_html_e('All Domains', 'latw-ai-translation-for-translatepress'); ?></option>
                        <?php foreach ($latwaitt_domains as $latwaitt_dom): ?>
                            <option value="<?php echo esc_attr($latwaitt_dom); ?>" <?php selected($latwaitt_domain, $latwaitt_dom); ?>>
                                <?php echo esc_html($latwaitt_dom); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>

                <?php if (count($latwaitt_string_langs) > 1): ?>
                <label class="latwaitt-filter-label" for="latwaitt-filter-language"><?php esc_html_e('Language:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="language" id="latwaitt-filter-language">
                        <option value=""><?php esc_html_e('Any target language', 'latw-ai-translation-for-translatepress'); ?></option>
                        <?php foreach ($latwaitt_string_langs as $latwaitt_lc): ?>
                            <option value="<?php echo esc_attr($latwaitt_lc); ?>" <?php selected($latwaitt_language, $latwaitt_lc); ?>>
                                <?php echo esc_html(isset($latwaitt_active_languages[$latwaitt_lc]) ? $latwaitt_active_languages[$latwaitt_lc]['display_name'] : $latwaitt_lc); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>

                <?php if (!$latwaitt_is_gettext): ?>
                <?php
                // Text outside a post's title and content — sidebars, widgets,
                // menus, header, footer — is never linked to a page by
                // TranslatePress, so no page job on the Pages screen carries it.
                // Image texts (alt, caption, title, description) are never
                // linked either; "Images" finds them by the Media Library.
                ?>
                <label class="latwaitt-filter-label" for="latwaitt-filter-placement"><?php esc_html_e('Appears in:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="placement" id="latwaitt-filter-placement">
                        <option value="" <?php selected($latwaitt_placement, ''); ?>><?php esc_html_e('Anywhere', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="<?php echo esc_attr(LATWAITT_String_Translator::PLACEMENT_PAGE); ?>" <?php selected($latwaitt_placement, LATWAITT_String_Translator::PLACEMENT_PAGE); ?>><?php esc_html_e('Page content', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="<?php echo esc_attr(LATWAITT_String_Translator::PLACEMENT_SHARED); ?>" <?php selected($latwaitt_placement, LATWAITT_String_Translator::PLACEMENT_SHARED); ?>><?php esc_html_e('Sidebar, menus, header, footer', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="<?php echo esc_attr(LATWAITT_String_Translator::PLACEMENT_IMAGES); ?>" <?php selected($latwaitt_placement, LATWAITT_String_Translator::PLACEMENT_IMAGES); ?>><?php esc_html_e('Images: alt text, captions, titles', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>
                <?php endif; ?>

                <label class="latwaitt-filter-label" for="latwaitt-filter-status"><?php esc_html_e('Status:', 'latw-ai-translation-for-translatepress'); ?>
                    <select name="status_filter" id="latwaitt-filter-status">
                        <option value="untranslated_any" <?php selected($latwaitt_status_filter, 'untranslated_any'); ?>><?php esc_html_e('Missing any target', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="translated_all"   <?php selected($latwaitt_status_filter, 'translated_all'); ?>><?php esc_html_e('Translated to all targets', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="machine"          <?php selected($latwaitt_status_filter, 'machine'); ?>><?php esc_html_e('Translated automatically', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value="human"            <?php selected($latwaitt_status_filter, 'human'); ?>><?php esc_html_e('Translated by hand', 'latw-ai-translation-for-translatepress'); ?></option>
                        <option value=""                 <?php selected($latwaitt_status_filter, ''); ?>><?php esc_html_e('All', 'latw-ai-translation-for-translatepress'); ?></option>
                    </select>
                </label>

                <?php if (!$latwaitt_is_gettext): ?>
                <label class="latwaitt-filter-label latwaitt-filter-checkbox" for="latwaitt-filter-show-noise">
                    <input type="checkbox" name="show_noise" id="latwaitt-filter-show-noise" value="1" <?php checked(!empty($latwaitt_show_noise)); ?>>
                    <?php esc_html_e('Show URLs & timestamps', 'latw-ai-translation-for-translatepress'); ?>
                </label>
                <?php endif; ?>

                <input type="submit" class="button" value="<?php esc_attr_e('Filter', 'latw-ai-translation-for-translatepress'); ?>">

                <?php if ($latwaitt_has_filters || $latwaitt_search !== ''): ?>
                <a href="<?php echo esc_url($latwaitt_clear_url); ?>" class="button latwaitt-clear-filters">
                    <?php esc_html_e('Clear Filters', 'latw-ai-translation-for-translatepress'); ?>
                </a>
                <?php endif; ?>
            </form>
        </div>

        <!-- Top tablenav -->
        <div class="tablenav top">
            <div class="alignleft actions bulkactions">
                <?php
                // Sent as force_full + again_scope, as from the Pages screen's
                // Translate Again modal. The handler treats anything but 'all'
                // as 'machine', so hand corrections are replaced only when
                // this says so; a language-file translation of a theme or
                // plugin string only with 'all' too.
                ?>
                <label class="screen-reader-text" for="latwaitt-strings-mode"><?php esc_html_e('What to translate', 'latw-ai-translation-for-translatepress'); ?></label>
                <select id="latwaitt-strings-mode">
                    <option value=""><?php esc_html_e('Missing translations only', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="machine"><?php esc_html_e('Translate again: machine translations only', 'latw-ai-translation-for-translatepress'); ?></option>
                    <?php // Disabled until LATW has read its earlier translations; LATWAITT_Ajax_Handler refuses it until then too. ?>
                    <option value="keep_latw" <?php disabled(!LATWAITT_String_Registry::is_ready()); ?>><?php esc_html_e('Translate again: machine translations, except those made with LATW', 'latw-ai-translation-for-translatepress'); ?></option>
                    <option value="all"><?php esc_html_e('Translate again: everything, from scratch', 'latw-ai-translation-for-translatepress'); ?></option>
                </select>
                <button type="button" class="button button-primary" id="latwaitt-translate-strings-btn">
                    <?php esc_html_e('Translate Selected', 'latw-ai-translation-for-translatepress'); ?>
                </button>
                <span id="latwaitt-strings-status" class="latwaitt-inline-status"></span>
            </div>

                        <!-- Search -->
            <form method="get" class="search-box">
                <input type="hidden" name="page" value="latwaitt-string-translations">
                <input type="hidden" name="per_page" value="<?php echo esc_attr($latwaitt_per_page); ?>">
                <?php foreach ($latwaitt_hidden_filters as $latwaitt_hf_name => $latwaitt_hf_value): ?>
                <input type="hidden" name="<?php echo esc_attr($latwaitt_hf_name); ?>" value="<?php echo esc_attr($latwaitt_hf_value); ?>">
                <?php endforeach; ?>
                <label class="screen-reader-text" for="string-search-input"><?php esc_html_e('Search', 'latw-ai-translation-for-translatepress'); ?></label>
                <input type="search" id="string-search-input" name="s" value="<?php echo esc_attr($latwaitt_search); ?>" placeholder="<?php esc_attr_e('Search strings…', 'latw-ai-translation-for-translatepress'); ?>">
                <input type="submit" class="button" value="<?php esc_attr_e('Search', 'latw-ai-translation-for-translatepress'); ?>">
                <?php if ($latwaitt_search !== ''): ?>
                    <a href="<?php echo esc_url(remove_query_arg('s', $latwaitt_pag_base)); ?>" class="button"><?php esc_html_e('Clear', 'latw-ai-translation-for-translatepress'); ?></a>
                <?php endif; ?>
            </form>

            <?php $latwaitt_render_pagination(); ?>
            <br class="clear">
        </div>

        <?php if (empty($latwaitt_strings_data['items'])): ?>
            <div class="notice notice-info"><p><?php esc_html_e('No strings match your filters.', 'latw-ai-translation-for-translatepress'); ?></p></div>
        <?php else: ?>

        <?php if ($latwaitt_total > count($latwaitt_strings_data['items'])): ?>
        <?php
        // Shown by admin.js once every row of this page is ticked. "Select
        // all" sends the filters, not ids: the handler lists the strings
        // again on the server (at most BULK_LIMIT per run).
        ?>
        <div id="latwaitt-strings-select-matching" class="latwaitt-select-matching" style="display:none;"
             data-total="<?php echo esc_attr($latwaitt_total); ?>"
             data-filters="<?php echo esc_attr(wp_json_encode($latwaitt_filter_args)); ?>">
            <p class="latwaitt-select-matching-page">
                <?php
                echo esc_html(sprintf(
                    /* translators: %d: number of strings shown on this page of the list */
                    _n('The %d string on this page is selected.', 'All %d strings on this page are selected.', count($latwaitt_strings_data['items']), 'latw-ai-translation-for-translatepress'),
                    count($latwaitt_strings_data['items'])
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-strings-select-matching-btn">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: number of strings that match the current filters */
                        __('Select all %s strings that match the filters', 'latw-ai-translation-for-translatepress'),
                        number_format_i18n($latwaitt_total)
                    ));
                    ?>
                </button>
            </p>
            <p class="latwaitt-select-matching-all" style="display:none;">
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: number of strings that match the current filters, 2: most strings queued in one run */
                    __('All %1$s strings that match the filters are selected, in the languages ticked on this page. Up to %2$s are queued per run.', 'latw-ai-translation-for-translatepress'),
                    number_format_i18n($latwaitt_total),
                    number_format_i18n(LATWAITT_String_Translator::BULK_LIMIT)
                ));
                ?>
                <button type="button" class="button-link" id="latwaitt-strings-select-matching-clear">
                    <?php esc_html_e('Clear selection', 'latw-ai-translation-for-translatepress'); ?>
                </button>
            </p>
        </div>
        <?php endif; ?>

        <form id="latwaitt-strings-form" method="post" onsubmit="return false;">
            <table class="wp-list-table widefat fixed striped" id="latwaitt-strings-table">
                <thead>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-strings-select-all">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('String', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column" style="width:180px;"><?php esc_html_e('Domain', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-source-lang" style="width:120px;"><?php esc_html_e('Source Language', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-missing-langs"><?php esc_html_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </thead>
                <tbody id="the-list">
                    <?php foreach ($latwaitt_strings_data['items'] as $latwaitt_str):
                        // 'r123' / 'g45': the kind of string and its original's id.
                        $latwaitt_sid = (string) $latwaitt_str['id'];
                    ?>
                    <tr>
                        <th scope="row" class="check-column">
                            <input type="checkbox" class="latwaitt-string-cb" value="<?php echo esc_attr($latwaitt_sid); ?>" data-source-lang="<?php echo esc_attr($latwaitt_str['language']); ?>">
                        </th>
                        <td class="title column-title column-primary" data-colname="<?php esc_attr_e('String', 'latw-ai-translation-for-translatepress'); ?>">
                            <strong><?php echo esc_html(mb_strimwidth((string) $latwaitt_str['value'], 0, 180, '…')); ?></strong>
                            <div class="row-actions">
                                <?php if (!empty($latwaitt_str['image'])): ?>
                                <span class="latwaitt-mono-meta"><?php
                                    echo esc_html(sprintf(
                                        /* translators: %s: title of the Media Library image the string belongs to */
                                        __('Image text — %s', 'latw-ai-translation-for-translatepress'),
                                        $latwaitt_str['image']
                                    ));
                                    if (empty($latwaitt_str['shared']) && (string) $latwaitt_str['name'] !== '') {
                                        echo ' · ' . esc_html($latwaitt_str['name']);
                                    }
                                ?></span>
                                <?php elseif (!empty($latwaitt_str['shared'])): ?>
                                <span class="latwaitt-mono-meta"><?php esc_html_e('Shared site element — not tied to a page', 'latw-ai-translation-for-translatepress'); ?></span>
                                <?php else: ?>
                                <span class="latwaitt-mono-meta"><?php echo esc_html($latwaitt_str['name']); ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td data-colname="<?php esc_attr_e('Domain', 'latw-ai-translation-for-translatepress'); ?>"><?php echo esc_html($latwaitt_str['context']); ?></td>
                        <td class="source-lang column-source-lang" data-colname="<?php esc_attr_e('Source Language', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            $latwaitt_src_name = isset($latwaitt_active_languages[$latwaitt_str['language']])
                                ? $latwaitt_active_languages[$latwaitt_str['language']]['native_name']
                                : $latwaitt_str['language'];
                            echo esc_html($latwaitt_src_name);
                            ?>
                        </td>
                        <td class="missing-langs column-missing-langs" data-colname="<?php esc_attr_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?>">
                            <?php
                            $latwaitt_lc_langs = array();
                            foreach ($latwaitt_string_langs as $latwaitt_tl) {
                                if ($latwaitt_tl === $latwaitt_str['language']) {
                                    continue;
                                }
                                $latwaitt_done = isset($latwaitt_str['existing_translations'][$latwaitt_tl])
                                    && (int) $latwaitt_str['existing_translations'][$latwaitt_tl]['status'] === LATWAITT_String_Translator::STATUS_COMPLETE;

                                $latwaitt_lc_langs[] = array(
                                    'code'         => $latwaitt_tl,
                                    'label'        => isset($latwaitt_active_languages[$latwaitt_tl]) ? $latwaitt_active_languages[$latwaitt_tl]['display_name'] : $latwaitt_tl,
                                    'state'        => $latwaitt_done ? 'translated' : 'missing',
                                    'queue_status' => isset($latwaitt_string_queue_status[$latwaitt_sid][$latwaitt_tl]) ? $latwaitt_string_queue_status[$latwaitt_sid][$latwaitt_tl] : '',
                                );
                            }

                            // Strings are addressed by a typed id ('r123'), so the shared
                            // partial emits data-string-id instead of a numeric id.
                            $latwaitt_lc_string_id = $latwaitt_sid;
                            $latwaitt_lc_cb_class  = 'latwaitt-target-lang-cb';
                            $latwaitt_lc_all_class = 'latwaitt-string-select-all-langs';
                            include LATWAITT_PLUGIN_DIR . 'admin/views/partials/language-cell.php';
                            ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td class="manage-column column-cb check-column">
                            <input type="checkbox" id="latwaitt-strings-select-all-foot">
                        </td>
                        <th scope="col" class="manage-column column-primary"><?php esc_html_e('String', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column"><?php esc_html_e('Domain', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-source-lang"><?php esc_html_e('Source Language', 'latw-ai-translation-for-translatepress'); ?></th>
                        <th scope="col" class="manage-column column-missing-langs"><?php esc_html_e('Target Languages', 'latw-ai-translation-for-translatepress'); ?></th>
                    </tr>
                </tfoot>
            </table>
        </form>

        <div class="tablenav bottom">
            <?php $latwaitt_render_pagination(false); ?>
            <br class="clear">
        </div>
        <?php endif; ?>

    </div>
</div>

