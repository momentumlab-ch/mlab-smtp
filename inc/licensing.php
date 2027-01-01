<?php
/**
 * SMTP Pro: uses the license key of the website that all MomentumLab plugins share (lib/mlab-license-client).
 * Delivery never depends on it.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

// Unlock slug of the Pro features on the license server.
const MLAB_SMTP_PRO_PRODUCT = 'mlab-smtp-pro';
// Where to ask for SMTP Pro, until there is a page to buy it.
const MLAB_SMTP_PRO_URL = 'https://momentumlab.ch';

// After the client has taken over the keys of older MomentumLab plugins (priority 10).
add_action( 'admin_init', 'mlab_smtp_license_adopt', 20 );
add_action( 'admin_init', 'mlab_smtp_license_check_fixed', 20 );
// Before the background check of the client (priority 10).
add_action( 'mlab_license_refresh', 'mlab_smtp_license_keep_quiet', 1 );

/**
 * Whether the license of this website includes SMTP Pro. Reads the stored answer only, no request.
 */
function mlab_smtp_has_pro(): bool {
	return mlab_license()->unlocked( MLAB_SMTP_PRO_PRODUCT );
}

/**
 * State of SMTP Pro on this website.
 *
 * @return string pro, none (no key yet), missing (accepted key, but the license is without SMTP Pro or has ended) or refused.
 */
function mlab_smtp_license_status(): string {
	if ( mlab_smtp_has_pro() ) {
		return 'pro';
	}
	if ( '' === mlab_license()->key() ) {
		return 'none';
	}
	return 'valid' === mlab_license()->state()['status'] ? 'missing' : 'refused';
}

/**
 * License setting that this plugin had for itself up to 1.6.0. A constant in wp-config.php wins over the stored value.
 *
 * @param array  $options Stored settings.
 * @param string $key     license_url or license_key.
 */
function mlab_smtp_license_former( array $options, string $key ): string {
	if ( mlab_smtp_is_locked( $key ) ) {
		return trim( (string) constant( 'MLAB_SMTP_' . strtoupper( $key ) ) );
	}
	$value = (string) ( $options[ $key ] ?? '' );
	return trim( 'license_key' === $key ? mlab_smtp_decrypt( $value ) : $value );
}

/**
 * Takes over the former own key once. A shared key of the website wins. The former settings are removed before
 * the key is checked, so a slow server is asked only once.
 */
function mlab_smtp_license_adopt(): void {
	$options = (array) get_option( MLAB_SMTP_OPTION, array() );
	$stored  = isset( $options['license_key'] ) || isset( $options['license_url'] );
	if ( wp_doing_ajax() || ( ! $stored && ! mlab_smtp_is_locked( 'license_key' ) ) ) {
		return;
	}
	$key    = strtoupper( mlab_smtp_license_former( $options, 'license_key' ) );
	$server = mlab_smtp_license_former( $options, 'license_url' );
	if ( $stored ) {
		unset( $options['license_url'], $options['license_key'] );
		update_option( MLAB_SMTP_OPTION, $options, false );
		delete_option( 'mlab_smtp_license_grant' );
	}
	// Only real keys: a browser may have filled a password into the former field, which must not be sent or shown.
	if ( '' === mlab_license()->key() && mlab_smtp_license_same_server( $server ) && preg_match( '/^MLAB(-[A-Z0-9]{4}){4}$/', $key ) ) {
		mlab_license()->save_key( $key );
	}
}

/**
 * Whether an address is the license server the shared client asks. A key for another server must not go there.
 *
 * @param string $url Former server address.
 */
function mlab_smtp_license_same_server( string $url ): bool {
	$host = static fn( string $address ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) );
	return $host( mlab_license()->server_url() ) === $host( $url );
}

/**
 * Checks a key that was just set in wp-config.php. The license box has no button for it, so the result would
 * otherwise appear only after the next background check.
 */
function mlab_smtp_license_check_fixed(): void {
	$license = mlab_license();
	if ( ! wp_doing_ajax() && $license->key_locked() && '' !== $license->key() && 'none' === $license->state()['status'] ) {
		$license->refresh();
	}
}

/**
 * Without a license key this plugin sends nothing to the license server, not even the address of the website.
 * The client would ask for the public catalog in the background, which only other MomentumLab plugins need.
 */
function mlab_smtp_license_keep_quiet(): void {
	if ( '' !== mlab_license()->key() ) {
		return;
	}
	$plugins = is_multisite() ? array_merge( wp_get_active_network_plugins(), wp_get_active_and_valid_plugins() ) : wp_get_active_and_valid_plugins();
	foreach ( $plugins as $file ) {
		if ( realpath( MLAB_SMTP_FILE ) !== realpath( $file ) && is_file( dirname( $file ) . '/lib/mlab-license-client/load.php' ) ) {
			return;
		}
	}
	remove_action( 'mlab_license_refresh', array( mlab_license(), 'refresh' ) );
}
