<?php
/**
 * Technocid Events Manager Uninstall Handler.
 *
 * Fired when the plugin is deleted via the WordPress Admin panel.
 * Completely cleans up custom post types, metadata, options, transients,
 * and scheduled cron events to leave no residual data in the database.
 *
 * @package Technocid_Events_Manager
 */

// If uninstall not called from WordPress, exit immediately.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Perform complete cleanup of Technocid Events Manager data for the current site.
 */
function tem_uninstall_cleanup_site() {
    global $wpdb;

    // 1. Clear scheduled background cron synchronization.
    wp_clear_scheduled_hook( 'tem_cron_sync' );
    wp_clear_scheduled_hook( 'tem_visitor_sync_hook' );

    // 2. Delete plugin transients.
    delete_transient( 'tem_sync_lock' );
    delete_transient( 'tem_last_trash_check' );
    delete_transient( 'tem_visitor_sync_throttle' );

    // 3. Delete all registered plugin options.
    $options = array(
        'tem_sync_language',
        'tem_last_sync',
        'tem_date_position',
        'tem_default_columns',
        'tem_container_width',
        'tem_event_limit',
        'tem_dev_notification_email',
        'tem_sync_fail_count',
        'tem_last_sync_error_details',
        'tem_last_alert_sent',
        'tem_last_successful_sync_time',
    );

    foreach ( $options as $option_name ) {
        delete_option( $option_name );
    }

    // 4. Force-delete all posts of post type 'supplier_event' along with their metadata.
    $event_ids = get_posts(
        array(
            'post_type'        => 'supplier_event',
            'post_status'      => 'any',
            'numberposts'      => -1,
            'fields'           => 'ids',
            'suppress_filters' => true,
            'no_found_rows'    => true,
        )
    );

    if ( ! empty( $event_ids ) ) {
        foreach ( $event_ids as $event_id ) {
            wp_delete_post( (int) $event_id, true ); // Bypass trash and delete post + postmeta.
        }
    }

    // 5. Direct database fallback sweep to ensure no orphaned entries or drafts remain.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->posts} WHERE post_type = %s",
            'supplier_event'
        )
    );

    $wpdb->query(
        "DELETE pm FROM {$wpdb->postmeta} pm
         LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE p.ID IS NULL"
    );

    // 6. Flush object cache if available.
    wp_cache_flush();
}

// Execute cleanup across all network sites in Multisite, or for the single site.
if ( is_multisite() ) {
    $tem_sites = get_sites( array( 'fields' => 'ids' ) );

    if ( ! empty( $tem_sites ) ) {
        foreach ( $tem_sites as $tem_site_id ) {
            switch_to_blog( (int) $tem_site_id );
            tem_uninstall_cleanup_site();
            restore_current_blog();
        }
    }

    // Clean up site-wide / network-level transients and options if any were set.
    delete_site_transient( 'tem_sync_lock' );
    delete_site_transient( 'tem_last_trash_check' );
    delete_site_option( 'tem_sync_language' );
    delete_site_option( 'tem_last_sync' );
} else {
    tem_uninstall_cleanup_site();
}
