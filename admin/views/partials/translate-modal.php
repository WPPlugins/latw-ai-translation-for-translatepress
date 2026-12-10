<?php
/**
 * The translate window of a listing's bulk action, the same on every screen.
 *
 * Opened by admin.js (window.latwaittOpenTranslateModal) when Translate is
 * applied to a selection. It asks what to translate and, on the Taxonomy
 * screen, whether subcategories come along; the languages are the ones
 * ticked in the selected rows, which the window lists. It is the
 * confirmation: nothing is asked again after "Queue translation".
 *
 * Expected locals:
 * - $latwaitt_tm_title    string window title, already translated
 * - $latwaitt_tm_memory   string localStorage key the chosen mode is remembered under
 * - $latwaitt_tm_all_note string optional: note for "everything, from scratch"
 * - $latwaitt_tm_children bool   optional: offer "Include subcategories"
 *
 * Each is unset after use, so the next include does not inherit it.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_tm_all_note = isset($latwaitt_tm_all_note) && $latwaitt_tm_all_note !== ''
    ? $latwaitt_tm_all_note
    : __('Translations you corrected by hand are replaced too. There is no undo.', 'latw-ai-translation-for-translatepress');
$latwaitt_tm_children = !empty($latwaitt_tm_children);

// Disabled until LATW has read which translations it made earlier. The gate
// is in two places on purpose: this is presentation, and
// LATWAITT_AJAX_Handler::require_registry_ready() refuses the request too.
$latwaitt_tm_registry_ready = LATWAITT_String_Registry::is_ready();

$latwaitt_tm_language_names = array();
foreach ((array) LATWAITT_TRP_Service::get_active_languages() as $latwaitt_tm_code => $latwaitt_tm_lang) {
    $latwaitt_tm_language_names[$latwaitt_tm_code] = isset($latwaitt_tm_lang['display_name']) ? $latwaitt_tm_lang['display_name'] : $latwaitt_tm_code;
}

$latwaitt_tm_modes = array(
    ''          => array(
        __('Missing translations only', 'latw-ai-translation-for-translatepress'),
        __('Translates only the text that has no translation yet. Everything already translated stays as it is.', 'latw-ai-translation-for-translatepress'),
    ),
    'machine'   => array(
        __('Translate again: machine translations only', 'latw-ai-translation-for-translatepress'),
        __('Replaces every machine translation, whichever engine made it, and fills in what is missing. Translations you corrected by hand are kept.', 'latw-ai-translation-for-translatepress'),
    ),
    'keep_latw' => array(
        __('Translate again: machine translations, except those made with LATW', 'latw-ai-translation-for-translatepress'),
        __('Replaces translations from other engines and fills in what is missing. Text LATW has already translated stays as it is, here and wherever the same text is used. Hand corrections are kept.', 'latw-ai-translation-for-translatepress'),
    ),
    'all'       => array(
        __('Translate again: everything, from scratch', 'latw-ai-translation-for-translatepress'),
        $latwaitt_tm_all_note,
    ),
);
?>
<div id="latwaitt-translate-modal" class="latwaitt-modal latwaitt-translate-modal" style="display:none;"
     role="dialog" aria-modal="true" aria-labelledby="latwaitt-translate-modal-title"
     data-memory="<?php echo esc_attr($latwaitt_tm_memory); ?>"
     data-languages="<?php echo esc_attr(wp_json_encode($latwaitt_tm_language_names)); ?>">
    <div class="latwaitt-modal-overlay"></div>
    <div class="latwaitt-modal-content latwaitt-modal-narrow">
        <div class="latwaitt-modal-header">
            <h2 id="latwaitt-translate-modal-title"><?php echo esc_html($latwaitt_tm_title); ?></h2>
            <button type="button" class="latwaitt-modal-close" aria-label="<?php esc_attr_e('Close', 'latw-ai-translation-for-translatepress'); ?>">&times;</button>
        </div>
        <div class="latwaitt-modal-body">
            <p class="latwaitt-translate-modal-count"></p>

            <fieldset class="latwaitt-field">
                <legend class="latwaitt-field-label"><?php esc_html_e('What to translate', 'latw-ai-translation-for-translatepress'); ?></legend>
                <?php foreach ($latwaitt_tm_modes as $latwaitt_tm_value => $latwaitt_tm_mode): ?>
                    <?php $latwaitt_tm_usable = $latwaitt_tm_value !== 'keep_latw' || $latwaitt_tm_registry_ready; ?>
                    <label class="latwaitt-choice latwaitt-choice-block">
                        <input type="radio" name="latwaitt_translate_mode" value="<?php echo esc_attr($latwaitt_tm_value); ?>"
                               <?php checked($latwaitt_tm_value, ''); ?> <?php disabled(!$latwaitt_tm_usable); ?>>
                        <span class="latwaitt-choice-title"><?php echo esc_html($latwaitt_tm_mode[0]); ?></span>
                        <span class="latwaitt-choice-note">
                            <?php echo esc_html($latwaitt_tm_mode[1]); ?>
                            <?php if (!$latwaitt_tm_usable): ?>
                                <?php esc_html_e('Available in a few minutes: LATW is still reading which translations it made earlier.', 'latw-ai-translation-for-translatepress'); ?>
                            <?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <?php if ($latwaitt_tm_children): ?>
            <div class="latwaitt-field">
                <label class="latwaitt-choice latwaitt-choice-block">
                    <input type="checkbox" id="latwaitt-tax-include-children" value="1">
                    <span class="latwaitt-choice-title"><?php esc_html_e('Include subcategories', 'latw-ai-translation-for-translatepress'); ?></span>
                    <span class="latwaitt-choice-note"><?php esc_html_e('Every subcategory of the selected categories is translated too, in the same languages, including subcategories not shown on this page.', 'latw-ai-translation-for-translatepress'); ?></span>
                </label>
            </div>
            <?php endif; ?>

            <p class="latwaitt-translate-modal-langs description"></p>

            <div class="latwaitt-modal-actions">
                <button type="button" class="button button-primary latwaitt-translate-modal-go"><?php esc_html_e('Queue translation', 'latw-ai-translation-for-translatepress'); ?></button>
                <button type="button" class="button latwaitt-translate-modal-cancel"><?php esc_html_e('Cancel', 'latw-ai-translation-for-translatepress'); ?></button>
            </div>
        </div>
    </div>
</div>
<?php
unset($latwaitt_tm_title, $latwaitt_tm_memory, $latwaitt_tm_all_note, $latwaitt_tm_children);
