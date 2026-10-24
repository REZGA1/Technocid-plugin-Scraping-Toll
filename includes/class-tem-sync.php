<?php

/**
 * Synchronization Engine for Technocid Events Manager.
 *
 * Handles API data retrieval from Malvern Panalytical, JSON normalization,
 * mutex concurrency locks, post creation/updates, and auto-trashing removed events.
 *
 * @package Technocid_Events_Manager
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Class TEM_Sync
 */
class TEM_Sync
{

    /**
     * Atomically acquire a synchronization mutex lock.
     *
     * Uses database-level atomic primitives (wp_options unique key constraint and
     * atomic Compare-And-Swap UPDATE) to guarantee mutual exclusion across concurrent
     * requests, WP-Cron jobs, and admin actions.
     *
     * @param int $ttl Lock time-to-live in seconds (default 300s).
     * @return string|false Unique lock owner token on success, false if lock is held by another process or on DB error.
     */
    public static function acquire_lock( $ttl = 300 ) {
        global $wpdb;

        if ( ! $wpdb || ! isset( $wpdb->options ) ) {
            return false;
        }

        $lock_key = Technocid_Events_Manager::LOCK_KEY;
        $now      = time();
        $expires  = $now + max( 60, (int) $ttl );

        // Generate unique random ownership token for this process.
        if ( function_exists( 'wp_generate_uuid4' ) ) {
            $token = wp_generate_uuid4();
        } else {
            $token = bin2hex( random_bytes( 16 ) );
        }

        $payload = $token . '|' . $expires;

        // 1. Attempt atomic INSERT. If no lock exists, this succeeds atomically.
        $suppress = $wpdb->suppress_errors( true );
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $lock_key,
                $payload
            )
        );
        $wpdb->suppress_errors( $suppress );

        if ( false !== $inserted && 1 === $inserted ) {
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( $lock_key, 'options' );
            }
            return $token;
        }

        // 2. Lock row already exists. Fetch current value directly from database.
        $current = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
                $lock_key
            )
        );

        if ( null === $current ) {
            // Row was deleted between INSERT and SELECT. Retry atomic INSERT once.
            $suppress = $wpdb->suppress_errors( true );
            $retry    = $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                    $lock_key,
                    $payload
                )
            );
            $wpdb->suppress_errors( $suppress );

            if ( false !== $retry && 1 === $retry ) {
                if ( function_exists( 'wp_cache_delete' ) ) {
                    wp_cache_delete( $lock_key, 'options' );
                }
                return $token;
            }
            return false;
        }

        // Parse existing lock payload: format is "<token>|<expiration_timestamp>".
        $parts       = explode( '|', (string) $current, 2 );
        $cur_expires = isset( $parts[1] ) ? (int) $parts[1] : 0;

        // If lock is still valid and unexpired, another active job owns it.
        if ( $cur_expires > $now ) {
            return false;
        }

        // 3. Stale lock recovery via atomic Compare-And-Swap (CAS).
        // The WHERE clause matches the exact current value. If another process won the race to reclaim,
        // rows_affected will be 0 and we safely fail closed.
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $payload,
                $lock_key,
                $current
            )
        );

        if ( false !== $updated && 1 === $updated ) {
            if ( function_exists( 'wp_cache_delete' ) ) {
                wp_cache_delete( $lock_key, 'options' );
            }
            return $token;
        }

        return false;
    }

    /**
     * Release a synchronization lock.
     *
     * Ensures only the lock owner possessing the original token can release it.
     * If the lock was reclaimed by another process after expiration, this is a no-op.
     *
     * @param string $token Lock ownership token returned by acquire_lock().
     * @return bool True if lock was released, false otherwise.
     */
    public static function release_lock( $token ) {
        global $wpdb;

        if ( ! $wpdb || ! isset( $wpdb->options ) || ! is_string( $token ) || '' === $token ) {
            return false;
        }

        $lock_key = Technocid_Events_Manager::LOCK_KEY;

        // Delete only if option_name matches and option_value starts with this owner token:
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
                $lock_key,
                $wpdb->esc_like( $token ) . '|%'
            )
        );

        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $lock_key, 'options' );
        }

        // Clean up transient fallback if present.
        delete_transient( $lock_key );

        return ( false !== $deleted && $deleted > 0 );
    }

    /**
     * Main entry point for event sync. Handles mutex locking to prevent race conditions.
     *
     * @param string $lang Target language ('en' or 'fr'). Empty string defaults to current language.
     * @return array Result status and sync metrics.
     */
    public static function run_sync($lang = '')
    {
        if (empty($lang)) {
            $lang = TEM_Helpers::get_current_language();
        }

        // Atomically acquire database lock for 5 minutes (300s).
        $lock_token = self::acquire_lock( 5 * MINUTE_IN_SECONDS );
        if ( ! $lock_token ) {
            return array(
                'status'   => 'locked',
                'language' => $lang,
                'message'  => __('A sync is already running. Please try again in a few moments.', 'technocid-events-manager'),
                'time'     => time(),
            );
        }

        // Allow sufficient execution time for network retries and processing.
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 180 );
        }

        try {
            $result = self::do_sync($lang);
        } finally {
            // Always release lock reliably upon completion or exception.
            // Only the owner possessing $lock_token can release it.
            self::release_lock( $lock_token );
        }

        // Save last sync summary to options.
        update_option(Technocid_Events_Manager::OPTION_LAST_SYNC, $result, false);

        if (isset($result['status']) && 'success' === $result['status']) {
            // Reset consecutive failures counter upon successful sync.
            update_option('tem_sync_fail_count', 0, false);
            update_option('tem_last_successful_sync_time', time(), false);
            delete_option('tem_last_sync_error_details');
        } elseif (isset($result['status']) && 'aborted' === $result['status']) {
            $fail_count = (int) get_option('tem_sync_fail_count', 0) + 1;
            update_option('tem_sync_fail_count', $fail_count, false);

            $error_details = array(
                'time'                 => time(),
                'language'             => $lang,
                'message'              => isset($result['message']) ? $result['message'] : '',
                'consecutive_failures' => $fail_count,
                'raw_snippet'          => isset($result['raw_snippet']) ? $result['raw_snippet'] : '',
                'error_type'           => isset($result['error_type']) ? $result['error_type'] : 'unknown',
            );
            update_option('tem_last_sync_error_details', $error_details, false);
        }

        return $result;
    }

    /**
     * Entry point for WP-Cron scheduled synchronization.
     * Sequentially executes French then English sync to keep all supplier banners fresh.
     *
     * @return array
     */
    public static function run_cron_sync()
    {
        return self::run_sync_both();
    }

    /**
     * Run sequential synchronization for both languages (FR first, then EN).
     * Prevents race conditions, avoids simultaneous memory spikes, and preserves
     * the active frontend display language.
     *
     * @return array Combined result summary.
     */
    public static function run_sync_both()
    {
        // Atomically acquire database lock for 8 minutes (480s) to cover both passes safely.
        $lock_token = self::acquire_lock( 8 * MINUTE_IN_SECONDS );
        if ( ! $lock_token ) {
            return array(
                'status'   => 'locked',
                'language' => 'both',
                'message'  => __('A sync is already running. Please try again in a few moments.', 'technocid-events-manager'),
                'time'     => time(),
            );
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        try {
            // Pass 1: Sync French
            $res_fr = self::do_sync('fr');

            // Brief pause (1 sec) between requests to let server sockets breathe
            sleep(1);

            // Pass 2: Sync English
            $res_en = self::do_sync('en');
        } finally {
            self::release_lock( $lock_token );
        }

        $success = ('success' === $res_fr['status'] && 'success' === $res_en['status']);
        $result  = array(
            'status'   => $success ? 'success' : (('success' === $res_fr['status'] || 'success' === $res_en['status']) ? 'partial' : 'aborted'),
            'language' => 'both',
            'time'     => time(),
            'message'  => sprintf(
                /* translators: 1: FR message, 2: EN message */
                __('Dual Sync completed. FR: %1$s | EN: %2$s', 'technocid-events-manager'),
                $res_fr['message'],
                $res_en['message']
            ),
            'fr'       => $res_fr,
            'en'       => $res_en,
        );

        update_option(Technocid_Events_Manager::OPTION_LAST_SYNC, $result, false);
        if ($success) {
            update_option('tem_sync_fail_count', 0, false);
            update_option('tem_last_successful_sync_time', time(), false);
            delete_option('tem_last_sync_error_details');
        } else {
            $fail_count = (int) get_option('tem_sync_fail_count', 0) + 1;
            update_option('tem_sync_fail_count', $fail_count, false);

            $error_details = array(
                'time'                 => time(),
                'language'             => 'both',
                'message'              => $result['message'],
                'consecutive_failures' => $fail_count,
                'raw_snippet'          => '',
                'error_type'           => ('partial' === $result['status']) ? 'partial_failure' : 'dual_sync_aborted',
            );
            update_option('tem_last_sync_error_details', $error_details, false);
        }

        return $result;
    }

    /**
     * Build standard error response array when sync aborts without touching existing data.
     *
     * @param string $message Abort reason message.
     * @param string $lang    Language code.
     * @param array  $extra   Diagnostic extra metadata.
     * @return array
     */
    private static function aborted($message, $lang = 'fr', $extra = array())
    {
        return array(
            'status'      => 'aborted',
            'language'    => $lang,
            'message'     => $message,
            'time'        => time(),
            'created'     => 0,
            'updated'     => 0,
            'restored'    => 0,
            'drafted'     => 0,
            'trashed'     => 0,
            'skipped'     => 0,
            'raw_snippet' => isset($extra['raw_snippet']) ? $extra['raw_snippet'] : '',
            'error_type'  => isset($extra['error_type']) ? $extra['error_type'] : 'aborted',
        );
    }

    /**
     * Map existing event posts by their target URL (_event_url).
     *
     * @param string $lang Optional language code ('en' or 'fr') to restrict mapping.
     * @return array [ url => post_id ]
     */
    public static function existing_map($lang = '')
    {
        $args = array(
            'post_type'        => Technocid_Events_Manager::POST_TYPE,
            'post_status'      => array('publish', 'draft', 'pending', 'future', 'private', 'trash'),
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'no_found_rows'    => true,
            'suppress_filters' => true,
        );

        if (! empty($lang)) {
            // Include posts matching $lang as well as legacy posts with unset or empty language
            // so they are updated and assigned the language rather than creating duplicate records.
            $args['meta_query'] = array(
                'relation' => 'OR',
                array(
                    'key'     => '_event_language',
                    'value'   => $lang,
                    'compare' => '=',
                ),
                array(
                    'key'     => '_event_language',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_event_language',
                    'value'   => '',
                    'compare' => '=',
                ),
            );
        }

        $ids = get_posts($args);

        $map = array();
        foreach ($ids as $id) {
            $url = (string) get_post_meta($id, '_event_url', true);
            if ('' !== $url && ! isset($map[$url])) {
                $map[$url] = (int) $id;
            }
        }
        return $map;
    }

    /**
     * Save all normalized event metadata attributes to a post record.
     *
     * @param int   $post_id Post ID.
     * @param array $e       Normalized event attributes.
     */
    public static function apply_event_meta($post_id, $e)
    {
        TEM_Helpers::set_meta($post_id, '_event_url', $e['url']);
        TEM_Helpers::set_meta($post_id, '_event_image', $e['image']);
        TEM_Helpers::set_meta($post_id, '_event_start_datetime', $e['start_iso']);
        TEM_Helpers::set_meta($post_id, '_event_formatted_date', $e['formatted_date']);
        TEM_Helpers::set_meta($post_id, '_event_time_range', $e['time_range']);
        TEM_Helpers::set_meta($post_id, '_event_type', $e['type']);
        TEM_Helpers::set_meta($post_id, '_event_tag_name', $e['tag_name']);
        TEM_Helpers::set_meta($post_id, '_event_products', $e['products']);
        TEM_Helpers::set_meta($post_id, '_event_technologies', $e['technologies']);
        TEM_Helpers::set_meta($post_id, '_event_industries', $e['industries']);
        TEM_Helpers::set_meta($post_id, '_event_measurements', $e['measurements']);
        TEM_Helpers::set_meta($post_id, '_event_button_text', $e['button']);
        TEM_Helpers::set_meta($post_id, '_event_end_timestamp', (int) $e['end_ts']);
        TEM_Helpers::set_meta($post_id, '_event_end_datetime', isset($e['end_iso']) ? $e['end_iso'] : '');
        TEM_Helpers::set_meta($post_id, '_tem_has_explicit_end', isset($e['has_explicit_end']) ? $e['has_explicit_end'] : 'no');
        TEM_Helpers::set_meta($post_id, '_event_language', ! empty($e['language']) ? $e['language'] : 'en');
    }

    /**
     * Normalize raw API payload item into a standardized event structure.
     *
     * @param array  $item Raw event item from JSON.
     * @param string $lang Language code ('en' or 'fr').
     * @return array|null Normalized event array, or null if invalid.
     */
    public static function normalize_item($item, $lang = 'fr')
    {
        if (! is_array($item)) {
            return null;
        }

        // 1. Resolve and validate target URL.
        $raw_url = (isset($item['url']) && is_scalar($item['url'])) ? (string) $item['url'] : '';
        $url     = TEM_Helpers::resolve_url($raw_url);
        if ('' === $url) {
            return null;
        }

        // 2. Resolve title (prefer pagetitle, fallback to title).
        $title_raw = '';
        if (! empty($item['pagetitle']) && is_scalar($item['pagetitle'])) {
            $title_raw = (string) $item['pagetitle'];
        } elseif (! empty($item['title']) && is_scalar($item['title'])) {
            $title_raw = (string) $item['title'];
        }
        $title = sanitize_text_field($title_raw);
        if ('' === $title) {
            return null;
        }

        // 3. Event type slug.
        $type = isset($item['type']) && is_string($item['type']) ? sanitize_key($item['type']) : 'other';
        if ( ( 'other' === $type || empty( $type ) ) && ! empty( $item['eventTagName'] ) && is_string( $item['eventTagName'] ) ) {
            $tag_lower = strtolower( trim( $item['eventTagName'] ) );
            if ( strpos( $tag_lower, 'meeting' ) !== false || strpos( $tag_lower, 'networking' ) !== false ) {
                $type = 'meeting-networking';
            }
        }

        // 4. Parse start date & time.
        $start = null;
        if (! empty($item['startdateAsDateTime']) && is_string($item['startdateAsDateTime'])) {
            $start = TEM_Helpers::parse_dt($item['startdateAsDateTime']);
        }
        if (! $start && ! empty($item['startdate']) && is_string($item['startdate'])) {
            $time_str = (! empty($item['starttime']) && is_string($item['starttime'])) ? trim($item['starttime']) : '12:00 AM';
            $combined = trim($item['startdate']) . ' ' . $time_str;

            $date_formats = array(
                'd/m/Y g:i A|',
                'd/m/Y H:i:s|',
                'd/m/Y H:i|',
                'Y-m-d g:i A|',
                'Y-m-d H:i:s|',
                'Y-m-d H:i|',
                'm/d/Y g:i A|',
                'd-m-Y g:i A|',
            );
            foreach ($date_formats as $fmt) {
                $dt = DateTimeImmutable::createFromFormat($fmt, $combined, new DateTimeZone('UTC'));
                if ($dt) {
                    $start = $dt;
                    break;
                }
            }
            if (! $start) {
                $start = TEM_Helpers::parse_dt($combined);
            }
        }

        // 5. Parse end time and end date if present.
        $end = null;
        if (! empty($item['enddateAsDateTime']) && is_string($item['enddateAsDateTime'])) {
            $end = TEM_Helpers::parse_dt($item['enddateAsDateTime']);
        } elseif (! empty($item['enddate']) && is_string($item['enddate'])) {
            $end_time_str = (! empty($item['endtime']) && is_string($item['endtime'])) ? trim($item['endtime']) : '11:59 PM';
            $end = TEM_Helpers::parse_dt(trim($item['enddate']) . ' ' . $end_time_str);
        }

        if (! $end && $start && ! empty($item['endtime']) && is_string($item['endtime'])) {
            $end_raw     = trim($item['endtime']);
            $end_formats = array('g:i A|', 'h:i A|', 'H:i:s|', 'H:i|');
            foreach ($end_formats as $efmt) {
                $e = DateTimeImmutable::createFromFormat(
                    'Y-m-d ' . $efmt,
                    $start->format('Y-m-d') . ' ' . $end_raw,
                    $start->getTimezone()
                );
                if ($e) {
                    if ($e <= $start) {
                        $e = $e->modify('+1 day');
                    }
                    $end = $e;
                    break;
                }
            }
        }

        // 6. Build display date and time range.
        $display = TEM_Helpers::build_display($start, $end);

        // 7. Badge tag name (e.g. "Trade Show & Expo").
        $tag_name = (! empty($item['eventTagName']) && is_string($item['eventTagName']))
            ? sanitize_text_field($item['eventTagName'])
            : '';
        if ('' === $tag_name) {
            $tag_name = TEM_Helpers::default_badge($type, $lang);
        }

        // 8. Image URL resolution.
        $image = '';
        if (! empty($item['image']) && is_string($item['image'])) {
            $image = TEM_Helpers::resolve_url($item['image']);
        }
        if ('' === $image) {
            $image = Technocid_Events_Manager::DEFAULT_FALLBACK_IMAGE;
        }

        return array(
            'url'            => $url,
            'title'          => $title,
            'type'           => $type,
            'image'          => $image,
            'start_iso'      => $start ? $start->setTimezone(new DateTimeZone('UTC'))->format('c') : '',
            'formatted_date' => $display['date'],
            'time_range'     => $display['range'],
            'tag_name'       => $tag_name,
            'products'       => TEM_Helpers::clean_list(isset($item['productTags']) ? $item['productTags'] : array()),
            'technologies'   => TEM_Helpers::clean_list(isset($item['technologyTags']) ? $item['technologyTags'] : array()),
            'industries'     => TEM_Helpers::clean_list(isset($item['industryTags']) ? $item['industryTags'] : array()),
            'measurements'   => TEM_Helpers::clean_list(isset($item['measurementTypeTags']) ? $item['measurementTypeTags'] : array()),
            'button'           => TEM_Helpers::default_button_text($type, $lang),
            'end_ts'           => TEM_Helpers::calc_end_timestamp($type, $start, $end),
            'end_iso'          => $end ? $end->setTimezone(new DateTimeZone('UTC'))->format('c') : '',
            'has_explicit_end' => $end ? 'yes' : 'no',
            'language'         => $lang,
        );
    }

    /**
     * Internal execution of the API synchronization workflow.
     *
     * @param string $lang Target language code ('en' or 'fr').
     * @return array Summary metrics of the sync.
     */
    private static function do_sync($lang = 'fr')
    {
        $api_url     = TEM_Helpers::get_api_url($lang);
        $accept_lang = ('fr' === $lang) ? 'fr-FR,fr;q=0.9,en;q=0.8' : 'en-US,en;q=0.9';

        // Step 1: Make HTTP GET request to Malvern Panalytical API with auto-retries and optimized timeouts.
        $response = TEM_Helpers::fetch_api(
            $api_url,
            array(
                'headers' => array(
                    'Accept-Language' => $accept_lang,
                ),
            )
        );

        // Handle network or connection errors.
        if (is_wp_error($response)) {
            return self::aborted(
                sprintf(
                    /* translators: %s: error message */
                    __('Sync aborted, request failed: %s', 'technocid-events-manager'),
                    $response->get_error_message()
                ),
                $lang,
                array(
                    'error_type'  => 'network_error',
                    'raw_snippet' => $response->get_error_message(),
                )
            );
        }

        // Handle non-200 HTTP status codes.
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        if (200 !== $code) {
            return self::aborted(
                sprintf(
                    /* translators: %d: HTTP status code */
                    __('Sync aborted, API returned HTTP %d. Existing events were not changed.', 'technocid-events-manager'),
                    $code
                ),
                $lang,
                array(
                    'error_type'  => 'http_error',
                    'raw_snippet' => substr($body, 0, 400),
                )
            );
        }

        // Step 2: Strip UTF-8 BOM if present and decode JSON.
        if (strlen($body) > 5 * 1024 * 1024) {
            return self::aborted(
                __('Sync aborted: API response payload exceeds maximum allowable size (5MB).', 'technocid-events-manager'),
                $lang,
                array( 'error_type' => 'payload_too_large' )
            );
        }
        $body = trim(preg_replace('/^\xEF\xBB\xBF/', '', $body));
        $data = json_decode($body, true, 512, JSON_BIGINT_AS_STRING);

        if (JSON_ERROR_NONE !== json_last_error() || ! is_array($data) || empty($data)) {
            return self::aborted(
                __('Sync aborted, the API response is not a valid non-empty JSON array. Existing events were not changed.', 'technocid-events-manager'),
                $lang,
                array(
                    'error_type'  => 'invalid_json',
                    'raw_snippet' => substr($body, 0, 400),
                )
            );
        }

        // Check for error responses formatted in JSON (e.g. {"error": "..."}).
        if ( isset( $data['error'] ) || isset( $data['errors'] ) || ( isset( $data['message'] ) && ! isset( $data[0] ) ) ) {
            return self::aborted(
                __( 'Sync aborted, API returned an error response payload. Existing events were not changed.', 'technocid-events-manager' ),
                $lang,
                array(
                    'error_type'  => 'api_error',
                    'raw_snippet' => substr( $body, 0, 400 ),
                )
            );
        }

        // Support wrapped array payloads (e.g. {"events": [...]}, {"data": [...]}, {"items": [...]}).
        if (! isset($data[0])) {
            foreach (array('events', 'items', 'data', 'results', 'value') as $wrap_key) {
                if (isset($data[$wrap_key]) && is_array($data[$wrap_key]) && ! empty($data[$wrap_key])) {
                    $data = $data[$wrap_key];
                    break;
                }
            }
        }

        // Step 3: Normalize each event item from the API response for the selected language.
        $events       = array();
        $unparsed_cnt = 0;
        foreach ($data as $item) {
            $event = self::normalize_item($item, $lang);
            if ($event) {
                // Deduplicate URLs in feed deterministically by keeping the first valid event:
                if (! isset($events[$event['url']])) {
                    $events[$event['url']] = $event;
                }
            } else {
                ++$unparsed_cnt;
            }
        }

        if (empty($events)) {
            return self::aborted(
                __('Sync aborted, no valid events were found in the API response (possible API structure change). Existing events were not changed.', 'technocid-events-manager'),
                $lang,
                array(
                    'error_type'  => 'structure_changed',
                    'raw_snippet' => substr($body, 0, 400),
                )
            );
        }

        // Step 4: Synchronize events into the WordPress database.
        $now      = time();
        $map      = self::existing_map($lang);
        $created  = 0;
        $updated  = 0;
        $restored = 0;
        $drafted  = 0;
        $skipped  = 0;

        foreach ($events as $url => $e) {
            try {
                // Case A: Event already exists in database.
                if (isset($map[$url])) {
                    $post_id = $map[$url];

                    // Skip manual events so admin edits are preserved.
                    if ('api' !== get_post_meta($post_id, '_sync_source', true)) {
                        ++$skipped;
                        continue;
                    }

                    // If event was previously trashed:
                    if ('trash' === get_post_status($post_id)) {
                        $auto_trashed = (bool) get_post_meta($post_id, '_tem_auto_trashed', true);
                        $is_auto_del  = ('yes' === get_post_meta($post_id, '_tem_auto_delete', true));
                        $is_expired   = false;
                        if ($is_auto_del) {
                            $exp_ts     = TEM_Helpers::get_event_expiry_timestamp($post_id);
                            $is_expired = ($exp_ts > 0 && $exp_ts <= $now);
                        }

                        // Restore ONLY if previously auto-trashed by the sync engine and not an expired auto-delete event.
                        // Manually trashed events are preserved in Trash according to administrator intent.
                        if ($auto_trashed && ! $is_expired) {
                            wp_untrash_post($post_id);
                            wp_update_post(
                                array(
                                    'ID'          => $post_id,
                                    'post_status' => 'publish',
                                )
                            );
                            delete_post_meta($post_id, '_tem_auto_trashed');
                            ++$restored;
                        } else {
                            // Preserved in Trash.
                            ++$skipped;
                            continue;
                        }
                    } elseif ('publish' !== get_post_status($post_id)) {
                        wp_update_post(
                            array(
                                'ID'          => $post_id,
                                'post_status' => 'publish',
                            )
                        );
                        ++$restored;
                    }

                    // Update title if it changed.
                    if (get_post_field('post_title', $post_id) !== $e['title']) {
                        wp_update_post(
                            array(
                                'ID'         => $post_id,
                                'post_title' => wp_slash($e['title']),
                            )
                        );
                    }

                    // Update metadata.
                    self::apply_event_meta($post_id, $e);
                    if ('' === (string) get_post_meta($post_id, '_is_hidden', true)) {
                        update_post_meta($post_id, '_is_hidden', 'no');
                    }
                    ++$updated;
                    continue;
                }

                // Case B: Brand new event returned by supplier.
                // Since the supplier is actively featuring it on their website, insert as published.
                $post_id = wp_insert_post(
                    array(
                        'post_type'   => Technocid_Events_Manager::POST_TYPE,
                        'post_status' => 'publish',
                        'post_title'  => wp_slash($e['title']),
                    ),
                    true
                );

                if (is_wp_error($post_id) || ! $post_id) {
                    ++$skipped;
                    continue;
                }

                self::apply_event_meta($post_id, $e);
                update_post_meta($post_id, '_sync_source', 'api');
                update_post_meta($post_id, '_is_hidden', 'no');
                $map[$url] = $post_id;
                ++$created;
            } catch (\Throwable $item_ex) {
                // Protect overall sync against unexpected failure on a single item.
                ++$skipped;
                continue;
            }
        }

        // Step 5: Automatically move API-synced events that disappeared from the supplier API directly to Trash.
        // Safety guard: Pruning requires a demonstrably complete, authoritative feed with 0 unparsed items.
        // If the payload had unparseable items, pruning is safely skipped to prevent trashing valid events.
        $trashed_api = 0;
        if ( 0 === $unparsed_cnt ) {
            $api_posts = get_posts(
                array(
                    'post_type'        => Technocid_Events_Manager::POST_TYPE,
                    'post_status'      => array('publish', 'draft'),
                    'posts_per_page'   => -1,
                    'fields'           => 'ids',
                    'meta_query'       => array(
                        'relation' => 'AND',
                        array(
                            'key'   => '_sync_source',
                            'value' => 'api',
                        ),
                        array(
                            'key'   => '_event_language',
                            'value' => $lang,
                        ),
                    ),
                    'no_found_rows'    => true,
                    'suppress_filters' => true,
                )
            );

            foreach ($api_posts as $post_id) {
                $url = (string) get_post_meta($post_id, '_event_url', true);

                // If the event is no longer present in the supplier API feed, move directly to Trash:
                if (! isset($events[$url])) {
                    wp_trash_post($post_id);
                    update_post_meta($post_id, '_tem_auto_trashed', 1);
                    ++$trashed_api;
                }
            }
        }

        // Step 6: Automatically move expired Manual events marked for auto-deletion to Trash.
        $trashed_manual = TEM_Helpers::trash_expired_events();
        $total_trashed  = $trashed_api + $trashed_manual;

        $lang_label = ('fr' === $lang) ? __('French (FR)', 'technocid-events-manager') : __('English (EN)', 'technocid-events-manager');

        $message = sprintf(
            /* translators: 1: lang, 2: created, 3: updated, 4: restored, 5: trashed, 6: skipped */
            __('Sync completed for %1$s. Created: %2$d, updated: %3$d, restored: %4$d, moved to trash: %5$d, skipped: %6$d.', 'technocid-events-manager'),
            $lang_label,
            $created,
            $updated,
            $restored,
            $total_trashed,
            $skipped
        );
        if ( $unparsed_cnt > 0 ) {
            $message .= ' ' . sprintf(
                /* translators: %d: number of unparsed items */
                __('(Notice: %d feed item(s) could not be parsed; missing-event trashing was skipped to protect existing events).', 'technocid-events-manager'),
                $unparsed_cnt
            );
        }

        return array(
            'status'   => 'success',
            'language' => $lang,
            'message'  => $message,
            'time'     => time(),
            'created'  => $created,
            'updated'  => $updated,
            'restored' => $restored,
            'drafted'  => 0,
            'trashed'  => $total_trashed,
            'skipped'  => $skipped,
        );
    }
}
