<?php
/**
 * Helper and utility functions for Technocid Events Manager.
 *
 * Handles date/time calculations, formatting, timezone operations,
 * tag list parsing, URL sanitization, and event expiration/trashing checks.
 *
 * @package Technocid_Events_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class TEM_Helpers
 */
class TEM_Helpers {

    /**
     * Get a DateTimeZone instance for the configured plugin timezone.
     *
     * @return DateTimeZone
     */
    public static function tz() {
        try {
            return new DateTimeZone( Technocid_Events_Manager::TIMEZONE );
        } catch ( Throwable $e ) {
            return new DateTimeZone( 'UTC' );
        }
    }

    /**
     * List of supported event type slugs and their human-readable labels.
     *
     * @return array
     */
    public static function event_types() {
        return array(
            'in-person-event'    => __( 'In-person event (Trade show)', 'technocid-events-manager' ),
            'user-training'      => __( 'User training (Class / Workshop)', 'technocid-events-manager' ),
            'meeting-networking' => __( 'Meeting & Networking', 'technocid-events-manager' ),
            'live-webinar'       => __( 'Live webinar', 'technocid-events-manager' ),
            'recorded-webinar'   => __( 'Recorded webinar', 'technocid-events-manager' ),
            'other'              => __( 'Other', 'technocid-events-manager' ),
        );
    }

    /**
     * Get the active synchronization language ('en' or 'fr').
     * Checks the saved user option first; if not set, auto-detects fallback.
     *
     * @return string 'en' or 'fr'.
     */
    public static function get_current_language() {
        $saved = get_option( Technocid_Events_Manager::OPTION_LANGUAGE );
        if ( in_array( $saved, array( 'en', 'fr', 'both' ), true ) ) {
            return $saved;
        }

        // Default language fallback is French.
        return 'fr';
    }

    /**
     * Return the Malvern Panalytical API URL based on language.
     *
     * @param string $lang 'en' or 'fr'.
     * @return string
     */
    public static function get_api_url( $lang = '' ) {
        if ( empty( $lang ) ) {
            $lang = self::get_current_language();
        }
        return ( 'en' === $lang ) ? Technocid_Events_Manager::API_URL_EN : Technocid_Events_Manager::API_URL_FR;
    }

    /**
     * Return the default badge label based on the event type slug and language.
     *
     * @param string $type Event type slug.
     * @param string $lang Language code ('en' or 'fr').
     * @return string
     */
    public static function default_badge( $type, $lang = 'fr' ) {
        if ( 'en' === $lang ) {
            switch ( $type ) {
                case 'in-person-event':
                    return 'Trade Show & Expo';
                case 'user-training':
                    return 'Class & Workshop';
                case 'meeting-networking':
                    return 'Meeting & Networking';
                case 'recorded-webinar':
                    return 'Webinar - Recorded';
                case 'live-webinar':
                case 'webinar':
                    return 'Webinar - Live';
                default:
                    return 'Event';
            }
        }

        switch ( $type ) {
            case 'in-person-event':
                return 'Trade Show & Expo';
            case 'user-training':
                return 'Class & Workshop';
            case 'meeting-networking':
                return 'Meeting & Networking';
            case 'recorded-webinar':
                return 'Webinar - Recorded';
            case 'live-webinar':
            case 'webinar':
                return 'Webinar - Live';
            default:
                return 'Événement';
        }
    }

    /**
     * Return the default CTA button text depending on event type and language.
     *
     * @param string $type Event type slug.
     * @param string $lang Language code ('en' or 'fr').
     * @return string
     */
    public static function default_button_text( $type, $lang = 'fr' ) {
        if ( 'en' === $lang ) {
            return ( 'recorded-webinar' === $type ) ? 'Watch now' : 'Book your place';
        }
        return ( 'recorded-webinar' === $type ) ? 'Regardez maintenant' : 'Réservez votre place';
    }

    /**
     * Resolve relative URLs to fully qualified absolute HTTPS URLs.
     *
     * @param string $url Target URL or path.
     * @return string
     */
    public static function resolve_url( $url ) {
        $url = trim( (string) $url );
        if ( '' === $url ) {
            return '';
        }
        // Reject unsafe URI schemes outright to prevent XSS / protocol smuggling (CVE prevention).
        if ( preg_match( '/^(javascript|data|vbscript|file):/i', $url ) ) {
            return '';
        }
        // Handle protocol-relative URLs (e.g. //cdn.example.com).
        if ( 0 === strpos( $url, '//' ) ) {
            $url = 'https:' . $url;
        } elseif ( ! preg_match( '#^https?://#i', $url ) ) {
            // Handle domain-relative or path-relative URLs.
            $url = rtrim( Technocid_Events_Manager::BASE_URL, '/' ) . '/' . ltrim( $url, '/' );
        }
        return esc_url_raw( $url, array( 'http', 'https' ) );
    }

