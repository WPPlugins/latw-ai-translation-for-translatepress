<?php
/**
 * LATW Cloud as the translation engine — the engine of every connected site.
 *
 * Unlike the other engines it is never called by the local queue. With LATW
 * Cloud as the engine, a translation started on this site is written as a queue
 * row with status 'cloud' (see LATWAITT_Cloud_Outbox): LATW Cloud is told which
 * items to translate, reads their content through the REST API, translates it
 * on its own servers and writes the result back. Model and billing are set per
 * site in LATW Cloud.
 *
 * The request methods below exist because LATWAITT_LLM_Provider requires them;
 * they only answer a row that was queued for another engine before connecting.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Engine extends LATWAITT_LLM_Provider {

    public function get_provider_id() {
        return LATWAITT_Cloud::PROVIDER;
    }

    public function get_provider_label() {
        return __('LATW Cloud', 'latw-ai-translation-for-translatepress');
    }

    /**
     * No key option: the secret lives in the connection
     * (LATWAITT_Cloud_Connection), and an empty name keeps the settings screen
     * from rendering a key field for it.
     */
    protected function get_api_key_option() {
        return '';
    }

    /** Chosen per site in LATW Cloud, not here. */
    public function get_model() {
        return '';
    }

    /**
     * "Configured" means connected with a readable secret. A connection whose
     * secret was lost still makes LATW Cloud the engine, so nothing is
     * translated until it is connected again or disconnected.
     */
    public function has_api_key() {
        $connection = LATWAITT_Cloud_Connection::get();

        return $connection !== null && $connection['secret'] !== '';
    }

    public function missing_key_message() {
        return __('LATW Cloud is not connected. Connect it, or disconnect it to choose another engine, under AI Translation → Settings → General.', 'latw-ai-translation-for-translatepress');
    }

    /**
     * The local queue never dispatches a LATW Cloud row; the processing mode
     * is set in LATW Cloud. Only synchronous is listed, because something has
     * to be.
     */
    public function supported_modes() {
        return array(self::MODE_SYNC);
    }

    public function translate_sync($content, $source_lang, $target_lang) {
        return self::not_local();
    }

    public function submit_background_translation($content, $source_lang, $target_lang) {
        return self::not_local();
    }

    public function submit_batch_translation($content, $source_lang, $target_lang, $custom_id) {
        return self::not_local();
    }

    public function get_response_status($response_id) {
        return self::not_local();
    }

    public function parse_translation_response($response_data) {
        return self::not_local();
    }

    /** A row queued for another engine before the site was connected to LATW Cloud. */
    private static function not_local() {
        return new WP_Error('latw_cloud_engine', __('This translation was queued for another engine before the site was connected to LATW Cloud. Start it again to send it to LATW Cloud.', 'latw-ai-translation-for-translatepress'));
    }
}
