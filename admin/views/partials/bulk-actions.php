<?php
/**
 * Bulk actions of a listing: one button, or an action select and Apply.
 *
 * Rendered by LATWAITT_Admin::render_bulk_actions(), which builds the list.
 * admin.js reads the chosen action on Apply (.latwaitt-bulk-apply).
 *
 * Expected locals:
 * - $latwaitt_bulk_actions   array  key => [ label, button?, disabled?, title? ]
 * - $latwaitt_bulk_screen    string 'pages', 'taxonomy', 'media' or 'strings'
 * - $latwaitt_bulk_context   string post type, taxonomy, string type or ''
 * - $latwaitt_bulk_status_id string id of the inline status, or ''
 * - $latwaitt_bulk_after     string markup printed by an older seam, already escaped
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_bulk_usable = array();
foreach ($latwaitt_bulk_actions as $latwaitt_bulk_key => $latwaitt_bulk_action) {
    if (is_array($latwaitt_bulk_action) && isset($latwaitt_bulk_action['label']) && (string) $latwaitt_bulk_action['label'] !== '') {
        $latwaitt_bulk_usable[(string) $latwaitt_bulk_key] = $latwaitt_bulk_action;
    }
}

if (empty($latwaitt_bulk_usable) && trim($latwaitt_bulk_after) === '') {
    return;
}
?>
<div class="alignleft actions bulkactions latwaitt-bulk"
     data-screen="<?php echo esc_attr($latwaitt_bulk_screen); ?>"
     data-context="<?php echo esc_attr($latwaitt_bulk_context); ?>">
    <?php if (count($latwaitt_bulk_usable) === 1): ?>
        <?php
        $latwaitt_bulk_key    = (string) key($latwaitt_bulk_usable);
        $latwaitt_bulk_action = current($latwaitt_bulk_usable);
        $latwaitt_bulk_text   = !empty($latwaitt_bulk_action['button']) ? $latwaitt_bulk_action['button'] : $latwaitt_bulk_action['label'];
        ?>
        <button type="button" class="button button-primary latwaitt-bulk-apply" data-action="<?php echo esc_attr($latwaitt_bulk_key); ?>"
                <?php disabled(!empty($latwaitt_bulk_action['disabled'])); ?>
                <?php echo !empty($latwaitt_bulk_action['title']) ? 'title="' . esc_attr($latwaitt_bulk_action['title']) . '"' : ''; ?>>
            <span class="latwaitt-mark" aria-hidden="true"></span>
            <?php echo esc_html($latwaitt_bulk_text); ?>
        </button>
    <?php elseif (count($latwaitt_bulk_usable) > 1): ?>
        <label class="screen-reader-text" for="latwaitt-bulk-action-<?php echo esc_attr($latwaitt_bulk_screen); ?>"><?php esc_html_e('Bulk action', 'latw-ai-translation-for-translatepress'); ?></label>
        <select class="latwaitt-bulk-action" id="latwaitt-bulk-action-<?php echo esc_attr($latwaitt_bulk_screen); ?>">
            <?php foreach ($latwaitt_bulk_usable as $latwaitt_bulk_key => $latwaitt_bulk_action): ?>
                <option value="<?php echo esc_attr($latwaitt_bulk_key); ?>"
                        <?php disabled(!empty($latwaitt_bulk_action['disabled'])); ?>
                        <?php echo !empty($latwaitt_bulk_action['title']) ? 'title="' . esc_attr($latwaitt_bulk_action['title']) . '"' : ''; ?>>
                    <?php echo esc_html($latwaitt_bulk_action['label']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="button" class="button button-primary latwaitt-bulk-apply">
            <span class="latwaitt-mark" aria-hidden="true"></span>
            <?php esc_html_e('Apply…', 'latw-ai-translation-for-translatepress'); ?>
        </button>
    <?php endif; ?>
    <?php
    // Printed by an add-on's own callback, which escapes it.
    echo $latwaitt_bulk_after; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?>
    <?php if ($latwaitt_bulk_status_id !== ''): ?>
        <span id="<?php echo esc_attr($latwaitt_bulk_status_id); ?>" class="latwaitt-inline-status"></span>
    <?php endif; ?>
</div>
