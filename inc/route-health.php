<?php
/**
 * Zustand des Hauptwegs: Er wird nach jedem Versand nachgeführt und zeigt, ob der Hauptweg gestört ist.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

const MLAB_SMTP_ROUTE_HEALTH_OPTION = 'mlab_smtp_route_health';

// A route fault with a planned retry counts once it has lasted this long.
const MLAB_SMTP_ROUTE_HEALTH_GRACE = 30 * MINUTE_IN_SECONDS;
// This many refused mails without an accepted one in between count as a fault.
const MLAB_SMTP_ROUTE_HEALTH_REJECTS = 3;
// Refused mails are forgotten this long after the last one.
const MLAB_SMTP_ROUTE_HEALTH_REJECT_TTL = 7 * DAY_IN_SECONDS;

/**
 * True when a failure says that the route itself does not work (connection, sign-in, provider down), false when it may
 * be about this one mail. The first matching rule decides.
 *
 * @param array $info Facts about the failure (see Mlab_Smtp_Route_Error).
 */
function mlab_smtp_route_is_fault( array $info ): bool {
	if ( ! empty( $info['route_fault'] ) ) {
		return true;
	}
	if ( ! empty( $info['local_failure'] ) ) {
		return false;
	}
	if ( ! empty( $info['smtp_phase'] ) ) {
		return 'connect' === $info['smtp_phase'];
	}
	$status = (int) ( $info['http_status'] ?? 0 );
	return ! empty( $info['transport'] ) || in_array( $status, array( 401, 403, 408, 425, 429 ), true ) || $status >= 500;
}

/**
 * Stored health of the main route, merged with its defaults.
 *
 * @return array{fails:int, fault_since:int, final:bool, rejected:string[], last_reject:int, backup:bool}
 */
function mlab_smtp_route_health_get(): array {
	$stored = get_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, array() );
	$stored = is_array( $stored ) ? $stored : array();
	return array(
		'fails'       => (int) ( $stored['fails'] ?? 0 ),
		'fault_since' => (int) ( $stored['fault_since'] ?? 0 ),
		'final'       => ! empty( $stored['final'] ),
		'rejected'    => array_values( array_filter( (array) ( $stored['rejected'] ?? array() ), 'is_string' ) ),
		'last_reject' => (int) ( $stored['last_reject'] ?? 0 ),
		'backup'      => ! empty( $stored['backup'] ),
	);
}

/**
 * Takes in the results of one send. Never throws: sending must not depend on it.
 *
 * @param array[]  $results Results per route tried (route, class, info).
 * @param array    $msg     Message context (track, mode, uuid).
 * @param int|null $now     Current time (tests).
 */
function mlab_smtp_route_health_observe( array $results, array $msg, ?int $now = null ): void {
	try {
		if ( empty( $msg['track'] ) || ! $results ) {
			return;
		}
		$now      = $now ?? time();
		$before   = mlab_smtp_route_signal( $now );
		$last     = (array) end( $results );
		$accepted = 'accepted' === $last['class'];
		$backup   = $accepted && 'fallback' === $last['route'];
		$main     = null;
		foreach ( $results as $result ) {
			if ( 'primary' === $result['route'] ) {
				$main = $result;
				break;
			}
		}
		$health = mlab_smtp_route_health_get();
		if ( null === $main ) {
			if ( $health['fails'] > 0 ) {
				$health['backup'] = $backup;
				update_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, $health, false );
				mlab_smtp_route_health_announce( $before, $now );
			}
			return;
		}
		if ( 'accepted' === $main['class'] ) {
			// Always ask the database: what this request has cached may miss a fault that another one stored.
			delete_option( MLAB_SMTP_ROUTE_HEALTH_OPTION );
			// Announces only what this request knows to have changed, the hourly run covers the rest.
			mlab_smtp_route_health_announce( $before, $now );
			return;
		}
		if ( in_array( $main['class'], array( 'unclear', 'partial' ), true ) ) {
			return;
		}
		++$health['fails'];
		$health['backup'] = $backup;
		if ( mlab_smtp_route_is_fault( (array) $main['info'] ) ) {
			$health['fault_since'] = $health['fault_since'] ? $health['fault_since'] : $now;
			$health['final']       = $health['final'] || ! mlab_smtp_route_retry_planned( $main['class'], $accepted, (string) ( $msg['mode'] ?? '' ) );
		} else {
			if ( $now - $health['last_reject'] > MLAB_SMTP_ROUTE_HEALTH_REJECT_TTL ) {
				$health['rejected'] = array();
			}
			$uuid = (string) ( $msg['uuid'] ?? '' );
			if ( ! in_array( $uuid, $health['rejected'], true ) ) {
				$health['rejected'][] = $uuid;
				$health['rejected']   = array_slice( $health['rejected'], -MLAB_SMTP_ROUTE_HEALTH_REJECTS );
			}
			$health['last_reject'] = $now;
		}
		update_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, $health, false );
		mlab_smtp_route_health_announce( $before, $now );
	} catch ( Throwable $e ) {
		unset( $e ); // The health record is an extra: the mail has its own result.
	}
}

/**
 * Announces to MomentumLab Monitor, when it is there, that the verdict about the main route changed.
 *
 * @param string $before Verdict before the change.
 * @param int    $now    Current time.
 */
function mlab_smtp_route_health_announce( string $before, int $now ): void {
	if ( mlab_smtp_route_signal( $now ) !== $before ) {
		do_action( 'mlab_mon_signals_changed' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of MomentumLab Monitor.
	}
}

/**
 * True when this mail will be tried again later, so a short outage may pass unnoticed.
 *
 * @param string $kind     Class of the result of the main route.
 * @param bool   $accepted True when any route accepted the mail.
 * @param string $mode     sync or queued.
 */
function mlab_smtp_route_retry_planned( string $kind, bool $accepted, string $mode ): bool {
	if ( 'temporary' !== $kind || $accepted || (int) mlab_smtp_get( 'max_attempts' ) < 2 ) {
		return false;
	}
	return 'queued' === $mode || ( mlab_smtp_get( 'retry_in_background' ) && ! mlab_smtp_flag( 'force' ) );
}

/**
 * Current verdict about the main route.
 *
 * @param int|null $now Current time (tests).
 * @return string Empty when it works, smtp_fallback_active when the fallback delivers, otherwise smtp_send_failing.
 */
function mlab_smtp_route_signal( ?int $now = null ): string {
	$now    = $now ?? time();
	$health = mlab_smtp_route_health_get();
	$fault  = $health['fault_since'] > 0 && ( $health['final'] || $now - $health['fault_since'] >= MLAB_SMTP_ROUTE_HEALTH_GRACE );
	$series = count( $health['rejected'] ) >= MLAB_SMTP_ROUTE_HEALTH_REJECTS && $now - $health['last_reject'] <= MLAB_SMTP_ROUTE_HEALTH_REJECT_TTL;
	if ( ! $fault && ! $series ) {
		return '';
	}
	return $health['backup'] ? 'smtp_fallback_active' : 'smtp_send_failing';
}
