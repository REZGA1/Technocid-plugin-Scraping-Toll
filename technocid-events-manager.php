<?php
/**
 * Plugin Name:       Technocid Events Manager
 * Plugin URI:        https://technocid-dz.com
 * Description:       Syncs Malvern Panalytical event banners (Overview card style), with manual admin controls, fail-safe sync engine, and the [technocid_events] shortcode.
 * Version:           1.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Technocid
 * Author URI:        https://technocid-dz.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       technocid-events-manager
 *
 * @package Technocid_Events_Manager
 */

// Exit immediately if accessed directly to prevent unauthorized code execution.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Main plugin class managing events synchronization, custom post type, admin UI, and frontend rendering.
 */
final class Technocid_Events_Manager {

    /* ====================================================================
     * CONSTANTS & CONFIGURATION
     * ================================================================== */

    /**
     * Custom Post Type identifier for supplier events.
     */
    const POST_TYPE        = 'supplier_event';

    /**
     * Malvern Panalytical API endpoint URL for homepage events overview.
     */
    const API_URL          = 'https://www-api.malvernpanalytical.com/api/Events/homepageeventsoverview/50';

    /**
     * Base website URL used to resolve relative event and image paths.
     */
    const BASE_URL         = 'https://www.malvernpanalytical.com';

    /**
     * Action hook name executed by the WordPress WP-Cron background scheduler.
     */
    const CRON_HOOK        = 'tem_cron_sync';

    /**
     * Recurrence interval name registered for WP-Cron (every 2 hours).
     */
    const CRON_INTERVAL    = 'tem_every_two_hours';

    /**
     * Default local timezone for event date/time display and calculations.
     */
    const TIMEZONE         = 'Africa/Algiers';

    /**
     * WordPress option name storing the status and metrics of the last sync run.
     */
    const OPTION_LAST_SYNC = 'tem_last_sync';

    /**
     * Transient key used as a mutex lock to prevent concurrent sync executions.
     */
    const LOCK_KEY         = 'tem_sync_lock';

    /**
     * Browser User-Agent header sent during API requests to avoid bot blocks.
     */
    const USER_AGENT       = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';

    /* ====================================================================
     * INITIALIZATION & HOOKS REGISTRATION
     * ================================================================== */

    /**
     * Register all WordPress lifecycle hooks, cron filters, shortcodes, and admin actions.
     */
    public static function init() {
        // Load plugin localization files for multi-language support.
        add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

        // Register custom 2-hour cron recurrence interval.
        add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );

