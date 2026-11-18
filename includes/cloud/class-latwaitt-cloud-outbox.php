<?php
/**
 * What this request asks LATW Cloud to translate.
 *
 * With LATW Cloud as the engine, starting a translation prepares it here as
 * usual — a queue row holding the strings to translate, with status 'cloud'
 * instead of 'pending' — and records the item in this outbox. At the end of the request (or when an admin-ajax handler
 * flushes it to report the result) the items go to LATW Cloud as one job:
 * `POST /jobs` with the resources and languages. LATW Cloud then reads each
 * prepared row through /content and writes the translation back through
 * /translations — nothing waits for WP-Cron.
 *
 * @package LATW_AI_Translation_For_TranslatePress
 */

if (!defined('ABSPATH')) {
    exit;
}

class LATWAITT_Cloud_Outbox {

    /** @var array<string,array{type:string, id:string, locale:string, row_id:int}> Prepared rows, keyed by row id. */
    private static $items = array();

    private static $hooked = false;

    /**
     * A prepared row LATW Cloud has to translate.
     *
     * @param string $type   Post type, taxonomy, or 'string_batch'.
     * @param string $id     Post id, term id, or the row id for a string batch.
     * @param string $locale Target language.
     * @param int    $row_id Queue row.
     */
    public static function add($type, $id, $locale, $row_id) {
        self::$items[(string) (int) $row_id] = array(
            'type'   => (string) $type,
            'id'     => (string) $id,
            'locale' => (string) $locale,
            'row_id' => (int) $row_id,
        );
        self::hook();
    }

    /**
     * Send what was collected. Safe to call more than once per request.
     *
     * @return array{sent:int, job:array|null, errors:string[]}
     */
    public static function flush() {
        $result = array('sent' => 0, 'job' => null, 'errors' => array());

        $items       = self::open_items(self::$items);
        self::$items = array();

        if (!empty($items)) {
            // Each resource with its title, language and the words of every
            // prepared language: LATW Cloud makes an item only for these and
            // prices the job from the words before it starts.
            $site      = new LATWAITT_Cloud_TRP();
            $resources = array();
            $locales   = array();
            foreach ($items as $item) {
                $key       = $item['type'] . ':' . $item['id'];
                $described = $site->describe_row(LATWAITT_Database::get_translation($item['row_id']), $item['id']);
                if (!isset($resources[$key])) {
                    $resources[$key] = array(
                        'type'          => $item['type'],
                        'id'            => $item['id'],
                        'title'         => $described['title'],
                        'source_locale' => $described['source_locale'],
                        'words'         => array(),
                    );
                }
                $resources[$key]['words'][$item['locale']] = $described['words'];
                $locales[$item['locale']]                  = true;
            }

            $job = LATWAITT()->cloud->client->signed('/jobs', array(
                'resources'       => array_values($resources),
                'locales'         => array_keys($locales),
                'idempotency_key' => wp_generate_uuid4(),
            ));

            if (is_wp_error($job)) {
                self::fail($items, $job->get_error_message());
                $result['errors'][] = sprintf(
                    /* translators: %s: reason given by LATW Cloud */
                    __('LATW Cloud did not accept the translation: %s', 'latw-ai-translation-for-translatepress'),
                    $job->get_error_message()
                );
            } else {
                $result['sent'] = count($items);
                $result['job']  = $job;
            }
        }

        return $result;
    }

    /** Whatever an admin-ajax handler did not flush goes at the end of the request. */
    private static function hook() {
        if (!self::$hooked) {
            self::$hooked = true;
            add_action('shutdown', array(__CLASS__, 'flush'));
        }
    }

    /**
     * Only rows still waiting for LATW Cloud — an extension may have taken one
     * over in the same request, or cancelled it.
     *
     * @param array $items
     * @return array
     */
    private static function open_items(array $items) {
        $open = array();
        foreach ($items as $key => $item) {
            $row = LATWAITT_Database::get_translation($item['row_id']);
            if ($row && $row['status'] === 'cloud' && LATWAITT_Response_Checker::is_cloud_row($row)) {
                $open[$key] = $item;
            }
        }

        return $open;
    }

    /**
     * LATW Cloud refused the job: nothing will pick these rows up, so they fail
     * with its reason.
     *
     * @param array  $items
     * @param string $reason
     */
    private static function fail(array $items, $reason) {
        foreach ($items as $item) {
            $row = LATWAITT_Database::get_translation($item['row_id']);
            if (!$row) {
                continue;
            }
            LATWAITT_Database::update_translation((int) $row['id'], array(
                'status'        => 'failed',
                'error_message' => 'LATW Cloud: ' . $reason,
            ));
        }
        self::log('error', 'LATW Cloud did not accept the translation job', array('rows' => wp_list_pluck($items, 'row_id'), 'error' => $reason));
    }

    private static function log($level, $message, array $context) {
        if (function_exists('LATWAITT') && LATWAITT()->logger) {
            LATWAITT()->logger->$level($message, $context);
        }
    }
}
