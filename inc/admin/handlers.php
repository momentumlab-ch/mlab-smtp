<?php
/**
 * Admin-post handlers: wizard steps, settings, test mail, clearing the log.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_mlab_smtp_wizard', 'mlab_smtp_handle_wizard' );
add_action( 'admin_post_mlab_smtp_wizard_discard', 'mlab_smtp_handle_wizard_discard' );
add_action( 'admin_post_mlab_smtp_save_settings', 'mlab_smtp_handle_save_settings' );
add_action( 'admin_post_mlab_smtp_test', 'mlab_smtp_handle_test' );
add_action( 'admin_post_mlab_smtp_clear_log_confirmed', 'mlab_smtp_handle_clear_log' );
add_action( 'admin_post_mlab_smtp_message_action', 'mlab_smtp_handle_message_action' );
add_action( 'admin_post_mlab_smtp_reencrypt', 'mlab_smtp_handle_reencrypt' );

/**
 * Setting keys the UI may save, grouped by form section. Every save names its group explicitly.
 * The provider is not in any group: the wizard keeps its choice as a draft and only switches the live
 * provider when the setup is finished.
 *
 * @return array<string, string[]>
 */
function mlab_smtp_key_groups(): array {
	$sender   = array( 'from_name', 'from_email', 'reply_to', 'dkim_selector' );
	$fallback = array( 'fb_from_email', 'fb_from_name', 'fb_reply_to', 'fb_dkim_selector', 'fallback_enabled', 'fb_provider', 'fb_resend_api_key', 'fb_smtp_host', 'fb_smtp_port', 'fb_smtp_secure', 'fb_smtp_auth', 'fb_smtp_user', 'fb_smtp_pass' );
	$groups   = array();
	foreach ( mlab_smtp_provider_defs() as $id => $def ) {
		$groups[ $id ] = $def['group'];
	}
	return array_merge(
		$groups,
		array(
			'sender'   => $sender,
			'fallback' => $fallback,
			'settings' => array_merge( $sender, $fallback, array( 'resend_webhook_secret', 'fb_resend_webhook_secret', 'force_from', 'notify_enabled', 'notify_email', 'notify_mode', 'log_enabled', 'log_retention', 'delivery_mode', 'retry_in_background', 'unclear_failover', 'queue_unclear_failover', 'max_attempts', 'payload_days' ) ),
		)
	);
}

/**
 * Saves one group of settings, in the wizard of a running site as a draft. A changed connection invalidates an earlier check through its fingerprint.
 *
 * @param string $group Group name from mlab_smtp_key_groups().
 * @param array  $input Raw, unslashed form data.
 * @return string[] Error messages, empty on success.
 */
function mlab_smtp_save_group( string $group, array $input ): array {
	$groups = mlab_smtp_key_groups();
	if ( ! isset( $groups[ $group ] ) ) {
		return array( __( 'Unbekannte Eingabe.', 'mlab-smtp' ) );
	}
	return mlab_smtp_save_fields( $input, $groups[ $group ], 'mlab_smtp_draft_store' );
}

/**
 * Raw POST data, unslashed. Values are sanitized per key by mlab_smtp_save_fields().
 *
 * @return array<string, mixed>
 */
function mlab_smtp_post_input(): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in mlab_smtp_guard(); secrets must not be trimmed or altered here.
	return (array) wp_unslash( $_POST );
}

/**
 * Fingerprint of the main connection of the provider the wizard works on (the draft provider while the
 * override is set). A check counts only as long as the connection is unchanged.
 */
function mlab_smtp_connection_fingerprint(): string {
	$provider = (string) mlab_smtp_get( 'provider' );
	$keys     = mlab_smtp_key_groups()[ $provider ] ?? array();
	$values   = array_map( 'mlab_smtp_get', $keys );
	return hash_hmac( 'sha256', $provider . wp_json_encode( $values ), wp_salt( 'auth' ) );
}