        // Register Custom Post Type and verify background cron schedule.
        add_action( 'init', array( __CLASS__, 'register_post_type' ) );
        add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );

        // Hook the background sync engine to the cron event.
        add_action( self::CRON_HOOK, array( __CLASS__, 'run_sync' ) );

        // Handle manual "Sync Now" button trigger in WordPress Admin.
        add_action( 'admin_post_tem_sync_now', array( __CLASS__, 'handle_sync_now' ) );

        // Register the frontend shortcode [technocid_events].
        add_shortcode( 'technocid_events', array( __CLASS__, 'shortcode' ) );

        // Administrative panel customizations.
        if ( is_admin() ) {
            // Add custom meta box on the Event edit screen.
            add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
            add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save_meta_box' ), 10, 2 );

            // Customize columns in the Admin Event list table.
            add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'list_columns' ) );
            add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'list_column_content' ), 10, 2 );

            // AJAX endpoint for real-time visibility toggle (Visible/Hidden).
            add_action( 'wp_ajax_tem_toggle_hidden', array( __CLASS__, 'ajax_toggle_hidden' ) );

            // Inject admin JavaScript and CSS on the Supplier Events list page.
            add_action( 'admin_footer-edit.php', array( __CLASS__, 'list_assets' ) );

            // Add "Sync Now" quick button above the Event list table.
            add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'list_sync_button' ) );

            // Register dedicated "Sync Events" settings sub-menu.
            add_action( 'admin_menu', array( __CLASS__, 'register_sync_page' ) );

            // Display admin feedback notices after a manual sync run.
            add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
        }
    }

    /**
     * Load plugin textdomain for internationalization (.mo/.po files).
     */
    public static function load_textdomain() {
        load_plugin_textdomain(
            'technocid-events-manager',
            false,
            dirname( plugin_basename( __FILE__ ) ) . '/languages'
        );
    }

    /* ====================================================================
     * ACTIVATION / DEACTIVATION / CRON SCHEDULING
     * ================================================================== */

    /**
     * Plugin activation callback:
     * - Registers post type.
     * - Registers cron interval and schedules the first background sync.
     */
    public static function activate() {
        self::register_post_type();
        add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            // Schedule the first run in 30 seconds.
            wp_schedule_event( time() + 30, self::CRON_INTERVAL, self::CRON_HOOK );
        }
    }

    /**
     * Plugin deactivation callback:
     * - Clears scheduled cron events.
     */
    public static function deactivate() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    /**
     * Fallback check on 'init' to ensure the cron job remains scheduled even if dropped.
     */
    public static function maybe_schedule() {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 120, self::CRON_INTERVAL, self::CRON_HOOK );
        }
    }

    /**
     * Register a custom 2-hour interval in WordPress cron schedules.
     *
     * @param array $schedules Existing WordPress cron schedules.
     * @return array Modified schedules list.
     */
    public static function add_cron_schedule( $schedules ) {
        $schedules[ self::CRON_INTERVAL ] = array(
            'interval' => 2 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 2 hours', 'technocid-events-manager' ),
        );
        return $schedules;
    }

    /* ====================================================================
     * CUSTOM POST TYPE REGISTRATION
     * ================================================================== */

    /**
     * Register the 'supplier_event' Custom Post Type.
     */
    public static function register_post_type() {
        $labels = array(
            'name'               => __( 'Supplier Events', 'technocid-events-manager' ),
            'singular_name'      => __( 'Supplier Event', 'technocid-events-manager' ),
            'menu_name'          => __( 'Supplier Events', 'technocid-events-manager' ),
            'add_new'            => __( 'Add New', 'technocid-events-manager' ),
            'add_new_item'       => __( 'Add New Event', 'technocid-events-manager' ),
            'edit_item'          => __( 'Edit Event', 'technocid-events-manager' ),
            'new_item'           => __( 'New Event', 'technocid-events-manager' ),
            'view_item'          => __( 'View Event', 'technocid-events-manager' ),
            'search_items'       => __( 'Search Events', 'technocid-events-manager' ),
            'not_found'          => __( 'No events found.', 'technocid-events-manager' ),
            'not_found_in_trash' => __( 'No events found in Trash.', 'technocid-events-manager' ),
            'all_items'          => __( 'All Events', 'technocid-events-manager' ),
        );

        register_post_type(
            self::POST_TYPE,
            array(
                'labels'              => $labels,
                'public'              => false,               // Not publicly queryable via single URL.
                'publicly_queryable'  => false,
                'exclude_from_search' => true,
                'show_ui'             => true,                // Display in WP Admin sidebar.
                'show_in_menu'        => true,
                'show_in_nav_menus'   => false,
                'show_in_admin_bar'   => false,
                'show_in_rest'        => false,               // Uses Classic meta box UI.
                'has_archive'         => false,
                'rewrite'             => false,
                'query_var'           => false,
                'menu_position'       => 26,
                'menu_icon'           => 'dashicons-calendar-alt',
                'capability_type'     => 'post',
                'supports'            => array( 'title' ),    // Event title supported; all other data stored in post meta.
            )
        );
    }

    /* ====================================================================
     * HELPER METHODS & UTILITIES
     * ================================================================== */

    /**
     * Get a DateTimeZone instance for the configured plugin timezone.
     *
     * @return DateTimeZone
     */
    private static function tz() {
        try {
            return new DateTimeZone( self::TIMEZONE );
        } catch ( Throwable $e ) {
            return new DateTimeZone( 'UTC' );
        }
    }

    /**
     * List of supported event type slugs and their human-readable labels.
     *
     * @return array
     */
    private static function event_types() {
        return array(
            'in-person-event'  => __( 'In-person event (Trade show)', 'technocid-events-manager' ),
            'user-training'    => __( 'User training (Class / Workshop)', 'technocid-events-manager' ),
            'live-webinar'     => __( 'Live webinar', 'technocid-events-manager' ),
            'recorded-webinar' => __( 'Recorded webinar', 'technocid-events-manager' ),
            'other'            => __( 'Other', 'technocid-events-manager' ),
        );
    }

    /**
     * Return the default badge label based on the event type slug.
     *
     * @param string $type Event type slug.
     * @return string
     */
    private static function default_badge( $type ) {
        switch ( $type ) {
            case 'in-person-event':
                return 'Trade Show & Expo';
            case 'user-training':
                return 'Class & Workshop';
            case 'recorded-webinar':
                return 'Webinar - Recorded';
            case 'live-webinar':
            case 'webinar':
                return 'Webinar - Live';
            default:
                return 'Event';
        }
    }

    /**
     * Return the default CTA button text depending on event type.
     *
     * @param string $type Event type slug.
     * @return string
     */
    private static function default_button_text( $type ) {
        return ( 'recorded-webinar' === $type ) ? 'Watch now' : 'Book your place';
    }

    /**
     * Resolve relative URLs to fully qualified absolute HTTPS URLs.
     *
     * @param string $url Target URL or path.
     * @return string
     */
    private static function resolve_url( $url ) {
        $url = trim( (string) $url );
        if ( '' === $url ) {
            return '';
        }
        // Handle protocol-relative URLs (e.g. //cdn.example.com).
        if ( 0 === strpos( $url, '//' ) ) {
            return esc_url_raw( 'https:' . $url );
        }
        // Handle domain-relative or path-relative URLs.
        if ( ! preg_match( '#^https?://#i', $url ) ) {
            $url = rtrim( self::BASE_URL, '/' ) . '/' . ltrim( $url, '/' );
        }
        return esc_url_raw( $url );
    }

    /**
     * Safely parse an ISO date/time string into a DateTimeImmutable object.
     *
     * @param string $iso ISO 8601 string or date string.
     * @return DateTimeImmutable|null
     */
    private static function parse_dt( $iso ) {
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
    private static function clean_list( $value ) {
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
                $out[] = $item;
            }
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * Retrieve and clean a serialized list from post meta.
     *
     * @param int    $post_id Post ID.
     * @param string $key     Meta key.
     * @return array
     */
    private static function get_list( $post_id, $key ) {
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
     * @return int Unix timestamp or 0.
     */
    private static function calc_end_timestamp( $type, $start ) {
        if ( 'recorded-webinar' === $type || ! ( $start instanceof DateTimeImmutable ) ) {
            return 0;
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
    private static function build_display( $start, $end = null ) {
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
            'range' => $range . ' ' . self::TIMEZONE,
        );
    }

    /**
     * Helper to safely update single post meta value with slash protection.
     *
     * @param int    $post_id Post ID.
     * @param string $key     Meta key.
     * @param mixed  $value   Meta value.
     */
    private static function set_meta( $post_id, $key, $value ) {
        update_post_meta( $post_id, $key, wp_slash( $value ) );
    }

    /**
     * Save all normalized event metadata attributes to a post record.
     *
     * @param int   $post_id Post ID.
     * @param array $e       Normalized event attributes.
     */
    private static function apply_event_meta( $post_id, $e ) {
        self::set_meta( $post_id, '_event_url', $e['url'] );
        self::set_meta( $post_id, '_event_image', $e['image'] );
        self::set_meta( $post_id, '_event_start_datetime', $e['start_iso'] );
        self::set_meta( $post_id, '_event_formatted_date', $e['formatted_date'] );
        self::set_meta( $post_id, '_event_time_range', $e['time_range'] );
        self::set_meta( $post_id, '_event_type', $e['type'] );
        self::set_meta( $post_id, '_event_tag_name', $e['tag_name'] );
        self::set_meta( $post_id, '_event_products', $e['products'] );
        self::set_meta( $post_id, '_event_technologies', $e['technologies'] );
        self::set_meta( $post_id, '_event_industries', $e['industries'] );
        self::set_meta( $post_id, '_event_measurements', $e['measurements'] );
        self::set_meta( $post_id, '_event_button_text', $e['button'] );
        self::set_meta( $post_id, '_event_end_timestamp', (int) $e['end_ts'] );
    }

    /* ====================================================================
     * SYNC ENGINE: DATA FETCHING, NORMALIZATION & DATABASE SYNC
     * ================================================================== */

    /**
     * Normalize raw API payload item into a standardized event structure.
     *
     * @param array $item Raw event item from JSON.
     * @return array|null Normalized event array, or null if invalid.
     */
    private static function normalize_item( $item ) {
        if ( ! is_array( $item ) ) {
            return null;
        }

        // 1. Resolve and validate target URL.
        $url = self::resolve_url( isset( $item['url'] ) ? $item['url'] : '' );
        if ( '' === $url ) {
            return null;
        }

        // 2. Resolve title (prefer pagetitle, fallback to title).
        $title_raw = '';
        if ( ! empty( $item['pagetitle'] ) && is_string( $item['pagetitle'] ) ) {
            $title_raw = $item['pagetitle'];
        } elseif ( ! empty( $item['title'] ) && is_string( $item['title'] ) ) {
            $title_raw = $item['title'];
        }
        $title = sanitize_text_field( $title_raw );
        if ( '' === $title ) {
            return null;
        }

        // 3. Event type slug.
        $type = isset( $item['type'] ) && is_string( $item['type'] ) ? sanitize_key( $item['type'] ) : 'other';

        // 4. Parse start date & time.
        $start = null;
        if ( ! empty( $item['startdateAsDateTime'] ) && is_string( $item['startdateAsDateTime'] ) ) {
            $start = self::parse_dt( $item['startdateAsDateTime'] );
        }
        if ( ! $start && ! empty( $item['startdate'] ) && is_string( $item['startdate'] ) ) {
            $time_str = ( ! empty( $item['starttime'] ) && is_string( $item['starttime'] ) ) ? trim( $item['starttime'] ) : '12:00 AM';
            $combined = trim( $item['startdate'] ) . ' ' . $time_str;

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
            foreach ( $date_formats as $fmt ) {
                $dt = DateTimeImmutable::createFromFormat( $fmt, $combined, new DateTimeZone( 'UTC' ) );
                if ( $dt ) {
                    $start = $dt;
                    break;
                }
            }
            if ( ! $start ) {
                $start = self::parse_dt( $combined );
            }
        }

        // 5. Parse end time if present.
        $end = null;
        if ( $start && ! empty( $item['endtime'] ) && is_string( $item['endtime'] ) ) {
            $end_raw     = trim( $item['endtime'] );
            $end_formats = array( 'g:i A|', 'h:i A|', 'H:i:s|', 'H:i|' );
            foreach ( $end_formats as $efmt ) {
                $e = DateTimeImmutable::createFromFormat(
                    'Y-m-d ' . $efmt,
                    $start->format( 'Y-m-d' ) . ' ' . $end_raw,
                    $start->getTimezone()
                );
                if ( $e ) {
                    if ( $e <= $start ) {
                        $e = $e->modify( '+1 day' );
                    }
                    $end = $e;
                    break;
                }
            }
        }

        // 6. Build display date and time range.
        $display = self::build_display( $start, $end );

        // 7. Badge tag name (e.g. "Trade Show & Expo").
        $tag_name = ( ! empty( $item['eventTagName'] ) && is_string( $item['eventTagName'] ) )
            ? sanitize_text_field( $item['eventTagName'] )
            : '';
        if ( '' === $tag_name ) {
            $tag_name = self::default_badge( $type );
        }

        // 8. Image URL resolution.
        $image = '';
        if ( ! empty( $item['image'] ) && is_string( $item['image'] ) ) {
            $image = self::resolve_url( $item['image'] );
        }

        return array(
            'url'            => $url,
            'title'          => $title,
            'type'           => $type,
            'image'          => $image,
            'start_iso'      => $start ? $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ) : '',
            'formatted_date' => $display['date'],
            'time_range'     => $display['range'],
            'tag_name'       => $tag_name,
            'products'       => self::clean_list( isset( $item['productTags'] ) ? $item['productTags'] : array() ),
            'technologies'   => self::clean_list( isset( $item['technologyTags'] ) ? $item['technologyTags'] : array() ),
            'industries'     => self::clean_list( isset( $item['industryTags'] ) ? $item['industryTags'] : array() ),
            'measurements'   => self::clean_list( isset( $item['measurementTypeTags'] ) ? $item['measurementTypeTags'] : array() ),
            'button'         => self::default_button_text( $type ),
            'end_ts'         => self::calc_end_timestamp( $type, $start ),
        );
    }

    /**
     * Map existing event posts by their target URL (_event_url).
     *
     * @return array [ url => post_id ]
     */
    private static function existing_map() {
        $ids = get_posts(
            array(
                'post_type'        => self::POST_TYPE,
                'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private', 'trash' ),
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'orderby'          => 'ID',
                'order'            => 'ASC',
                'no_found_rows'    => true,
                'suppress_filters' => true,
            )
        );

        $map = array();
        foreach ( $ids as $id ) {
            $url = (string) get_post_meta( $id, '_event_url', true );
            if ( '' !== $url && ! isset( $map[ $url ] ) ) {
                $map[ $url ] = (int) $id;
            }
        }
        return $map;
    }

    /**
     * Main entry point for event sync. Handles mutex locking to prevent race conditions.
     *
     * @return array Result status and sync metrics.
     */
    public static function run_sync() {
        // Prevent concurrent execution if another sync is currently running.
        if ( get_transient( self::LOCK_KEY ) ) {
            return array(
                'status'  => 'locked',
                'message' => __( 'A sync is already running. Please try again in a few moments.', 'technocid-events-manager' ),
                'time'    => time(),
            );
        }

        // Set lock transient for 5 minutes.
        set_transient( self::LOCK_KEY, 1, 5 * MINUTE_IN_SECONDS );

        try {
            $result = self::do_sync();
        } finally {
            // Always release lock upon completion or exception.
            delete_transient( self::LOCK_KEY );
        }

        // Save last sync summary to options.
        update_option( self::OPTION_LAST_SYNC, $result, false );
        return $result;
    }

    /**
     * Build standard error response array when sync aborts without touching existing data.
     *
     * @param string $message Abort reason message.
     * @return array
     */
    private static function aborted( $message ) {
        return array(
            'status'   => 'aborted',
            'message'  => $message,
            'time'     => time(),
            'created'  => 0,
            'updated'  => 0,
            'restored' => 0,
            'drafted'  => 0,
            'skipped'  => 0,
        );
    }

    /**
     * Internal execution of the API synchronization workflow.
     *
     * @return array Summary metrics of the sync.
     */
    private static function do_sync() {
        // Step 1: Make HTTP GET request to Malvern Panalytical API.
        $response = wp_remote_get(
            self::API_URL,
            array(
                'timeout'     => 25,
                'redirection' => 5,
                'user-agent'  => self::USER_AGENT,
                'headers'     => array(
                    'Accept'          => 'application/json, text/plain, */*',
                    'Accept-Language' => 'en-US,en;q=0.9',
                ),
            )
        );

        // Handle network or connection errors.
        if ( is_wp_error( $response ) ) {
            return self::aborted(
                sprintf(
                    /* translators: %s: error message */
                    __( 'Sync aborted, request failed: %s', 'technocid-events-manager' ),
                    $response->get_error_message()
                )
            );
        }

        // Handle non-200 HTTP status codes.
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $code ) {
            return self::aborted(
                sprintf(
                    /* translators: %d: HTTP status code */
                    __( 'Sync aborted, API returned HTTP %d. Existing events were not changed.', 'technocid-events-manager' ),
                    $code
                )
            );
        }

        // Step 2: Strip UTF-8 BOM if present and decode JSON.
        $body = (string) wp_remote_retrieve_body( $response );
        $body = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $body ) );
        $data = json_decode( $body, true );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) || empty( $data ) ) {
            return self::aborted( __( 'Sync aborted, the API response is not a valid non-empty JSON array. Existing events were not changed.', 'technocid-events-manager' ) );
        }

        // Support wrapped array payloads (e.g. {"events": [...]}, {"data": [...]}, {"items": [...]}).
        if ( ! isset( $data[0] ) ) {
            foreach ( array( 'events', 'items', 'data', 'results', 'value' ) as $wrap_key ) {
                if ( isset( $data[ $wrap_key ] ) && is_array( $data[ $wrap_key ] ) && ! empty( $data[ $wrap_key ] ) ) {
                    $data = $data[ $wrap_key ];
                    break;
                }
            }
        }

        // Step 3: Normalize each event item from the API response.
        $events = array();
        foreach ( $data as $item ) {
            $event = self::normalize_item( $item );
            if ( $event ) {
                $events[ $event['url'] ] = $event;
            }
        }

        if ( empty( $events ) ) {
            return self::aborted( __( 'Sync aborted, no valid events were found in the API response. Existing events were not changed.', 'technocid-events-manager' ) );
        }

        // Step 4: Synchronize events into the WordPress database.
        $now      = time();
        $map      = self::existing_map();
        $created  = 0;
        $updated  = 0;
        $restored = 0;
        $drafted  = 0;
        $skipped  = 0;

        foreach ( $events as $url => $e ) {
            $expired = ( $e['end_ts'] > 0 && $e['end_ts'] <= $now );

            // Case A: Event already exists in database.
            if ( isset( $map[ $url ] ) ) {
                $post_id = $map[ $url ];

                // Skip manual events or trashed posts so admin edits are preserved.
                if ( 'api' !== get_post_meta( $post_id, '_sync_source', true ) || 'trash' === get_post_status( $post_id ) ) {
                    ++$skipped;
                    continue;
                }

                // Update title if it changed.
                if ( get_post_field( 'post_title', $post_id ) !== $e['title'] ) {
                    wp_update_post(
                        array(
                            'ID'         => $post_id,
                            'post_title' => wp_slash( $e['title'] ),
                        )
                    );
                }

                // Update metadata.
                self::apply_event_meta( $post_id, $e );
                if ( '' === (string) get_post_meta( $post_id, '_is_hidden', true ) ) {
                    update_post_meta( $post_id, '_is_hidden', 'no' );
                }
                ++$updated;

                // Auto-restore previously auto-drafted event if it became active again.
                if ( ! $expired && 'draft' === get_post_status( $post_id ) && get_post_meta( $post_id, '_tem_auto_drafted', true ) ) {
                    wp_update_post(
                        array(
                            'ID'          => $post_id,
                            'post_status' => 'publish',
                        )
                    );
                    delete_post_meta( $post_id, '_tem_auto_drafted' );
                    ++$restored;
                }
                continue;
            }

            // Case B: New event that is already expired -> skip.
            if ( $expired ) {
                ++$skipped;
                continue;
            }

            // Case C: Insert brand new active event.
            $post_id = wp_insert_post(
                array(
                    'post_type'   => self::POST_TYPE,
                    'post_status' => 'publish',
                    'post_title'  => wp_slash( $e['title'] ),
                ),
                true
            );

            if ( is_wp_error( $post_id ) || ! $post_id ) {
                ++$skipped;
                continue;
            }

            self::apply_event_meta( $post_id, $e );
            update_post_meta( $post_id, '_sync_source', 'api' );
            update_post_meta( $post_id, '_is_hidden', 'no' );
            ++$created;
        }

        // Step 5: Automatically set API-synced events that are no longer in the API or have expired to 'draft'.
        $api_posts = get_posts(
            array(
                'post_type'        => self::POST_TYPE,
                'post_status'      => 'publish',
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'meta_key'         => '_sync_source',
                'meta_value'       => 'api',
                'no_found_rows'    => true,
                'suppress_filters' => true,
            )
        );

        foreach ( $api_posts as $post_id ) {
            $url = (string) get_post_meta( $post_id, '_event_url', true );
            $end = (int) get_post_meta( $post_id, '_event_end_timestamp', true );

            if ( ! isset( $events[ $url ] ) || ( $end > 0 && $end <= $now ) ) {
                wp_update_post(
                    array(
                        'ID'          => $post_id,
                        'post_status' => 'draft',
                    )
                );
                update_post_meta( $post_id, '_tem_auto_drafted', 1 );
                ++$drafted;
            }
        }

        return array(
            'status'   => 'success',
            'message'  => sprintf(
                /* translators: 1: created, 2: updated, 3: restored, 4: drafted, 5: skipped */
                __( 'Sync completed. Created: %1$d, updated: %2$d, restored: %3$d, set to draft: %4$d, skipped: %5$d.', 'technocid-events-manager' ),
                $created,
                $updated,
                $restored,
                $drafted,
                $skipped
            ),
            'time'     => time(),
            'created'  => $created,
            'updated'  => $updated,
            'restored' => $restored,
            'drafted'  => $drafted,
            'skipped'  => $skipped,
        );
    }

    /* ====================================================================
     * ADMIN ACTIONS, NOTICES & PAGES
     * ================================================================== */

    /**
     * Process manual "Sync Now" trigger from Admin UI.
     */
    public static function handle_sync_now() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'technocid-events-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tem_sync_now' );

        self::run_sync();

        $redirect = wp_get_referer();
        if ( ! $redirect ) {
            $redirect = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=tem-sync' );
        }
        wp_safe_redirect( add_query_arg( 'tem_synced', '1', $redirect ) );
        exit;
    }

    /**
     * Display dismissible admin notice when returning from a manual sync.
     */
    public static function admin_notices() {
        if ( empty( $_GET['tem_synced'] ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $last = get_option( self::OPTION_LAST_SYNC );
        if ( ! is_array( $last ) || empty( $last['message'] ) ) {
            return;
        }
        $class = ( isset( $last['status'] ) && 'success' === $last['status'] ) ? 'notice-success' : 'notice-error';
        printf(
            '<div class="notice %1$s is-dismissible"><p><strong>%2$s</strong> %3$s</p></div>',
            esc_attr( $class ),
            esc_html__( 'Technocid Events:', 'technocid-events-manager' ),
            esc_html( $last['message'] )
        );
    }

    /**
     * Add "Sync" sub-menu item under "Supplier Events".
     */
    public static function register_sync_page() {
        add_submenu_page(
            'edit.php?post_type=' . self::POST_TYPE,
            __( 'Sync Events', 'technocid-events-manager' ),
            __( 'Sync', 'technocid-events-manager' ),
            'manage_options',
            'tem-sync',
            array( __CLASS__, 'render_sync_page' )
        );
    }

    /**
     * Render the "Sync Events" admin dashboard page.
     */
    public static function render_sync_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $last = get_option( self::OPTION_LAST_SYNC );
        $next = wp_next_scheduled( self::CRON_HOOK );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Sync Supplier Events', 'technocid-events-manager' ); ?></h1>
            <p><?php esc_html_e( 'Events are imported automatically every 2 hours from the Malvern Panalytical API. You can also run a sync right now.', 'technocid-events-manager' ); ?></p>

            <table class="widefat striped" style="max-width:720px; margin-top:16px;">
                <tbody>
                    <tr>
                        <th scope="row" style="width:200px;"><?php esc_html_e( 'Last sync', 'technocid-events-manager' ); ?></th>
                        <td>
                            <?php
                            if ( is_array( $last ) && ! empty( $last['time'] ) ) {
                                echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $last['time'] ) );
                            } else {
                                esc_html_e( 'Never', 'technocid-events-manager' );
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Result', 'technocid-events-manager' ); ?></th>
                        <td>
                            <?php
                            if ( is_array( $last ) && ! empty( $last['message'] ) ) {
                                echo esc_html( $last['message'] );
                            } else {
                                echo '&mdash;';
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Next scheduled run', 'technocid-events-manager' ); ?></th>
                        <td><?php echo $next ? esc_html( wp_date( 'Y-m-d H:i:s', (int) $next ) ) : esc_html__( 'Not scheduled', 'technocid-events-manager' ); ?></td>
                    </tr>
                </tbody>
            </table>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:20px;">
                <input type="hidden" name="action" value="tem_sync_now" />
                <?php wp_nonce_field( 'tem_sync_now' ); ?>
                <?php submit_button( __( 'Sync Now', 'technocid-events-manager' ), 'primary', 'submit', false ); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Add "Sync Now" button to top bar of the Supplier Events list table.
     *
     * @param string $which Table navigation location ('top' or 'bottom').
     */
    public static function list_sync_button( $which ) {
        if ( 'top' !== $which || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen || 'edit-' . self::POST_TYPE !== $screen->id ) {
            return;
        }
        $url = wp_nonce_url( admin_url( 'admin-post.php?action=tem_sync_now' ), 'tem_sync_now' );
        echo '<div class="alignleft actions"><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Sync Now', 'technocid-events-manager' ) . '</a></div>';
    }

    /* ====================================================================
     * EVENT EDIT SCREEN META BOXES
     * ================================================================== */

    /**
     * Register meta box for editing event details.
     */
    public static function register_meta_boxes() {
        add_meta_box(
            'tem_event_details',
            __( 'Event Details', 'technocid-events-manager' ),
            array( __CLASS__, 'render_meta_box' ),
            self::POST_TYPE,
            'normal',
            'high'
        );
    }

    /**
     * Render the Event Details meta box form.
     *
     * @param WP_Post $post Current post object.
     */
    public static function render_meta_box( $post ) {
        $id       = $post->ID;
        $url      = (string) get_post_meta( $id, '_event_url', true );
        $image    = (string) get_post_meta( $id, '_event_image', true );
        $type     = (string) get_post_meta( $id, '_event_type', true );
        $badge    = (string) get_post_meta( $id, '_event_tag_name', true );
        $range    = (string) get_post_meta( $id, '_event_time_range', true );
        $source   = (string) get_post_meta( $id, '_sync_source', true );
        $hidden   = ( 'yes' === get_post_meta( $id, '_is_hidden', true ) );
        $products = self::get_list( $id, '_event_products' );
        $techs    = self::get_list( $id, '_event_technologies' );
        $inds     = self::get_list( $id, '_event_industries' );
        $meas     = self::get_list( $id, '_event_measurements' );

        if ( '' === $source ) {
            $source = 'manual';
        }
        if ( '' === $type ) {
            $type = 'in-person-event';
        }

        $start_local = '';
        $start       = self::parse_dt( (string) get_post_meta( $id, '_event_start_datetime', true ) );
        if ( $start ) {
            $start_local = $start->setTimezone( self::tz() )->format( 'Y-m-d\TH:i' );
        }

        $types = self::event_types();
        if ( ! isset( $types[ $type ] ) ) {
            $types[ $type ] = $type;
        }

        wp_nonce_field( 'tem_save_meta', 'tem_meta_nonce' );
        ?>
        <style>
            .tem-mb th { width: 190px; text-align: left; vertical-align: top; padding: 12px 10px 12px 0; font-weight: 600; }
            .tem-mb td { padding: 8px 0; }
            .tem-mb input[type="text"], .tem-mb input[type="url"], .tem-mb input[type="datetime-local"], .tem-mb select, .tem-mb textarea { width: 100%; max-width: 640px; }
        </style>
        <?php if ( 'api' === $source && 'auto-draft' !== $post->post_status ) : ?>
            <div class="notice notice-info inline" style="margin: 10px 0 16px;"><p><?php esc_html_e( 'This event is imported automatically. Your changes will be overwritten at the next sync unless you switch "Source" to Manual.', 'technocid-events-manager' ); ?></p></div>
        <?php endif; ?>
        <table class="tem-mb" style="width:100%;">
            <tbody>
                <tr>
                    <th><label for="tem_url"><?php esc_html_e( 'Target URL', 'technocid-events-manager' ); ?></label></th>
                    <td><input type="url" id="tem_url" name="tem_url" value="<?php echo esc_attr( $url ); ?>" placeholder="https://www.malvernpanalytical.com/..." required /></td>
                </tr>
                <tr>
                    <th><label for="tem_image"><?php esc_html_e( 'Image URL', 'technocid-events-manager' ); ?></label></th>
                    <td><input type="url" id="tem_image" name="tem_image" value="<?php echo esc_attr( $image ); ?>" placeholder="https://..." /></td>
                </tr>
                <tr>
                    <th><label for="tem_start"><?php esc_html_e( 'Start date & time', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <input type="datetime-local" id="tem_start" name="tem_start" value="<?php echo esc_attr( $start_local ); ?>" required />
                        <p class="description"><?php esc_html_e( 'Entered in Africa/Algiers local time.', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_range"><?php esc_html_e( 'Time range (display)', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <input type="text" id="tem_range" name="tem_range" value="<?php echo esc_attr( $range ); ?>" placeholder="8:00 AM - 3:00 PM Africa/Algiers" />
                        <p class="description"><?php esc_html_e( 'Leave empty to generate automatically from the start time.', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_type"><?php esc_html_e( 'Event type', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <select id="tem_type" name="tem_type">
                            <?php foreach ( $types as $value => $label ) : ?>
                                <option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_badge"><?php esc_html_e( 'Badge label', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <input type="text" id="tem_badge" name="tem_badge" value="<?php echo esc_attr( $badge ); ?>" list="tem-badges" placeholder="Trade Show & Expo" />
                        <datalist id="tem-badges">
                            <option value="Trade Show &amp; Expo"></option>
                            <option value="Class &amp; Workshop"></option>
                            <option value="Webinar - Recorded"></option>
                            <option value="Webinar - Live"></option>
                        </datalist>
                        <p class="description"><?php esc_html_e( 'Leave empty to use the default for the selected type.', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_products"><?php esc_html_e( 'Products', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <textarea id="tem_products" name="tem_products" rows="3"><?php echo esc_textarea( implode( "\n", $products ) ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'One per line (or comma separated).', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_technologies"><?php esc_html_e( 'Technologies', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <textarea id="tem_technologies" name="tem_technologies" rows="3"><?php echo esc_textarea( implode( "\n", $techs ) ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'One per line (or comma separated).', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_industries"><?php esc_html_e( 'Industries', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <textarea id="tem_industries" name="tem_industries" rows="3"><?php echo esc_textarea( implode( "\n", $inds ) ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'One per line (or comma separated).', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_measurements"><?php esc_html_e( 'Measurement types', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <textarea id="tem_measurements" name="tem_measurements" rows="3"><?php echo esc_textarea( implode( "\n", $meas ) ); ?></textarea>
                        <p class="description"><?php esc_html_e( 'One per line (or comma separated).', 'technocid-events-manager' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_source"><?php esc_html_e( 'Source', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <select id="tem_source" name="tem_source">
                            <option value="manual" <?php selected( $source, 'manual' ); ?>><?php esc_html_e( 'Manual (never overwritten by sync)', 'technocid-events-manager' ); ?></option>
                            <option value="api" <?php selected( $source, 'api' ); ?>><?php esc_html_e( 'API (managed by automated sync)', 'technocid-events-manager' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Visibility', 'technocid-events-manager' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="tem_hidden" value="1" <?php checked( $hidden ); ?> /> <?php esc_html_e( 'Hide this event on the website frontend', 'technocid-events-manager' ); ?></label>
                    </td>
                </tr>
            </tbody>
        </table>
        <?php
    }

    /**
     * Save meta box data when an event post is saved in WP Admin.
     *
     * @param int     $post_id Post ID.
     * @param WP_Post $post    Post object.
     */
    public static function save_meta_box( $post_id, $post ) {
        // Verify nonce.
        if ( ! isset( $_POST['tem_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tem_meta_nonce'] ) ), 'tem_save_meta' ) ) {
            return;
        }
        // Skip autosaves and revisions.
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Sanitize incoming fields.
        $url   = self::resolve_url( isset( $_POST['tem_url'] ) ? wp_unslash( $_POST['tem_url'] ) : '' );
        $image = isset( $_POST['tem_image'] ) ? esc_url_raw( trim( wp_unslash( $_POST['tem_image'] ) ) ) : '';

        $type = isset( $_POST['tem_type'] ) ? sanitize_key( wp_unslash( $_POST['tem_type'] ) ) : 'other';
        if ( '' === $type ) {
            $type = 'other';
        }

        $badge     = isset( $_POST['tem_badge'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_badge'] ) ) : '';
        $range     = isset( $_POST['tem_range'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_range'] ) ) : '';
        $start_raw = isset( $_POST['tem_start'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_start'] ) ) : '';
        $products  = self::clean_list( isset( $_POST['tem_products'] ) ? wp_unslash( $_POST['tem_products'] ) : '' );
        $techs     = self::clean_list( isset( $_POST['tem_technologies'] ) ? wp_unslash( $_POST['tem_technologies'] ) : '' );
        $inds      = self::clean_list( isset( $_POST['tem_industries'] ) ? wp_unslash( $_POST['tem_industries'] ) : '' );
        $meas      = self::clean_list( isset( $_POST['tem_measurements'] ) ? wp_unslash( $_POST['tem_measurements'] ) : '' );

        $source = isset( $_POST['tem_source'] ) ? sanitize_key( wp_unslash( $_POST['tem_source'] ) ) : 'manual';
        if ( ! in_array( $source, array( 'api', 'manual' ), true ) ) {
            $source = 'manual';
        }
        $hidden = ! empty( $_POST['tem_hidden'] ) ? 'yes' : 'no';

        // Parse start date from local time input.
        $start = null;
        if ( '' !== $start_raw ) {
            $tz    = self::tz();
            $start = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i|', $start_raw, $tz );
            if ( ! $start ) {
                $start = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s|', $start_raw, $tz );
            }
            if ( ! $start ) {
                try {
                    $start = new DateTimeImmutable( $start_raw, $tz );
                } catch ( Throwable $e ) {
                    $start = null;
                }
            }
        }

        $display = self::build_display( $start );
        if ( '' === $range ) {
            $range = $display['range'];
        }
        if ( '' === $badge ) {
            $badge = self::default_badge( $type );
        }

        // Save all meta values.
        self::set_meta( $post_id, '_event_url', $url );
        self::set_meta( $post_id, '_event_image', $image );
        self::set_meta( $post_id, '_event_start_datetime', $start ? $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ) : '' );
        self::set_meta( $post_id, '_event_formatted_date', $display['date'] );
        self::set_meta( $post_id, '_event_time_range', $range );
        self::set_meta( $post_id, '_event_type', $type );
        self::set_meta( $post_id, '_event_tag_name', $badge );
        self::set_meta( $post_id, '_event_products', $products );
        self::set_meta( $post_id, '_event_technologies', $techs );
        self::set_meta( $post_id, '_event_industries', $inds );
        self::set_meta( $post_id, '_event_measurements', $meas );
        self::set_meta( $post_id, '_event_button_text', self::default_button_text( $type ) );
        self::set_meta( $post_id, '_event_end_timestamp', self::calc_end_timestamp( $type, $start ) );
        update_post_meta( $post_id, '_sync_source', $source );
        update_post_meta( $post_id, '_is_hidden', $hidden );
    }

    /* ====================================================================
     * ADMIN LIST TABLE: COLUMNS & AJAX TOGGLE
     * ================================================================== */

    /**
     * Define custom column headers in the Supplier Events admin list table.
     *
     * @param array $columns Existing columns.
     * @return array Modified columns.
     */
    public static function list_columns( $columns ) {
        $new = array();
        if ( isset( $columns['cb'] ) ) {
            $new['cb'] = $columns['cb'];
        }
        $new['title']          = __( 'Event Title', 'technocid-events-manager' );
        $new['tem_type']       = __( 'Event Type', 'technocid-events-manager' );
        $new['tem_badge']      = __( 'Badge', 'technocid-events-manager' );
        $new['tem_date']       = __( 'Date & Time', 'technocid-events-manager' );
        $new['tem_source']     = __( 'Source', 'technocid-events-manager' );
        $new['tem_visibility'] = __( 'Visibility Status', 'technocid-events-manager' );
        return $new;
    }

    /**
     * Render cell contents for custom list table columns.
     *
     * @param string $column  Column key.
     * @param int    $post_id Post ID.
     */
    public static function list_column_content( $column, $post_id ) {
        switch ( $column ) {
            case 'tem_type':
                $type  = (string) get_post_meta( $post_id, '_event_type', true );
                $types = self::event_types();
                echo esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type );
                break;

            case 'tem_badge':
                echo esc_html( (string) get_post_meta( $post_id, '_event_tag_name', true ) );
                break;

            case 'tem_date':
                $date  = (string) get_post_meta( $post_id, '_event_formatted_date', true );
                $range = (string) get_post_meta( $post_id, '_event_time_range', true );
                $start = self::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
                $end   = (int) get_post_meta( $post_id, '_event_end_timestamp', true );

                if ( '' !== $date ) {
                    echo '<strong>' . esc_html( $date ) . '</strong>';
                    if ( $start ) {
                        echo ' <span class="description">' . esc_html( $start->setTimezone( self::tz() )->format( 'Y' ) ) . '</span>';
                    }
                }
                if ( '' !== $range ) {
                    echo '<br /><span class="description">' . esc_html( $range ) . '</span>';
                }
                if ( $end > 0 && $end <= time() ) {
                    echo '<br /><span style="color:#d63638;font-weight:600;">' . esc_html__( 'Expired', 'technocid-events-manager' ) . '</span>';
                }
                break;

            case 'tem_source':
                echo ( 'api' === get_post_meta( $post_id, '_sync_source', true ) ) ? esc_html__( 'API', 'technocid-events-manager' ) : esc_html__( 'Manual', 'technocid-events-manager' );
                break;

            case 'tem_visibility':
                $is_hidden = ( 'yes' === get_post_meta( $post_id, '_is_hidden', true ) );
                printf(
                    '<button type="button" class="button tem-toggle %1$s" data-post-id="%2$d">%3$s</button>',
                    esc_attr( $is_hidden ? 'tem-is-hidden' : 'tem-is-visible' ),
                    (int) $post_id,
                    $is_hidden ? esc_html__( 'Hidden', 'technocid-events-manager' ) : esc_html__( 'Visible', 'technocid-events-manager' )
                );
                break;
        }
    }

    /**
     * Inject list table JavaScript and styles for the real-time AJAX visibility button.
     */
    public static function list_assets() {
        $screen = get_current_screen();
        if ( ! $screen || 'edit-' . self::POST_TYPE !== $screen->id ) {
            return;
        }
        $config = array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'tem_toggle_hidden' ),
            'visible' => __( 'Visible', 'technocid-events-manager' ),
            'hidden'  => __( 'Hidden', 'technocid-events-manager' ),
            'error'   => __( 'Could not update the visibility. Please try again.', 'technocid-events-manager' ),
        );
        ?>
        <style>
            .column-tem_visibility { width: 130px; }
            .tem-toggle { min-width: 80px; text-align: center; font-weight: 600; cursor: pointer; transition: all 0.2s ease; }
            .tem-toggle.tem-is-visible { background: #00a850; border-color: #00a850; color: #fff; }
            .tem-toggle.tem-is-visible:hover, .tem-toggle.tem-is-visible:focus { background: #008f43; border-color: #008f43; color: #fff; }
            .tem-toggle.tem-is-hidden { background: #f0f0f1; border-color: #8c8f94; color: #50575e; }
            .tem-toggle.tem-is-hidden:hover, .tem-toggle.tem-is-hidden:focus { background: #e2e4e7; border-color: #646970; color: #2c3338; }
        </style>
        <script>
        (function () {
            var cfg = <?php echo wp_json_encode( $config ); ?>;
            document.addEventListener('click', function (ev) {
                var btn = ev.target.closest ? ev.target.closest('.tem-toggle') : null;
                if (!btn) { return; }
                ev.preventDefault();
                if (btn.disabled) { return; }
                btn.disabled = true;

                var body = new URLSearchParams();
                body.append('action', 'tem_toggle_hidden');
                body.append('nonce', cfg.nonce);
                body.append('post_id', btn.getAttribute('data-post-id'));

                fetch(cfg.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    body: body.toString()
                })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.success) {
                        var isHidden = res.data.hidden === 'yes';
                        btn.classList.toggle('tem-is-hidden', isHidden);
                        btn.classList.toggle('tem-is-visible', !isHidden);
                        btn.textContent = isHidden ? cfg.hidden : cfg.visible;
                    } else {
                        window.alert(cfg.error);
                    }
                })
                .catch(function () { window.alert(cfg.error); })
                .then(function () { btn.disabled = false; });
            });
        })();
        </script>
        <?php
    }

    /**
     * AJAX handler to toggle the '_is_hidden' meta flag between 'yes' and 'no'.
     */
    public static function ajax_toggle_hidden() {
        check_ajax_referer( 'tem_toggle_hidden', 'nonce' );

        $post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
        if ( ! $post_id || self::POST_TYPE !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
        }

        $current = (string) get_post_meta( $post_id, '_is_hidden', true );
        $new     = ( 'yes' === $current ) ? 'no' : 'yes';
        update_post_meta( $post_id, '_is_hidden', $new );

        wp_send_json_success( array( 'hidden' => $new ) );
    }

    /* ====================================================================
     * FRONTEND SHORTCODE & CARD RENDERING
     * ================================================================== */

    /**
     * Inline CSS rules for the frontend events grid and responsive cards.
     *
     * @return string
     */
    private static function frontend_css() {
        return '<style id="tem-styles">
.tem-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:24px;margin:0 0 24px;padding:0;align-items:stretch}
.tem-grid *,.tem-grid *::before,.tem-grid *::after{box-sizing:border-box}
.tem-grid .tem-card{display:flex;flex-direction:column;background:#fff;border:1px solid #dbe3e7;border-radius:6px;overflow:hidden;box-shadow:0 2px 8px rgba(0,47,60,.08);transition:box-shadow .2s ease,transform .2s ease;margin:0}
.tem-grid .tem-card:hover{box-shadow:0 6px 18px rgba(0,47,60,.16);transform:translateY(-2px)}
.tem-grid .tem-badge{background:#f1f5f7;color:#002f3c;font-size:12px;font-weight:600;letter-spacing:.05em;text-transform:uppercase;line-height:1.3;padding:9px 16px;border-bottom:1px solid #dbe3e7}
.tem-grid .tem-image{display:flex;align-items:center;justify-content:center;height:190px;background:#fff;padding:12px;text-decoration:none;border:0}
.tem-grid .tem-image img{display:block;max-width:100%;max-height:100%;width:auto;height:auto;object-fit:contain;margin:0;border:0;box-shadow:none}
.tem-grid .tem-when{background:#002f3c;color:#fff;padding:14px 16px}
.tem-grid .tem-when-date{display:block;font-size:26px;font-weight:700;line-height:1.1;color:#fff}
.tem-grid .tem-when-time{display:block;font-size:13px;line-height:1.4;margin-top:5px;color:#d5e4ea}
.tem-grid .tem-body{flex:1 1 auto;padding:16px}
.tem-grid .tem-title{margin:0 0 14px;padding:0;font-size:18px;line-height:1.3;font-weight:700;color:#002f3c}
.tem-grid .tem-meta{margin:0 0 10px;font-size:13px;line-height:1.5;color:#33474f}
.tem-grid .tem-meta-label{display:block;font-weight:700;color:#002f3c;margin-bottom:3px}
.tem-grid .tem-tag{display:inline-block;background:#eaf1f4;border-radius:3px;padding:2px 8px;margin:0 4px 4px 0;font-size:12px;line-height:1.5;color:#33474f}
.tem-grid .tem-btn{display:block;width:100%;padding:14px 16px;text-align:center;color:#fff!important;font-size:15px;font-weight:700;line-height:1.2;text-decoration:none!important;border:0;transition:background .2s ease}
.tem-grid .tem-btn--book{background:#00a850}
.tem-grid .tem-btn--book:hover,.tem-grid .tem-btn--book:focus{background:#008f43}
.tem-grid .tem-btn--watch{background:#004b5f}
.tem-grid .tem-btn--watch:hover,.tem-grid .tem-btn--watch:focus{background:#002f3c}
.tem-empty{padding:16px;color:#33474f}
@media (max-width:1024px){.tem-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:640px){.tem-grid{grid-template-columns:minmax(0,1fr)}}
</style>';
    }

    /**
     * Shortcode handler [technocid_events limit="3" columns="3" type=""].
     *
     * @param array $atts Shortcode attributes.
     * @return string Rendered HTML.
     */
    public static function shortcode( $atts ) {
        $atts = shortcode_atts(
            array(
                'limit'   => 3,
                'columns' => 3,
                'type'    => '',
            ),
            $atts,
            'technocid_events'
        );

        $limit   = intval( $atts['limit'] );
        $columns = min( 4, max( 1, absint( $atts['columns'] ) ) );
        $type    = sanitize_key( $atts['type'] );
        $now     = time();

        // Build meta query filters.
        $meta_query = array(
            'relation' => 'AND',
            // Filter 1: Must not be hidden.
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_is_hidden',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_is_hidden',
                    'value'   => 'yes',
                    'compare' => '!=',
                ),
            ),
            // Filter 2: Must not be expired (end_timestamp > now OR 0 for recorded webinars).
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_event_end_timestamp',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_event_end_timestamp',
                    'value'   => 0,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ),
                array(
                    'key'     => '_event_end_timestamp',
                    'value'   => $now,
                    'compare' => '>',
                    'type'    => 'NUMERIC',
                ),
            ),
        );

        // Optional filter by event type.
        if ( '' !== $type ) {
            $meta_query[] = array(
                'key'     => '_event_type',
                'value'   => $type,
                'compare' => '=',
            );
        }

        // Query published event post IDs.
        $ids = get_posts(
            array(
                'post_type'        => self::POST_TYPE,
                'post_status'      => 'publish',
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'orderby'          => 'ID',
                'no_found_rows'    => true,
                'suppress_filters' => true,
                'meta_query'       => $meta_query,
            )
        );

        // Ensure CSS is output once per request.
        static $css_printed = false;
        $output             = '';
        if ( ! $css_printed ) {
            $output     .= self::frontend_css();
            $css_printed = true;
        }

        if ( empty( $ids ) ) {
            return $output . '<p class="tem-empty">' . esc_html__( 'No upcoming events at the moment.', 'technocid-events-manager' ) . '</p>';
        }

        // Prepare sorting: Live & upcoming events first (soonest first), followed by recorded webinars (most recent first).
        $items = array();
        foreach ( $ids as $id ) {
            $start   = self::parse_dt( (string) get_post_meta( $id, '_event_start_datetime', true ) );
            $items[] = array(
                'id'       => (int) $id,
                'ts'       => $start ? $start->getTimestamp() : 0,
                'recorded' => ( 'recorded-webinar' === get_post_meta( $id, '_event_type', true ) ),
            );
        }

        usort(
            $items,
            static function ( $a, $b ) {
                if ( $a['recorded'] !== $b['recorded'] ) {
                    return $a['recorded'] ? 1 : -1;
                }
                return $a['recorded'] ? ( $b['ts'] <=> $a['ts'] ) : ( $a['ts'] <=> $b['ts'] );
            }
        );

        // Apply count limit if limit > 0.
        if ( $limit > 0 ) {
            $items = array_slice( $items, 0, $limit );
        }

        $grid_style = ( 3 !== $columns ) ? ' style="grid-template-columns:repeat(' . (int) $columns . ',minmax(0,1fr));"' : '';
        $output    .= '<div class="tem-grid"' . $grid_style . '>';
        foreach ( $items as $item ) {
            $output .= self::render_card( $item['id'] );
        }
        $output .= '</div>';

        return $output;
    }

    /**
     * Render single event card HTML.
     *
     * @param int $post_id Event post ID.
     * @return string Card HTML.
     */
    private static function render_card( $post_id ) {
        $title    = get_the_title( $post_id );
        $url      = (string) get_post_meta( $post_id, '_event_url', true );
        $image    = (string) get_post_meta( $post_id, '_event_image', true );
        $date     = (string) get_post_meta( $post_id, '_event_formatted_date', true );
        $range    = (string) get_post_meta( $post_id, '_event_time_range', true );
        $type     = (string) get_post_meta( $post_id, '_event_type', true );
        $badge    = (string) get_post_meta( $post_id, '_event_tag_name', true );
        $button   = (string) get_post_meta( $post_id, '_event_button_text', true );
        $products = self::get_list( $post_id, '_event_products' );
        $techs    = self::get_list( $post_id, '_event_technologies' );
        $inds     = self::get_list( $post_id, '_event_industries' );
        $meas     = self::get_list( $post_id, '_event_measurements' );

        if ( '' === $button ) {
            $button = self::default_button_text( $type );
        }
        $btn_class = ( 'recorded-webinar' === $type ) ? 'tem-btn--watch' : 'tem-btn--book';

        $html = '<article class="tem-card">';

        // 1. Badge label header (e.g. "Trade Show & Expo").
        if ( '' !== $badge ) {
            $html .= '<div class="tem-badge">' . esc_html( $badge ) . '</div>';
        }

        // 2. Event featured image banner (only rendered if image URL is available).
        if ( '' !== $image ) {
            $html .= '<a class="tem-image" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $title ) . '">';
            $html .= '<img src="' . esc_url( $image ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" decoding="async" />';
            $html .= '</a>';
        }

        // 3. Date & time block (dark banner).
        if ( '' !== $date || '' !== $range ) {
            $html .= '<div class="tem-when">';
            if ( '' !== $date ) {
                $html .= '<span class="tem-when-date">' . esc_html( $date ) . '</span>';
            }
            if ( '' !== $range ) {
                $html .= '<span class="tem-when-time">' . esc_html( $range ) . '</span>';
            }
            $html .= '</div>';
        }

        // 4. Card body content & metadata tags.
        $html .= '<div class="tem-body">';
        $html .= '<h3 class="tem-title">' . esc_html( $title ) . '</h3>';

        if ( ! empty( $products ) ) {
            $html .= '<div class="tem-meta"><span class="tem-meta-label">' . esc_html__( 'Products:', 'technocid-events-manager' ) . '</span>';
            foreach ( $products as $tag ) {
                $html .= '<span class="tem-tag">' . esc_html( $tag ) . '</span>';
            }
            $html .= '</div>';
        }

        if ( ! empty( $techs ) ) {
            $html .= '<div class="tem-meta"><span class="tem-meta-label">' . esc_html__( 'Technologies:', 'technocid-events-manager' ) . '</span>';
            foreach ( $techs as $tag ) {
                $html .= '<span class="tem-tag">' . esc_html( $tag ) . '</span>';
            }
            $html .= '</div>';
        }

        if ( ! empty( $inds ) ) {
            $html .= '<div class="tem-meta"><span class="tem-meta-label">' . esc_html__( 'Industries:', 'technocid-events-manager' ) . '</span>';
            foreach ( $inds as $tag ) {
                $html .= '<span class="tem-tag">' . esc_html( $tag ) . '</span>';
            }
            $html .= '</div>';
        }

        if ( ! empty( $meas ) ) {
            $html .= '<div class="tem-meta"><span class="tem-meta-label">' . esc_html__( 'Measurement types:', 'technocid-events-manager' ) . '</span>';
            foreach ( $meas as $tag ) {
                $html .= '<span class="tem-tag">' . esc_html( $tag ) . '</span>';
            }
            $html .= '</div>';
        }

        $html .= '</div>';

        // 5. Call-to-action button ("Book your place" or "Watch now").
        $html .= '<a class="tem-btn ' . esc_attr( $btn_class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $button ) . '</a>';
        $html .= '</article>';

        return $html;
    }
}

/* ====================================================================
 * PLUGIN BOOTSTRAP HOOKS
 * ================================================================== */

// Register activation and deactivation hooks.
register_activation_hook( __FILE__, array( 'Technocid_Events_Manager', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Technocid_Events_Manager', 'deactivate' ) );

// Initialize the plugin.
Technocid_Events_Manager::init();