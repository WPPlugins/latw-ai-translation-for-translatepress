<?php
/**
 * Legend of the language state icons, shared by every translation listing.
 *
 * Sits directly below the top tablenav, the same on every screen, and lists
 * the icons the language cells (partials/language-cell.php, and the Media
 * screen's own cells) can show.
 *
 * Expected locals:
 * - $latwaitt_legend_partial bool optional, default true: list "Partly
 *                            translated". The String Translation screen
 *                            turns it off: a single string is translated
 *                            or not, never partly. Unset after use.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_legend_partial = isset($latwaitt_legend_partial) ? (bool) $latwaitt_legend_partial : true;
?>
<ul class="latwaitt-lang-legend" aria-hidden="true">
    <li><span class="latwaitt-lang-state is-missing"></span> <?php esc_html_e('Not translated', 'latw-ai-translation-for-translatepress'); ?></li>
    <?php if ($latwaitt_legend_partial): ?>
    <li><span class="latwaitt-lang-state is-outdated"></span> <?php esc_html_e('Partly translated', 'latw-ai-translation-for-translatepress'); ?></li>
    <?php endif; ?>
    <li><span class="latwaitt-lang-state is-current"></span> <?php esc_html_e('Translated', 'latw-ai-translation-for-translatepress'); ?></li>
    <li><span class="latwaitt-lang-state is-queued"></span> <?php esc_html_e('Queued', 'latw-ai-translation-for-translatepress'); ?></li>
    <li><span class="latwaitt-lang-state is-progress"></span> <?php esc_html_e('Translating', 'latw-ai-translation-for-translatepress'); ?></li>
</ul>
<?php
unset($latwaitt_legend_partial);
