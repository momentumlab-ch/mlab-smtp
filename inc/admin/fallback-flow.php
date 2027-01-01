<?php
/**
 * Geführter Ablauf für den Ersatzweg in drei Schritten: Zugangsdaten, Testmail, Fertig (view=fallback&step=N).
 *
 * Jeder Schritt funktioniert ohne JavaScript. Jede Änderung läuft über ein POST mit Nonce und Berechtigung
 * (mlab_smtp_guard). Die Testmail geht ausschliesslich über den Ersatzweg.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

const MLAB_SMTP_RESEND_KEYS = 'https://resend.com/api-keys';

add_action( 'admin_post_mlab_smtp_fallback', 'mlab_smtp_handle_fallback' );

/**
 * Labels of the steps.
 *
 * @return string[] Step number => label.
 */
function mlab_smtp_fallback_steps(): array {
	return array(
		1 => __( 'Zugangsdaten', 'mlab-smtp' ),
		2 => __( 'Testmail', 'mlab-smtp' ),
		3 => __( 'Fertig', 'mlab-smtp' ),
	);
}

/**
 * Step number within the flow. Higher numbers from addresses of older versions end at the last step.
 *
 * @param int $step Requested step.
 */
function mlab_smtp_fallback_step( int $step ): int {
	return max( 1, min( count( mlab_smtp_fallback_steps() ), $step ) );
}

/**
 * URL of a step.
 *
 * @param int $step Step number.
 */
function mlab_smtp_fallback_url( int $step = 1 ): string {
	return mlab_smtp_page_url(
		array(
			'view' => 'fallback',
			'step' => mlab_smtp_fallback_step( $step ),
		)
	);
}

/**
 * The next thing to do for a working fallback: set up, test, switch on. Every page leads to the same step.
 *
 * @return array{step:int, label:string, url:string}
 */
function mlab_smtp_fallback_next_step(): array {
	$answer = mlab_smtp_fallback_tested_answer();
	$labels = array(
		1 => __( 'Ersatzweg einrichten', 'mlab-smtp' ),
		2 => __( 'Ersatzweg testen', 'mlab-smtp' ),
		3 => __( 'Ersatzweg einschalten', 'mlab-smtp' ),
	);
	$step   = mlab_smtp_fallback_filled() ? 2 : 1;
	if ( $answer['tested'] && ! $answer['enabled'] ) {
		$step = 3;
	}
	return array(
		'step'  => $step,
		'label' => $labels[ $step ],
		'url'   => mlab_smtp_fallback_url( $step ),
	);
}

/**
 * Provider of the fallback that the flow works on: the stored one, as far as it can be a fallback here.
 */
function mlab_smtp_fallback_provider(): string {
	$stored = (string) mlab_smtp_get( 'fb_provider' );
	return in_array( $stored, mlab_smtp_fallback_options(), true ) ? $stored : 'smtp';
}

/**
 * What the fallback key of Resend may do: full, sending (restricted to sending mails), error or none.
 */
function mlab_smtp_fallback_resend_scope(): string {
	if ( '' === (string) mlab_smtp_get( 'fb_resend_api_key' ) ) {
		return 'none';
	}
	$info = mlab_smtp_with_resend_key( 'fb_resend_api_key', 'mlab_smtp_resend_domains' );
	return is_wp_error( $info ) ? 'error' : (string) $info['scope'];
}

/**
 * Explanation of a key that may only send mails.
 */
function mlab_smtp_fallback_sending_text(): string {
	return __( 'Der Key darf nur Mails senden («Sending access»). Das ist die sicherste Einstellung. Weil er die Domain-Liste nicht lesen darf, kann das Plugin den Domain-Status nicht anzeigen. Ob die Domain verifiziert ist, zeigt die Testmail.', 'mlab-smtp' );
}

/**
 * Page of the flow: heading, stepper, current step.
 */
