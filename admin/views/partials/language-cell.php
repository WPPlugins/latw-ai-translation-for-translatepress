<?php
/**
 * One row's language cell, shared by the page and string listings.
 *
 * Every target language gets a pill, finished or not, so the cell shows the
 * whole picture. Only the languages that still have work to send start ticked
 * (missing, outdated, not read yet); a finished language is muted and
 * unticked but can be ticked: the queue handler then reports it as "already
 * complete" and sends nothing, because dispatch collects untranslated strings
 * only (Translate Again, which replaces everything, is the modal's job). The
 * handler checks that on the server, so the box is a convenience, not the gate.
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
 * - $latwaitt_lc_wanted    array  optional: language codes to start ticked
 *                                 (the Pages screen narrows them by its
 *                                 Language and Translation state filters).
 *                                 Without it every language that still has
 *                                 work starts ticked. Unset after use.
 * - $latwaitt_lc_preview   array  optional: [ type => 'post'|'term', taxonomy? ]
 *                                 adds the read-only strings preview button
 *                                 (admin.js). Unset after use, so the next
 *                                 include does not inherit it.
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

// Posts are addressed by a numeric id, terms by data-term-id, strings by a
// typed id ('r123') — so the id attribute differs per screen and each screen's
// JS keys off its own one.
$latwaitt_lc_id_name  = isset($latwaitt_lc_id_attr) ? (string) $latwaitt_lc_id_attr : (isset($latwaitt_lc_string_id) ? 'data-string-id' : 'data-post-id');
$latwaitt_lc_id_value = isset($latwaitt_lc_string_id) ? $latwaitt_lc_string_id : $latwaitt_lc_object_id;

// "All languages" mirrors the per-language defaults: it is ticked when every
// box that can be ticked is, so one finished language leaves it unticked, and
// it is disabled when no box can be ticked at all (every job already running).
$latwaitt_lc_wanted      = isset($latwaitt_lc_wanted) && is_array($latwaitt_lc_wanted) ? $latwaitt_lc_wanted : null;
$latwaitt_lc_any_enabled = false;
$latwaitt_lc_all_needed  = true;
foreach ($latwaitt_lc_langs as $latwaitt_lc_lang) {
    if (!empty($latwaitt_lc_lang['queue_status'])) {
        continue;
    }
    $latwaitt_lc_any_enabled = true;
    if ($latwaitt_lc_wanted === null ? $latwaitt_lc_lang['state'] === 'translated' : !in_array($latwaitt_lc_lang['code'], $latwaitt_lc_wanted, true)) {
        $latwaitt_lc_all_needed = false;
    }
}
?>
<div class="latwaitt-language-checkboxes">
    <label class="latwaitt-lang-checkbox-label latwaitt-lang-all">
        <input type="checkbox" class="<?php echo esc_attr($latwaitt_lc_all_class); ?>"
               <?php echo esc_attr($latwaitt_lc_id_name); ?>="<?php echo esc_attr($latwaitt_lc_id_value); ?>"
               <?php checked($latwaitt_lc_any_enabled && $latwaitt_lc_all_needed); ?>
               <?php disabled(!$latwaitt_lc_any_enabled); ?>>
        <strong><?php esc_html_e('All Languages', 'latw-ai-translation-for-translatepress'); ?></strong>
    </label>

    <?php foreach ($latwaitt_lc_langs as $latwaitt_lc_lang): ?>
        <?php
        $latwaitt_lc_state  = $latwaitt_lc_lang['state'];
        $latwaitt_lc_queue  = !empty($latwaitt_lc_lang['queue_status']) ? $latwaitt_lc_lang['queue_status'] : '';
        $latwaitt_lc_active = $latwaitt_lc_queue !== '';

        // LATW Cloud translates a row on its own servers; it counts as
        // running here, since nothing on this site waits to send it.
        $latwaitt_lc_cloud   = ($latwaitt_lc_queue === 'cloud');
        $latwaitt_lc_running = ($latwaitt_lc_queue === 'in_progress' || $latwaitt_lc_cloud);

        if ($latwaitt_lc_active) {
            $latwaitt_lc_class = $latwaitt_lc_running ? 'is-progress' : 'is-queued';
            if ($latwaitt_lc_cloud) {
                $latwaitt_lc_title = __('In LATW Cloud', 'latw-ai-translation-for-translatepress');
            } elseif ($latwaitt_lc_running) {
                $latwaitt_lc_title = __('Translating…', 'latw-ai-translation-for-translatepress');
            } else {
                $latwaitt_lc_title = __('Queued', 'latw-ai-translation-for-translatepress');
            }
        } elseif ($latwaitt_lc_state === 'translated') {
            $latwaitt_lc_class = 'is-current';
            $latwaitt_lc_title = __('Fully translated — nothing left to send', 'latw-ai-translation-for-translatepress');
        } elseif ($latwaitt_lc_state === 'outdated') {
            $latwaitt_lc_class = 'is-outdated';
            $latwaitt_lc_title = __('Partly translated — new text has appeared since', 'latw-ai-translation-for-translatepress');
        } elseif ($latwaitt_lc_state === 'unseen') {
            $latwaitt_lc_class = '';
            $latwaitt_lc_title = '';
        } else {
            $latwaitt_lc_class = 'is-missing';
            $latwaitt_lc_title = __('Not translated yet', 'latw-ai-translation-for-translatepress');
        }
        ?>
        <label class="latwaitt-lang-checkbox-label<?php echo $latwaitt_lc_active ? ' latwaitt-lang-disabled' : ''; ?>"
               data-lang-code="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>"
               <?php echo $latwaitt_lc_title !== '' ? 'title="' . esc_attr($latwaitt_lc_title) . '"' : ''; ?>>
            <input type="checkbox" class="<?php echo esc_attr($latwaitt_lc_cb_class); ?>"
                   <?php echo esc_attr($latwaitt_lc_id_name); ?>="<?php echo esc_attr($latwaitt_lc_id_value); ?>"
                   data-lang-code="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>"
                   data-state="<?php echo esc_attr($latwaitt_lc_state); ?>"
                   value="<?php echo esc_attr($latwaitt_lc_lang['code']); ?>"
                   <?php echo $latwaitt_lc_active ? ' data-active-status="' . esc_attr($latwaitt_lc_queue) . '"' : ''; ?>
                   <?php disabled($latwaitt_lc_active); ?>
                   <?php checked(!$latwaitt_lc_active && ($latwaitt_lc_wanted === null ? $latwaitt_lc_state !== 'translated' : in_array($latwaitt_lc_lang['code'], $latwaitt_lc_wanted, true))); ?>>
            <?php echo esc_html($latwaitt_lc_lang['label']); ?>
            <?php if ($latwaitt_lc_class !== ''): ?>
                <span class="latwaitt-lang-state <?php echo esc_attr($latwaitt_lc_class); ?>" aria-hidden="true"></span>
                <span class="screen-reader-text">(<?php echo esc_html($latwaitt_lc_title); ?>)</span>
            <?php endif; ?>
            <?php if (!empty($latwaitt_lc_lang['untranslated']) && !$latwaitt_lc_active): ?>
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
            <?php if ($latwaitt_lc_cloud): ?>
                <span class="latwaitt-queue-indicator latwaitt-queue-progress"><?php echo esc_html($latwaitt_lc_title); ?></span>
            <?php endif; ?>
        </label>
    <?php endforeach; ?>

    <?php if (!empty($latwaitt_lc_preview['type']) && !empty($latwaitt_lc_langs)): ?>
        <button type="button" class="latwaitt-preview-strings"
                data-object-type="<?php echo esc_attr($latwaitt_lc_preview['type']); ?>"
                data-object-id="<?php echo esc_attr($latwaitt_lc_object_id); ?>"
                <?php if (!empty($latwaitt_lc_preview['taxonomy'])): ?>data-taxonomy="<?php echo esc_attr($latwaitt_lc_preview['taxonomy']); ?>"<?php endif; ?>
                title="<?php esc_attr_e('See every string, its translation and what a translation would send', 'latw-ai-translation-for-translatepress'); ?>">
            <svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true" focusable="false"><path d="M1.2 8s2.5-4.6 6.8-4.6S14.8 8 14.8 8s-2.5 4.6-6.8 4.6S1.2 8 1.2 8z" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/><circle cx="8" cy="8" r="2.1" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
            <?php esc_html_e('Preview strings', 'latw-ai-translation-for-translatepress'); ?>
        </button>
    <?php endif; ?>
</div>
<?php
unset($latwaitt_lc_preview, $latwaitt_lc_wanted);
