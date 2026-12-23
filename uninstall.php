<?php
/**
 * Optionally removes settings (including secrets) and the log.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Scheduled tasks never survive the plugin.
foreach ( array( 'sbsm_cleanup', 'sbsm_queue_run', 'sbsm_weekly' ) as $sbsm_hook ) {
	wp_clear_scheduled_hook( $sbsm_hook );
}

// Data is only removed if the administrator asked for it in the settings.
$sbsm_options = get_option( 'sbsm' );
if ( empty( $sbsm_options['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}sbsm_log`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}sbsm_queue`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}sbsm_files`" ); // phpcs:ignore WordPress.DB

delete_option( 'sbsm' );
delete_option( 'sbsm_connections' );
delete_option( 'sbsm_routing' );
delete_site_option( 'sbsm_network' );
delete_option( 'sbsm_db_version' );
delete_option( 'sbsm_version' );
delete_option( 'sbsm_test_ok' );
delete_option( 'sbsm_setup_done' );
delete_option( 'sbsm_alert_state' );
delete_option( 'sbsm_events' );
delete_option( 'sbsm_consent_asked' );
delete_transient( 'sbsm_recent_failures' );
delete_metadata( 'user', 0, 'sbsm_columns', '', true );
