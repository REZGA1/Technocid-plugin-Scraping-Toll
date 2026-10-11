<?php
/**
 * Plugin Name:       Technocid Events Manager
 * Plugin URI:        https://technocid-dz.com
 * Description:       Syncs Malvern Panalytical event banners (Overview card style), with manual admin controls, fail-safe sync engine, and the [technocid_events] shortcode.
 * Version:           1.3.0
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
     * Malvern Panalytical API endpoint URLs by language.
     * Endpoint 53 corresponds to French (/fr).
     * Endpoint 50 corresponds to English (/en).
     */
    const API_URL_FR       = 'https://www-api.malvernpanalytical.com/api/Events/homepageeventsoverview/53';
    const API_URL_EN       = 'https://www-api.malvernpanalytical.com/api/Events/homepageeventsoverview/50';

    /**
     * WordPress option name storing the user's selected sync language.
     */
    const OPTION_LANGUAGE  = 'tem_sync_language';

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
     * Transient key throttling expired events trashing checks.
     */
    const TRASH_LOCK_KEY   = 'tem_last_trash_check';

    /**
     * Browser User-Agent header sent during API requests to avoid bot blocks.
     */
    const USER_AGENT       = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';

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

        // Periodic check to trash expired events marked for auto-deletion.
        add_action( 'init', array( __CLASS__, 'maybe_trash_expired_events' ) );

        // Handle manual "Sync Now" button trigger in WordPress Admin.
        add_action( 'admin_post_tem_sync_now', array( __CLASS__, 'handle_sync_now' ) );

        // Register the frontend shortcode [technocid_events].
        add_shortcode( 'technocid_events', array( __CLASS__, 'shortcode' ) );

        // Administrative panel customizations.
        if ( is_admin() ) {
            // Enqueue WordPress Media Uploader and admin scripts on event edit screens.
            add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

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
     * Get the active synchronization language ('en' or 'fr').
     * Checks the saved user option first; if not set, auto-detects from WordPress site language / locale.
     *
     * @return string 'en' or 'fr'.
     */
    public static function get_current_language() {
        $saved = get_option( self::OPTION_LANGUAGE );
        if ( in_array( $saved, array( 'en', 'fr' ), true ) ) {
            return $saved;
        }

        // Default language fallback. To make English the default in the future, change 'fr' to 'en'.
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
        return ( 'en' === $lang ) ? self::API_URL_EN : self::API_URL_FR;
    }

    /**
     * Return the default badge label based on the event type slug and language.
     *
     * @param string $type Event type slug.
     * @param string $lang Language code ('en' or 'fr').
     * @return string
     */
    private static function default_badge( $type, $lang = 'fr' ) {
        if ( 'en' === $lang ) {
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
    private static function default_button_text( $type, $lang = 'fr' ) {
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
    private static function resolve_url( $url ) {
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
            $url = rtrim( self::BASE_URL, '/' ) . '/' . ltrim( $url, '/' );
        }
        return esc_url_raw( $url, array( 'http', 'https' ) );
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
        self::set_meta( $post_id, '_event_language', ! empty( $e['language'] ) ? $e['language'] : 'en' );
    }

    /**
     * Normalize raw API payload item into a standardized event structure.
     *
     * @param array  $item Raw event item from JSON.
     * @param string $lang Language code ('en' or 'fr').
     * @return array|null Normalized event array, or null if invalid.
     */
    private static function normalize_item( $item, $lang = 'fr' ) {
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
            $tag_name = self::default_badge( $type, $lang );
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
            'button'         => self::default_button_text( $type, $lang ),
            'end_ts'         => self::calc_end_timestamp( $type, $start ),
            'language'       => $lang,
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
     * @param string $lang Target language ('en' or 'fr'). Empty string defaults to current language.
     * @return array Result status and sync metrics.
     */
    public static function run_sync( $lang = '' ) {
        if ( empty( $lang ) ) {
            $lang = self::get_current_language();
        }

        // Prevent concurrent execution if another sync is currently running.
        if ( get_transient( self::LOCK_KEY ) ) {
            return array(
                'status'   => 'locked',
                'language' => $lang,
                'message'  => __( 'A sync is already running. Please try again in a few moments.', 'technocid-events-manager' ),
                'time'     => time(),
            );
        }

        // Set lock transient for 5 minutes.
        set_transient( self::LOCK_KEY, 1, 5 * MINUTE_IN_SECONDS );

        try {
            $result = self::do_sync( $lang );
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
     * @param string $lang    Language code.
     * @return array
     */
    private static function aborted( $message, $lang = 'fr' ) {
        return array(
            'status'   => 'aborted',
            'language' => $lang,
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
     * @param string $lang Target language code ('en' or 'fr').
     * @return array Summary metrics of the sync.
     */
    private static function do_sync( $lang = 'fr' ) {
        $api_url     = self::get_api_url( $lang );
        $accept_lang = ( 'fr' === $lang ) ? 'fr-FR,fr;q=0.9,en;q=0.8' : 'en-US,en;q=0.9';

        // Step 1: Make HTTP GET request to Malvern Panalytical API for selected language.
        $response = wp_remote_get(
            $api_url,
            array(
                'timeout'     => 25,
                'redirection' => 5,
                'user-agent'  => self::USER_AGENT,
                'headers'     => array(
                    'Accept'          => 'application/json, text/plain, */*',
                    'Accept-Language' => $accept_lang,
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
                ),
                $lang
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
                ),
                $lang
            );
        }

        // Step 2: Strip UTF-8 BOM if present and decode JSON.
        $body = (string) wp_remote_retrieve_body( $response );
        if ( strlen( $body ) > 5 * 1024 * 1024 ) {
            return self::aborted( __( 'Sync aborted: API response payload exceeds maximum allowable size (5MB).', 'technocid-events-manager' ), $lang );
        }
        $body = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $body ) );
        $data = json_decode( $body, true, 512, JSON_BIGINT_AS_STRING );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) || empty( $data ) ) {
            return self::aborted( __( 'Sync aborted, the API response is not a valid non-empty JSON array. Existing events were not changed.', 'technocid-events-manager' ), $lang );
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

        // Step 3: Normalize each event item from the API response for the selected language.
        $events = array();
        foreach ( $data as $item ) {
            $event = self::normalize_item( $item, $lang );
            if ( $event ) {
                $events[ $event['url'] ] = $event;
            }
        }

        if ( empty( $events ) ) {
            return self::aborted( __( 'Sync aborted, no valid events were found in the API response. Existing events were not changed.', 'technocid-events-manager' ), $lang );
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

        // Step 6: Automatically move expired events marked for auto-deletion to Trash.
        $trashed = self::trash_expired_events();

        $lang_label = ( 'fr' === $lang ) ? __( 'French (FR)', 'technocid-events-manager' ) : __( 'English (EN)', 'technocid-events-manager' );

        return array(
            'status'   => 'success',
            'language' => $lang,
            'message'  => sprintf(
                /* translators: 1: lang, 2: created, 3: updated, 4: restored, 5: drafted, 6: trashed, 7: skipped */
                __( 'Sync completed for %1$s. Created: %2$d, updated: %3$d, restored: %4$d, set to draft: %5$d, auto-deleted to trash: %6$d, skipped: %7$d.', 'technocid-events-manager' ),
                $lang_label,
                $created,
                $updated,
                $restored,
                $drafted,
                $trashed,
                $skipped
            ),
            'time'     => time(),
            'created'  => $created,
            'updated'  => $updated,
            'restored' => $restored,
            'drafted'  => $drafted,
            'trashed'  => $trashed,
            'skipped'  => $skipped,
        );
    }

    /**
     * Process manual "Sync Now" trigger from Admin UI.
     */
    public static function handle_sync_now() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'technocid-events-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tem_sync_now' );

        $lang = '';
        if ( isset( $_REQUEST['tem_language'] ) ) {
            $req_lang = sanitize_key( wp_unslash( $_REQUEST['tem_language'] ) );
            if ( in_array( $req_lang, array( 'en', 'fr' ), true ) ) {
                $lang = $req_lang;
                update_option( self::OPTION_LANGUAGE, $lang );
            }
        }
        if ( empty( $lang ) ) {
            $lang = self::get_current_language();
        }

        // Save date position setting if submitted.
        if ( isset( $_POST['tem_date_position'] ) ) {
            $date_pos = sanitize_key( wp_unslash( $_POST['tem_date_position'] ) );
            if ( in_array( $date_pos, array( 'default', 'top' ), true ) ) {
                update_option( 'tem_date_position', $date_pos );
            }
        }

        // Save default columns setting if submitted.
        if ( isset( $_POST['tem_default_columns'] ) ) {
            $cols = absint( wp_unslash( $_POST['tem_default_columns'] ) );
            if ( in_array( $cols, array( 2, 3, 4 ), true ) ) {
                update_option( 'tem_default_columns', $cols );
            }
        }

        // Save container width setting if submitted.
        if ( isset( $_POST['tem_container_width'] ) ) {
            $cwidth = sanitize_key( wp_unslash( $_POST['tem_container_width'] ) );
            if ( in_array( $cwidth, array( 'wide', 'standard' ), true ) ) {
                update_option( 'tem_container_width', $cwidth );
            }
        }

        // Determine safe internal redirect URL.
        $fallback = admin_url( 'edit.php?post_type=' . self::POST_TYPE . '&page=tem-sync' );
        $redirect = wp_get_referer();
        if ( ! $redirect || false === strpos( $redirect, admin_url() ) ) {
            $redirect = $fallback;
        }

        // If user clicked "Save Preference Only", do not trigger sync.
        if ( ! empty( $_POST['tem_save_only'] ) ) {
            wp_safe_redirect( add_query_arg( array( 'tem_settings_saved' => '1', 'tem_lang' => $lang ), $redirect ) );
            exit;
        }

        self::run_sync( $lang );

        wp_safe_redirect( add_query_arg( array( 'tem_synced' => '1', 'tem_lang' => $lang ), $redirect ) );
        exit;
    }

    /**
     * Display dismissible admin notice when returning from a manual sync or settings save.
     */
    public static function admin_notices() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( ! empty( $_GET['tem_settings_saved'] ) || ! empty( $_GET['tem_lang_saved'] ) ) {
            $lang_label = ( ! empty( $_GET['tem_lang'] ) && 'fr' === $_GET['tem_lang'] ) ? 'Français (FR)' : 'English (EN)';
            $lim        = (string) get_option( self::OPTION_LIMIT, 'all' );
            $lim_text   = ( 'all' === $lim || '0' === $lim ) ? esc_html__( 'All (no limit)', 'technocid-events-manager' ) : (string) (int) $lim;
            $cols_val   = (int) get_option( 'tem_default_columns', 4 );
            $cwidth_val = (string) get_option( 'tem_container_width', 'wide' );
            printf(
                '<div class="notice notice-success is-dismissible"><p><strong>%1$s</strong> %2$s</p></div>',
                esc_html__( 'Technocid Events:', 'technocid-events-manager' ),
                sprintf(
                    esc_html__( 'Settings saved successfully. Active Language: %1$s, Columns: %2$d, Container: %3$s.', 'technocid-events-manager' ),
                    esc_html( $lang_label ),
                    $cols_val,
                    esc_html( $cwidth_val )
                )
            );
        }

        if ( empty( $_GET['tem_synced'] ) ) {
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
        $last         = get_option( self::OPTION_LAST_SYNC );
        $next         = wp_next_scheduled( self::CRON_HOOK );
        $current_lang = self::get_current_language();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Sync Supplier Events', 'technocid-events-manager' ); ?></h1>
            <p><?php esc_html_e( 'Events are imported automatically every 2 hours from the Malvern Panalytical API. You can choose whether to fetch English (EN) or French (FR) events.', 'technocid-events-manager' ); ?></p>

            <table class="widefat striped" style="max-width:760px; margin-top:16px;">
                <tbody>
                    <tr>
                        <th scope="row" style="width:220px;"><?php esc_html_e( 'Active Language', 'technocid-events-manager' ); ?></th>
                        <td>
                            <strong style="display:inline-flex; align-items:center; gap:6px;">
                                <span style="background:<?php echo ( 'fr' === $current_lang ) ? '#004b5f' : '#00a850'; ?>; color:#fff; padding:2px 8px; border-radius:3px; font-size:12px;">
                                    <?php echo strtoupper( esc_html( $current_lang ) ); ?>
                                </span>
                                <?php echo ( 'fr' === $current_lang ) ? 'Français (FR)' : 'English (EN)'; ?>
                            </strong>
                            <span class="description" style="margin-left:8px;">(<?php echo esc_html( self::get_api_url( $current_lang ) ); ?>)</span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Last sync', 'technocid-events-manager' ); ?></th>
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

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:24px; max-width:760px; background:#fff; padding:20px 24px; border:1px solid #c3c4c7; border-radius:6px; box-shadow:0 1px 3px rgba(0,0,0,.04);">
                <input type="hidden" name="action" value="tem_sync_now" />
                <?php wp_nonce_field( 'tem_sync_now' ); ?>

                <h2 style="margin-top:0; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Select Sync Language (EN / FR)', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:16px;">
                    <?php esc_html_e( 'Select the language to fetch from Malvern Panalytical. The selected language will be saved and used for future automated 2-hour cron syncs.', 'technocid-events-manager' ); ?>
                </p>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:20px;">
                    <label style="border:2px solid <?php echo ( 'en' === $current_lang ) ? '#00a850' : '#dcdcde'; ?>; border-radius:6px; padding:14px; cursor:pointer; background:<?php echo ( 'en' === $current_lang ) ? '#f4faf6' : '#fff'; ?>; display:flex; flex-direction:column; gap:6px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <input type="radio" name="tem_language" value="en" <?php checked( $current_lang, 'en' ); ?> />
                            <strong style="font-size:15px; color:#002f3c;">English (EN)</strong>
                        </div>
                        <span class="description" style="margin-left:24px;"><?php esc_html_e( 'Fetches English overview catalog (Endpoint 50).', 'technocid-events-manager' ); ?></span>
                    </label>

                    <label style="border:2px solid <?php echo ( 'fr' === $current_lang ) ? '#004b5f' : '#dcdcde'; ?>; border-radius:6px; padding:14px; cursor:pointer; background:<?php echo ( 'fr' === $current_lang ) ? '#f0f7f9' : '#fff'; ?>; display:flex; flex-direction:column; gap:6px;">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <input type="radio" name="tem_language" value="fr" <?php checked( $current_lang, 'fr' ); ?> />
                            <strong style="font-size:15px; color:#002f3c;">Français (FR)</strong>
                        </div>
                        <span class="description" style="margin-left:24px;"><?php esc_html_e( 'Fetches French overview catalog (Endpoint 53).', 'technocid-events-manager' ); ?></span>
                    </label>
                </div>

                <div class="description" style="margin-bottom:20px; padding:12px 16px; background:#f4faf6; border-left:3px solid #00a850; border-radius:4px; line-height:1.7;">
                    <strong><?php esc_html_e( 'Display Settings (عرض المنشورات):', 'technocid-events-manager' ); ?></strong>
                    <br />
                    <?php esc_html_e( 'الوضع الافتراضي يعرض جميع المنشورات المنشورة (All). لإخفاء أي منشور لا تريده، يكفي الضغط على زر "Visible / Hidden" في جدول المنشورات لإخفائه بنقرة واحدة.', 'technocid-events-manager' ); ?>
                </div>

                <h2 style="margin-top:24px; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Card Layout & Date Position (موضع التاريخ في البطاقة)', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'اختر مكان ظهور تاريخ ووقت الحدث في البطاقة:', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_date_pos = get_option( 'tem_date_position', 'default' ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_date_position" value="default" <?php checked( 'default' === $current_date_pos ); ?> />
                        <strong><?php esc_html_e( 'Supplier Style: Under Image (نفس تصميم المورد الأصلي: تحت الصورة)', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_date_position" value="top" <?php checked( 'top' === $current_date_pos ); ?> />
                        <strong><?php esc_html_e( 'Above Image (ظهور التاريخ والوقت فوق الصورة)', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <h2 style="margin-top:24px; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Columns per Row (عدد الأعمدة في الصف)', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'اختر عدد البطاقات المعروضة في الصف الواحد على الشاشات الكبيرة (افتراضياً 4 لعرض جميع البطاقات في صف واحد):', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_cols = (int) get_option( 'tem_default_columns', 4 ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_default_columns" value="4" <?php checked( 4 === $current_cols ); ?> />
                        <strong><?php esc_html_e( '4 Columns (4 بطاقات في الصف - الأنسب للشاشات العريضة)', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_default_columns" value="3" <?php checked( 3 === $current_cols ); ?> />
                        <strong><?php esc_html_e( '3 Columns (3 بطاقات في الصف)', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <h2 style="margin-top:24px; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Container Width (عرض الحاوية في الصفحة)', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'اختر نمط عرض الحاوية (وضع Wide يمنع تضييق القالب للبطاقات ويتيح لها التمدد حتى 1400px):', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_cwidth = get_option( 'tem_container_width', 'wide' ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_container_width" value="wide" <?php checked( 'wide' === $current_cwidth ); ?> />
                        <strong><?php esc_html_e( 'Wide Breakout (عريض يملأ مساحة الشاشة حتى 1400px - موصى به)', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_container_width" value="standard" <?php checked( 'standard' === $current_cwidth ); ?> />
                        <strong><?php esc_html_e( 'Standard Content (العرض العادي داخل محتوى القالب)', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; padding-top:12px; border-top:1px solid #f0f0f1;">
                    <button type="submit" class="button button-primary button-large" style="background:#00a850; border-color:#00a850;">
                        <?php esc_html_e( 'Sync Now with Selected Language', 'technocid-events-manager' ); ?>
                    </button>
                    <button type="submit" name="tem_save_only" value="1" class="button button-secondary button-large">
                        <?php esc_html_e( 'Save Preference Only', 'technocid-events-manager' ); ?>
                    </button>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * Add "Sync Now" button to top bar of the Supplier Events list table.
     * Includes one-click quick triggers for English (EN) and French (FR).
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
        $current  = self::get_current_language();
        $url_sync = wp_nonce_url( admin_url( 'admin-post.php?action=tem_sync_now&tem_language=' . $current ), 'tem_sync_now' );
        $url_en   = wp_nonce_url( admin_url( 'admin-post.php?action=tem_sync_now&tem_language=en' ), 'tem_sync_now' );
        $url_fr   = wp_nonce_url( admin_url( 'admin-post.php?action=tem_sync_now&tem_language=fr' ), 'tem_sync_now' );

        echo '<div class="alignleft actions tem-sync-actions" style="display:inline-flex; gap:6px; align-items:center; margin-right:8px;">';
        echo '<a class="button button-primary" href="' . esc_url( $url_sync ) . '">' . sprintf( esc_html__( 'Sync Now (%s)', 'technocid-events-manager' ), strtoupper( $current ) ) . '</a>';
        echo '<a class="button" href="' . esc_url( $url_en ) . '" title="' . esc_attr__( 'Fetch English catalog (EN)', 'technocid-events-manager' ) . '">' . ( 'en' === $current ? '✓ ' : '' ) . 'Sync EN</a>';
        echo '<a class="button" href="' . esc_url( $url_fr ) . '" title="' . esc_attr__( 'Fetch French catalog (FR)', 'technocid-events-manager' ) . '">' . ( 'fr' === $current ? '✓ ' : '' ) . 'Sync FR</a>';
        echo '</div>';
    }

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
        $id          = $post->ID;
        $url         = (string) get_post_meta( $id, '_event_url', true );
        $image       = (string) get_post_meta( $id, '_event_image', true );
        $type        = (string) get_post_meta( $id, '_event_type', true );
        $badge       = (string) get_post_meta( $id, '_event_tag_name', true );
        $range       = (string) get_post_meta( $id, '_event_time_range', true );
        $source      = (string) get_post_meta( $id, '_sync_source', true );
        $hidden      = ( 'yes' === get_post_meta( $id, '_is_hidden', true ) );
        $auto_delete  = ( 'yes' === get_post_meta( $id, '_tem_auto_delete', true ) );
        $keep_expired = ( 'yes' === get_post_meta( $id, '_tem_keep_expired_visible', true ) );
        $expiry_ts    = (int) get_post_meta( $id, '_tem_expiry_timestamp', true );
        $products     = self::get_list( $id, '_event_products' );
        $techs        = self::get_list( $id, '_event_technologies' );
        $inds         = self::get_list( $id, '_event_industries' );
        $meas         = self::get_list( $id, '_event_measurements' );

        $expiry_local = '';
        if ( $expiry_ts > 0 ) {
            try {
                $exp_dt       = ( new DateTimeImmutable( '@' . $expiry_ts ) )->setTimezone( self::tz() );
                $expiry_local = $exp_dt->format( 'Y-m-d\TH:i' );
            } catch ( Throwable $e ) {
                $expiry_local = '';
            }
        }

        $event_lang = (string) get_post_meta( $id, '_event_language', true );
        if ( '' === $event_lang ) {
            $event_lang = self::get_current_language();
        }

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
                    <th><label for="tem_image"><?php esc_html_e( 'Event Image', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <div style="display:flex; gap:8px; align-items:center; max-width:640px; flex-wrap:wrap;">
                            <input type="text" id="tem_image" name="tem_image" value="<?php echo esc_attr( $image ); ?>" placeholder="https://... or click Upload / Select" style="flex:1; min-width:260px;" />
                            <button type="button" class="button button-secondary" id="tem_upload_btn">
                                <span class="dashicons dashicons-upload" style="vertical-align:text-top; font-size:16px; width:16px; height:16px; margin-right:4px;"></span>
                                <?php esc_html_e( 'Upload / Select Image', 'technocid-events-manager' ); ?>
                            </button>
                            <button type="button" class="button button-link-delete" id="tem_remove_img_btn" style="<?php echo empty( $image ) ? 'display:none;' : ''; ?>">
                                <?php esc_html_e( 'Remove', 'technocid-events-manager' ); ?>
                            </button>
                        </div>
                        <div id="tem_preview_box" style="<?php echo empty( $image ) ? 'display:none;' : ''; ?> margin-top:10px;">
                            <img id="tem_preview_img" src="<?php echo esc_url( $image ); ?>" alt="Preview" style="max-width:260px; max-height:140px; border-radius:6px; border:1px solid #c3c4c7; display:block; object-fit:cover; background:#f0f0f1;" />
                        </div>
                        <p class="description"><?php esc_html_e( 'Enter an image URL directly, or click "Upload / Select Image" to upload or pick one from your WordPress Media Library.', 'technocid-events-manager' ); ?></p>
                    </td>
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
                    <th><label for="tem_language"><?php esc_html_e( 'Language', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <select id="tem_language" name="tem_language">
                            <option value="en" <?php selected( $event_lang, 'en' ); ?>><?php esc_html_e( 'English (EN)', 'technocid-events-manager' ); ?></option>
                            <option value="fr" <?php selected( $event_lang, 'fr' ); ?>><?php esc_html_e( 'Français (FR)', 'technocid-events-manager' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Visibility', 'technocid-events-manager' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="tem_hidden" value="1" <?php checked( $hidden ); ?> /> <?php esc_html_e( 'Hide this event on the website frontend', 'technocid-events-manager' ); ?></label>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Auto-Delete on Expiry', 'technocid-events-manager' ); ?></th>
                    <td>
                        <label style="font-weight:600; display:inline-flex; align-items:center; gap:6px; cursor:pointer;">
                            <input type="checkbox" id="tem_auto_delete" name="tem_auto_delete" value="1" <?php checked( $auto_delete ); ?> />
                            <?php esc_html_e( 'Delete when time runs out (Move to Trash automatically)', 'technocid-events-manager' ); ?>
                        </label>
                        <p class="description" style="margin-top:4px;">
                            <?php esc_html_e( 'When enabled, this event will be automatically moved to Trash once its date/time passes.', 'technocid-events-manager' ); ?>
                        </p>
                        <div id="tem_expiry_custom_wrap" style="<?php echo $auto_delete ? '' : 'display:none;'; ?> margin-top:8px; padding:10px 14px; background:#f0f6fc; border-left:3px solid #2271b1; border-radius:3px; max-width:610px;">
                            <label for="tem_expiry" style="display:block; font-weight:600; margin-bottom:4px; font-size:12px;">
                                <?php esc_html_e( 'Custom Expiration Date & Time (Optional):', 'technocid-events-manager' ); ?>
                            </label>
                            <input type="datetime-local" id="tem_expiry" name="tem_expiry" value="<?php echo esc_attr( $expiry_local ); ?>" style="max-width:320px;" />
                            <p class="description" style="margin-top:4px; font-size:12px;">
                                <?php esc_html_e( 'Leave empty to automatically calculate expiration from the event date/duration.', 'technocid-events-manager' ); ?>
                            </p>
                        </div>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Frontend Display When Expired', 'technocid-events-manager' ); ?></th>
                    <td>
                        <label style="font-weight:600; display:inline-flex; align-items:center; gap:6px; cursor:pointer;">
                            <input type="checkbox" id="tem_keep_expired_visible" name="tem_keep_expired_visible" value="yes" <?php checked( $keep_expired ); ?> />
                            <?php esc_html_e( 'Keep visible on frontend after event date passes', 'technocid-events-manager' ); ?>
                        </label>
                        <p class="description" style="margin-top:4px;">
                            <?php esc_html_e( 'غير مفعل افتراضياً. عند تحديد هذا الخيار، سيبقى المنشور اليدوي ظاهراً في واجهة الموقع بعد انتهاء وقته.', 'technocid-events-manager' ); ?>
                        </p>
                    </td>
                </tr>
            </tbody>
        </table>
        <script>
        jQuery(document).ready(function($) {
            var fileFrame;
            var $imgInput    = $('#tem_image');
            var $previewBox  = $('#tem_preview_box');
            var $previewImg  = $('#tem_preview_img');
            var $removeBtn   = $('#tem_remove_img_btn');

            $('#tem_upload_btn').on('click', function(e) {
                e.preventDefault();
                if (fileFrame) {
                    fileFrame.open();
                    return;
                }
                fileFrame = wp.media({
                    title: '<?php echo esc_js( __( 'Select or Upload Event Image', 'technocid-events-manager' ) ); ?>',
                    button: { text: '<?php echo esc_js( __( 'Use this image', 'technocid-events-manager' ) ); ?>' },
                    multiple: false,
                    library: { type: 'image' }
                });

                fileFrame.on('select', function() {
                    var attachment = fileFrame.state().get('selection').first().toJSON();
                    var url = attachment.url;
                    $imgInput.val(url);
                    $previewImg.attr('src', url);
                    $previewBox.show();
                    $removeBtn.show();
                });

                fileFrame.open();
            });

            $removeBtn.on('click', function(e) {
                e.preventDefault();
                $imgInput.val('');
                $previewImg.attr('src', '');
                $previewBox.hide();
                $(this).hide();
            });

            $imgInput.on('input change', function() {
                var url = $(this).val().trim();
                if (url) {
                    $previewImg.attr('src', url);
                    $previewBox.show();
                    $removeBtn.show();
                } else {
                    $previewBox.hide();
                    $removeBtn.hide();
                }
            });

            $('#tem_auto_delete').on('change', function() {
                if ($(this).is(':checked')) {
                    $('#tem_expiry_custom_wrap').slideDown(150);
                } else {
                    $('#tem_expiry_custom_wrap').slideUp(150);
                }
            });
        });
        </script>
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
        // Verify post type belongs to supplier_event and current user has edit capability.
        if ( self::POST_TYPE !== get_post_type( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Sanitize incoming fields.
        $url   = self::resolve_url( isset( $_POST['tem_url'] ) ? wp_unslash( $_POST['tem_url'] ) : '' );
        $image = isset( $_POST['tem_image'] ) ? esc_url_raw( trim( wp_unslash( $_POST['tem_image'] ) ), array( 'http', 'https' ) ) : '';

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

        $event_lang = 'en';
        if ( isset( $_POST['tem_language'] ) ) {
            $posted_lang = sanitize_key( wp_unslash( $_POST['tem_language'] ) );
            if ( in_array( $posted_lang, array( 'en', 'fr' ), true ) ) {
                $event_lang = $posted_lang;
            }
        }

        $hidden               = ! empty( $_POST['tem_hidden'] ) ? 'yes' : 'no';
        $auto_delete          = ! empty( $_POST['tem_auto_delete'] ) ? 'yes' : 'no';
        $keep_expired_visible = ! empty( $_POST['tem_keep_expired_visible'] ) ? 'yes' : 'no';
        $expiry_raw           = isset( $_POST['tem_expiry'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_expiry'] ) ) : '';

        // Parse optional custom expiry date.
        $expiry_ts = 0;
        if ( '' !== $expiry_raw ) {
            $tz     = self::tz();
            $exp_dt = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i|', $expiry_raw, $tz );
            if ( ! $exp_dt ) {
                $exp_dt = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s|', $expiry_raw, $tz );
            }
            if ( ! $exp_dt ) {
                try {
                    $exp_dt = new DateTimeImmutable( $expiry_raw, $tz );
                } catch ( Throwable $e ) {
                    $exp_dt = null;
                }
            }
            if ( $exp_dt ) {
                $expiry_ts = $exp_dt->getTimestamp();
            }
        }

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
            $badge = self::default_badge( $type, $event_lang );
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
        self::set_meta( $post_id, '_event_button_text', self::default_button_text( $type, $event_lang ) );
        self::set_meta( $post_id, '_event_end_timestamp', self::calc_end_timestamp( $type, $start ) );
        self::set_meta( $post_id, '_event_language', $event_lang );
        update_post_meta( $post_id, '_sync_source', $source );
        update_post_meta( $post_id, '_is_hidden', $hidden );
        update_post_meta( $post_id, '_tem_auto_delete', $auto_delete );
        update_post_meta( $post_id, '_tem_keep_expired_visible', $keep_expired_visible );
        update_post_meta( $post_id, '_tem_expiry_timestamp', $expiry_ts );

        // If auto-delete is enabled and event is already expired at saving time, trash it if user has delete permission.
        if ( 'yes' === $auto_delete && current_user_can( 'delete_post', $post_id ) ) {
            $expiry = self::get_event_expiry_timestamp( $post_id );
            if ( $expiry > 0 && $expiry <= time() ) {
                wp_trash_post( $post_id );
            }
        }
    }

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
        $new['tem_lang']       = __( 'Lang', 'technocid-events-manager' );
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
            case 'tem_lang':
                $el = (string) get_post_meta( $post_id, '_event_language', true );
                if ( 'fr' === $el ) {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#004b5f;color:#fff;font-size:11px;font-weight:700;">FR</span>';
                } else {
                    echo '<span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#00a850;color:#fff;font-size:11px;font-weight:700;">EN</span>';
                }
                break;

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
                $end   = self::get_event_expiry_timestamp( $post_id );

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
                    $src = (string) get_post_meta( $post_id, '_sync_source', true );
                    if ( 'manual' === $src || empty( $src ) ) {
                        $keep = get_post_meta( $post_id, '_tem_keep_expired_visible', true );
                        if ( 'yes' === $keep ) {
                            echo ' <span style="color:#004b56;background:#e3f5f8;padding:1px 6px;border-radius:3px;font-size:11px;font-weight:600;display:inline-block;margin-top:2px;">👁 ' . esc_html__( 'Visible on frontend', 'technocid-events-manager' ) . '</span>';
                        } else {
                            echo ' <span style="color:#646970;background:#f0f0f1;padding:1px 6px;border-radius:3px;font-size:11px;font-weight:600;display:inline-block;margin-top:2px;">🚫 ' . esc_html__( 'Hidden on frontend', 'technocid-events-manager' ) . '</span>';
                        }
                    }
                }
                if ( 'yes' === get_post_meta( $post_id, '_tem_auto_delete', true ) ) {
                    echo '<br /><span style="color:#b25e00;background:#fff8e5;padding:1px 6px;border-radius:3px;font-size:11px;font-weight:600;display:inline-block;margin-top:2px;">⏱ ' . esc_html__( 'Auto-delete on expiry', 'technocid-events-manager' ) . '</span>';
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
     * Enqueue WordPress Media Uploader and admin scripts for the Supplier Event edit screen.
     *
     * @param string $hook_suffix Current admin page hook.
     */
    public static function admin_assets( $hook_suffix ) {
        $screen = get_current_screen();
        if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
            return;
        }

        if ( in_array( $screen->base, array( 'post', 'post-new' ), true ) || in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
            wp_enqueue_media();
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
            var cfg = <?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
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

        // 2. Check calculated end timestamp.
        $end_ts = (int) get_post_meta( $post_id, '_event_end_timestamp', true );
        if ( $end_ts > 0 ) {
            return $end_ts;
        }

        // 3. Fallback to start datetime timestamp.
        $start = self::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
        if ( $start ) {
            return $start->getTimestamp();
        }

        return 0;
    }

    /**
     * Throttled check for trashed expired events (at most once every 30 seconds).
     *
     * @return int Number of events trashed.
     */
    public static function maybe_trash_expired_events() {
        $last_check = (int) get_transient( self::TRASH_LOCK_KEY );
        if ( $last_check && ( time() - $last_check ) < 30 ) {
            return 0;
        }
        set_transient( self::TRASH_LOCK_KEY, time(), 30 );
        return self::trash_expired_events();
    }

    /**
     * Move expired events that have auto-delete enabled to Trash.
     *
     * @return int Number of events trashed.
     */
    public static function trash_expired_events() {
        $now = time();
        $posts = get_posts(
            array(
                'post_type'        => self::POST_TYPE,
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
            if ( ! $post_id || self::POST_TYPE !== get_post_type( $post_id ) ) {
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
     * Inline CSS rules for the frontend events grid and responsive cards.
     * Matches Malvern Panalytical's official overview cards (Screenshot 2).
     *
     * @return string
     */
    private static function frontend_css() {
        return '<style id="tem-styles">
.tem-container {
    width: 100%;
    max-width: 1360px;
    margin: 0 auto 36px !important;
    padding: 0 16px;
    box-sizing: border-box;
    display: block;
    clear: both;
    position: static;
}
.tem-container.alignwide {
    max-width: 1360px;
    margin-left: auto !important;
    margin-right: auto !important;
}
.tem-container.alignfull {
    max-width: 100%;
    margin-left: auto !important;
    margin-right: auto !important;
}
.tem-container--wide {
    max-width: 1360px;
}
.tem-container--standard {
    max-width: 1040px;
}
.tem-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 310px));
    justify-content: center;
    gap: 24px;
    margin: 0 auto 28px;
    padding: 0;
    align-items: stretch;
    width: 100%;
    box-sizing: border-box;
}
.tem-grid *, .tem-grid *::before, .tem-grid *::after {
    box-sizing: border-box;
}
.tem-grid .tem-card {
    display: flex;
    flex-direction: column;
    background: #004b56;
    border-radius: 6px;
    overflow: hidden;
    box-shadow: 0 4px 16px rgba(0, 47, 60, 0.12);
    transition: transform 0.25s ease, box-shadow 0.25s ease;
    margin: 0 auto;
    border: none;
    width: 100%;
    max-width: 320px;
    box-sizing: border-box;
    text-align: left;
}
.tem-grid .tem-card:hover {
    box-shadow: 0 10px 28px rgba(0, 47, 60, 0.22);
    transform: translateY(-4px);
}
.tem-grid .tem-card-header {
    position: relative;
    width: 100%;
    height: 175px;
    background: #ffffff;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}
.tem-grid .tem-badge-pill {
    position: absolute;
    top: 10px;
    right: 10px;
    z-index: 3;
    background: rgba(220, 245, 250, 0.94);
    color: #004b56;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    padding: 3px 9px;
    border-radius: 4px;
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
    line-height: 1.3;
}
.tem-grid .tem-image-link {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    background: #ffffff;
    text-decoration: none;
    border: 0;
    overflow: hidden;
}
.tem-grid .tem-image-link img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    margin: 0;
    border: 0;
    box-shadow: none;
    transition: transform 0.3s ease;
}
.tem-grid .tem-card:hover .tem-image-link img {
    transform: scale(1.03);
}
.tem-grid .tem-card-body {
    flex: 1 1 auto;
    display: flex;
    flex-direction: column;
    padding: 18px 18px 18px;
    background: #004b56;
    color: #ffffff;
}
.tem-grid .tem-meta-when {
    margin-bottom: 12px;
}
.tem-grid .tem-date-large {
    font-size: 25px;
    font-weight: 800;
    line-height: 1.1;
    color: #ffffff;
    letter-spacing: -0.02em;
    margin-bottom: 5px;
}
.tem-grid .tem-time-sub {
    font-size: 12.5px;
    color: #b2d7e0;
    line-height: 1.4;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}
.tem-grid .tem-lang-tag {
    color: #d8edf2;
    font-weight: 600;
}
.tem-grid .tem-recorded-date {
    font-size: 12.5px;
    font-weight: 600;
    color: #b2d7e0;
    line-height: 1.4;
}
.tem-grid .tem-sep {
    opacity: 0.6;
    margin: 0 3px;
}
.tem-grid .tem-title {
    margin: 0 0 14px;
    padding: 0;
    font-size: 16px;
    line-height: 1.35;
    font-weight: 700;
    color: #ffffff;
}
.tem-grid .tem-title a {
    color: #ffffff !important;
    text-decoration: none !important;
    transition: color 0.2s ease;
}
.tem-grid .tem-title a:hover {
    color: #52e396 !important;
}
.tem-grid .tem-specs {
    margin: 0 0 16px;
    font-size: 12.5px;
    flex: 1 0 auto;
}
.tem-grid .tem-spec-group {
    margin-bottom: 10px;
}
.tem-grid .tem-spec-group:last-child {
    margin-bottom: 0;
}
.tem-grid .tem-spec-label {
    display: block;
    font-size: 11.5px;
    font-weight: 700;
    color: #82b3be;
    margin-bottom: 2px;
    text-transform: capitalize;
}
.tem-grid .tem-spec-list {
    margin: 0;
    padding: 0;
    list-style: none;
}
.tem-grid .tem-spec-list li {
    font-size: 12.5px;
    color: #ffffff;
    line-height: 1.4;
    margin-bottom: 1px;
}
.tem-grid .tem-card-footer {
    margin-top: auto;
    padding-top: 12px;
}
.tem-grid .tem-btn {
    display: block;
    width: 100%;
    padding: 10px 14px;
    text-align: center;
    font-size: 13.5px;
    font-weight: 700;
    line-height: 1.3;
    border-radius: 4px;
    text-decoration: none !important;
    cursor: pointer;
    transition: all 0.2s ease;
}
.tem-grid .tem-btn--book {
    background: #00a850;
    color: #ffffff !important;
    border: none;
}
.tem-grid .tem-btn--book:hover, .tem-grid .tem-btn--book:focus {
    background: #008f43;
    transform: translateY(-1px);
    box-shadow: 0 4px 10px rgba(0, 168, 80, 0.3);
}
.tem-grid .tem-btn--watch {
    background: transparent;
    color: #ffffff !important;
    border: 1.5px solid #82b3be;
}
.tem-grid .tem-btn--watch:hover, .tem-grid .tem-btn--watch:focus {
    background: rgba(255, 255, 255, 0.15);
    border-color: #ffffff;
    transform: translateY(-1px);
}
/* If date is placed on top */
.tem-grid .tem-card--date-top .tem-meta-when {
    padding: 14px 18px 12px;
    background: #004b56;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
    margin-bottom: 0;
}
.tem-empty {
    padding: 24px;
    color: #004b56;
    font-weight: 600;
    background: #f4faf6;
    border-radius: 6px;
    text-align: center;
}
@media (max-width: 600px) {
    .tem-grid {
        grid-template-columns: minmax(0, 320px) !important;
        gap: 16px;
    }
}
</style>';
    }

    /**
     * Shortcode handler [technocid_events limit="all" columns="3" type="" lang="" date_position="default"].
     *
     * @param array $atts Shortcode attributes.
     * @return string Rendered HTML.
     */
    public static function shortcode( $atts ) {
        self::maybe_trash_expired_events();

        $saved_pos       = get_option( 'tem_date_position', 'default' );
        $saved_cols      = (int) get_option( 'tem_default_columns', 4 );
        $saved_container = (string) get_option( 'tem_container_width', 'wide' );

        $atts = shortcode_atts(
            array(
                'limit'         => 'all',
                'columns'       => $saved_cols,
                'container'     => $saved_container,
                'type'          => '',
                'lang'          => '',
                'date_position' => $saved_pos,
            ),
            $atts,
            'technocid_events'
        );

        // Normalize limit: accepts numbers, or "all" to show all events.
        $raw_limit = is_string( $atts['limit'] ) ? strtolower( trim( $atts['limit'] ) ) : (string) $atts['limit'];
        if ( 'all' === $raw_limit || '0' === $raw_limit || '-1' === $raw_limit || '' === $raw_limit ) {
            $limit = 0; // 0 means show all events without limit
        } else {
            $limit = max( 0, intval( $raw_limit ) );
        }

        $columns       = min( 4, max( 1, absint( $atts['columns'] ) ) );
        $container     = in_array( $atts['container'], array( 'wide', 'standard' ), true ) ? $atts['container'] : 'wide';
        $type          = sanitize_key( $atts['type'] );
        $lang          = in_array( $atts['lang'], array( 'en', 'fr' ), true ) ? sanitize_key( $atts['lang'] ) : '';
        $date_position = in_array( $atts['date_position'], array( 'default', 'top' ), true ) ? sanitize_key( $atts['date_position'] ) : 'default';
        $now           = time();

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
        );

        // Optional filter by event type.
        if ( '' !== $type ) {
            $meta_query[] = array(
                'key'     => '_event_type',
                'value'   => $type,
                'compare' => '=',
            );
        }

        // Optional filter by language if specified.
        if ( ! empty( $lang ) ) {
            $meta_query[] = array(
                'key'     => '_event_language',
                'value'   => $lang,
                'compare' => '=',
            );
        }

        // Query published event post IDs.
        $raw_ids = get_posts(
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

        // Filter expired events:
        // - Live/future events (end_ts > now OR 0): always displayed.
        // - Expired API events: hidden from frontend.
        // - Expired Manual events: stay visible UNLESS user explicitly unchecked the option (_tem_keep_expired_visible === 'no').
        $ids = array();
        foreach ( $raw_ids as $id ) {
            $source = (string) get_post_meta( $id, '_sync_source', true );
            if ( empty( $source ) ) {
                $source = 'manual';
            }
            $end_ts      = (int) get_post_meta( $id, '_event_end_timestamp', true );
            $event_type  = (string) get_post_meta( $id, '_event_type', true );
            $is_recorded = ( 'recorded-webinar' === $event_type );
            // Recorded webinars remain available on-demand, they do not expire.
            $is_expired  = ( ! $is_recorded && $end_ts > 0 && $end_ts <= $now );

            if ( $is_expired ) {
                if ( 'manual' === $source ) {
                    $keep = (string) get_post_meta( $id, '_tem_keep_expired_visible', true );
                    if ( 'yes' !== $keep ) {
                        continue;
                    }
                } else {
                    continue;
                }
            }

            $ids[] = (int) $id;
        }

        // Ensure CSS is output once per request.
        static $css_printed = false;
        $output             = '';
        if ( ! $css_printed ) {
            $output     .= self::frontend_css();
            $css_printed = true;
        }

        if ( empty( $ids ) ) {
            $empty_text = ( 'fr' === ( ! empty( $lang ) ? $lang : self::get_current_language() ) )
                ? 'Aucun événement à venir pour le moment.'
                : esc_html__( 'No upcoming events at the moment.', 'technocid-events-manager' );
            return $output . '<p class="tem-empty">' . esc_html( $empty_text ) . '</p>';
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

        $container_class = 'tem-container alignwide ' . ( 'wide' === $container ? 'tem-container--wide' : 'tem-container--standard' );
        $col_max         = min( 4, max( 1, (int) $columns ) );
        $max_grid_width  = ( $col_max * 310 ) + ( ( $col_max - 1 ) * 24 );
        $grid_style      = ' style="max-width:' . (int) $max_grid_width . 'px;"';

        $output         .= '<div class="' . esc_attr( $container_class ) . '">';
        $output         .= '<div class="tem-grid"' . $grid_style . '>';
        foreach ( $items as $item ) {
            $output .= self::render_card( $item['id'], $date_position );
        }
        $output .= '</div>';
        $output .= '</div>';

        return $output;
    }

    /**
     * Render single event card HTML matching Malvern Panalytical's official layout.
     *
     * @param int    $post_id       Event post ID.
     * @param string $date_position 'default' (below image) or 'top' (above image).
     * @return string Card HTML.
     */
    private static function render_card( $post_id, $date_position = 'default' ) {
        $title      = get_the_title( $post_id );
        $url        = (string) get_post_meta( $post_id, '_event_url', true );
        $image      = (string) get_post_meta( $post_id, '_event_image', true );
        $date       = (string) get_post_meta( $post_id, '_event_formatted_date', true );
        $range      = (string) get_post_meta( $post_id, '_event_time_range', true );
        $type       = (string) get_post_meta( $post_id, '_event_type', true );
        $badge      = (string) get_post_meta( $post_id, '_event_tag_name', true );
        $button     = (string) get_post_meta( $post_id, '_event_button_text', true );
        $event_lang = (string) get_post_meta( $post_id, '_event_language', true );
        $start      = self::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
        $products   = self::get_list( $post_id, '_event_products' );
        $techs      = self::get_list( $post_id, '_event_technologies' );
        $inds       = self::get_list( $post_id, '_event_industries' );
        $meas       = self::get_list( $post_id, '_event_measurements' );

        if ( empty( $event_lang ) ) {
            $event_lang = self::get_current_language();
        }
        $is_fr = ( 'fr' === $event_lang );

        if ( '' === $button ) {
            $button = self::default_button_text( $type, $event_lang );
        }
        $is_recorded = ( 'recorded-webinar' === $type );
        $btn_class   = $is_recorded ? 'tem-btn--watch' : 'tem-btn--book';

        $lbl_products = $is_fr ? 'Produits:' : esc_html__( 'Products:', 'technocid-events-manager' );
        $lbl_techs    = $is_fr ? 'Technologies:' : esc_html__( 'Technologies:', 'technocid-events-manager' );
        $lbl_inds     = $is_fr ? 'Industries:' : esc_html__( 'Industries:', 'technocid-events-manager' );
        $lbl_meas     = $is_fr ? 'Types de mesure:' : esc_html__( 'Measurement types:', 'technocid-events-manager' );

        $event_lang_label = '';
        if ( 'fr' === $event_lang ) {
            $event_lang_label = $is_fr ? 'French' : 'Français';
        } elseif ( 'en' === $event_lang ) {
            $event_lang_label = 'English';
        }

        // Build Date & Time HTML snippet
        $when_html = '';
        if ( $is_recorded ) {
            $rec_date = $date;
            if ( $start ) {
                $rec_date = wp_date( 'j F Y', $start->getTimestamp(), self::tz() );
            }
            $when_html .= '<div class="tem-meta-when">';
            $when_html .= '<div class="tem-recorded-date">' . esc_html( $rec_date );
            if ( '' !== $event_lang_label ) {
                $when_html .= ' <span class="tem-sep">|</span> ' . esc_html( $event_lang_label );
            }
            $when_html .= '</div></div>';
        } else {
            if ( '' !== $date || '' !== $range ) {
                $when_html .= '<div class="tem-meta-when">';
                if ( '' !== $date ) {
                    $when_html .= '<div class="tem-date-large">' . esc_html( $date ) . '</div>';
                }
                if ( '' !== $range || '' !== $event_lang_label ) {
                    $when_html .= '<div class="tem-time-sub">';
                    if ( '' !== $range ) {
                        $when_html .= '<span>' . esc_html( $range ) . '</span>';
                    }
                    if ( '' !== $event_lang_label ) {
                        $when_html .= '<span class="tem-lang-tag">' . esc_html( $event_lang_label ) . '</span>';
                    }
                    $when_html .= '</div>';
                }
                $when_html .= '</div>';
            }
        }

        $is_date_top  = ( 'top' === $date_position );
        $card_classes = 'tem-card' . ( $is_date_top ? ' tem-card--date-top' : '' );

        $html = '<article class="' . esc_attr( $card_classes ) . '">';

        // If date is requested to be displayed above image
        if ( $is_date_top && '' !== $when_html ) {
            $html .= $when_html;
        }

        $html .= '<div class="tem-card-header">';
        if ( '' !== $badge ) {
            $html .= '<span class="tem-badge-pill">' . esc_html( $badge ) . '</span>';
        }
        if ( '' !== $image ) {
            $html .= '<a class="tem-image-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $title ) . '">';
            $html .= '<img src="' . esc_url( $image ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" decoding="async" />';
            $html .= '</a>';
        } else {
            $html .= '<div class="tem-image-link" style="background:linear-gradient(135deg,#003945 0%,#005d6e 100%);"></div>';
        }
        $html .= '</div>';

        $html .= '<div class="tem-card-body">';

        if ( ! $is_date_top && '' !== $when_html ) {
            $html .= $when_html;
        }

        $html .= '<h3 class="tem-title">';
        $html .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a>';
        $html .= '</h3>';

        $html .= '<div class="tem-specs">';

        if ( ! empty( $products ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_products ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $products as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $techs ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_techs ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $techs as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $inds ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_inds ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $inds as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $meas ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_meas ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $meas as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        $html .= '</div>';

        $html .= '<div class="tem-card-footer">';
        $html .= '<a class="tem-btn ' . esc_attr( $btn_class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $button ) . '</a>';
        $html .= '</div>';

        $html .= '</div>';
        $html .= '</article>';

        return $html;
    }
}

register_activation_hook( __FILE__, array( 'Technocid_Events_Manager', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Technocid_Events_Manager', 'deactivate' ) );
Technocid_Events_Manager::init();