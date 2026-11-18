<?php
/**
 * One row's language cell, shared by the page and string listings.
 *
 * Every target language gets a row, finished or not, so the cell shows the
 * whole picture. Only unfinished languages can be ticked, and they start
 * ticked: this plugin sends only strings that have no translation yet and
 * never replaces one, so a finished language has nothing to send and its box
 * is disabled rather than offered and then answered with "already complete".
 * The queue handler checks the same thing on the server (dispatch collects
 * untranslated strings only), so the disabled box is presentation, not the
 * gate.
 *
 * A language with an in-flight job is disabled and marked, so a second job
 * cannot be queued for work already running.
 *
 * Expected locals:
 * - $latwaitt_lc_object_id int    post id (0 for string rows)
 * - $latwaitt_lc_langs     array  [ code, label, state, queue_status, untranslated? ]
 *                                 state: 'missing', 'outdated' (partly
 *                                 translated, new text since), 'translated',
 *                                 or 'unseen' (TranslatePress has not read the
 *                                 page yet: selectable, no icon or count)
 * - $latwaitt_lc_cb_class  string css class for the per-language checkbox
 * - $latwaitt_lc_all_class string css class for the "all languages" checkbox
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_lc_object_id = isset($latwaitt_lc_object_id) ? (int) $latwaitt_lc_object_id : 0;
$latwaitt_lc_langs     = isset($latwaitt_lc_langs) ? (array) $latwaitt_lc_langs : array();
$latwaitt_lc_cb_class  = isset($latwaitt_lc_cb_class) ? $latwaitt_lc_cb_class : 'latwaitt-select-lang';
$latwaitt_lc_all_class = isset($latwaitt_lc_all_class) ? $latwaitt_lc_all_class : 'latwaitt-select-all-langs';

// Posts are addressed by a numeric id, strings by a typed id ('r123') — so the
// id attribute differs per screen and the JS for each keys off its own one.
$latwaitt_lc_id_name  = isset($latwaitt_lc_string_id) ? 'data-string-id' : 'data-post-id';
$latwaitt_lc_id_value = isset($latwaitt_lc_string_id) ? $latwaitt_lc_string_id : $latwaitt_lc_object_id;

// "All languages" mirrors the per-language defaults: every box that can be
// ticked starts ticked, so it is ticked whenever there is one, and disabled
// when there is none.
$latwaitt_lc_any_enabled = false;
foreach ($latwaitt_lc_langs as $latwaitt_lc_lang) {
    if ($latwaitt_lc_lang['state'] !== 'translated' && empty($latwaitt_lc_lang['queue_status'])) {
        $latwaitt_lc_any_enabled = true;
        break;
    }
}
?>
<div class="latwaitt-language-links">
    <label class="latwaitt-lang-checkbox-label latwaitt-lang-all">
        <input type="checkbox" class="<?php echo esc_attr($latwaitt_lc_all_class); ?>"
               <?php echo esc_attr($latwaitt_lc_id_name); ?>="<?php echo esc_attr($latwaitt_lc_id_value); ?>"
               <?php checked($latwaitt_lc_any_enabled); ?>
               <?php disabled(!$latwaitt_lc_any_enabled); ?>>
        <strong><?php esc_html_e('All Languages', 'latw-ai-translation-for-translatepress'); ?></strong>
    </label>

    <?php foreach ($latwaitt_lc_langs as $latwaitt_lc_lang): ?>
        <?php
        $latwaitt_lc_state    = $latwaitt_lc_lang['state'];
        $latwaitt_lc_queue    = !empty($latwaitt_lc_lang['queue_status']) ? $latwaitt_lc_lang['queue_status'] : '';
        $latwaitt_lc_active   = $latwaitt_lc_queue !== '';
        $latwaitt_lc_done     = ($latwaitt_lc_state === 'translated');
        $latwaitt_lc_disabled = $latwaitt_lc_active || $latwaitt_lc_done;

        switch ($latwaitt_lc_state) {
            case 'translated':
                $latwaitt_lc_icon  = 'dashicons-yes-alt';
                $latwaitt_lc_color = '#46b450';
                $latwaitt_lc_title = __('Fully translated — nothing left to send', 'latw-ai-translation-for-translatepress');
                break;
            case 'outdated':
                $latwaitt_lc_icon  = 'dashicons-warning';
                $latwaitt_lc_color = '#dba617';
                $latwaitt_lc_title = __('Partly translated — new text has appeared since', 'latw-ai-translation-for-translatepress');
                break;
            default:
                $latwaitt_lc_icon  = 'dashicons-minus';
                $latwaitt_lc_color = '#c3c4c7';
                $latwaitt_lc_title = __('Not translated yet', 'latw-ai-translation-for-translatepress');
        }
        ?>
        <div class="latwaitt-lang-row<?php echo $latwaitt_lc_disabled ? ' latwaitt-lang-disabled' : ''; ?>"
             data-lang-code="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>">
            <input type="checkbox" class="<?php echo esc_attr($latwaitt_lc_cb_class); ?>"
                   <?php echo esc_attr($latwaitt_lc_id_name); ?>="<?php echo esc_attr($latwaitt_lc_id_value); ?>"
                   data-lang-code="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>"
                   data-state="<?php echo esc_attr($latwaitt_lc_state); ?>"
                   value="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>"
                   <?php echo $latwaitt_lc_active ? ' data-active-status="' . esc_attr($latwaitt_lc_queue) . '"' : ''; ?>
                   <?php disabled($latwaitt_lc_disabled); ?>
                   <?php checked(!$latwaitt_lc_disabled); ?>>

            <span class="latwaitt-lang-name"><?php echo esc_html($latwaitt_lc_lang['label']); ?></span>

            <?php if (!empty($latwaitt_lc_lang['untranslated'])): ?>
                <span class="latwaitt-lang-count">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %d: number of strings on the page that are not translated yet */
                        _n('%d string left', '%d strings left', (int) $latwaitt_lc_lang['untranslated'], 'latw-ai-translation-for-translatepress'),
                        (int) $latwaitt_lc_lang['untranslated']
                    ));
                    ?>
                </span>
            <?php endif; ?>

            <?php if ($latwaitt_lc_state !== 'unseen'): ?>
            <span class="dashicons <?php echo esc_attr($latwaitt_lc_icon); ?> latwaitt-lang-state"
                  style="color: <?php echo esc_attr($latwaitt_lc_color); ?>;"
                  title="<?php echo esc_attr($latwaitt_lc_title); ?>"></span>
            <?php endif; ?>

            <?php if ($latwaitt_lc_active): ?>
                <?php
                // LATW Cloud translates a row on its own servers; it counts as
                // running here, since nothing on this site waits to send it.
                $latwaitt_lc_cloud   = ($latwaitt_lc_queue === 'cloud');
                $latwaitt_lc_running = ($latwaitt_lc_queue === 'in_progress' || $latwaitt_lc_cloud);
                if ($latwaitt_lc_cloud) {
                    $latwaitt_lc_label = __('In LATW Cloud', 'latw-ai-translation-for-translatepress');
                } elseif ($latwaitt_lc_running) {
                    $latwaitt_lc_label = __('Translating…', 'latw-ai-translation-for-translatepress');
                } else {
                    $latwaitt_lc_label = __('Queued', 'latw-ai-translation-for-translatepress');
                }
                ?>
                <span class="latwaitt-queue-indicator latwaitt-queue-<?php echo $latwaitt_lc_running ? 'progress' : 'queued'; ?>"
                      title="<?php echo esc_attr($latwaitt_lc_label); ?>">
                    <?php echo $latwaitt_lc_cloud ? '☁️' : ($latwaitt_lc_running ? '⚙️' : '⏳'); ?>
                    <?php echo esc_html($latwaitt_lc_label); ?>
                </span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