    /**
     * Safely parse an ISO date/time string into a DateTimeImmutable object.
     *
     * @param string $iso ISO 8601 string or date string.
     * @return DateTimeImmutable|null
     */
    public static function parse_dt( $iso ) {
        $iso = trim( (string) $iso );
        if ( '' === $iso ) {
            return null;
        }
        try {
            return new DateTimeImmutable( $iso );
        } catch ( Throwable $e ) {
            return null;
        }
    }

    /**
     * Clean and sanitize tag lists (products, technologies, industries, measurements).
     * Accepts arrays, comma-separated strings, newline-separated strings, or JSON object lists.
     *
     * @param mixed $value Input tags.
     * @return array Array of sanitized unique non-empty string tags.
     */
    public static function clean_list( $value ) {
        if ( is_string( $value ) ) {
            $value = preg_split( '/[\r\n,]+/', $value );
        }
        if ( ! is_array( $value ) ) {
            return array();
        }

        $out = array();
        foreach ( $value as $item ) {
            // Handle cases where API returns an array of tag objects: [{"name": "..."}, ...]
            if ( is_array( $item ) ) {
                if ( isset( $item['name'] ) && is_scalar( $item['name'] ) ) {
                    $item = (string) $item['name'];
                } elseif ( isset( $item['title'] ) && is_scalar( $item['title'] ) ) {
                    $item = (string) $item['title'];
                } elseif ( isset( $item['label'] ) && is_scalar( $item['label'] ) ) {
                    $item = (string) $item['label'];
                } elseif ( isset( $item['value'] ) && is_scalar( $item['value'] ) ) {
                    $item = (string) $item['value'];
                } else {
                    continue;
                }
            }

            if ( ! is_scalar( $item ) ) {
                continue;
            }

            $item = trim( sanitize_text_field( (string) $item ) );
            if ( '' !== $item ) {
                $out[] = function_exists( 'mb_substr' ) ? mb_substr( $item, 0, 150 ) : substr( $item, 0, 150 );
            }
        }
        return array_values( array_unique( array_slice( $out, 0, 50 ) ) );
    }

    /**
     * Retrieve and clean a serialized list from post meta.
     *
     * @param int    $post_id Post ID.
     * @param string $key     Meta key.
     * @return array
     */
    public static function get_list( $post_id, $key ) {
        return self::clean_list( get_post_meta( $post_id, $key, true ) );
    }

    /**
     * Calculate unix timestamp when an event should be considered expired.
     * - Recorded webinars never expire (return 0).
     * - Trade shows / in-person events expire 3 days after start.
     * - User training workshops expire 2 days after start.
     * - Live webinars expire at midnight (00:00:00) at the end of the event day.
     *
     * @param string                  $type  Event type slug.
     * @param DateTimeImmutable|null $start Event start datetime.
     * @param DateTimeImmutable|null $end   Optional event end datetime.
     * @return int Unix timestamp or 0.
     */
    public static function calc_end_timestamp( $type, $start, $end = null ) {
        if ( 'recorded-webinar' === $type || ! ( $start instanceof DateTimeImmutable ) ) {
            return 0;
        }

        // When an explicit end datetime is available, use its exact timestamp for pinpoint accuracy.
        if ( $end instanceof DateTimeImmutable ) {
            return $end->getTimestamp();
        }

        $ts = $start->getTimestamp();
        switch ( $type ) {
            case 'in-person-event':
                return $ts + ( 3 * DAY_IN_SECONDS );
            case 'user-training':
                return $ts + ( 2 * DAY_IN_SECONDS );
            default:
                return $start->setTimezone( self::tz() )->setTime( 0, 0, 0 )->modify( '+1 day' )->getTimestamp();
        }
    }