/**
 * One-hour flag per user that remembers a successful check or test mail of the wizard. Both are bound to the
 * connection fingerprint, the test mail also to the sender address, so editing either resets the flag.
 *
 * @param string    $name verified or tested.
 * @param bool|null $set  true or false to change the flag, null to read it.
 */
function mlab_smtp_wizard_flag( string $name, ?bool $set = null ): bool {
	$key   = 'mlab_smtp_' . $name . '_' . get_current_user_id();
	$value = mlab_smtp_connection_fingerprint();
	if ( 'tested' === $name ) {
		$value = hash( 'sha256', $value . (string) mlab_smtp_get( 'from_email' ) );
	}
	if ( null === $set ) {
		return get_transient( $key ) === $value;
	}
	if ( $set ) {
		set_transient( $key, $value, HOUR_IN_SECONDS );
	} else {
		delete_transient( $key );
	}
	return $set;
}

/**
 * Provider the current user chose in the wizard, kept until the setup is finished. The live provider stays
 * untouched meanwhile.
 *
 * @param string|null $set Provider key to remember, empty string to forget, null to only read.
 * @return string Draft provider, empty when none.
 */
function mlab_smtp_draft_provider( ?string $set = null ): string {
	$key = 'mlab_smtp_draft_' . get_current_user_id();
	if ( null !== $set ) {
		if ( in_array( $set, mlab_smtp_choices()['provider'], true ) ) {
			set_transient( $key, $set, 6 * HOUR_IN_SECONDS );
		} else {
			delete_transient( $key );
		}
	}
	$draft = get_transient( $key );
	return in_array( $draft, mlab_smtp_choices()['provider'], true ) ? $draft : '';
}

/**
 * Wizard URL.
 *
 * @param int    $step     Step 1 to 4.
 * @param string $provider Provider key.
 */
function mlab_smtp_wizard_url( int $step, string $provider ): string {
	return mlab_smtp_page_url(
		array(
			'view'     => 'wizard',
			'step'     => $step,
			'provider' => $provider,
		)
	);
}

/**
 * Dispatches a wizard form post to the handler of its step.
 */
function mlab_smtp_handle_wizard(): void {
	mlab_smtp_guard( 'mlab_smtp_wizard' );
	$input    = mlab_smtp_post_input();
	$step     = max( 1, min( 4, (int) ( $input['step'] ?? 1 ) ) );
	$provider = mlab_smtp_pick( $input['provider'] ?? '', mlab_smtp_choices()['provider'], 'smtp' );
	$action   = (string) ( $input['do'] ?? 'next' );
	// This request works on the draft; the live provider and its data stay untouched.
	mlab_smtp_draft_active( true );
	mlab_smtp_provider_override( $provider );
	mlab_smtp_draft_provider( $provider );
	$steps = array(
		1 => 'mlab_smtp_wizard_step_provider',
		2 => 'mlab_smtp_wizard_step_connect',
		3 => 'mlab_smtp_wizard_step_sender',
		4 => 'mlab_smtp_wizard_step_test',
	);
	call_user_func( $steps[ $step ], $input, $provider, $action );
	mlab_smtp_back( array( 'view' => 'wizard' ) );
}

/**
 * Forgets the changes made in the wizard that are not live yet.
 */
function mlab_smtp_handle_wizard_discard(): void {
	mlab_smtp_guard( 'mlab_smtp_wizard_discard' );
	mlab_smtp_draft_discard();
	mlab_smtp_flash( 'success', __( 'Die Änderungen wurden verworfen. Die Website versendet weiter wie bisher.', 'mlab-smtp' ) );
	mlab_smtp_back();
}

/**
 * Wizard step 1: remember the choice in the URL, nothing is stored yet.
 *
 * @param array  $input    Form data.
 * @param string $provider Chosen provider.
 */
function mlab_smtp_wizard_step_provider( array $input, string $provider ): void {
	wp_safe_redirect( mlab_smtp_wizard_url( 2, $provider ) );
	exit;
}

