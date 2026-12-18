<?php
/**
 * Settings → General, the rows shown when the engine is LATW Cloud: the
 * connection, and — once connected — the plan, model and recent jobs, which are
 * set in LATW Cloud and only shown here.
 *
 * Rendered inside the General tab's form table; the buttons are plain buttons
 * driven by admin/js/cloud.js, not part of the settings form.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

$latwaitt_cloud      = LATWAITT_Cloud_Connection::get();
$latwaitt_cloud_ok   = $latwaitt_cloud && $latwaitt_cloud['secret'] !== '';
$latwaitt_cloud_site = $latwaitt_cloud_ok ? LATWAITT_Cloud::site_url('settings') : '';
?>
<tr class="latwaitt-provider-row" data-provider="<?php echo esc_attr(LATWAITT_Cloud::PROVIDER); ?>">
    <th scope="row"><?php esc_html_e('LATW Cloud', 'latw-ai-translation-for-translatepress'); ?></th>
    <td>
        <div id="latwaitt-cloud-message" class="notice inline" hidden><p></p></div>

        <?php if (!$latwaitt_cloud_ok): ?>
            <?php if ($latwaitt_cloud): ?>
                <p class="latwaitt-text-error"><strong><?php esc_html_e('Connection lost', 'latw-ai-translation-for-translatepress'); ?></strong> — <?php esc_html_e('the site security keys changed, so the connection secret can no longer be read. Connect the site again.', 'latw-ai-translation-for-translatepress'); ?></p>
            <?php endif; ?>
            <p class="latwaitt-cloud-pitch"><?php esc_html_e('Translations run on LATW servers. The model, LATW Credits or your own API key, the prompt, the glossary, the website description and the budget limits are set per site in LATW Cloud.', 'latw-ai-translation-for-translatepress'); ?></p>
            <p class="description"><?php esc_html_e('No LATW account yet? You\'ll create a free one in the next window - new accounts get 10,000 free words for their first site.', 'latw-ai-translation-for-translatepress'); ?></p>
            <p class="latwaitt-button-row">
                <button type="button" class="button button-primary" id="latwaitt-cloud-connect"><?php esc_html_e('Connect with LATW', 'latw-ai-translation-for-translatepress'); ?></button>
                <?php // A lost connection still locks the engine (LATWAITT_LLM_Factory::get_active_provider()) — this is the way out. ?>
                <?php if ($latwaitt_cloud): ?>
                    <button type="button" class="button button-link-delete" id="latwaitt-cloud-disconnect"><?php esc_html_e('Disconnect', 'latw-ai-translation-for-translatepress'); ?></button>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <table class="widefat latwaitt-kv-table">
                <tbody>
                    <tr>
                        <td><?php esc_html_e('Status', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td>
                            <strong><?php esc_html_e('Connected', 'latw-ai-translation-for-translatepress'); ?></strong>
                            <?php if ($latwaitt_cloud['connected_at'] !== ''): ?>
                                <span class="description">
                                    <?php
                                    echo esc_html(sprintf(
                                        /* translators: %s: date the site was connected */
                                        __('since %s', 'latw-ai-translation-for-translatepress'),
                                        wp_date(get_option('date_format'), strtotime($latwaitt_cloud['connected_at']))
                                    ));
                                    ?>
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Plan and balance', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td id="latwaitt-cloud-summary"><span class="spinner is-active" style="float:none;margin:0;"></span></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Model', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td id="latwaitt-cloud-model">—</td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Recent jobs', 'latw-ai-translation-for-translatepress'); ?></td>
                        <td id="latwaitt-cloud-jobs">—</td>
                    </tr>
                </tbody>
            </table>
            <p class="description">
                <?php esc_html_e('Translations run on LATW servers. The model, LATW Credits or your own API key, the prompt, the glossary, the website description and the budget limits are set per site in LATW Cloud.', 'latw-ai-translation-for-translatepress'); ?>
            </p>
            <p class="latwaitt-button-row">
                <?php if ($latwaitt_cloud_site !== ''): ?>
                    <a class="button" href="<?php echo esc_url($latwaitt_cloud_site); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Site settings in LATW Cloud', 'latw-ai-translation-for-translatepress'); ?> ↗</a>
                <?php endif; ?>
                <button type="button" class="button" id="latwaitt-cloud-test"><?php esc_html_e('Test connection', 'latw-ai-translation-for-translatepress'); ?></button>
                <button type="button" class="button button-link-delete" id="latwaitt-cloud-disconnect"><?php esc_html_e('Disconnect', 'latw-ai-translation-for-translatepress'); ?></button>
            </p>
        <?php endif; ?>
    </td>
</tr>
