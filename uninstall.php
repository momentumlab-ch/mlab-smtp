<?php
/**
 * Räumt beim Löschen des Plugins alle gespeicherten Daten auf, bei Multisite auf jeder Unterseite.
 *
 * @package mlab-smtp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Names of the per-user transients (flash message, wizard flags and draft).
 *
 * @return string[]
 */
function mlab_smtp_uninstall_user_transients(): array {
	$names = array();
	foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
		foreach ( array( 'flash', 'verified', 'tested', 'draft', 'draft_data' ) as $name ) {
			$names[] = 'mlab_smtp_' . $name . '_' . (int) $user_id;
		}
	}
	return $names;
}

/**
 * Drops the four tables of the current site.
 */
function mlab_smtp_uninstall_tables(): void {
	global $wpdb;
	foreach ( array( 'messages', 'attempts', 'events', 'recipients' ) as $name ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed table names, uninstall cleanup.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mlab_smtp_' . $name ) );
	}
}

/**
 * Removes the shared license of the website, unless another installed MomentumLab plugin uses it.
 */
function mlab_smtp_uninstall_license(): void {
	foreach ( (array) glob( WP_PLUGIN_DIR . '/*/lib/mlab-license-client/load.php' ) as $file ) {
		if ( realpath( dirname( $file, 3 ) ) !== realpath( __DIR__ ) ) {
			return;
		}
	}
	foreach ( array( 'mlab_license_key', 'mlab_license_state', 'mlab_license_ping_at' ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'mlab_license_refresh', 'mlab_license_ping_refresh', 'mlab_license_update_check' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}

/**
 * Removes the data of the current site.
 */
function mlab_smtp_uninstall_site(): void {
	global $wpdb;

	// Delete the known transients through the API, so a persistent object cache is cleared as well.
	$transients = array( 'mlab_smtp_notify_throttle' );
	foreach ( (array) get_option( 'mlab_smtp_token_keys', array() ) as $key ) {
		$transients[] = (string) $key;
	}
	foreach ( array_merge( $transients, mlab_smtp_uninstall_user_transients() ) as $transient ) {
		delete_transient( $transient );
	}
	foreach ( array( 'mlab_smtp_token_keys', 'mlab_smtp_options', 'mlab_smtp_log', 'mlab_smtp_state', 'mlab_smtp_monitor', 'mlab_smtp_days', 'mlab_smtp_days_state', 'mlab_smtp_report', 'mlab_smtp_db_version', 'mlab_smtp_hmac_key', 'mlab_smtp_migration', 'mlab_smtp_migration_lock', 'mlab_smtp_signals', 'mlab_smtp_route_health' ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'mlab_smtp_daily', 'mlab_smtp_hourly', 'mlab_smtp_process_queue' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	mlab_smtp_uninstall_license();
	mlab_smtp_uninstall_tables();
	// Remaining transients by prefix (DNS and detection cache, OAuth states, tokens of older versions).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of prefixed transients.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_mlab\_smtp\_%' OR option_name LIKE '\_transient\_timeout\_mlab\_smtp\_%'" );
	// Every option of the plugin has the prefix mlab_smtp_: a list that is kept by hand drifts, so remove by prefix as well.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup of prefixed options.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mlab\_smtp\_%'" );
}

mlab_smtp_uninstall_site();

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $mlab_smtp_blog_id ) {
		if ( get_current_blog_id() === (int) $mlab_smtp_blog_id ) {
			continue;
		}
		switch_to_blog( (int) $mlab_smtp_blog_id );
		mlab_smtp_uninstall_site();
		restore_current_blog();
	}
}

delete_metadata( 'user', 0, 'mlab_smtp_dismissed', '', true );
