<?php

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Explicit uninstall removes access records and logs, never site content or theme files.
function animeoid_control_uninstall_site(): void {
	global $wpdb;
	wp_clear_scheduled_hook( 'animeoid_control_cleanup_receipts' );
	wp_clear_scheduled_hook( 'animeoid_control_workflow_cleanup' );
	wp_unschedule_hook( 'animeoid_control_audit_tick' );
	wp_unschedule_hook( 'animeoid_control_maintenance_tick' );
 wp_clear_scheduled_hook( 'animeoid_control_license_refresh' );
	wp_clear_scheduled_hook( 'animeoid_control_relay_retry_worker' );
	wp_clear_scheduled_hook( 'animeoid_ap_tick' );
	wp_clear_scheduled_hook( 'animeoid_control_relay_heartbeat' );
	wp_clear_scheduled_hook( 'animeoid_cleanup_one_use' );
	foreach ( array( 'animeoid_control_', 'animeoid_once_', 'animeoid_ext_', 'animeoid_ap_', 'animeoid_image_result_', '_transient_animeoid_control_', '_transient_timeout_animeoid_control_', '_transient_animeoid_ap_', '_transient_timeout_animeoid_ap_', '_transient_animeoid_update_', '_transient_timeout_animeoid_update_', '_site_transient_animeoid_control_', '_site_transient_timeout_animeoid_control_' ) as $prefix ) {
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall removes this plugin's own records; there is no WordPress API that lists options by prefix.
		foreach ( $names as $name ) { delete_option( $name ); }
	}
	// Removing the plugin's own two tables is the purpose of uninstall; there is no WordPress API for it.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'animeoid_control_log' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes this plugin's own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'animeoid_control_oauth' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes this plugin's own table.
}
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $animeoid_control_site_id ) { switch_to_blog( $animeoid_control_site_id ); animeoid_control_uninstall_site(); restore_current_blog(); }
} else { animeoid_control_uninstall_site(); }
delete_metadata( 'user', 0, 'animeoid_control_auth_epoch', '', true );