/**
 * Wizard step 2: save the connection data, then check, sign in with Google, or continue.
 *
 * @param array  $input    Form data.
 * @param string $provider Chosen provider.
 * @param string $action   do value: check, google or next.
 */
function mlab_smtp_wizard_step_connect( array $input, string $provider, string $action ): void {
	$errors = mlab_smtp_save_group( $provider, $input );
	if ( $errors ) {
		mlab_smtp_flash( 'error', implode( ' ', $errors ) );
	} elseif ( 'google' === $action ) {
		wp_safe_redirect( mlab_smtp_google_connect_redirect_url() );
		exit;
	} elseif ( 'check' === $action ) {
		mlab_smtp_flash_check( 'primary' );
	} elseif ( mlab_smtp_wizard_flag( 'verified' ) ) {
		wp_safe_redirect( mlab_smtp_wizard_url( 3, $provider ) );
		exit;
	} else {
		mlab_smtp_flash( 'error', __( 'Bitte prüfen Sie zuerst die Verbindung.', 'mlab-smtp' ) );
	}
	wp_safe_redirect( mlab_smtp_wizard_url( 2, $provider ) );
	exit;
}

/**
 * Runs a connection check without JavaScript and leaves the result as a notice.
 *
 * @param string $route primary or fallback.
 */
function mlab_smtp_flash_check( string $route ): void {
	$result = mlab_smtp_run_check( $route );
	if ( $result['ok'] ) {
		mlab_smtp_flash( 'success', $result['message'] );
		return;
	}
	mlab_smtp_flash( 'error', $result['message'], $result['detail'] );
}

/**
 * Wizard step 3: save the sender and continue to the test mail.
 *
 * @param array  $input    Form data.
 * @param string $provider Chosen provider.
 */
function mlab_smtp_wizard_step_sender( array $input, string $provider ): void {
	$errors = mlab_smtp_save_group( 'sender', $input );
	if ( $errors ) {
		mlab_smtp_flash( 'error', implode( ' ', $errors ) );
	}
	wp_safe_redirect( mlab_smtp_wizard_url( $errors ? 3 : 4, $provider ) );
	exit;
}

/**
 * Wizard step 4: send the test mail without JavaScript, or finish the setup after a successful one.
 *
 * @param array  $input    Form data.
 * @param string $provider Chosen provider.
 * @param string $action   do value: test or finish.
 */
function mlab_smtp_wizard_step_test( array $input, string $provider, string $action ): void {
	if ( 'finish' !== $action ) {
		mlab_smtp_flash_test( (string) ( $input['to'] ?? '' ) );
	} elseif ( ! mlab_smtp_wizard_flag( 'tested' ) ) {
		mlab_smtp_flash( 'error', __( 'Bitte senden Sie zuerst eine erfolgreiche Testmail.', 'mlab-smtp' ) );
	} elseif ( ! mlab_smtp_draft_apply( $provider ) ) {
		mlab_smtp_flash( 'error', mlab_smtp_crypto_error()->get_error_message() );
	} else {
		mlab_smtp_flash( 'success', __( 'Einrichtung abgeschlossen. Mails werden jetzt über den neuen Versandweg gesendet.', 'mlab-smtp' ) );
		mlab_smtp_back();
	}
	wp_safe_redirect( mlab_smtp_wizard_url( 4, $provider ) );
	exit;
}

/**
 * Sends a test mail without JavaScript and leaves the result as a notice.
 *
 * @param string $to Recipient as typed.
 */
function mlab_smtp_flash_test( string $to ): void {
	$result = mlab_smtp_run_test_request( $to );
	mlab_smtp_flash( $result['ok'] ? 'success' : 'error', $result['message'], $result['detail'] );
}

/**
 * Saves the settings form.
 */
function mlab_smtp_handle_save_settings(): void {
	mlab_smtp_guard( 'mlab_smtp_save_settings' );
	$input  = mlab_smtp_post_input();
	$errors = array_merge( mlab_smtp_save_group( 'settings', $input ), mlab_smtp_save_security_forms( $input ) );
	if ( $errors ) {
		mlab_smtp_flash( 'error', implode( ' ', $errors ) );
	} else {
		mlab_smtp_flash( 'success', __( 'Die Einstellungen wurden gespeichert.', 'mlab-smtp' ) );
	}
	mlab_smtp_back( array( 'view' => 'settings' ) );
}