    /**
     * Build formatted display strings for card date (e.g. "15 Oct") and time range.
     *
     * @param DateTimeImmutable|null $start Start datetime.
     * @param DateTimeImmutable|null $end   Optional end datetime.
     * @return array ['date' => string, 'range' => string]
     */
    public static function build_display( $start, $end = null ) {
        if ( ! ( $start instanceof DateTimeImmutable ) ) {
            return array( 'date' => '', 'range' => '' );
        }

        $tz    = self::tz();
        $local = $start->setTimezone( $tz );
        $range = $local->format( 'g:i A' );

        if ( $end instanceof DateTimeImmutable ) {
            $range .= ' - ' . $end->setTimezone( $tz )->format( 'g:i A' );
        }

        return array(
            'date'  => $local->format( 'j M' ),
            'range' => $range . ' ' . Technocid_Events_Manager::TIMEZONE,
        );
    }

    /**
     * Helper to safely update single post meta value with slash protection.
     *
     * @param int    $post_id Post ID.
     * @param string $key     Meta key.
     * @param mixed  $value   Meta value.
     */
    public static function set_meta( $post_id, $key, $value ) {
        update_post_meta( $post_id, $key, wp_slash( $value ) );
    }

    /**
     * Get the expiration timestamp for an event post.
     * Checks explicit custom expiry date first, then calculated end timestamp, then start date.
     *
     * @param int $post_id Event post ID.
     * @return int Expiration Unix timestamp, or 0 if none.
     */
    public static function get_event_expiry_timestamp( $post_id ) {
        // 1. Check if an explicit custom expiration date/time was set.
        $custom_ts = (int) get_post_meta( $post_id, '_tem_expiry_timestamp', true );
        if ( $custom_ts > 0 ) {
            return $custom_ts;
        }

        // Recorded webinars never expire (return 0) unless an explicit custom expiry was set above.
        $type = (string) get_post_meta( $post_id, '_event_type', true );
        if ( 'recorded-webinar' === $type ) {
            return 0;
        }

        // 2. Check calculated end timestamp.
        $end_ts = (int) get_post_meta( $post_id, '_event_end_timestamp', true );
        if ( $end_ts > 0 ) {
            return $end_ts;
        }

        // 3. Fallback to start datetime timestamp for non-recorded events.
        $start = self::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
        if ( $start ) {
            return $start->getTimestamp();
        }

        return 0;
    }

    /**
     * Trigger a smart visitor-driven synchronization:
     * When visitors are browsing events, sync at most once every 10 minutes to guarantee
     * real-time accuracy with the supplier without waiting for the 12-hour cron.
     * When there are no visitors, the standard 12-hour WP-Cron handles it.
     */
    public static function maybe_visitor_sync() {
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }

        $throttle_key = 'tem_visitor_sync_throttle';
        if ( get_transient( $throttle_key ) ) {
            return;
        }

        // Throttle for 10 minutes (600 seconds) during active visitor browsing:
        set_transient( $throttle_key, time(), 10 * MINUTE_IN_SECONDS );

