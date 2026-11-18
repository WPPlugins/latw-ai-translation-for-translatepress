<?php
/**
 * Logger for LATWAITT
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Logger {

    /**
     * Daily maintenance event owned by the core (log rotation).
     */
    const CRON_HOOK = 'latwaitt_daily_maintenance';

    /**
     * Log levels
     */
    const LEVEL_DEBUG = 'debug';
    const LEVEL_INFO = 'info';
    const LEVEL_WARNING = 'warning';
    const LEVEL_ERROR = 'error';

    /**
     * Log directory, relative to the uploads base directory.
     */
    const LOG_SUBDIR = 'latw-ai-translation-for-translatepress/logs';

    /**
     * Log file path
     */
    private $log_file;

    /**
     * Constructor
     */
    public function __construct() {
        $log_dir = self::get_log_dir();

        self::protect_log_dir($log_dir);

        // The file name carries a per-site token. The directory sits in
        // uploads/, and .htaccess protects it only on Apache: on nginx a
        // date-only name could be fetched by anyone who guesses the day.
        $this->log_file = $log_dir . '/latwaitt-' . gmdate('Y-m-d') . '-' . self::file_token() . '.log';

        // Log rotation used to ride on the licence check cron. That cron now
        // belongs to the Pro add-on, so the core schedules its own daily event.
        add_action(self::CRON_HOOK, array($this, 'clear_old_logs'));

        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if (!$timestamp) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    /**
     * Absolute path of the log directory, without a trailing slash.
     *
     * @return string
     */
    public static function get_log_dir() {
        // false: do not create this month's uploads folder just to log.
        $upload_dir = wp_upload_dir(null, false);

        return $upload_dir['basedir'] . '/' . self::LOG_SUBDIR;
    }

    /**
     * Unguessable, stable per site: derived from the site's salts, so nothing
     * has to be stored and nobody outside the server can work it out.
     *
     * @return string
     */
    private static function file_token() {
        return substr(wp_hash('latwaitt-log-file'), 0, 20);
    }

    /**
     * Create the log directory and keep it closed to the web.
     *
     * Runs its file writes once: index.php is written last and doubles as
     * the marker, so on every later request this is two file_exists() calls.
     * A directory left by a build that wrote a date-only file name and an
     * Apache 2.2-only .htaccess is brought up to date the same way, and its
     * guessable files are deleted rather than kept readable.
     *
     * @param string $log_dir
     */
    private static function protect_log_dir($log_dir) {
        if (file_exists($log_dir . '/index.php') && file_exists($log_dir . '/.htaccess')) {
            return;
        }

        if (!file_exists($log_dir)) {
            wp_mkdir_p($log_dir);
        }

        // Apache 2.4 and 2.2. nginx ignores this file; there the token in the
        // file name and index.php against directory listing carry it.
        $htaccess = "# Written by LATW AI Translation for TranslatePress\n"
            . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
        file_put_contents($log_dir . '/.htaccess', $htaccess);

        foreach (glob($log_dir . '/latwaitt-*.log') ?: array() as $file) {
            if (preg_match('/^latwaitt-\d{4}-\d{2}-\d{2}\.log$/', basename($file))) {
                wp_delete_file($file);
            }
        }

        $silence = "<?php\n// Silence is golden.\n";
        $parent  = dirname($log_dir);
        if (is_dir($parent) && !file_exists($parent . '/index.php')) {
            file_put_contents($parent . '/index.php', $silence);
        }
        file_put_contents($log_dir . '/index.php', $silence);
    }

    /**
     * Log a message
     */
    public function log($message, $level = self::LEVEL_INFO, $context = array()) {
        // Check if debug mode is enabled for debug level messages
        if ($level === self::LEVEL_DEBUG && get_option('latwaitt_debug_mode') !== 'yes') {
            return;
        }

        $timestamp = current_time('mysql', true);
        $formatted_message = $this->format_message($message, $level, $timestamp, $context);

        // Write to file
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- message type 3: this plugin's own log file, not PHP's debug log
        error_log($formatted_message . PHP_EOL, 3, $this->log_file);

        // If error level, also log to PHP error log so a fatal-adjacent
        // condition is visible even to a site owner who never opens the
        // plugin's own log screen.
        if ($level === self::LEVEL_ERROR) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: surfaces plugin errors in the server's error log
            error_log('LATWAITT Error: ' . $message);
        }

        do_action('latwaitt_log', $message, $level, $context);
    }

    /**
     * Format log message
     */
    private function format_message($message, $level, $timestamp, $context) {
        $formatted = sprintf(
            '[%s] [%s] %s',
            $timestamp,
            strtoupper($level),
            $message
        );

        if (!empty($context)) {
            $formatted .= ' | Context: ' . json_encode($context);
        }

        return $formatted;
    }

    /**
     * Debug log
     */
    public function debug($message, $context = array()) {
        $this->log($message, self::LEVEL_DEBUG, $context);
    }

    /**
     * Info log
     */
    public function info($message, $context = array()) {
        $this->log($message, self::LEVEL_INFO, $context);
    }

    /**
     * Warning log
     */
    public function warning($message, $context = array()) {
        $this->log($message, self::LEVEL_WARNING, $context);
    }

    /**
     * Error log
     */
    public function error($message, $context = array()) {
        $this->log($message, self::LEVEL_ERROR, $context);
    }

    /**
     * Get recent logs
     */
    public function get_recent_logs($lines = 100) {
        if (!file_exists($this->log_file)) {
            return array();
        }

        $file = new SplFileObject($this->log_file, 'r');
        $file->seek(PHP_INT_MAX);
        $total_lines = $file->key() + 1;

        $start_line = max(0, $total_lines - $lines);
        $file->seek($start_line);

        $logs = array();
        while (!$file->eof()) {
            $line = trim($file->current());
            if (!empty($line)) {
                $logs[] = $line;
            }
            $file->next();
        }

        return array_reverse($logs);
    }

    /**
     * Clear old logs
     */
    public function clear_old_logs($days = 3) {
        $log_dir = self::get_log_dir();

        if (!file_exists($log_dir)) {
            return;
        }

        $files = glob($log_dir . '/latwaitt-*.log');
        $cutoff = strtotime("-{$days} days");

        foreach ($files as $file) {
            if (filemtime($file) < $cutoff) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Get log file path
     */
    public function get_log_file() {
        return $this->log_file;
    }

    /**
     * Wipe every plugin log file and remove the log directory entirely.
     *
     * Called from uninstall.php only. Deactivation is deliberately
     * non-destructive — logs survive a deactivate/reactivate cycle.
     */
    public static function purge_all_logs() {
        $log_dir = self::get_log_dir();
        if (!is_dir($log_dir)) {
            return;
        }

        // glob('*') skips dotfiles, and a .htaccess left behind would keep
        // rmdir() below from removing the directory.
        $files   = glob($log_dir . '/*') ?: array();
        $files[] = $log_dir . '/.htaccess';
        $files[] = dirname($log_dir) . '/index.php';

        foreach ($files as $file) {
            if (is_file($file)) {
                wp_delete_file($file);
            }
        }

        global $wp_filesystem;
        if (!$wp_filesystem) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }
        if ($wp_filesystem) {
            $wp_filesystem->rmdir($log_dir);
            $wp_filesystem->rmdir(dirname($log_dir));
        }
    }
}
