<?php
/**
 * Uninstall AltPost — remove plugin data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Remove plugin options.
delete_option( 'altpost_options' );
delete_option( 'altpost_license' );
delete_option( 'altpost_free_registered' );
delete_option( 'altpost_free_registration' );
delete_option( 'altpost_last_results' );
delete_option( 'altpost_run_totals' );
delete_option( 'altpost_bg_status' );
delete_option( 'altpost_bg_overwrite' );
delete_option( 'altpost_image_redirects' );
delete_option( 'altpost_image_fallback' );
delete_option( 'altpost_broken_results' );
delete_option( 'altpost_broken_state' );
delete_option( 'altpost_broken_last_scan' );

// Remove monthly usage + rollback counters (keyed by YYYY_MM).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; no object-cache equivalent for LIKE deletes.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'altpost\_usage\_%'" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'altpost\_rollback\_usage\_%'" );

// Clear transients.
delete_transient( 'altpost_queue' );
delete_transient( 'altpost_lock' );
delete_transient( 'altpost_paused' );
delete_transient( 'altpost_bg_queue' );

// Remove per-attachment usage list transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%\_transient\_altpost\_usage\_%'" );

// Clean up post meta added by the plugin.
$altpost_meta_keys = [
    '_altpost_prev_alt',
    '_altpost_prev_title',
    '_altpost_prev_caption',
    '_altpost_prev_description',
    '_altpost_generated_at',
    '_altpost_decorative',
    '_altpost_decorative_prev_alt',
    '_altpost_prev_filename',
    '_altpost_renamed_file',
    '_altpost_renamed_at',
];

foreach ( $altpost_meta_keys as $altpost_meta_key ) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup; delete_metadata_by_mid not suitable for bulk by key.
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
        $altpost_meta_key
    ) );
}

delete_option( 'altpost_batches' );
delete_option( 'altpost_db_version' );
delete_option( 'altpost_credits_cache' );
delete_option( 'altpost_report_history' );
delete_option( 'altpost_activated_at' );
delete_option( 'altpost_success_count' );
delete_option( 'altpost_success_count_repaired' );
delete_option( 'altpost_has_generated' );
delete_option( 'altpost_has_generated_checked' );

// Setup / review notice user meta.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup.
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN ('altpost_setup_dismissed','altpost_review_dismissed','altpost_review_later')" );

// Drop history table.
require_once dirname( __FILE__ ) . '/includes/class-altpost-history.php';
if ( class_exists( 'ALTPOST_History' ) ) {
	ALTPOST_History::drop_table();
	ALTPOST_History::unschedule_prune();
}

// Clear scheduled events.
wp_clear_scheduled_hook( 'altpost_daily_license_check' );
wp_clear_scheduled_hook( 'altpost_bg_tick' );
wp_clear_scheduled_hook( 'altpost_daily_scan' );
wp_clear_scheduled_hook( 'altpost_broken_weekly_scan' );
wp_clear_scheduled_hook( 'altpost_prune_history' );

// Unschedule Action Scheduler jobs if available.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( 'altpost_bg_process_image', null, 'altpost' );
}