function mlab_smtp_render_fallback_flow(): void {
	$step  = mlab_smtp_fallback_step( (int) mlab_smtp_query( 'step', '1' ) );
	$views = array(
		1 => 'mlab_smtp_render_fb_credentials',
		2 => 'mlab_smtp_render_fb_test',
		3 => 'mlab_smtp_render_fb_done',
	);
	echo '<hr class="wp-header-end">';
	echo '<div class="mlab-wizard mlab-fbflow"><div class="mlab-card mlab-wiz"><div class="mlab-wiz-top"><span class="mlab-caption">' . esc_html__( 'Ersatzweg', 'mlab-smtp' ) . '</span>';
	echo '<a class="mlab-close" href="' . esc_url( mlab_smtp_settings_url( 'fallback' ) ) . '" aria-label="' . esc_attr__( 'Schliessen', 'mlab-smtp' ) . '">' . mlab_smtp_ui_svg( 'close' ) . '</a></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
	echo '<h1>' . esc_html__( 'Ersatzweg einrichten', 'mlab-smtp' ) . '</h1>';
	mlab_smtp_render_fb_stepper( $step );
	mlab_smtp_render_flash( true );
	if ( $step > 1 && ! mlab_smtp_fallback_filled() ) {
		mlab_smtp_ui_hint( 'warn', __( 'Zuerst die Zugangsdaten eintragen', 'mlab-smtp' ), __( 'Der Ersatzweg ist noch nicht eingetragen. Bitte zuerst Schritt 1 abschliessen.', 'mlab-smtp' ) );
		echo '<div class="mlab-foot"><a class="button button-primary" href="' . esc_url( mlab_smtp_fallback_url( 1 ) ) . '">' . esc_html__( 'Zu Schritt 1', 'mlab-smtp' ) . '</a></div>';
	} else {
		call_user_func( $views[ $step ] );
	}
	echo '</div></div>';
}

/**
 * Step indicator (same markup and classes as the setup wizard). A skipped test mail is not shown as done.
 *
 * @param int $step Current step.
 */
function mlab_smtp_render_fb_stepper( int $step ): void {
	$labels = mlab_smtp_fallback_steps();
	$done   = array(
		1 => mlab_smtp_fallback_filled(),
		2 => mlab_smtp_fallback_tested_answer()['tested'],
	);
	/* translators: 1: current step, 2: number of steps, 3: name of the step */
	echo '<p class="mlab-stepcount">' . esc_html( sprintf( __( 'Schritt %1$d von %2$d: %3$s', 'mlab-smtp' ), $step, count( $labels ), $labels[ $step ] ) ) . '</p>';
	echo '<ol class="mlab-stepper">';
	foreach ( $labels as $number => $label ) {
		$class = $number === $step ? 'is-now' : ( $number < $step && $done[ $number ] ? 'is-done' : '' );
		echo '<li class="' . esc_attr( $class ) . '"' . ( $number === $step ? ' aria-current="step"' : '' ) . '><span class="mlab-step-label">' . esc_html( $label ) . '</span></li>';
	}
	echo '</ol>';
}

/**
 * Opens the form of a step: nonce, action, step number.
 *
 * @param int $step Step number.
 */
function mlab_smtp_fb_form_open( int $step ): void {
	mlab_smtp_ui_form_open( 'mlab_smtp_fallback' );
	echo '<input type="hidden" name="step" value="' . esc_attr( (string) $step ) . '">';
}

/**
 * Step 1: provider, credentials and, if wanted, an own sender. One button saves and checks the connection.
 * Resend is not offered when it is the main route; Microsoft 365 and Google are no fallback.
 */
