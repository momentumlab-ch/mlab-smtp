<?php
/**
 * SMTP Pro: checks the sender domain once a day and reports a record that was fine and is now missing or wrong.
 * Delivery never depends on the result.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

const MLAB_SMTP_MONITOR_OPTION = 'mlab_smtp_monitor';
// Days in a row a record must be wrong before a mail goes out. One bad day may be a short DNS outage.
const MLAB_SMTP_MONITOR_DAYS = 2;

// After the log was trimmed (10): that must not depend on DNS answers.
add_action( MLAB_SMTP_CRON_HOOK, 'mlab_smtp_monitor_run', 15 );

/**
 * True when the background functions of Pro may run: licensed, set up, and not a copy of the website.
 */
function mlab_smtp_pro_active(): bool {
	return mlab_smtp_has_pro() && mlab_smtp_is_configured() && 'off' === mlab_smtp_staging_status()['effective'];
}

/**
 * Routes that deliver: the main route and an active backup route.
 *
 * @return string[]
 */
function mlab_smtp_active_routes(): array {
	return mlab_smtp_fallback_ready() ? array( 'primary', 'fallback' ) : array( 'primary' );
}

/**
 * Judgement of one record in a domain report.
 *
 * @param string $status Status from mlab_smtp_domain_report().
 * @return string ok, bad or unknown (for example DNS did not answer).
 */
function mlab_smtp_domain_verdict( string $status ): string {
	$verdicts = array(
		'found'             => 'ok',
		'provider_verified' => 'ok',
		'missing'           => 'bad',
		'warning'           => 'bad',
	);
	return $verdicts[ $status ] ?? 'unknown';
}

/**
 * Daily check of the main route and of an active backup route. Checks less than 20 hours apart count once: WP-Cron
 * runs late on a quiet website, so two runs can follow each other closely.
 */
function mlab_smtp_monitor_run(): void {
	if ( ! mlab_smtp_pro_active() ) {
		return;
	}
	$state = (array) get_option( MLAB_SMTP_MONITOR_OPTION, array() );
	if ( time() - (int) ( $state['checked_at'] ?? 0 ) < 20 * HOUR_IN_SECONDS ) {
		return;
	}
	$routes = array();
	foreach ( mlab_smtp_active_routes() as $route ) {
		$routes[ $route ] = mlab_smtp_monitor_route( $route, (array) ( $state['routes'][ $route ] ?? array() ) );
	}
	$state = array(
		'checked_at' => time(),
		'routes'     => $routes,
	);
	update_option( MLAB_SMTP_MONITOR_OPTION, $state, false );
	if ( mlab_smtp_get( 'notify_enabled' ) ) {
		mlab_smtp_monitor_notify( $state );
	}
}

/**
 * Checks one route and continues its history. Another provider, domain or selector starts a new
 * history, a new password does not.
 *
 * @param string $route primary or fallback.
 * @param array  $known Stored history of the route.
 * @return array{key:string, domain:string, records:array<string, array{bad:int, reported:bool}>}
 */
function mlab_smtp_monitor_route( string $route, array $known ): array {
	mlab_smtp_domain_recheck( $route, false );
	$report  = (array) mlab_smtp_domain_last_report( $route );
	$prefix  = 'fallback' === $route ? 'fb_' : '';
	$key     = implode( '|', array( mlab_smtp_get( $prefix . 'provider' ), $report['domain'] ?? '', mlab_smtp_get( $prefix . 'dkim_selector' ) ) );
	$records = ( $known['key'] ?? '' ) === $key ? (array) $known['records'] : array();
	foreach ( array( 'SPF', 'DKIM', 'DMARC' ) as $type ) {
		$verdict = mlab_smtp_domain_verdict( (string) ( $report[ $type ] ?? '' ) );
		if ( 'ok' === $verdict ) {
			$records[ $type ] = array(
				'bad'      => 0,
				'reported' => $records[ $type ]['reported'] ?? false,
			);
		} elseif ( 'bad' === $verdict && isset( $records[ $type ] ) ) {
			++$records[ $type ]['bad'];
		}
	}
	return array(
		'key'     => $key,
		'domain'  => (string) ( $report['domain'] ?? '' ),
		'records' => $records,
	);
}

