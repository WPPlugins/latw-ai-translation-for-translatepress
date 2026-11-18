<?php
/**
 * Upsell for the Pro add-on.
 *
 * Banners and in-context notices describing what the separately installed
 * add-on adds. It gates nothing: every feature this plugin has is available
 * to every site running it.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Freemium {

    /**
     * URL for upgrading to Pro
     */
    const UPGRADE_URL = 'https://app.latw.ai/plugins/translatepress';

    /**
     * Check if Pro version is active (has valid license)
     *
     * @return bool
     */
    public function is_pro() {
        /**
         * Whether the Pro add-on is installed and licensed.
         *
         * False on its own: this plugin has no licence of its own and no way
         * to check one. The add-on answers from its licence state, and the
         * screens ask before advertising what it adds — an upsell shown to
         * someone who already paid is the one thing worse than no upsell.
         *
         * It says nothing about what this plugin will do. Everything here
         * works the same either way: every language, every model it offers,
         * every screen.
         *
         * @param bool $is_pro
         */
        return (bool) apply_filters('latwaitt_is_pro', false);
    }

    /**
     * Get upgrade banner HTML for display on admin pages
     *
     * @return string HTML
     */
    public function get_upgrade_banner_html() {
        if ($this->is_pro()) {
            return '';
        }

        // Check if banner was dismissed (reappears after 24 hours)
        $dismissed_at = get_option('latwaitt_upgrade_banner_dismissed_at', 0);
        if ($dismissed_at && (time() - $dismissed_at) < DAY_IN_SECONDS) {
            return '';
        }

        $upgrade_url = esc_url(self::UPGRADE_URL);
        $banner_title = __('Free Version', 'latw-ai-translation-for-translatepress');
        $banner_text = __('You are using the free version. The Pro add-on adds bulk translation, a glossary, a prompt of your own and more translation engines.', 'latw-ai-translation-for-translatepress');
        $button_text = __('Upgrade to Pro', 'latw-ai-translation-for-translatepress');

        return sprintf(
            '<div class="latwaitt-upgrade-banner" id="latwaitt-upgrade-banner">
                <div class="latwaitt-upgrade-banner-icon">
                    <span class="dashicons dashicons-translation"></span>
                </div>
                <div class="latwaitt-upgrade-banner-content">
                    <div class="latwaitt-upgrade-banner-title">%s</div>
                    <div class="latwaitt-upgrade-banner-text">%s</div>
                    <a href="%s" target="_blank" class="button button-primary latwaitt-upgrade-banner-btn">%s</a>
                </div>
                <button type="button" class="latwaitt-upgrade-banner-close" id="latwaitt-dismiss-upgrade-banner" title="%s">&times;</button>
            </div>',
            esc_html($banner_title),
            esc_html($banner_text),
            $upgrade_url,
            esc_html($button_text),
            esc_attr__('Dismiss', 'latw-ai-translation-for-translatepress')
        );
    }

    /**
     * Get a descriptive "available in Pro" notice for a specific feature area.
     *
     * Unlike the generic upgrade banner, this describes what the Pro version adds
     * in the exact place the user is looking at, so each screen can advertise the
     * features that are relevant to it.
     *
     * @param string   $intro    Short sentence describing what the add-on adds here.
     * @param string[] $features Optional bullet list of individual features.
     * @return string HTML
     */
    public function get_pro_feature_notice_html($intro, $features = array()) {
        if ($this->is_pro()) {
            return '';
        }

        $list_html = '';
        if (!empty($features)) {
            $items = '';
            foreach ($features as $feature) {
                $items .= '<li>' . wp_kses_post($feature) . '</li>';
            }
            $list_html = '<ul class="latwaitt-pro-notice-list">' . $items . '</ul>';
        }

        return sprintf(
            '<div class="latwaitt-pro-notice">
                <span class="latwaitt-pro-notice-badge">%s</span>
                <div class="latwaitt-pro-notice-content">
                    <p class="latwaitt-pro-notice-intro">%s</p>
                    %s
                    <a href="%s" target="_blank" class="latwaitt-pro-notice-link">%s</a>
                </div>
            </div>',
            esc_html__('PRO', 'latw-ai-translation-for-translatepress'),
            wp_kses_post($intro),
            $list_html,
            esc_url(self::UPGRADE_URL),
            esc_html__('Upgrade to Pro', 'latw-ai-translation-for-translatepress')
        );
    }

    /**
     * Get the upgrade URL
     *
     * @return string
     */
    public function get_upgrade_url() {
        return self::UPGRADE_URL;
    }
}
