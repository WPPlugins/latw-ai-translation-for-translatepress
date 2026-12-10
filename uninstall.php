<?php
/**
 * Uninstall handler.
 *
 * Runs only when the plugin is deleted from the WordPress admin, never on
 * deactivation. This is where all plugin data is destroyed: the queue table,
 * the latwaitt_* options, the lock transient, both cron events and the log
 * files.
 *
 * Translations are left untouched: they live in TranslatePress's own tables
 * (wp_trp_*), belong to TranslatePress and the site, and no wp_trp_* table is
 * read, altered or dropped here.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// The main plugin file is not loaded during uninstall, so define what the
// class files rely on.
if (!defined('LATWAITT_PLUGIN_DIR')) {
    define('LATWAITT_PLUGIN_DIR', plugin_dir_path(__FILE__));
}
if (!defined('LATWAITT_VERSION')) {
    define('LATWAITT_VERSION', '1.0.1');
}

if (file_exists(LATWAITT_PLUGIN_DIR . 'vendor/autoload.php')) {
    require_once LATWAITT_PLUGIN_DIR . 'vendor/autoload.php';
}

// Drop the plugin tables.
if (file_exists(LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-database.php')) {
    require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-database.php';
    if (class_exists('LATWAITT_Database')) {
        LATWAITT_Database::drop_tables();
    }
}

// The record of which translations this plugin wrote. Only that record goes:
// the translations themselves stay in TranslatePress's tables.
if (file_exists(LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-string-registry.php')) {
    require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-string-registry.php';
    if (class_exists('LATWAITT_String_Registry')) {
        LATWAITT_String_Registry::drop_table();
    }
}

$latwaitt_options = array(
    // Engine choice and each engine's credentials and model.
    'latwaitt_llm_provider',
    'latwaitt_processing_mode',
    'latwaitt_openai_api_key',
    'latwaitt_openai_model',
    'latwaitt_gemini_api_key',
    'latwaitt_gemini_model',
    'latwaitt_google_translate_api_key',
    'latwaitt_google_translate_model',
    'latwaitt_mymemory_email',
    'latwaitt_reasoning_effort',
    'latwaitt_website_description',
    'latwaitt_target_languages',
    'latwaitt_engine_model',
    'latwaitt_editor_button_enabled',
    'latwaitt_manual_check_responses',
    'latwaitt_debug_mode',
    // Never read by anything and removed before release; still deleted here so
    // a site that ran a pre-release build does not keep the row.
    'latwaitt_enable_telemetry',
    'latwaitt_upgrade_banner_dismissed_at',
    'latwaitt_review_first_seen',
    'latwaitt_review_dismissed_stage',
    'latwaitt_review_done',
    'latwaitt_review_stats',
    'latwaitt_cron_last_ran',
    'latwaitt_cron_last_manual',
    'latwaitt_cron_last_server_run',
    'latwaitt_cron_overdue_since',
    'latwaitt_cron_idle',
    'latwaitt_db_version',
    'latwaitt_db_schema',
    'latwaitt_registry_backfill',
    'latwaitt_translate_image_texts',
    'latwaitt_translate_seo_meta',

    // LATW Cloud connection (secret included). Pairing transients, replay
    // nonces and the cached coverage expire on their own.
    'latwaitt_cloud_connection',
    'latwaitt_cloud_lost',
);

foreach ($latwaitt_options as $latwaitt_option) {
    delete_option($latwaitt_option);
}

delete_transient('latwaitt_response_checker_lock');
delete_transient('latwaitt_local_work_open');
delete_transient('latwaitt_request_worker_lock');
// Written by 1.2.1 and 1.2.2 only; sites that ran them still carry it.
delete_post_meta_by_key('_latwaitt_excerpt_seen');
delete_post_meta_by_key('_latwaitt_seo_texts');
delete_post_meta_by_key('_latwaitt_seo_dirty');
delete_metadata('term', 0, '_latwaitt_seo_texts', '', true);
delete_metadata('term', 0, '_latwaitt_seo_dirty', '', true);
delete_metadata('term', 0, '_latwaitt_term_dirty', '', true);

// Deactivation clears these too; clearing them here as well means uninstall
// does not depend on how the plugin was switched off first.
wp_clear_scheduled_hook('latwaitt_check_response_statuses');
wp_clear_scheduled_hook('latwaitt_prepare_requested');
wp_clear_scheduled_hook('latwaitt_daily_maintenance');

// Purge log files last, so the steps above could still write to them.
if (file_exists(LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-logger.php')) {
    require_once LATWAITT_PLUGIN_DIR . 'includes/class-latwaitt-logger.php';
    if (class_exists('LATWAITT_Logger') && method_exists('LATWAITT_Logger', 'purge_all_logs')) {
        LATWAITT_Logger::purge_all_logs();
    }
}
