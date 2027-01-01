<?php
/**
 * Entwurf des Assistenten: Ist die Website schon eingerichtet, bleiben neue Zugangsdaten und der neue Absender
 * beim Benutzer gespeichert, bis eine Testmail angenommen und die Einrichtung abgeschlossen ist. Der laufende
 * Versand benutzt bis dahin die bisherigen Angaben.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Transient name of the draft of the current user.
 */
function mlab_smtp_draft_key(): string {
	return 'mlab_smtp_draft_data_' . get_current_user_id();
}

/**
 * Draft of the current user.
 *
 * @return array{values:array<string, mixed>, readiness:array<string, array>} Changed settings (secrets encrypted) and results of checks made with them.
 */
function mlab_smtp_draft_data(): array {
	$data = get_transient( mlab_smtp_draft_key() );
	return array_merge(
		array(
			'values'    => array(),
			'readiness' => array(),
		),
		is_array( $data ) ? $data : array()
	);
}

/**
 * Writes the draft of the current user.
 *
 * @param array $data See mlab_smtp_draft_data().
 */
function mlab_smtp_draft_put( array $data ): void {
	set_transient( mlab_smtp_draft_key(), $data, 6 * HOUR_IN_SECONDS );
}

/**
 * Lets the settings of this request read and write the draft (wizard pages and their requests only).
 *
 * @param bool|null $set New value, null to only read.
 */
function mlab_smtp_draft_active( ?bool $set = null ): bool {
	if ( null !== $set ) {
		mlab_smtp_settings_overlay( $set ? mlab_smtp_draft_data()['values'] : false );
	}
	return null !== mlab_smtp_settings_overlay();
}

/**
 * Runs a callback with the draft and the provider of the wizard. Without a provider it runs on the live settings.
 *
 * @param string   $provider Provider key the wizard works on, empty outside the wizard.
 * @param callable $callback Work to do.
 * @return mixed Result of the callback.
 */
function mlab_smtp_with_draft( string $provider, callable $callback ) {
	if ( '' === $provider ) {
		return $callback();
	}
	$previous = mlab_smtp_draft_active();
	mlab_smtp_draft_active( true );
	try {
		return mlab_smtp_with_provider( $provider, $callback );
	} finally {
		mlab_smtp_draft_active( $previous );
	}
}

/**
 * Saves settings: into the draft while it is active and the site is already sending, otherwise live.
 * The draft only holds what differs from the live settings.
 *
 * @param array<string, mixed> $changes Key => new plain value.
 * @return bool False when a secret could not be stored because the encryption is not available.
 */
function mlab_smtp_draft_store( array $changes ): bool {
	if ( ! mlab_smtp_draft_active() || ! mlab_smtp_is_configured() ) {
		return mlab_smtp_store( $changes );
	}
	$secrets = mlab_smtp_secret_keys();
	if ( ! mlab_smtp_crypto_available() && array_intersect( array_keys( $changes ), $secrets ) ) {
		return false;
	}
	$data    = mlab_smtp_draft_data();
	$changed = mlab_smtp_changed_keys( mlab_smtp_get_live(), $changes );
	foreach ( $changes as $key => $value ) {
		unset( $data['values'][ $key ] );
		if ( in_array( $key, $changed, true ) ) {
			$data['values'][ $key ] = in_array( $key, $secrets, true ) ? mlab_smtp_encrypt( (string) $value ) : $value;
		}
	}
	mlab_smtp_draft_put( $data );
	mlab_smtp_settings_overlay( $data['values'] );
	return true;
}

/**
 * Remembers the result of a check or test mail made with the draft. It becomes the state of the main route
 * together with the draft.
 *
 * @param string $kind  check or test.
 * @param array  $entry Entry of mlab_smtp_readiness_record().
 */
function mlab_smtp_draft_readiness( string $kind, array $entry ): void {
	$data                       = mlab_smtp_draft_data();
	$data['readiness'][ $kind ] = $entry;
	mlab_smtp_draft_put( $data );
}

/**
 * Makes the draft live in one write and finishes the setup. Data typed for another provider is dropped.
 *
 * @param string $provider Provider whose test mail was accepted.
 * @return bool False when a secret could not be stored.
 */
function mlab_smtp_draft_apply( string $provider ): bool {
	$data    = mlab_smtp_draft_data();
	$def     = mlab_smtp_provider_def( $provider );
	$keys    = array_merge( $def['group'], $def['credentials'], mlab_smtp_key_groups()['sender'] );
	$changes = array();
	foreach ( array_intersect_key( $data['values'], array_flip( $keys ) ) as $key => $value ) {
		$changes[ $key ] = in_array( $key, mlab_smtp_secret_keys(), true ) ? mlab_smtp_decrypt( (string) $value ) : $value;
	}
	$changes['provider']   = $provider;
	$changes['setup_done'] = 1;
	if ( ! mlab_smtp_store( $changes ) ) {
		return false;
	}
	if ( $data['readiness'] ) {
		$all            = mlab_smtp_readiness_get();
		$all['primary'] = array_merge( $all['primary'] ?? array(), $data['readiness'] );
		update_option( MLAB_SMTP_READINESS_OPTION, $all, false );
	}
	mlab_smtp_draft_discard();
	return true;
}

/**
 * Forgets the draft of the current user, the provider chosen in the wizard and its check results.
 */
function mlab_smtp_draft_discard(): void {
	delete_transient( mlab_smtp_draft_key() );
	mlab_smtp_draft_provider( '' );
	mlab_smtp_wizard_flag( 'verified', false );
	mlab_smtp_wizard_flag( 'tested', false );
	mlab_smtp_draft_active( false );
}