        // If fastcgi_finish_request is available, run on shutdown so page rendering is never blocked:
        if ( function_exists( 'fastcgi_finish_request' ) ) {
            add_action(
                'shutdown',
                static function() {
                    if ( function_exists( 'ignore_user_abort' ) ) {
                        @ignore_user_abort( true );
                    }
                    if ( function_exists( 'fastcgi_finish_request' ) ) {
                        fastcgi_finish_request();
                    }
                    if ( class_exists( 'TEM_Sync' ) ) {
                        TEM_Sync::run_sync_both();
                    }
                },
                100
            );
        } else {
            // Schedule an immediate one-off background sync and trigger WP-Cron:
            if ( ! wp_next_scheduled( Technocid_Events_Manager::VISITOR_CRON_HOOK ) ) {
                wp_schedule_single_event( time(), Technocid_Events_Manager::VISITOR_CRON_HOOK );
            }
            if ( function_exists( 'spawn_cron' ) ) {
                spawn_cron();
            }
        }
    }

    /**
     * Throttled check for trashed expired events (at most once every 30 seconds).
     *
     * @return int Number of events trashed.
     */
    public static function maybe_trash_expired_events() {
        $last_check = (int) get_transient( Technocid_Events_Manager::TRASH_LOCK_KEY );
        if ( $last_check && ( time() - $last_check ) < 30 ) {
            return 0;
        }
        set_transient( Technocid_Events_Manager::TRASH_LOCK_KEY, time(), 30 );
        return self::trash_expired_events();
    }

    /**
     * Move expired events that have auto-delete enabled to Trash.
     *
     * @return int Number of events trashed.
     */
    public static function trash_expired_events() {
        $now   = time();
        $posts = get_posts(
            array(
                'post_type'        => Technocid_Events_Manager::POST_TYPE,
                'post_status'      => array( 'publish', 'draft' ),
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'no_found_rows'    => true,
                'suppress_filters' => true,
                'meta_query'       => array(
                    array(
                        'key'     => '_tem_auto_delete',
                        'value'   => 'yes',
                        'compare' => '=',
                    ),
                ),
            )
        );

        if ( empty( $posts ) ) {
            return 0;
        }

        $trashed = 0;
        foreach ( $posts as $post_id ) {
            $post_id = absint( $post_id );
            if ( ! $post_id || Technocid_Events_Manager::POST_TYPE !== get_post_type( $post_id ) ) {
                continue;
            }
            $expiry = self::get_event_expiry_timestamp( $post_id );
            if ( $expiry > 0 && $expiry <= $now ) {
                wp_trash_post( $post_id );
                ++$trashed;
            }
        }

        return $trashed;
    }

    /**
     * Tune cURL options specifically for Malvern Panalytical API endpoints.
     * Overrides WordPress's default 10-second CURLOPT_CONNECTTIMEOUT and forces IPv4
     * to eliminate connection timeouts caused by slow DNS/TLS handshakes or IPv6 routing issues.
     *
     * @param resource|\CurlHandle $handle      cURL resource handle.
     * @param array                $parsed_args Request arguments.
     * @param string               $url         Request URL.
     */
    public static function customize_curl( $handle, $parsed_args, $url ) {
        if ( ! is_string( $url ) || false === strpos( $url, 'malvernpanalytical.com' ) ) {
            return;
        }

        if ( ! is_resource( $handle ) && ! is_object( $handle ) ) {
            return;
        }

        // Increase connection timeout from WordPress default 10s to 30s.
        $connect_timeout = (int) apply_filters( 'tem_connect_timeout', 30 );
        curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, $connect_timeout );

        // Ensure total operation timeout is sufficient (45s).
        $total_timeout = (int) apply_filters( 'tem_http_timeout', 45 );
        curl_setopt( $handle, CURLOPT_TIMEOUT, $total_timeout );

        // Force IPv4 if supported, bypassing dual-stack IPv6 routing delays.
        if ( defined( 'CURLOPT_IPRESOLVE' ) && defined( 'CURL_IPRESOLVE_V4' ) ) {
            curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
        }
    }

    /**
     * Filter the timeout for HTTP requests targeting Malvern Panalytical API.
     *
     * @param int|float $timeout Timeout in seconds.
     * @param string    $url     Request URL.
     * @return int|float Modified timeout.
     */
    public static function filter_request_timeout( $timeout, $url ) {
        if ( is_string( $url ) && false !== strpos( $url, 'malvernpanalytical.com' ) ) {
            $tem_timeout = (int) apply_filters( 'tem_http_timeout', 45 );
            return max( (int) $timeout, $tem_timeout );
        }
        return $timeout;
    }

    /**
     * Resilient HTTP GET client for Malvern Panalytical API.
     * Features automatic retry mechanism with staggered backoff for transient timeouts and connection drops.
     *
     * @param string $url         Target API endpoint URL.
     * @param array  $custom_args Custom arguments for wp_remote_get.
     * @param int    $max_retries Number of attempts (default 3).
     * @return array|\WP_Error   Response array or WP_Error on final failure.
     */
    public static function fetch_api( $url, $custom_args = array(), $max_retries = 3 ) {
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 120 );
        }

        $timeout     = (int) apply_filters( 'tem_http_timeout', 45 );
        $max_retries = max( 1, (int) apply_filters( 'tem_max_retries', $max_retries ) );

        $defaults = array(
            'timeout'     => $timeout,
            'redirection' => 5,
            'user-agent'  => apply_filters( 'tem_user_agent', Technocid_Events_Manager::USER_AGENT ),
            'headers'     => array(
                'Accept' => 'application/json, text/plain, */*',
            ),
        );

        $parsed_args = wp_parse_args( $custom_args, $defaults );
        if ( isset( $custom_args['headers'] ) && is_array( $custom_args['headers'] ) ) {
            $parsed_args['headers'] = array_merge( $defaults['headers'], $custom_args['headers'] );
        }

        $response   = null;
        $last_error = null;

        for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
            $response = wp_remote_get( $url, $parsed_args );

            if ( ! is_wp_error( $response ) ) {
                $code = (int) wp_remote_retrieve_response_code( $response );

                // If success (200), or client error that won't change with retry (400-499 except 429), return immediately.
                if ( 200 === $code || ( $code >= 400 && $code < 500 && 429 !== $code ) ) {
                    return $response;
                }

                // If 5xx server error or 429 rate limit, wait and retry if attempts remain
                if ( $attempt < $max_retries ) {
                    sleep( $attempt );
                    continue;
                }

                return $response;
            }

            // WP_Error encountered (e.g. timeout / connection failure)
            $last_error = $response;

            if ( $attempt < $max_retries ) {
                // Staggered backoff: 1s before attempt 2, 2s before attempt 3
                sleep( $attempt );
            }
        }

        return $last_error ? $last_error : $response;
    }

    /**
     * Diagnostic test of the Malvern Panalytical API connection and JSON structure.
     * Safely probes the endpoint without modifying any database records.
     *
     * @param string $lang Language code ('en' or 'fr').
     * @return array Diagnostic results.
     */
    public static function test_api_structure( $lang = '' ) {
        if ( empty( $lang ) ) {
            $lang = self::get_current_language();
        }

        $api_url     = self::get_api_url( $lang );
        $accept_lang = ( 'fr' === $lang ) ? 'fr-FR,fr;q=0.9,en;q=0.8' : 'en-US,en;q=0.9';

        $response = self::fetch_api(
            $api_url,
            array(
                'headers' => array(
                    'Accept-Language' => $accept_lang,
                ),
            ),
            2
        );

        if ( is_wp_error( $response ) ) {
            return array(
                'status'    => 'error',
                'http_code' => 0,
                'message'   => sprintf( __( 'Connection failed: %s', 'technocid-events-manager' ), $response->get_error_message() ),
                'keys'      => array(),
                'count'     => 0,
                'snippet'   => '',
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );
        $body_clean = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $body ) );
        $snippet    = substr( $body_clean, 0, 400 );

        if ( 200 !== $code ) {
            return array(
                'status'    => 'error',
                'http_code' => $code,
                'message'   => sprintf( __( 'API returned HTTP status %d', 'technocid-events-manager' ), $code ),
                'keys'      => array(),
                'count'     => 0,
                'snippet'   => $snippet,
            );
        }

        $data = json_decode( $body_clean, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            return array(
                'status'    => 'error',
                'http_code' => $code,
                'message'   => __( 'Invalid JSON response received from API.', 'technocid-events-manager' ),
                'keys'      => array(),
                'count'     => 0,
                'snippet'   => $snippet,
            );
        }

        $items = $data;
        if ( ! isset( $items[0] ) ) {
            foreach ( array( 'events', 'items', 'data', 'results', 'value' ) as $key ) {
                if ( isset( $items[ $key ] ) && is_array( $items[ $key ] ) ) {
                    $items = $items[ $key ];
                    break;
                }
            }
        }

        if ( empty( $items ) || ! isset( $items[0] ) || ! is_array( $items[0] ) ) {
            return array(
                'status'    => 'error',
                'http_code' => $code,
                'message'   => __( 'No event items array found in JSON payload.', 'technocid-events-manager' ),
                'keys'      => array_keys( $data ),
                'count'     => 0,
                'snippet'   => $snippet,
            );
        }

        $first_item = $items[0];
        $keys       = array_keys( $first_item );

        // Check required core keys: url, (pagetitle or title), (startdate or startdateAsDateTime).
        $has_url   = isset( $first_item['url'] );
        $has_title = ! empty( $first_item['pagetitle'] ) || ! empty( $first_item['title'] );
        $has_date  = ! empty( $first_item['startdateAsDateTime'] ) || ! empty( $first_item['startdate'] );

        if ( ! $has_url || ! $has_title || ! $has_date ) {
            return array(
                'status'    => 'warning',
                'http_code' => $code,
                'message'   => __( 'API structure has changed! One or more expected fields (url, title/pagetitle, startdate) are missing.', 'technocid-events-manager' ),
                'keys'      => $keys,
                'count'     => count( $items ),
                'snippet'   => $snippet,
            );
        }

        return array(
            'status'    => 'ok',
            'http_code' => $code,
            'message'   => sprintf( __( 'API connected successfully! %d events detected with valid schema.', 'technocid-events-manager' ), count( $items ) ),
            'keys'      => $keys,
            'count'     => count( $items ),
            'snippet'   => $snippet,
        );
    }
}

