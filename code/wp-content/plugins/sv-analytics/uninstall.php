<?php
/**
 * Uninstall: remove plugin settings and Analytics Pro tables.
 * (Order meta _sv_analytics_purchase_tracked / _sv_fp_purchase_recorded is
 * left on orders as a historical record that events already fired.)
 *
 * @package Skillzversity\Analytics
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'sv_analytics_settings' );
delete_option( 'sv_analytics_pro_token' );
delete_option( 'sv_analytics_pro_db_version' );

wp_clear_scheduled_hook( 'sv_analytics_pro_aggregate' );
wp_clear_scheduled_hook( 'sv_analytics_pro_cleanup' );

foreach ( array( 'sv_analytics_events', 'sv_analytics_sessions', 'sv_analytics_daily' ) as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . $table );
}

foreach ( array( 'administrator', 'sv_co_admin' ) as $role_name ) {
	$role = get_role( $role_name );
	if ( $role ) {
		$role->remove_cap( 'sv_view_analytics' );
	}
}
