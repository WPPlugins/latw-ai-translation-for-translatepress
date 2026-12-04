<?php
/**
 * Pagination block shared by every translation listing.
 *
 * The navigation controls are always rendered: with a single page they simply
 * come out all-disabled instead of disappearing, so the item count and the
 * page-size control keep their position across requests rather than jumping
 * around as the result set changes.
 *
 * Items-per-page belongs to pagination, so it lives here too. It submits the
 * screen's filter form through the `form` attribute even though it sits on the
 * right, which is why it is rendered on the top block only — a second copy
 * would duplicate the element id.
 *
 * Expected locals:
 * - $latwaitt_pg_total       int    total items
 * - $latwaitt_pg_total_pages int    total pages (>= 1)
 * - $latwaitt_pg_paged       int    current page
 * - $latwaitt_pg_per_page    int    page size
 * - $latwaitt_pg_url         callable(int $page): string
 * - $latwaitt_pg_show_size   bool   render the per-page select (top block only)
 * - $latwaitt_pg_form_id     string id of the filter form the select submits
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_pg_total       = isset($latwaitt_pg_total) ? (int) $latwaitt_pg_total : 0;
$latwaitt_pg_total_pages = isset($latwaitt_pg_total_pages) ? max(1, (int) $latwaitt_pg_total_pages) : 1;
$latwaitt_pg_paged       = isset($latwaitt_pg_paged) ? max(1, (int) $latwaitt_pg_paged) : 1;
$latwaitt_pg_per_page    = isset($latwaitt_pg_per_page) ? (int) $latwaitt_pg_per_page : 20;
$latwaitt_pg_show_size   = isset($latwaitt_pg_show_size) ? (bool) $latwaitt_pg_show_size : true;
$latwaitt_pg_form_id     = isset($latwaitt_pg_form_id) ? $latwaitt_pg_form_id : 'latwaitt-filter-form';
$latwaitt_pg_sizes       = isset($latwaitt_pg_sizes) && is_array($latwaitt_pg_sizes) ? $latwaitt_pg_sizes : array(20, 50, 100);
?>
<div class="tablenav-pages">
    <?php if ($latwaitt_pg_show_size): ?>
        <label class="screen-reader-text" for="latwaitt-per-page"><?php esc_html_e('Items per page', 'latw-ai-translation-for-translatepress'); ?></label>
        <select name="per_page" id="latwaitt-per-page" form="<?php echo esc_attr($latwaitt_pg_form_id); ?>" onchange="this.form.submit()">
            <?php foreach ($latwaitt_pg_sizes as $latwaitt_pg_size): ?>
                <option value="<?php echo esc_attr($latwaitt_pg_size); ?>" <?php selected($latwaitt_pg_per_page, $latwaitt_pg_size); ?>>
                    <?php
                    printf(
                        /* translators: %d: number of items per page */
                        esc_html__('%d / page', 'latw-ai-translation-for-translatepress'),
                        (int) $latwaitt_pg_size
                    );
                    ?>
                </option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>

    <span class="displaying-num">
        <?php
        echo esc_html(
            sprintf(
                /* translators: %s: number of items */
                _n('%s item', '%s items', $latwaitt_pg_total, 'latw-ai-translation-for-translatepress'),
                number_format_i18n($latwaitt_pg_total)
            )
        );
        ?>
    </span>

    <span class="pagination-links">
        <?php if ($latwaitt_pg_paged > 1): ?>
            <a class="first-page button" href="<?php echo esc_url(call_user_func($latwaitt_pg_url, 1)); ?>">
                <span class="screen-reader-text"><?php esc_html_e('First page', 'latw-ai-translation-for-translatepress'); ?></span>
                <span aria-hidden="true">&laquo;</span>
            </a>
            <a class="prev-page button" href="<?php echo esc_url(call_user_func($latwaitt_pg_url, max(1, $latwaitt_pg_paged - 1))); ?>">
                <span class="screen-reader-text"><?php esc_html_e('Previous page', 'latw-ai-translation-for-translatepress'); ?></span>
                <span aria-hidden="true">&lsaquo;</span>
            </a>
        <?php else: ?>
            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&laquo;</span>
            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
        <?php endif; ?>

        <span class="paging-input">
            <span class="tablenav-paging-text">
                <?php echo esc_html(number_format_i18n($latwaitt_pg_paged)); ?>
                <?php esc_html_e('of', 'latw-ai-translation-for-translatepress'); ?>
                <span class="total-pages"><?php echo esc_html(number_format_i18n($latwaitt_pg_total_pages)); ?></span>
            </span>
        </span>

        <?php if ($latwaitt_pg_paged < $latwaitt_pg_total_pages): ?>
            <a class="next-page button" href="<?php echo esc_url(call_user_func($latwaitt_pg_url, min($latwaitt_pg_total_pages, $latwaitt_pg_paged + 1))); ?>">
                <span class="screen-reader-text"><?php esc_html_e('Next page', 'latw-ai-translation-for-translatepress'); ?></span>
                <span aria-hidden="true">&rsaquo;</span>
            </a>
            <a class="last-page button" href="<?php echo esc_url(call_user_func($latwaitt_pg_url, $latwaitt_pg_total_pages)); ?>">
                <span class="screen-reader-text"><?php esc_html_e('Last page', 'latw-ai-translation-for-translatepress'); ?></span>
                <span aria-hidden="true">&raquo;</span>
            </a>
        <?php else: ?>
            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
            <span class="tablenav-pages-navspan button disabled" aria-hidden="true">&raquo;</span>
        <?php endif; ?>
    </span>
</div>
