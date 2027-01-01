<?php
/**
 * Gesundheitsprüfungen für die Übersicht.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds one check row.
 *
 * @param string $level  ok, warn or bad.
 * @param string $title  Short title.
 * @param string $text   Explanation, says what to do.
 * @param string $label  Label of the action link, empty for none.
 * @param string $url    Target of the action link.
 * @return array{level:string, title:string, text:string, action_label:string, action_url:string}
 */
function mlab_smtp_health_row( string $level, string $title, string $text, string $label = '', string $url = '' ): array {
	return array(
		'level'        => $level,
		'title'        => $title,
		'text'         => $text,
		'action_label' => $label,
		'action_url'   => $url,
	);
}

/**
 * All health checks of the current configuration. Empty while the plugin is not set up.
 *
 * @return array<int, array{level:string, title:string, text:string, action_label:string, action_url:string}>
 */
function mlab_smtp_health_checks(): array {
	if ( ! mlab_smtp_is_configured() ) {
		return array();
	}
	mlab_smtp_health_engine( true );
	$checks = array_merge( array( mlab_smtp_health_connection() ), mlab_smtp_health_setup_checks(), array( mlab_smtp_health_fallback(), mlab_smtp_health_queue(), mlab_smtp_health_unclear(), mlab_smtp_health_failed() ) );
	return array_values( array_filter( $checks ) );
}

/**
 * Checks of the set-up only: credentials, sender domain, notification, encryption. The overview shows the state of the
 * routes and the queue itself. Some of these checks ask DNS or the provider, so no page may wait for them.
 *
 * @return array<int, array{level:string, title:string, text:string, action_label:string, action_url:string}>
 */
function mlab_smtp_health_setup_checks(): array {
	if ( ! mlab_smtp_is_configured() ) {
		return array();
	}
	$def    = mlab_smtp_provider_def( (string) mlab_smtp_get( 'provider' ) );
	$checks = array( mlab_smtp_health_credentials() );
	foreach ( (array) ( $def['health'] ?? array() ) as $check ) {
		$checks[] = call_user_func( $check );
	}
	if ( false !== ( $def['spf'] ?? '' ) ) {
		$checks[] = mlab_smtp_health_spf();
	}
	array_push( $checks, mlab_smtp_health_dmarc(), mlab_smtp_health_notify(), mlab_smtp_health_fallback_security() );
	return array_values( array_filter( $checks ) );
}

/**
 * URL of the wizard step with the connection data, where a secret and its expiry date are entered.
 */
function mlab_smtp_health_connect_url(): string {
	return mlab_smtp_wizard_url( 2, (string) mlab_smtp_get( 'provider' ) );
}

/**
 * Check: last known state of the connection.
 *
 * @return array
 */
function mlab_smtp_health_connection(): array {
	$status = mlab_smtp_status();
	$levels = array(
		'ok'   => 'ok',
		'warn' => 'warn',
		'bad'  => 'bad',
	);
	$text   = '' !== $status['text'] ? $status['text'] : __( 'Der letzte Versand war erfolgreich.', 'mlab-smtp' );
	return mlab_smtp_health_row( $levels[ $status['state'] ] ?? 'warn', __( 'Verbindung', 'mlab-smtp' ), $text, 'ok' === $status['state'] ? '' : __( 'Verbindung prüfen', 'mlab-smtp' ), 'ok' === $status['state'] ? '' : mlab_smtp_health_connect_url() );
}

/**
 * Check: stored secrets that can no longer be decrypted (salts changed) or required fields that are missing.
 *
 * @return array|null Row, null when all secrets are readable.
 */
