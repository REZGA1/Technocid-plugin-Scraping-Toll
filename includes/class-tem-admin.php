<?php
/**
 * Admin Panel & Meta Boxes for Technocid Events Manager.
 *
 * Handles admin menu pages, the "Sync Events" settings dashboard,
 * event edit meta boxes, admin list table columns, and AJAX toggles.
 *
 * @package Technocid_Events_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class TEM_Admin
 */
class TEM_Admin {

    /**
     * Register all admin hooks and actions.
     */
    public static function init() {
        // Enqueue WordPress Media Uploader and admin scripts on event edit screens.
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

        // Add custom meta box on the Event edit screen.
        add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
        add_action( 'save_post_' . Technocid_Events_Manager::POST_TYPE, array( __CLASS__, 'save_meta_box' ), 10, 2 );

        // Customize columns in the Admin Event list table.
        add_filter( 'manage_' . Technocid_Events_Manager::POST_TYPE . '_posts_columns', array( __CLASS__, 'list_columns' ) );
        add_action( 'manage_' . Technocid_Events_Manager::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'list_column_content' ), 10, 2 );

        // AJAX endpoint for real-time visibility toggle (Visible/Hidden).
        add_action( 'wp_ajax_tem_toggle_hidden', array( __CLASS__, 'ajax_toggle_hidden' ) );

        // Inject admin JavaScript and CSS on the Supplier Events list page.
        add_action( 'admin_footer-edit.php', array( __CLASS__, 'list_assets' ) );

        // Add "Sync Now" quick button above the Event list table in All Events.
        add_action( 'manage_posts_extra_tablenav', array( __CLASS__, 'list_sync_button' ) );

        // Filter events by language in Admin Event list table.
        add_action( 'pre_get_posts', array( __CLASS__, 'filter_admin_posts_by_language' ) );

        // Register dedicated "Settings" sub-menu.
        add_action( 'admin_menu', array( __CLASS__, 'register_settings_page' ) );