/**
 * Sends the warning and the all-clear that are due. What could not be sent stays due for the next day.
 *
 * @param array $state Current state.
 */
function mlab_smtp_monitor_notify( array $state ): void {
	foreach ( array( true, false ) as $warning ) {
		$lines = array();
		$due   = array();
		foreach ( $state['routes'] as $route => $entry ) {
			foreach ( $entry['records'] as $type => $record ) {
				if ( $warning === $record['reported'] || ( $warning ? $record['bad'] < MLAB_SMTP_MONITOR_DAYS : $record['bad'] > 0 ) ) {
					continue;
				}
				$due[]   = array( $route, $type );
				$lines[] = $entry['domain'] . ': ' . mlab_smtp_monitor_record_text( $type );
			}
		}
		if ( ! $due || ! mlab_smtp_monitor_send( $warning, array_unique( $lines ) ) ) {
			continue;
		}
		foreach ( $due as list( $route, $type ) ) {
			$state['routes'][ $route ]['records'][ $type ]['reported'] = $warning;
		}
		update_option( MLAB_SMTP_MONITOR_OPTION, $state, false );
	}
}

/**
 * Record with its purpose in plain words.
 *
 * @param string $type SPF, DKIM or DMARC.
 */
function mlab_smtp_monitor_record_text( string $type ): string {
	$texts = array(
		'SPF'   => __( 'SPF (erlaubt Ihrem Mailanbieter den Versand)', 'mlab-smtp' ),
		'DKIM'  => __( 'DKIM (bestätigt, dass Mails wirklich von Ihnen stammen)', 'mlab-smtp' ),
		'DMARC' => __( 'DMARC (sagt Empfängern, was mit gefälschten Mails geschehen soll)', 'mlab-smtp' ),
	);
	return $texts[ $type ];
}

/**
 * Sends the warning or the all-clear.
 *
 * @param bool     $warning True for the warning, false for the all-clear.
 * @param string[] $lines   Affected records.
 */
function mlab_smtp_monitor_send( bool $warning, array $lines ): bool {
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$list = '- ' . implode( "\n- ", $lines );
	if ( ! $warning ) {
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Absender-Domain: Eintrag wieder in Ordnung', 'mlab-smtp' ), $site );
		return mlab_smtp_send_notification( $subject, __( 'Diese Einträge sind wieder in Ordnung. Sie müssen nichts tun.', 'mlab-smtp' ) . "\n\n" . $list, false );
	}
	$body = array(
		__( 'Bei Ihrer Absender-Domain fehlt ein Eintrag oder er ist fehlerhaft:', 'mlab-smtp' ),
		$list,
		__( 'Ihre Website versendet weiterhin Mails. Sie können aber im Spam landen oder abgelehnt werden.', 'mlab-smtp' ),
		__( 'Was zu tun ist: Prüfen Sie bei Ihrem DNS-Anbieter (meist dort, wo die Domain registriert ist), ob der Eintrag geändert oder gelöscht wurde, und stellen Sie ihn wieder her. Sobald er wieder stimmt, erhalten Sie eine Entwarnung.', 'mlab-smtp' ),
		__( 'Details finden Sie hier:', 'mlab-smtp' ) . ' ' . mlab_smtp_settings_url( 'domain' ),
	);
	/* translators: %s: site name */
	return mlab_smtp_send_notification( sprintf( __( '[%s] Absender-Domain: Eintrag fehlt oder ist fehlerhaft', 'mlab-smtp' ), $site ), implode( "\n\n", $body ), false );
}