function mlab_smtp_health_credentials(): ?array {
	foreach ( mlab_smtp_secret_keys() as $key ) {
		if ( ! mlab_smtp_is_locked( $key ) && mlab_smtp_secret_unreadable( $key ) ) {
			return mlab_smtp_health_row( 'bad', __( 'Zugangsdaten nicht lesbar', 'mlab-smtp' ), __( 'Gespeicherte Passwörter oder Schlüssel können nicht mehr entschlüsselt werden, zum Beispiel nach einem Wechsel der WordPress-Schlüssel. Bitte geben Sie sie in den Einstellungen neu ein.', 'mlab-smtp' ), __( 'Einstellungen öffnen', 'mlab-smtp' ), mlab_smtp_settings_url( 'encryption' ) );
		}
	}
	if ( ! mlab_smtp_has_credentials() ) {
		return mlab_smtp_health_row( 'bad', __( 'Zugangsdaten fehlen', 'mlab-smtp' ), mlab_smtp_credentials_error(), __( 'Assistent öffnen', 'mlab-smtp' ), mlab_smtp_page_url( array( 'view' => 'wizard' ) ) );
	}
	return null;
}

/**
 * Check: expiry of the Microsoft 365 secret (registry entry «health» of Microsoft 365).
 *
 * @return array
 */
function mlab_smtp_health_secret_expiry(): array {
	$title = __( 'Ablauf des Client-Secrets', 'mlab-smtp' );
	$label = __( 'Datum eintragen', 'mlab-smtp' );
	$days  = mlab_smtp_secret_days_left();
	if ( null === $days ) {
		return mlab_smtp_health_row( 'warn', $title, __( 'Das Ablaufdatum ist nicht erfasst. Tragen Sie es ein, damit Sie 30 Tage vorher erinnert werden. Sie finden es in Microsoft Entra unter «Zertifikate & Geheimnisse».', 'mlab-smtp' ), $label, mlab_smtp_health_connect_url() );
	}
	if ( $days < 0 ) {
		return mlab_smtp_health_row( 'bad', $title, __( 'Das Secret ist abgelaufen. Erstellen Sie in Microsoft Entra ein neues und tragen Sie es ein.', 'mlab-smtp' ), __( 'Secret erneuern', 'mlab-smtp' ), mlab_smtp_health_connect_url() );
	}
	if ( $days <= 30 ) {
		/* translators: %d: number of days */
		return mlab_smtp_health_row( 'warn', $title, sprintf( _n( 'Das Secret läuft in %d Tag ab. Erstellen Sie rechtzeitig ein neues.', 'Das Secret läuft in %d Tagen ab. Erstellen Sie rechtzeitig ein neues.', $days, 'mlab-smtp' ), $days ), __( 'Secret erneuern', 'mlab-smtp' ), mlab_smtp_health_connect_url() );
	}
	/* translators: %d: number of days */
	return mlab_smtp_health_row( 'ok', $title, sprintf( __( 'Das Secret ist noch %d Tage gültig.', 'mlab-smtp' ), $days ) );
}

/**
 * Check: Google app in test mode, the refresh token expires after 7 days (registry entry «health» of Google).
 *
 * @return array
 */
function mlab_smtp_health_google(): array {
	$title = __( 'Google-Zugriff', 'mlab-smtp' );
	if ( false !== stripos( (string) mlab_smtp_state_get()['last_error'], 'invalid_grant' ) ) {
		return mlab_smtp_health_row(
			'bad',
			$title,
			mlab_smtp_explain_error( 'invalid_grant' ),
			__( 'Neu verbinden', 'mlab-smtp' ),
			mlab_smtp_page_url(
				array(
					'view'     => 'wizard',
					'step'     => 2,
					'provider' => 'google',
				)
			)
		);
	}
	return mlab_smtp_health_row( 'ok', $title, __( 'Verbunden. Die Google-App muss in der Google Cloud Console auf «In Produktion» stehen, sonst läuft der Zugriff nach 7 Tagen ab.', 'mlab-smtp' ) );
}

/**
 * Domain whose DNS records are checked: the sender domain, otherwise the site's admin e-mail domain.
 */
function mlab_smtp_health_domain(): string {
	$domain = mlab_smtp_domain_of( (string) mlab_smtp_get( 'from_email' ) );
	return '' !== $domain ? $domain : mlab_smtp_domain_of( (string) get_option( 'admin_email' ) );
}