/**
 * Sends the quick test mail of the overview without JavaScript.
 */
function mlab_smtp_handle_test(): void {
	mlab_smtp_guard( 'mlab_smtp_test' );
	$input = mlab_smtp_post_input();
	mlab_smtp_flash_test( (string) ( $input['to'] ?? '' ) );
	mlab_smtp_back();
}

/**
 * Clears the log after the in-page confirmation.
 */
function mlab_smtp_handle_clear_log(): void {
	mlab_smtp_guard( 'mlab_smtp_clear_log_confirmed' );
	if ( mlab_smtp_log_clear() ) {
		mlab_smtp_flash( 'success', __( 'Das Protokoll wurde geleert.', 'mlab-smtp' ) );
	} else {
		mlab_smtp_flash( 'error', __( 'Das Protokoll konnte nicht vollständig geleert werden. Bitte versuchen Sie es noch einmal.', 'mlab-smtp' ) );
	}
	mlab_smtp_back( array( 'view' => 'log' ) );
}

/**
 * Name of the nonce of one manual action on one message.
 *
 * @param int    $id        Message id.
 * @param string $operation retry, resend or delivered.
 */
function mlab_smtp_message_nonce_action( int $id, string $operation ): string {
	return 'mlab_smtp_message_' . $operation . '_' . $id;
}

/**
 * Manual action on one message: retry (failed), resend (unclear, a duplicate is possible) or mark as delivered (unclear).
 * The nonce is bound to the action and the message, so one captured nonce cannot be used for anything else.
 * Requests with the field «back» (queue and log screens) return to the same page.
 */
function mlab_smtp_handle_message_action(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is checked in mlab_smtp_guard() right after the two values are read; it is bound to exactly these values.
	$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
	$id = isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0;
	$ui = isset( $_REQUEST['back'] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $id < 1 || ! in_array( $do, array( 'retry', 'resend', 'delivered' ), true ) ) {
		wp_die( esc_html__( 'Diese Aktion ist nicht gültig.', 'mlab-smtp' ), '', array( 'response' => 400 ) );
	}
	mlab_smtp_guard( mlab_smtp_message_nonce_action( $id, $do ) );
	$result = mlab_smtp_engine_run_action( $do, $id );
	if ( is_wp_error( $result ) ) {
		mlab_smtp_flash( 'error', $result->get_error_message() );
	} else {
		mlab_smtp_flash( 'success', $ui ? mlab_smtp_queue_done_text( $do ) : __( 'Die Aktion wurde ausgeführt.', 'mlab-smtp' ) );
	}
	mlab_smtp_back( $ui ? mlab_smtp_queue_back_args() : array( 'view' => 'log' ) );
}

/**
 * Stores the readable secrets again with the current key and reports the counts.
 */
function mlab_smtp_handle_reencrypt(): void {
	mlab_smtp_guard( 'mlab_smtp_reencrypt' );
	$result = mlab_smtp_reencrypt_secrets();
	if ( $result['unreadable'] > 0 ) {
		/* translators: 1: re-encrypted count, 2: unreadable count */
		mlab_smtp_flash( 'warning', sprintf( __( '%1$d Zugangsdaten neu verschlüsselt. %2$d sind nicht lesbar und blieben unverändert. Bitte geben Sie diese neu ein.', 'mlab-smtp' ), $result['reencrypted'], $result['unreadable'] ) );
	} else {
		/* translators: %d: count */
		mlab_smtp_flash( 'success', sprintf( __( '%d Zugangsdaten mit dem aktuellen Schlüssel neu verschlüsselt.', 'mlab-smtp' ), $result['reencrypted'] ) );
	}
	mlab_smtp_back( array( 'view' => 'settings' ) );
}