        // Display admin feedback notices.
        add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );

        // Handle manual "Sync Now" button trigger in All Events.
        add_action( 'admin_post_tem_sync_now', array( __CLASS__, 'handle_sync_now' ) );

        // Handle save settings trigger in Settings page.
        add_action( 'admin_post_tem_save_settings', array( __CLASS__, 'handle_save_settings' ) );

        // Handle API connection and structure diagnostic testing.
        add_action( 'admin_post_tem_test_api', array( __CLASS__, 'handle_test_api' ) );
    }

    /**
     * Process manual "Sync Now" trigger from All Events page.
     */
    public static function handle_sync_now() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'technocid-events-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tem_sync_now' );

        // Always run dual sync to keep both language catalogs fresh.
        TEM_Sync::run_sync_both();

        $redirect = admin_url( 'edit.php?post_type=' . Technocid_Events_Manager::POST_TYPE );
        wp_safe_redirect( add_query_arg( array( 'tem_synced' => '1' ), $redirect ) );
        exit;
    }

    /**
     * Process save settings submission from Admin Settings page.
     */
    public static function handle_save_settings() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'technocid-events-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tem_save_settings' );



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

        $redirect = admin_url( 'edit.php?post_type=' . Technocid_Events_Manager::POST_TYPE . '&page=tem-settings' );
        wp_safe_redirect( add_query_arg( array( 'tem_settings_saved' => '1' ), $redirect ) );
        exit;
    }

    /**
     * Process diagnostic API test trigger from Admin UI.
     */
    public static function handle_test_api() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'technocid-events-manager' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tem_test_api' );

        $lang = '';
        if ( isset( $_REQUEST['tem_language'] ) ) {
            $req_lang = sanitize_key( wp_unslash( $_REQUEST['tem_language'] ) );
            if ( in_array( $req_lang, array( 'en', 'fr' ), true ) ) {
                $lang = $req_lang;
            }
        }
        if ( empty( $lang ) ) {
            $lang = TEM_Helpers::get_current_language();
        }

        $diag = TEM_Helpers::test_api_structure( $lang );
        set_transient( 'tem_last_api_test_result', $diag, 60 );

        $fallback = admin_url( 'edit.php?post_type=' . Technocid_Events_Manager::POST_TYPE . '&page=tem-sync' );
        $redirect = wp_get_referer();
        if ( ! $redirect || false === strpos( $redirect, admin_url() ) ) {
            $redirect = $fallback;
        }

        wp_safe_redirect( add_query_arg( array( 'tem_tested' => '1', 'tem_lang' => $lang ), $redirect ) );
        exit;
    }

    /**
     * Display dismissible admin notice when returning from a manual sync or settings save.
     */
    public static function admin_notices() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( ! empty( $_GET['tem_settings_saved'] ) ) {
            $cols_val   = (int) get_option( 'tem_default_columns', 4 );
            $cwidth_val = (string) get_option( 'tem_container_width', 'wide' );
            printf(
                '<div class="notice notice-success is-dismissible"><p><strong>%1$s</strong> %2$s</p></div>',
                esc_html__( 'Technocid Events:', 'technocid-events-manager' ),
                sprintf(
                    esc_html__( 'Settings saved successfully. Columns: %1$d, Container: %2$s.', 'technocid-events-manager' ),
                    $cols_val,
                    esc_html( $cwidth_val )
                )
            );
        }

        // Display API Diagnostic test result notice.
        if ( ! empty( $_GET['tem_tested'] ) ) {
            $diag = get_transient( 'tem_last_api_test_result' );
            if ( is_array( $diag ) ) {
                $status_class = ( 'ok' === $diag['status'] ) ? 'notice-success' : ( ( 'warning' === $diag['status'] ) ? 'notice-warning' : 'notice-error' );
                printf(
                    '<div class="notice %1$s is-dismissible"><p><strong>%2$s</strong> %3$s</p></div>',
                    esc_attr( $status_class ),
                    esc_html__( 'Technocid API Diagnostics:', 'technocid-events-manager' ),
                    esc_html( $diag['message'] )
                );
            }
        }

        if ( empty( $_GET['tem_synced'] ) ) {
            return;
        }
        $last = get_option( Technocid_Events_Manager::OPTION_LAST_SYNC );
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
     * Add "Settings" sub-menu item under "Supplier Events".
     */
    public static function register_settings_page() {
        add_submenu_page(
            'edit.php?post_type=' . Technocid_Events_Manager::POST_TYPE,
            __( 'Settings', 'technocid-events-manager' ),
            __( 'Settings', 'technocid-events-manager' ),
            'manage_options',
            'tem-settings',
            array( __CLASS__, 'render_settings_page' )
        );
    }

    /**
     * Render the "Settings" admin page.
     */
    public static function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $current_lang = TEM_Helpers::get_current_language();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Event Settings', 'technocid-events-manager' ); ?></h1>
            <p><?php esc_html_e( 'Configure event card display options and grid layout.', 'technocid-events-manager' ); ?></p>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:20px; max-width:760px; background:#fff; padding:20px 24px; border:1px solid #c3c4c7; border-radius:6px; box-shadow:0 1px 3px rgba(0,0,0,.04);">
                <input type="hidden" name="action" value="tem_save_settings" />
                <?php wp_nonce_field( 'tem_save_settings' ); ?>

                <h2 style="margin-top:0; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Card Layout & Date Position', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'Choose where the event date and time are displayed on the card:', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_date_pos = get_option( 'tem_date_position', 'default' ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_date_position" value="default" <?php checked( 'default' === $current_date_pos ); ?> />
                        <strong><?php esc_html_e( 'Supplier Style: Under Image', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_date_position" value="top" <?php checked( 'top' === $current_date_pos ); ?> />
                        <strong><?php esc_html_e( 'Above Image', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <h2 style="margin-top:24px; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Columns per Row', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'Choose the number of event cards displayed per row on desktop screens (default is 4 columns):', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_cols = (int) get_option( 'tem_default_columns', 4 ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_default_columns" value="4" <?php checked( 4 === $current_cols ); ?> />
                        <strong><?php esc_html_e( '4 Columns (Best for wide screens)', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_default_columns" value="3" <?php checked( 3 === $current_cols ); ?> />
                        <strong><?php esc_html_e( '3 Columns', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <h2 style="margin-top:24px; padding-bottom:8px; border-bottom:1px solid #f0f0f1; font-size:16px;">
                    <?php esc_html_e( 'Container Width', 'technocid-events-manager' ); ?>
                </h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'Choose the container layout style (Wide Breakout allows the grid to expand up to 1400px):', 'technocid-events-manager' ); ?>
                </p>
                <?php $current_cwidth = get_option( 'tem_container_width', 'wide' ); ?>
                <div style="margin-bottom:22px; display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_container_width" value="wide" <?php checked( 'wide' === $current_cwidth ); ?> />
                        <strong><?php esc_html_e( 'Wide Breakout (Expands up to 1400px - Recommended)', 'technocid-events-manager' ); ?></strong>
                    </label>
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                        <input type="radio" name="tem_container_width" value="standard" <?php checked( 'standard' === $current_cwidth ); ?> />
                        <strong><?php esc_html_e( 'Standard Content (Constrained to theme content width)', 'technocid-events-manager' ); ?></strong>
                    </label>
                </div>

                <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; padding-top:12px; border-top:1px solid #f0f0f1;">
                    <button type="submit" class="button button-primary button-large" style="background:#00a850; border-color:#00a850;">
                        <?php esc_html_e( 'Save Settings', 'technocid-events-manager' ); ?>
                    </button>
                </div>
            </form>

            <div style="margin-top:20px; max-width:760px; padding:12px 16px; background:#fff; border:1px solid #e2e4e7; border-radius:6px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <span style="font-size:12px; color:#646970;">
                    Technocid Events Manager v<?php echo esc_html( TEM_VERSION ); ?> &bull; <?php esc_html_e( 'Developed by Rezig Abderrahmane (REZGA)', 'technocid-events-manager' ); ?>
                </span>
            </div>
        </div>
        <?php
    }

    /**
     * Add "Sync Now" button to top bar of the Supplier Events list table in All Events.
     * Includes one-click quick triggers for English (EN) and French (FR).
     *
     * @param string $which Table navigation location ('top' or 'bottom').
     */
    public static function list_sync_button( $which ) {
        if ( 'top' !== $which || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen || 'edit-' . Technocid_Events_Manager::POST_TYPE !== $screen->id ) {
            return;
        }
        $current = TEM_Helpers::get_current_language(); // 'fr', 'en', or 'both'

        // Single primary sync button:
        $url_sync = wp_nonce_url( admin_url( 'admin-post.php?action=tem_sync_now' ), 'tem_sync_now' );

        // Language & display selector buttons:
        $base_url = admin_url( 'edit.php?post_type=' . Technocid_Events_Manager::POST_TYPE );
        $url_all  = wp_nonce_url( add_query_arg( array( 'tem_lang_filter' => 'all' ), $base_url ), 'tem_filter_lang' );
        $url_fr   = wp_nonce_url( add_query_arg( array( 'tem_lang_filter' => 'fr' ), $base_url ), 'tem_filter_lang' );
        $url_en   = wp_nonce_url( add_query_arg( array( 'tem_lang_filter' => 'en' ), $base_url ), 'tem_filter_lang' );

        echo '<div class="alignleft actions tem-sync-actions" style="display:inline-flex; gap:8px; align-items:center; margin-right:12px; flex-wrap:wrap;">';

        // 1. Single Sync Button (syncs both FR and EN from supplier)
        echo '<a class="button button-primary" href="' . esc_url( $url_sync ) . '" style="background:#004b56;border-color:#004b56;font-weight:600;" title="' . esc_attr__( 'Sync all events from Malvern Panalytical (FR + EN) in the background', 'technocid-events-manager' ) . '">🔄 ' . esc_html__( 'Sync Events', 'technocid-events-manager' ) . '</a>';

        // Vertical divider
        echo '<span style="border-left:1px solid #c3c4c7; height:20px; margin:0 4px; display:inline-block;"></span>';

        // 2. Active Display Selector / Filter buttons
        echo '<span style="font-size:12px; font-weight:600; color:#50575e;">' . esc_html__( 'Display on Site:', 'technocid-events-manager' ) . '</span>';

        $is_all = ( 'both' === $current );
        $is_fr  = ( 'fr' === $current );
        $is_en  = ( 'en' === $current );

        $style_active   = 'background:#004b56;color:#fff;border-color:#004b56;font-weight:700;';
        $style_inactive = 'background:#f6f7f7;color:#2c3338;border-color:#c3c4c7;';

        echo '<a class="button" href="' . esc_url( $url_all ) . '" style="' . ( $is_all ? $style_active : $style_inactive ) . '" title="' . esc_attr__( 'Display both French and English banners on the website', 'technocid-events-manager' ) . '">' . ( $is_all ? '✓ ' : '' ) . esc_html__( 'All Banners (FR & EN)', 'technocid-events-manager' ) . '</a>';
        echo '<a class="button" href="' . esc_url( $url_fr ) . '" style="' . ( $is_fr ? $style_active : $style_inactive ) . '" title="' . esc_attr__( 'Display only French banners on the website (hide English)', 'technocid-events-manager' ) . '">' . ( $is_fr ? '✓ ' : '' ) . esc_html__( 'French (FR)', 'technocid-events-manager' ) . '</a>';
        echo '<a class="button" href="' . esc_url( $url_en ) . '" style="' . ( $is_en ? $style_active : $style_inactive ) . '" title="' . esc_attr__( 'Display only English banners on the website (hide French)', 'technocid-events-manager' ) . '">' . ( $is_en ? '✓ ' : '' ) . esc_html__( 'English (EN)', 'technocid-events-manager' ) . '</a>';

        echo '</div>';
    }

    /**
     * Filter admin post list by selected language (FR, EN, or All), and save active display language for website.
     *
     * @param WP_Query $query The current WP_Query instance.
     */
    public static function filter_admin_posts_by_language( $query ) {
        if ( ! is_admin() || ! $query->is_main_query() ) {
            return;
        }

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'edit-' . Technocid_Events_Manager::POST_TYPE !== $screen->id ) {
            return;
        }

        // 1. If user clicked one of the display buttons, update the saved site display language:
        // Requires manage_options capability and valid nonce verification to prevent CSRF.
        if ( isset( $_GET['tem_lang_filter'] ) && current_user_can( 'manage_options' ) ) {
            if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'tem_filter_lang' ) ) {
                $clicked_lang = sanitize_key( wp_unslash( $_GET['tem_lang_filter'] ) );
                if ( in_array( $clicked_lang, array( 'en', 'fr', 'all', 'both' ), true ) ) {
                    $save_lang = ( 'all' === $clicked_lang ) ? 'both' : $clicked_lang;
                    update_option( Technocid_Events_Manager::OPTION_LANGUAGE, $save_lang );
                }
            }
        }

        // 2. Filter the admin table based on the active selection:
        $active_lang = TEM_Helpers::get_current_language(); // 'fr', 'en', or 'both'
        if ( in_array( $active_lang, array( 'en', 'fr' ), true ) ) {
            $meta_query   = (array) $query->get( 'meta_query' );
            $meta_query[] = array(
                'key'     => '_event_language',
                'value'   => $active_lang,
                'compare' => '=',
            );
            $query->set( 'meta_query', $meta_query );
        }
    }

    /**
     * Register meta box for editing event details.
     */
    public static function register_meta_boxes() {
        add_meta_box(
            'tem_event_details',
            __( 'Event Details', 'technocid-events-manager' ),
            array( __CLASS__, 'render_meta_box' ),
            Technocid_Events_Manager::POST_TYPE,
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
        $custom_type = (string) get_post_meta( $id, '_event_custom_type', true );
        $badge       = (string) get_post_meta( $id, '_event_tag_name', true );
        $range       = (string) get_post_meta( $id, '_event_time_range', true );
        $source      = (string) get_post_meta( $id, '_sync_source', true );
        $hidden      = ( 'yes' === get_post_meta( $id, '_is_hidden', true ) );
        $auto_delete  = ( 'yes' === get_post_meta( $id, '_tem_auto_delete', true ) );
        $keep_expired = ( 'yes' === get_post_meta( $id, '_tem_keep_expired_visible', true ) );
        $expiry_ts    = (int) get_post_meta( $id, '_tem_expiry_timestamp', true );
        $products     = TEM_Helpers::get_list( $id, '_event_products' );
        $techs        = TEM_Helpers::get_list( $id, '_event_technologies' );
        $inds         = TEM_Helpers::get_list( $id, '_event_industries' );
        $meas         = TEM_Helpers::get_list( $id, '_event_measurements' );

        $expiry_local = '';
        if ( $expiry_ts > 0 ) {
            try {
                $exp_dt       = ( new DateTimeImmutable( '@' . $expiry_ts ) )->setTimezone( TEM_Helpers::tz() );
                $expiry_local = $exp_dt->format( 'Y-m-d\TH:i' );
            } catch ( Throwable $e ) {
                $expiry_local = '';
            }
        }

        $event_lang = (string) get_post_meta( $id, '_event_language', true );
        if ( '' === $event_lang ) {
            $event_lang = TEM_Helpers::get_current_language();
        }

        if ( '' === $source ) {
            $source = 'manual';
        }
        if ( '' === $type ) {
            $type = 'in-person-event';
        }

        $start_local = '';
        $start       = TEM_Helpers::parse_dt( (string) get_post_meta( $id, '_event_start_datetime', true ) );
        if ( $start ) {
            $start_local = $start->setTimezone( TEM_Helpers::tz() )->format( 'Y-m-d\TH:i' );
        }

        $end_local = '';
        $end_dt    = TEM_Helpers::parse_dt( (string) get_post_meta( $id, '_event_end_datetime', true ) );
        if ( ! $end_dt ) {
            $has_explicit_end = ( 'yes' === get_post_meta( $id, '_tem_has_explicit_end', true ) );
            $end_saved_ts     = (int) get_post_meta( $id, '_event_end_timestamp', true );
            if ( $has_explicit_end && $end_saved_ts > 0 ) {
                try {
                    $end_dt = ( new DateTimeImmutable( '@' . $end_saved_ts ) )->setTimezone( TEM_Helpers::tz() );
                } catch ( Throwable $e ) {
                    $end_dt = null;
                }
            }
        }
        if ( $end_dt ) {
            $end_local = $end_dt->setTimezone( TEM_Helpers::tz() )->format( 'Y-m-d\TH:i' );
        }

        $types = TEM_Helpers::event_types();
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
                            <img id="tem_preview_img" src="<?php echo esc_url( $image ); ?>" alt="Preview" style="max-width:260px; max-height:140px; border-radius:6px; border:1px solid #c3c4c7; display:block; object-fit:cover; background:#004b56;" />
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
                    <th><label for="tem_end"><?php esc_html_e( 'End date & time (Optional)', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <div style="display:flex; gap:8px; align-items:center; max-width:640px; flex-wrap:wrap;">
                            <input type="datetime-local" id="tem_end" name="tem_end" value="<?php echo esc_attr( $end_local ); ?>" style="flex:1; min-width:260px;" />
                            <button type="button" class="button button-secondary" id="tem_clear_end_btn" style="<?php echo empty( $end_local ) ? 'display:none;' : ''; ?>">
                                <?php esc_html_e( 'Clear', 'technocid-events-manager' ); ?>
                            </button>
                        </div>
                        <p class="description"><?php esc_html_e( 'Optional. Leave empty to automatically calculate the end time based on the event type.', 'technocid-events-manager' ); ?></p>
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
                        <div id="tem_custom_type_wrap" style="<?php echo ( 'other' === $type ) ? 'margin-top:10px;' : 'display:none; margin-top:10px;'; ?>">
                            <input type="text" id="tem_custom_type" name="tem_custom_type" value="<?php echo esc_attr( $custom_type ); ?>" placeholder="<?php esc_attr_e( 'Enter custom event type name (optional)...', 'technocid-events-manager' ); ?>" style="max-width:360px;" />
                            <p class="description"><?php esc_html_e( 'Specify a custom label for this event type if needed.', 'technocid-events-manager' ); ?></p>
                        </div>
                    </td>
                </tr>
                <tr>
                    <th><label for="tem_badge"><?php esc_html_e( 'Badge label', 'technocid-events-manager' ); ?></label></th>
                    <td>
                        <input type="text" id="tem_badge" name="tem_badge" value="<?php echo esc_attr( $badge ); ?>" list="tem-badges" placeholder="Trade Show & Expo" />
                        <datalist id="tem-badges">
                            <option value="Trade Show &amp; Expo"></option>
                            <option value="Class &amp; Workshop"></option>
                            <option value="Meeting &amp; Networking"></option>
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
                            <?php esc_html_e( 'Disabled by default. When enabled, this manual event will remain visible on the frontend even after its scheduled date passes.', 'technocid-events-manager' ); ?>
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

            $('#tem_type').on('change', function() {
                if ($(this).val() === 'other') {
                    $('#tem_custom_type_wrap').slideDown(150);
                    $('#tem_custom_type').focus();
                } else {
                    $('#tem_custom_type_wrap').slideUp(150);
                }
            });

            $('#tem_auto_delete').on('change', function() {
                if ($(this).is(':checked')) {
                    $('#tem_expiry_custom_wrap').slideDown(150);
                } else {
                    $('#tem_expiry_custom_wrap').slideUp(150);
                }
            });

            $('#tem_end').on('input change', function() {
                if ($(this).val()) {
                    $('#tem_clear_end_btn').show();
                } else {
                    $('#tem_clear_end_btn').hide();
                }
            });

            $('#tem_clear_end_btn').on('click', function(e) {
                e.preventDefault();
                $('#tem_end').val('').trigger('change');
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
        if ( Technocid_Events_Manager::POST_TYPE !== get_post_type( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Sanitize incoming fields.
        $url   = TEM_Helpers::resolve_url( isset( $_POST['tem_url'] ) ? wp_unslash( $_POST['tem_url'] ) : '' );
        $image = isset( $_POST['tem_image'] ) ? esc_url_raw( trim( wp_unslash( $_POST['tem_image'] ) ), array( 'http', 'https' ) ) : '';

        $type = isset( $_POST['tem_type'] ) ? sanitize_key( wp_unslash( $_POST['tem_type'] ) ) : 'other';
        if ( '' === $type ) {
            $type = 'other';
        }
        $custom_type = isset( $_POST['tem_custom_type'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_custom_type'] ) ) : '';
        if ( 'other' !== $type ) {
            $custom_type = '';
        }

        $badge     = isset( $_POST['tem_badge'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_badge'] ) ) : '';
        $range     = isset( $_POST['tem_range'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_range'] ) ) : '';
        $start_raw = isset( $_POST['tem_start'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_start'] ) ) : '';
        $products  = TEM_Helpers::clean_list( isset( $_POST['tem_products'] ) ? wp_unslash( $_POST['tem_products'] ) : '' );
        $techs     = TEM_Helpers::clean_list( isset( $_POST['tem_technologies'] ) ? wp_unslash( $_POST['tem_technologies'] ) : '' );
        $inds      = TEM_Helpers::clean_list( isset( $_POST['tem_industries'] ) ? wp_unslash( $_POST['tem_industries'] ) : '' );
        $meas      = TEM_Helpers::clean_list( isset( $_POST['tem_measurements'] ) ? wp_unslash( $_POST['tem_measurements'] ) : '' );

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
            $tz     = TEM_Helpers::tz();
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
            $tz    = TEM_Helpers::tz();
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

        // Parse optional end date from local time input.
        $end_raw = isset( $_POST['tem_end'] ) ? sanitize_text_field( wp_unslash( $_POST['tem_end'] ) ) : '';
        $end     = null;
        if ( '' !== $end_raw ) {
            $tz  = TEM_Helpers::tz();
            $end = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i|', $end_raw, $tz );
            if ( ! $end ) {
                $end = DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s|', $end_raw, $tz );
            }
            if ( ! $end ) {
                try {
                    $end = new DateTimeImmutable( $end_raw, $tz );
                } catch ( Throwable $e ) {
                    $end = null;
                }
            }
        }

        $display = TEM_Helpers::build_display( $start, $end );
        if ( '' === $range ) {
            $range = $display['range'];
        }
        if ( '' === $badge ) {
            if ( 'other' === $type && '' !== $custom_type ) {
                $badge = $custom_type;
            } else {
                $badge = TEM_Helpers::default_badge( $type, $event_lang );
            }
        }

        $end_ts = $end ? $end->getTimestamp() : TEM_Helpers::calc_end_timestamp( $type, $start );

        // Save all meta values.
        TEM_Helpers::set_meta( $post_id, '_event_url', $url );
        TEM_Helpers::set_meta( $post_id, '_event_image', $image );
        TEM_Helpers::set_meta( $post_id, '_event_start_datetime', $start ? $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ) : '' );
        TEM_Helpers::set_meta( $post_id, '_event_end_datetime', $end ? $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'c' ) : '' );
        TEM_Helpers::set_meta( $post_id, '_tem_has_explicit_end', $end ? 'yes' : 'no' );
        TEM_Helpers::set_meta( $post_id, '_event_formatted_date', $display['date'] );
        TEM_Helpers::set_meta( $post_id, '_event_time_range', $range );
        TEM_Helpers::set_meta( $post_id, '_event_type', $type );
        TEM_Helpers::set_meta( $post_id, '_event_custom_type', $custom_type );
        TEM_Helpers::set_meta( $post_id, '_event_tag_name', $badge );
        TEM_Helpers::set_meta( $post_id, '_event_products', $products );
        TEM_Helpers::set_meta( $post_id, '_event_technologies', $techs );
        TEM_Helpers::set_meta( $post_id, '_event_industries', $inds );
        TEM_Helpers::set_meta( $post_id, '_event_measurements', $meas );
        TEM_Helpers::set_meta( $post_id, '_event_button_text', TEM_Helpers::default_button_text( $type, $event_lang ) );
        TEM_Helpers::set_meta( $post_id, '_event_end_timestamp', $end_ts );
        TEM_Helpers::set_meta( $post_id, '_event_language', $event_lang );
        update_post_meta( $post_id, '_sync_source', $source );
        update_post_meta( $post_id, '_is_hidden', $hidden );
        update_post_meta( $post_id, '_tem_auto_delete', $auto_delete );
        update_post_meta( $post_id, '_tem_keep_expired_visible', $keep_expired_visible );
        update_post_meta( $post_id, '_tem_expiry_timestamp', $expiry_ts );

        // If auto-delete is enabled and event is already expired at saving time, trash it if user has delete permission.
        if ( 'yes' === $auto_delete && current_user_can( 'delete_post', $post_id ) ) {
            $expiry = TEM_Helpers::get_event_expiry_timestamp( $post_id );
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
                $type   = (string) get_post_meta( $post_id, '_event_type', true );
                $custom = (string) get_post_meta( $post_id, '_event_custom_type', true );
                if ( 'other' === $type && '' !== $custom ) {
                    echo esc_html( $custom );
                } else {
                    $types = TEM_Helpers::event_types();
                    echo esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type );
                }
                break;

            case 'tem_badge':
                echo esc_html( (string) get_post_meta( $post_id, '_event_tag_name', true ) );
                break;

            case 'tem_date':
                $date  = (string) get_post_meta( $post_id, '_event_formatted_date', true );
                $range = (string) get_post_meta( $post_id, '_event_time_range', true );
                $start = TEM_Helpers::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
                $end   = TEM_Helpers::get_event_expiry_timestamp( $post_id );

                if ( '' !== $date ) {
                    echo '<strong>' . esc_html( $date ) . '</strong>';
                    if ( $start ) {
                        echo ' <span class="description">' . esc_html( $start->setTimezone( TEM_Helpers::tz() )->format( 'Y' ) ) . '</span>';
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
        if ( ! $screen || Technocid_Events_Manager::POST_TYPE !== $screen->post_type ) {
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
        if ( ! $screen || 'edit-' . Technocid_Events_Manager::POST_TYPE !== $screen->id ) {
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
        if ( ! $post_id || Technocid_Events_Manager::POST_TYPE !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
        }

        $current = (string) get_post_meta( $post_id, '_is_hidden', true );
        $new     = ( 'yes' === $current ) ? 'no' : 'yes';
        update_post_meta( $post_id, '_is_hidden', $new );

        wp_send_json_success( array( 'hidden' => $new ) );
    }
}