/**
 * TXT records of a host as plain strings.
 *
 * @param string $host Host name.
 * @return string[]|null Strings, null when the lookup is not possible.
 */
function mlab_smtp_health_txt( string $host ): ?array {
	$records = mlab_smtp_dns_lookup( $host, DNS_TXT );
	if ( null === $records ) {
		return null;
	}
	return array_map(
		static function ( array $record ): string {
			return (string) ( $record['txt'] ?? '' );
		},
		$records
	);
}

/**
 * Check: sender domain at Resend (registry entry «health» of Resend). Resend keeps its SPF record on its own
 * subdomain, which is why its registry entry skips the SPF check of the main domain.
 *
 * @return array|null Row, null when there is nothing to say.
 */
function mlab_smtp_health_resend(): ?array {
	$title = __( 'Resend-Domain', 'mlab-smtp' );
	$state = mlab_smtp_resend_domain_state( mlab_smtp_resend_sender_domain() );
	$text  = mlab_smtp_resend_state_text( $state );
	if ( '' === $text['message'] ) {
		return null;
	}
	$level = 'info' === $text['level'] ? 'ok' : $text['level'];
	$line  = $text['title'] . ': ' . $text['message'];
	if ( 'ok' === $level ) {
		return mlab_smtp_health_row( 'ok', $title, $line );
	}
	return mlab_smtp_health_row( $level, $title, $line, __( 'Domain prüfen', 'mlab-smtp' ), mlab_smtp_wizard_url( 3, 'resend' ) );
}

/**
 * Check: SPF record of the sender domain.
 *
 * @return array
 */
function mlab_smtp_health_spf(): array {
	$title  = __( 'SPF-Eintrag', 'mlab-smtp' );
	$domain = mlab_smtp_health_domain();
	$txt    = mlab_smtp_health_txt( $domain );
	if ( null === $txt ) {
		return mlab_smtp_health_row( 'warn', $title, __( 'Der SPF-Eintrag konnte nicht geprüft werden, weil die DNS-Abfrage auf diesem Server nicht möglich ist. Prüfen Sie ihn bei Ihrem Domain-Anbieter.', 'mlab-smtp' ) );
	}
	$spf = array_values( array_filter( $txt, static fn( string $t ): bool => 0 === stripos( $t, 'v=spf1' ) ) );
	if ( ! $spf ) {
		/* translators: %s: domain */
		return mlab_smtp_health_row( 'bad', $title, sprintf( __( 'Für %s gibt es keinen SPF-Eintrag. Ohne ihn landen Mails eher im Spam. Ergänzen Sie ihn bei Ihrem Domain-Anbieter als TXT-Eintrag.', 'mlab-smtp' ), $domain ) );
	}
	$needle = (string) ( mlab_smtp_provider_def( (string) mlab_smtp_get( 'provider' ) )['spf'] ?? '' );
	if ( '' !== $needle && false === stripos( $spf[0], $needle ) ) {
		/* translators: %s: SPF include to add */
		return mlab_smtp_health_row( 'warn', $title, sprintf( __( 'Der SPF-Eintrag erlaubt Ihren Anbieter noch nicht. Ergänzen Sie «%s» im bestehenden Eintrag.', 'mlab-smtp' ), $needle ) );
	}
	return mlab_smtp_health_row( 'ok', $title, __( 'Der SPF-Eintrag ist vorhanden.', 'mlab-smtp' ) );
}

/**
 * Check: DMARC record of the sender domain.
 *
 * @return array
 */
