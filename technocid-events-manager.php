<?php
/**
 * Plugin Name:       Technocid Events Manager
 * Description:       Syncs Malvern Panalytical event banners (Overview card style), with manual admin controls, fail-safe sync engine, and the [technocid_events] shortcode. Developed by Rezig Abderrahmane.
 * Version:           2.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            REZGA
 * Author URI:        https://webtechnocidscriping-tool.vercel.app/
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

/* ====================================================================
 * PLUGIN CONSTANTS
 * ================================================================== */
if ( ! defined( 'TEM_PLUGIN_FILE' ) ) {
    define( 'TEM_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'TEM_PLUGIN_DIR' ) ) {
    define( 'TEM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'TEM_PLUGIN_URL' ) ) {
    define( 'TEM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'TEM_VERSION' ) ) {
    define( 'TEM_VERSION', '2.0' );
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
     * Default fallback image URL for events without a custom image banner.
     * Uses Malvern Panalytical's official default event banner logo.
     */
    const DEFAULT_FALLBACK_IMAGE = 'https://assets-ext.bizzabo.com/bizzaboprod/image/upload/q_auto,f_auto,c_scale,c_crop,g_custom/v1791192609/ucgwyqgectdusl57wocl';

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
    const CRON_HOOK         = 'tem_cron_sync';

    /**
     * Action hook name for on-demand visitor-driven background sync (every 10 minutes when active).
     */
    const VISITOR_CRON_HOOK = 'tem_visitor_sync_hook';

    /**
     * Recurrence interval name registered for WP-Cron (every 12 hours).
     */
    const CRON_INTERVAL     = 'tem_every_twelve_hours';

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
     * User-Agent header sent during API requests identifying this plugin honestly.
     */
    const USER_AGENT       = 'TechnocidEventsManager/2.0';

    /**
     * Load modular component classes.
     */
    public static function load_dependencies() {
        require_once TEM_PLUGIN_DIR . 'includes/class-tem-helpers.php';
        require_once TEM_PLUGIN_DIR . 'includes/class-tem-sync.php';
        require_once TEM_PLUGIN_DIR . 'includes/class-tem-admin.php';
        require_once TEM_PLUGIN_DIR . 'includes/class-tem-frontend.php';
    }

    /**
     * Register all WordPress lifecycle hooks, cron filters, shortcodes, and admin actions.
     */
    public static function init() {
        // Load modular component dependencies.
        self::load_dependencies();

        // Load plugin localization files for multi-language support.
        add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

        // Register custom 2-hour cron recurrence interval.
        add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_schedule' ) );

        // Register Custom Post Type and verify background cron schedule.
        add_action( 'init', array( __CLASS__, 'register_post_type' ) );
        add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );

        // Hook the background sync engine to the cron event (runs sequential dual sync).
        add_action( self::CRON_HOOK, array( 'TEM_Sync', 'run_cron_sync' ) );
        add_action( self::VISITOR_CRON_HOOK, array( 'TEM_Sync', 'run_cron_sync' ) );

        // Periodic check to trash expired events marked for auto-deletion.
        add_action( 'init', array( 'TEM_Helpers', 'maybe_trash_expired_events' ) );

        // Configure resilient cURL parameters and timeout for external API requests.
        add_action( 'http_api_curl', array( 'TEM_Helpers', 'customize_curl' ), 10, 3 );
        add_filter( 'http_request_timeout', array( 'TEM_Helpers', 'filter_request_timeout' ), 10, 2 );

        // Initialize frontend shortcode handler.
        TEM_Frontend::init();

        // Initialize administrative panel customizations.
        if ( is_admin() ) {
            TEM_Admin::init();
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
        $schedules['tem_every_two_hours'] = array(
            'interval' => 2 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 2 hours', 'technocid-events-manager' ),
        );
        $schedules[ self::CRON_INTERVAL ] = array(
            'interval' => 12 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 12 hours', 'technocid-events-manager' ),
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

    /* ====================================================================
     * BACKWARD-COMPATIBILITY DELEGATION METHODS
     * ================================================================== */

    /**
     * Delegate sync trigger to TEM_Sync.
     *
     * @param string $lang Target language.
     * @return array
     */
    public static function run_sync( $lang = '' ) {
        return TEM_Sync::run_sync( $lang );
    }

    /**
     * Delegate active language check to TEM_Helpers.
     *
     * @return string
     */
    public static function get_current_language() {
        return TEM_Helpers::get_current_language();
    }

    /**
     * Delegate API URL resolution to TEM_Helpers.
     *
     * @param string $lang Language code.
     * @return string
     */
    public static function get_api_url( $lang = '' ) {
        return TEM_Helpers::get_api_url( $lang );
    }

    /**
     * Delegate expiry timestamp calculation to TEM_Helpers.
     *
     * @param int $post_id Post ID.
     * @return int
     */
    public static function get_event_expiry_timestamp( $post_id ) {
        return TEM_Helpers::get_event_expiry_timestamp( $post_id );
    }

    /**
     * Delegate expired events check to TEM_Helpers.
     *
     * @return int
     */
    public static function maybe_trash_expired_events() {
        return TEM_Helpers::maybe_trash_expired_events();
    }

    /**
     * Delegate expired events trashing to TEM_Helpers.
     *
     * @return int
     */
    public static function trash_expired_events() {
        return TEM_Helpers::trash_expired_events();
    }

    /**
     * Delegate shortcode handler to TEM_Frontend.
     *
     * @param array $atts Shortcode attributes.
     * @return string
     */
    public static function shortcode( $atts ) {
        return TEM_Frontend::shortcode( $atts );
    }
}

register_activation_hook( __FILE__, array( 'Technocid_Events_Manager', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Technocid_Events_Manager', 'deactivate' ) );
Technocid_Events_Manager::init();