function mlab_smtp_render_fb_credentials(): void {
	echo '<h2>' . esc_html__( 'Worüber soll der Ersatzweg senden?', 'mlab-smtp' ) . '</h2><p class="mlab-muted">' . esc_html__( 'Der Ersatzweg springt ein, wenn der Hauptweg ausfällt oder eine Mail ablehnt. Er sollte darum unabhängig vom Hauptweg sein.', 'mlab-smtp' ) . '</p>';
	mlab_smtp_fb_form_open( 1 );
	echo '<div class="mlab-fb"><fieldset class="mlab-providers"><legend class="screen-reader-text">' . esc_html__( 'Anbieter des Ersatzwegs', 'mlab-smtp' ) . '</legend>';
	$options = mlab_smtp_fallback_options();
	foreach ( $options as $key ) {
		mlab_smtp_render_provider_card( $key, mlab_smtp_ui_providers()[ $key ], mlab_smtp_fallback_provider(), false );
	}
	echo '</fieldset>';
	if ( 'resend' === (string) mlab_smtp_get( 'provider' ) ) {
		echo '<p class="mlab-muted mlab-small">' . esc_html__( 'Resend ist bereits Ihr Hauptweg und steht darum hier nicht zur Wahl.', 'mlab-smtp' ) . '</p>';
	}
	foreach ( $options as $key ) {
		echo '<div class="mlab-fields is-open" data-fb="' . esc_attr( $key ) . '">';
		call_user_func( 'resend' === $key ? 'mlab_smtp_render_fallback_resend' : 'mlab_smtp_render_fallback_smtp' );
		echo '</div>';
	}
	echo '</div>';
	mlab_smtp_render_fb_sender();
	echo '<div class="mlab-foot"><a class="button button-link" href="' . esc_url( mlab_smtp_settings_url( 'fallback' ) ) . '">' . esc_html__( 'Abbrechen', 'mlab-smtp' ) . '</a><button type="submit" formnovalidate class="button button-primary">' . esc_html__( 'Prüfen und weiter', 'mlab-smtp' ) . mlab_smtp_ui_svg( 'arrow' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
	mlab_smtp_ui_form_close();
}

/**
 * Providers that can serve as fallback. Resend is left out when it is already the main route, and a provider fixed in
 * wp-config.php is the only choice.
 *
 * @return string[] Provider keys.
 */
function mlab_smtp_fallback_options(): array {
	if ( mlab_smtp_is_locked( 'fb_provider' ) ) {
		return array( (string) mlab_smtp_get( 'fb_provider' ) );
	}
	// The own mail server is the default, so it comes first.
	$others = array_diff( mlab_smtp_choices()['fb_provider'], array( 'smtp', (string) mlab_smtp_get( 'provider' ) ) );
	return array_merge( array( 'smtp' ), array_values( $others ) );
}

/**
 * Fields of the own mail server as fallback.
 */
function mlab_smtp_render_fallback_smtp(): void {
	echo '<p class="mlab-muted">' . esc_html__( 'Diese Angaben stehen im Kundencenter Ihres Hosters, meist unter «E-Mail-Programm einrichten». Am besten ist ein Postfach bei einem anderen Anbieter als der Hauptweg.', 'mlab-smtp' ) . '</p>';
	mlab_smtp_ui_field(
		'fb_smtp_host',
		__( 'Server', 'mlab-smtp' ),
		array(
			'placeholder' => 'mail.ihre-domain.ch',
			'help'        => __( 'Hier gehört der SMTP-Server Ihres Mailanbieters hinein, nicht automatisch Ihre Absender- oder Versanddomain.', 'mlab-smtp' ),
		)
	);
	mlab_smtp_ui_field(
		'fb_smtp_port',
		__( 'Port', 'mlab-smtp' ),
		array(
			'type'  => 'number',
			'attrs' => array(
				'min' => '1',
				'max' => '65535',
			),
		)
	);
	mlab_smtp_ui_field( 'fb_smtp_secure', __( 'Verschlüsselung', 'mlab-smtp' ), array( 'options' => mlab_smtp_secure_options() ) );
	mlab_smtp_render_smtp_port_hint( 'fb_smtp_secure' );
	mlab_smtp_render_insecure_note( 'fb_smtp_secure' );
	mlab_smtp_ui_switch( 'fb_smtp_auth', __( 'Der Server verlangt Benutzername und Passwort', 'mlab-smtp' ) );
	mlab_smtp_ui_field( 'fb_smtp_user', __( 'Benutzername', 'mlab-smtp' ) );
	mlab_smtp_ui_field( 'fb_smtp_pass', __( 'Passwort', 'mlab-smtp' ), array( 'type' => 'password' ) );
}

/**
 * Resend as fallback: guide and its own API key.
 */
function mlab_smtp_render_fallback_resend(): void {
	mlab_smtp_render_guide(
		__( 'So erhalten Sie den API-Key', 'mlab-smtp' ),
		static function (): void {
			mlab_smtp_render_guide_item( __( 'Domain bestätigen', 'mlab-smtp' ), __( 'Öffnen Sie bei Resend «Domains», legen Sie die Domain Ihrer Absender-Adresse an und tragen Sie die DNS-Einträge bei Ihrem Domain-Anbieter ein.', 'mlab-smtp' ), '', '', MLAB_SMTP_RESEND_DOMAINS, __( 'Domains bei Resend öffnen', 'mlab-smtp' ) );
			mlab_smtp_render_guide_item( __( 'API-Key erstellen', 'mlab-smtp' ), __( 'Öffnen Sie «API Keys» und erstellen Sie einen neuen Key nur für den Ersatzweg. Mit der Berechtigung «Sending access» genügt er zum Senden und ist am sichersten. «Full access» zeigt zusätzlich den Domain-Status an.', 'mlab-smtp' ), '', '', MLAB_SMTP_RESEND_KEYS, __( 'API-Keys bei Resend öffnen', 'mlab-smtp' ) );
		},
		'',
		'',
		'' === (string) mlab_smtp_get( 'fb_resend_api_key' )
	);
	mlab_smtp_ui_field(
		'fb_resend_api_key',
		__( 'API-Key von Resend', 'mlab-smtp' ),
		array(
			'type'        => 'password',
			'placeholder' => 're_…',
			'help'        => __( 'Beginnt mit «re_». Die Domain Ihrer Absender-Adresse muss bei Resend verifiziert sein, und der Ersatzweg sendet immer mit dieser Adresse.', 'mlab-smtp' ),
		)
	);
}

/**
 * Own sender of the fallback. Closed while the sender of the main route is used, which is the normal case.
 */
function mlab_smtp_render_fb_sender(): void {
	$own = array_filter( array_map( 'mlab_smtp_get', mlab_smtp_fallback_sender_keys() ) );
	echo '<details class="mlab-more"' . ( $own ? ' open' : '' ) . '><summary>' . esc_html__( 'Anderer Absender für den Ersatzweg (optional)', 'mlab-smtp' ) . '</summary>';
	mlab_smtp_render_fallback_sender_fields();
	echo '</details>';
}

/**
 * Step 2: test mail through the fallback only. A success can switch the fallback on right away.
 */
function mlab_smtp_render_fb_test(): void {
	$state = mlab_smtp_route_state( 'fallback' );
	echo '<h2>' . esc_html__( 'Testmail über den Ersatzweg', 'mlab-smtp' ) . '</h2><p class="mlab-muted">' . esc_html__( 'Diese Testmail geht ausschliesslich über den Ersatzweg. Der Hauptweg wird dabei nicht verwendet. Kommt sie an, ist der Ersatzweg getestet.', 'mlab-smtp' ) . '</p>';
	mlab_smtp_render_fb_facts( $state );
	mlab_smtp_fb_form_open( 2 );
	echo '<div class="mlab-fields is-open"><div class="mlab-field"><label for="mlab-fb-to">' . esc_html__( 'An', 'mlab-smtp' ) . '</label><input type="email" id="mlab-fb-to" name="to" required value="' . esc_attr( wp_get_current_user()->user_email ) . '"></div>';
	if ( ! mlab_smtp_get( 'fallback_enabled' ) && ! mlab_smtp_is_locked( 'fallback_enabled' ) ) {
		echo '<label class="mlab-switch"><input type="checkbox" name="activate" value="1" checked> <span>' . esc_html__( 'Ersatzweg nach erfolgreicher Testmail einschalten', 'mlab-smtp' ) . '</span></label>';
	}
	echo '</div>';
	if ( $state['tested_at'] && $state['getestet'] ) {
		/* translators: 1: time, 2: masked recipient */
		echo '<p class="mlab-muted mlab-small">' . esc_html( sprintf( __( 'Letzte erfolgreiche Testmail: %1$s an %2$s.', 'mlab-smtp' ), mlab_smtp_ui_time( $state['tested_at'] ), $state['tested_to'] ) ) . '</p>';
	}
	echo '<div class="mlab-foot"><a class="button button-link" href="' . esc_url( mlab_smtp_fallback_url( 1 ) ) . '">' . esc_html__( 'Zurück', 'mlab-smtp' ) . '</a><button type="submit" class="button button-primary">' . mlab_smtp_ui_svg( 'send' ) . esc_html__( 'Testmail senden', 'mlab-smtp' ) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
	mlab_smtp_ui_form_close();
	echo '<details class="mlab-more"' . ( 'domain' === mlab_smtp_query( 'feedback' ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Mail kommt nicht an oder landet im Spam? Absender-Domain prüfen', 'mlab-smtp' ) . '</summary>';
	mlab_smtp_render_domain_check( 'fallback', mlab_smtp_domain_last_report( 'fallback' ), 'fallback' );
	echo '</details>';
}

/**
 * Provider and sender the fallback really uses.
 *
 * @param array $state Result of mlab_smtp_route_state().
 */
function mlab_smtp_render_fb_facts( array $state ): void {
	echo '<dl class="mlab-facts"><dt>' . esc_html__( 'Anbieter', 'mlab-smtp' ) . '</dt><dd>' . esc_html( mlab_smtp_ui_providers()[ $state['provider'] ]['name'] ?? $state['provider'] ) . '</dd>';
	echo '<dt>' . esc_html__( 'Absender', 'mlab-smtp' ) . '</dt><dd>' . esc_html( mlab_smtp_sender_for_route( 'fallback' )['email'] ) . '</dd></dl>';
}

/**
 * Step 3: result with the one thing that is still to do, if any.
 */
function mlab_smtp_render_fb_done(): void {
	$state   = mlab_smtp_route_state( 'fallback' );
	$enabled = (bool) mlab_smtp_get( 'fallback_enabled' );
	$ready   = mlab_smtp_fallback_tested_answer()['tested'];
	if ( $enabled && $ready ) {
		mlab_smtp_ui_hint( 'ok', __( 'Der Ersatzweg ist eingeschaltet', 'mlab-smtp' ), __( 'Fällt der Hauptweg aus, stellt er die Mails zu. Sie müssen nichts weiter tun.', 'mlab-smtp' ) );
	} elseif ( $ready ) {
		mlab_smtp_ui_hint( 'warn', __( 'Der Ersatzweg ist getestet, aber noch ausgeschaltet', 'mlab-smtp' ), __( 'Schalten Sie ihn ein, damit er bei einem Ausfall einspringt.', 'mlab-smtp' ) );
	} else {
		mlab_smtp_ui_hint( 'warn', $enabled ? __( 'Der Ersatzweg ist eingeschaltet, aber nicht getestet', 'mlab-smtp' ) : __( 'Zuerst eine Testmail über den Ersatzweg senden', 'mlab-smtp' ), $state['text'] );
	}
	mlab_smtp_render_fb_facts( $state );
	mlab_smtp_fb_form_open( 3 );
	echo '<div class="mlab-foot"><a class="button button-link" href="' . esc_url( mlab_smtp_settings_url( 'fallback' ) ) . '">' . esc_html__( 'Zu den Einstellungen', 'mlab-smtp' ) . '</a>';
	if ( ! $ready ) {
		echo '<a class="button button-primary" href="' . esc_url( mlab_smtp_fallback_url( 2 ) ) . '">' . esc_html__( 'Zur Testmail', 'mlab-smtp' ) . '</a>';
	} elseif ( $enabled ) {
		echo '<a class="button button-primary" href="' . esc_url( mlab_smtp_page_url() ) . '">' . esc_html__( 'Zur Übersicht', 'mlab-smtp' ) . '</a>';
	} else {
		echo '<button type="submit" name="do" value="activate" class="button button-primary">' . esc_html__( 'Ersatzweg einschalten', 'mlab-smtp' ) . '</button>';
	}
	echo '</div>';
	mlab_smtp_ui_form_close();
}

/**
 * Admin-post handler of every step: capability and nonce first, then the step.
 */
function mlab_smtp_handle_fallback(): void {
	mlab_smtp_guard( 'mlab_smtp_fallback' );
	$input = mlab_smtp_post_input();
	$steps = array(
		1 => 'mlab_smtp_fallback_post_credentials',
		2 => 'mlab_smtp_fallback_post_test',
		3 => 'mlab_smtp_fallback_post_activate',
	);
	$next  = (int) call_user_func( $steps[ mlab_smtp_fallback_step( (int) ( $input['step'] ?? 1 ) ) ], $input );
	wp_safe_redirect( mlab_smtp_fallback_url( $next ) );
	exit;
}

/**
 * Setting keys of the optional sender.
 *
 * @return string[]
 */
function mlab_smtp_fallback_sender_keys(): array {
	return array( 'fb_from_email', 'fb_from_name', 'fb_reply_to', 'fb_dkim_selector' );
}

/**
 * Setting keys that step 1 saves for a provider. The data of the other provider stay as they are.
 *
 * @param string $provider smtp or resend.
 * @return string[]
 */
function mlab_smtp_fallback_credential_keys( string $provider ): array {
	return 'resend' === $provider
		? array( 'fb_resend_api_key' )
		: array( 'fb_smtp_host', 'fb_smtp_port', 'fb_smtp_secure', 'fb_smtp_auth', 'fb_smtp_user', 'fb_smtp_pass' );
}

/**
 * Step 1: saves provider, credentials and sender, then checks the connection. The fallback stays as switched as it was,
 * and one that is in use is only replaced by data that work.
 *
 * @param array $input Form data.
 * @return int Next step.
 */
function mlab_smtp_fallback_post_credentials( array $input ): int {
	$provider = mlab_smtp_pick( $input['provider'] ?? '', mlab_smtp_fallback_options(), '' );
	if ( '' === $provider ) {
		mlab_smtp_flash( 'error', __( 'Dieser Anbieter ist als Ersatzweg nicht möglich. Bitte wählen Sie einen eigenen Mailserver oder Resend.', 'mlab-smtp' ) );
		return 1;
	}
	$data   = mlab_smtp_fallback_read( $input, $provider );
	$in_use = mlab_smtp_fallback_ready();
	$kept   = $in_use ? ' ' . mlab_smtp_fallback_kept_text() : '';
	$before = array_combine( array_keys( $data['changes'] ), array_map( 'mlab_smtp_get', array_keys( $data['changes'] ) ) );
	if ( ! $in_use || ! $data['errors'] ) {
		mlab_smtp_store( $data['changes'] );
	}
	if ( $data['errors'] ) {
		mlab_smtp_flash( 'error', implode( ' ', $data['errors'] ) . $kept );
		return 1;
	}
	if ( mlab_smtp_flash_fallback_check( $kept ) ) {
		return 2;
	}
	if ( $in_use ) {
		mlab_smtp_store( $before );
	}
	return 1;
}

/**
 * Clean values of step 1 without saving them.
 *
 * @param array  $input    Form data.
 * @param string $provider smtp or resend.
 * @return array{changes:array<string, mixed>, errors:string[]}
 */
function mlab_smtp_fallback_read( array $input, string $provider ): array {
	$changes = mlab_smtp_is_locked( 'fb_provider' ) ? array() : array( 'fb_provider' => $provider );
	$keys    = array_merge( mlab_smtp_fallback_credential_keys( $provider ), mlab_smtp_fallback_sender_keys() );
	$errors  = mlab_smtp_save_fields(
		$input,
		$keys,
		static function ( array $values ) use ( &$changes ): void {
			$changes += $values;
		}
	);
	return array(
		'changes' => $changes,
		'errors'  => $errors,
	);
}

/**
 * Says that wrong data did not touch the fallback in use.
 */
function mlab_smtp_fallback_kept_text(): string {
	return __( 'Der bisherige Ersatzweg bleibt unverändert in Betrieb.', 'mlab-smtp' );
}

/**
 * Checks the fallback connection and leaves the result as a notice. A key that may only send gets its explanation.
 *
 * @param string $on_error Text added to an error.
 * @return bool True when the connection works.
 */
function mlab_smtp_flash_fallback_check( string $on_error = '' ): bool {
	$result = mlab_smtp_run_check( 'fallback' );
	if ( ! $result['ok'] ) {
		mlab_smtp_flash( 'error', $result['message'] . $on_error, $result['detail'] );
		return false;
	}
	$extra = 'resend' === mlab_smtp_fallback_provider() && 'sending' === mlab_smtp_fallback_resend_scope() ? ' ' . mlab_smtp_fallback_sending_text() : '';
	mlab_smtp_flash( 'success', $result['message'] . $extra );
	return true;
}

/**
 * Step 2: test mail through the fallback only. Once accepted, it switches the fallback on if that was ticked.
 *
 * @param array $input Form data.
 * @return int Next step.
 */
function mlab_smtp_fallback_post_test( array $input ): int {
	$to = mlab_smtp_clean_email( (string) ( $input['to'] ?? '' ) );
	if ( '' === $to ) {
		mlab_smtp_flash( 'error', __( 'Bitte geben Sie eine gültige E-Mail-Adresse ein.', 'mlab-smtp' ) );
		return 2;
	}
	$result = mlab_smtp_run_fallback_test( $to );
	if ( ! $result['sent'] ) {
		mlab_smtp_flash( 'error', '' !== $result['hint'] ? $result['hint'] : $result['error'], $result['error'] . "\n" . $result['debug'] );
		return 2;
	}
	$error = empty( $input['activate'] ) ? '' : mlab_smtp_fallback_activate();
	if ( '' !== $error ) {
		mlab_smtp_flash( 'error', $error );
		return 3;
	}
	/* translators: %s: recipient address */
	mlab_smtp_flash( 'success', sprintf( __( 'Testmail an %s über den Ersatzweg versendet. Bitte prüfen Sie den Posteingang, auch den Spam-Ordner.', 'mlab-smtp' ), $to ) );
	return 3;
}

/**
 * Switches the fallback on, but only when it is tested and nothing changed since.
 *
 * @return string Error message, empty on success.
 */
function mlab_smtp_fallback_activate(): string {
	if ( mlab_smtp_is_locked( 'fallback_enabled' ) ) {
		return __( 'Der Ersatzweg ist in wp-config.php festgelegt. Ändern Sie zuerst die entsprechenden Konstanten.', 'mlab-smtp' );
	}
	if ( ! mlab_smtp_fallback_tested_answer()['tested'] ) {
		return __( 'Der Ersatzweg lässt sich erst einschalten, wenn eine aktuelle Testmail vom Ersatzweg angenommen wurde.', 'mlab-smtp' );
	}
	mlab_smtp_store( array( 'fallback_enabled' => 1 ) );
	return '';
}

/**
 * Step 3: the button that switches the fallback on.
 *
 * @return int Next step.
 */
function mlab_smtp_fallback_post_activate(): int {
	$error = mlab_smtp_fallback_activate();
	if ( '' !== $error ) {
		mlab_smtp_flash( 'error', $error );
	}
	return 3;
}