function mlab_smtp_health_dmarc(): array {
	$title  = __( 'DMARC-Eintrag', 'mlab-smtp' );
	$domain = mlab_smtp_health_domain();
	$txt    = mlab_smtp_health_txt( '_dmarc.' . $domain );
	$org    = mlab_smtp_organization_domain( $domain );
	if ( array() === $txt && ! in_array( $org, array( '', $domain ), true ) ) {
		$txt = mlab_smtp_health_txt( '_dmarc.' . $org ); // A subdomain follows the policy of its organisation.
	}
	if ( null === $txt ) {
		return mlab_smtp_health_row( 'warn', $title, __( 'Der DMARC-Eintrag konnte nicht geprüft werden, weil die DNS-Abfrage auf diesem Server nicht möglich ist. Prüfen Sie ihn bei Ihrem Domain-Anbieter.', 'mlab-smtp' ) );
	}
	foreach ( $txt as $record ) {
		if ( 0 === stripos( $record, 'v=DMARC1' ) ) {
			return mlab_smtp_health_row( 'ok', $title, __( 'Der DMARC-Eintrag ist vorhanden.', 'mlab-smtp' ) );
		}
	}
	return mlab_smtp_health_row( 'warn', $title, __( 'Es gibt keinen DMARC-Eintrag. Er schützt Ihre Domain vor Missbrauch und verbessert die Zustellung. Ergänzen Sie bei Ihrem Domain-Anbieter einen TXT-Eintrag für _dmarc.', 'mlab-smtp' ) );
}

/**
 * Check: notifications.
 *
 * @return array
 */
function mlab_smtp_health_notify(): array {
	$title = __( 'Benachrichtigung', 'mlab-smtp' );
	if ( mlab_smtp_get( 'notify_enabled' ) ) {
		/* translators: %s: e-mail address */
		return mlab_smtp_health_row( 'ok', $title, sprintf( __( 'Bei Störungen wird %s benachrichtigt.', 'mlab-smtp' ), mlab_smtp_notify_recipient() ) );
	}
	return mlab_smtp_health_row( 'warn', $title, __( 'Die Benachrichtigung ist ausgeschaltet. Sie erfahren dann nicht, wenn Mails nicht mehr ankommen.', 'mlab-smtp' ), __( 'Einschalten', 'mlab-smtp' ), mlab_smtp_settings_url( 'notify' ) );
}

/**
 * Check: fallback route.
 *
 * @return array
 */
function mlab_smtp_health_fallback(): array {
	$title  = __( 'Ersatzweg', 'mlab-smtp' );
	$answer = mlab_smtp_fallback_tested_answer();
	$next   = mlab_smtp_fallback_next_step();
	if ( ! mlab_smtp_fallback_filled() ) {
		return mlab_smtp_health_row( 'warn', $title, __( 'Es ist kein Ersatzweg eingerichtet. Fällt der Hauptweg aus, gehen Mails verloren. Empfohlen: ein zweiter Mailserver.', 'mlab-smtp' ), $next['label'], $next['url'] );
	}
	if ( $answer['tested'] && $answer['enabled'] ) {
		return mlab_smtp_health_row( 'ok', $title, __( 'Getestet: Fällt der Hauptweg aus, stellt der Ersatzweg die Mails zu.', 'mlab-smtp' ) );
	}
	return mlab_smtp_health_row( 'warn', $title, $answer['label'] . '. ' . $answer['text'], $next['label'], $next['url'] );
}

/**
 * Text that says why an unencrypted SMTP connection is a problem.
 */
function mlab_smtp_insecure_text(): string {
	return __( 'Ohne Verschlüsselung gehen Passwort und Mailinhalt im Klartext über das Netz und können mitgelesen werden. Wählen Sie «STARTTLS» (Port 587) oder «SSL/TLS» (Port 465). Das Zertifikat des Servers wird dabei immer geprüft.', 'mlab-smtp' );
}

/**
 * Check: the own mail server is used without encryption (registry entry «health» of the mail server).
 *
 * @return array|null Row, null when the connection is encrypted.
 */
function mlab_smtp_health_smtp_security(): ?array {
	if ( 'none' !== (string) mlab_smtp_get( 'smtp_secure' ) ) {
		return null;
	}
	return mlab_smtp_health_row( 'bad', __( 'Unverschlüsselte Verbindung', 'mlab-smtp' ), mlab_smtp_insecure_text(), __( 'Verbindung ändern', 'mlab-smtp' ), mlab_smtp_wizard_url( 2, 'smtp' ) );
}

/**
 * Check: the fallback mail server is used without encryption.
 *
 * @return array|null Row, null when there is nothing to warn about.
 */
function mlab_smtp_health_fallback_security(): ?array {
	if ( ! mlab_smtp_get( 'fallback_enabled' ) || 'smtp' !== (string) mlab_smtp_get( 'fb_provider' ) || 'none' !== (string) mlab_smtp_get( 'fb_smtp_secure' ) ) {
		return null;
	}
	return mlab_smtp_health_row( 'bad', __( 'Ersatzweg ohne Verschlüsselung', 'mlab-smtp' ), mlab_smtp_insecure_text(), __( 'Ersatzweg ändern', 'mlab-smtp' ), mlab_smtp_fallback_url( 1 ) );
}

/**
 * Summary of the delivery engine, once per list of checks. Null when the tables are not available.
 *
 * @param bool $fresh True to read it again.
 */
function mlab_smtp_health_engine( bool $fresh = false ): ?array {
	static $summary = false;
	if ( $fresh || false === $summary ) {
		$summary = function_exists( 'mlab_smtp_engine_summary' ) && mlab_smtp_engine_store_ready() ? mlab_smtp_engine_summary() : null;
	}
	return $summary;
}

/**
 * Check: the queue does not move (the oldest due message waited more than 10 minutes). Shows the cron state.
 *
 * @return array|null Row, null when nothing is stuck.
 */
function mlab_smtp_health_queue(): ?array {
	$sum = mlab_smtp_health_engine();
	if ( ! $sum || ! $sum['stale'] ) {
		return null;
	}
	$text = sprintf(
		/* translators: 1: minutes, 2: cron explanation */
		__( 'Die älteste fällige Nachricht wartet seit %1$d Minuten. %2$s', 'mlab-smtp' ),
		(int) floor( $sum['oldest_wait'] / MINUTE_IN_SECONDS ),
		$sum['cron_text']
	);
	return mlab_smtp_health_row( 'warn', __( 'Warteschlange staut sich', 'mlab-smtp' ), $text, __( 'Protokoll öffnen', 'mlab-smtp' ), mlab_smtp_page_url( array( 'view' => 'log' ) ) );
}

/**
 * Check: messages whose delivery status is unclear.
 *
 * @return array|null Row, null when there are none.
 */
function mlab_smtp_health_unclear(): ?array {
	$count = (int) ( mlab_smtp_health_engine()['unclear'] ?? 0 );
	if ( $count < 1 ) {
		return null;
	}
	/* translators: %d: number of messages */
	$text = sprintf( _n( '%d Nachricht hat einen unklaren Versandstatus: Der Anbieter hat möglicherweise angenommen. Sie wird nicht automatisch erneut gesendet.', '%d Nachrichten haben einen unklaren Versandstatus: Der Anbieter hat möglicherweise angenommen. Sie werden nicht automatisch erneut gesendet.', $count, 'mlab-smtp' ), $count );
	return mlab_smtp_health_row( 'warn', __( 'Versandstatus unklar', 'mlab-smtp' ), $text, __( 'Protokoll öffnen', 'mlab-smtp' ), mlab_smtp_page_url( array( 'view' => 'log' ) ) );
}

/**
 * Check: messages that failed for good.
 *
 * @return array|null Row, null when there are none.
 */
function mlab_smtp_health_failed(): ?array {
	$count = (int) ( mlab_smtp_health_engine()['failed'] ?? 0 );
	if ( $count < 1 ) {
		return null;
	}
	/* translators: %d: number of messages */
	$text = sprintf( _n( '%d Nachricht konnte endgültig nicht zugestellt werden.', '%d Nachrichten konnten endgültig nicht zugestellt werden.', $count, 'mlab-smtp' ), $count );
	return mlab_smtp_health_row( 'warn', __( 'Endgültige Fehler', 'mlab-smtp' ), $text, __( 'Protokoll öffnen', 'mlab-smtp' ), mlab_smtp_page_url( array( 'view' => 'log' ) ) );
}
