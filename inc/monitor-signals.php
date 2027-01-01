<?php
/**
 * Meldungen an MomentumLab Monitor: nur Kennung und Anzahl, stündlich berechnet und bei Änderung angekündigt.
 * Ohne den Monitor geschieht nichts. Versand und Bericht dürfen an keinem Fehler hier scheitern.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

const MLAB_SMTP_SIGNALS_OPTION = 'mlab_smtp_signals';
const MLAB_SMTP_SIGNALS_HOOK   = 'mlab_smtp_hourly';

// Mails count as stuck when this many have waited longer than this, even if none is overdue.
const MLAB_SMTP_SIGNALS_WAITING_COUNT = 3;
const MLAB_SMTP_SIGNALS_WAITING_AFTER = HOUR_IN_SECONDS;

add_filter( 'mlab_mon_signals', 'mlab_smtp_signals_collect' );
add_action( MLAB_SMTP_SIGNALS_HOOK, 'mlab_smtp_signals_tick' );
add_action( 'admin_init', 'mlab_smtp_signals_schedule' );
add_action( MLAB_SMTP_CRON_HOOK, 'mlab_smtp_signals_schedule' );

/**
 * Current mail problems of this website. Reads only. An optional check (Pro) that fails is left out, so a disturbed
 * route is still reported.
 *
 * @param bool $volume_unknown Set to true only when the check of the number of mails (or of Pro) throws.
 * @return array<string, int> Code => count.
 */
function mlab_smtp_signals( bool &$volume_unknown = false ): array {
	$volume_unknown = false;
	// Mails do not leave the website as configured: nothing else matters then.
	if ( ! mlab_smtp_is_configured() || 'off' !== mlab_smtp_staging_status()['effective'] ) {
		return array( 'smtp_inactive' => 1 );
	}
	$signals = array();
	$route   = mlab_smtp_route_signal();
	if ( '' !== $route ) {
		$signals[ $route ] = max( 1, mlab_smtp_route_health_get()['fails'] );
	}
	$stalled = mlab_smtp_store_overdue( mlab_smtp_alerts_stalled_limit() );
	// With a disturbed route, waiting mails are a consequence of it, not a second problem.
	if ( $stalled < 1 && '' === $route ) {
		$waiting = mlab_smtp_store_waiting( time() - MLAB_SMTP_SIGNALS_WAITING_AFTER );
		$stalled = $waiting >= MLAB_SMTP_SIGNALS_WAITING_COUNT ? $waiting : 0;
	}
	if ( $stalled > 0 ) {
		$signals['smtp_queue_stalled'] = $stalled;
	}
	try {
		if ( ! mlab_smtp_pro_active() ) {
			return $signals;
		}
	} catch ( Throwable $e ) {
		$volume_unknown = true;
		return $signals;
	}
	// Each check on its own: one that fails must not take the other with it.
	try {
		$signals += mlab_smtp_signals_domain();
	} catch ( Throwable $e ) {
		unset( $e );
	}
	try {
		$signals += mlab_smtp_signals_volume();
	} catch ( Throwable $e ) {
		$volume_unknown = true;
	}
	return $signals;
}

/**
 * SMTP Pro: records of the sender domain.
 *
 * @return array<string, int> Code => count.
 */
function mlab_smtp_signals_domain(): array {
	$pairs   = array();
	$monitor = (array) get_option( MLAB_SMTP_MONITOR_OPTION, array() );
	foreach ( (array) ( $monitor['routes'] ?? array() ) as $entry ) {
		foreach ( (array) ( $entry['records'] ?? array() ) as $type => $record ) {
			if ( (int) ( $record['bad'] ?? 0 ) >= MLAB_SMTP_MONITOR_DAYS ) {
				// Both routes may use the same domain: count the record once.
				$pairs[ ( $entry['domain'] ?? '' ) . '|' . $type ] = true;
			}
		}
	}
	return $pairs ? array( 'smtp_domain_record' => count( $pairs ) ) : array();
}

/**
 * SMTP Pro: an unusual number of mails.
 *
 * @return array<string, int> Code => count.
 */
function mlab_smtp_signals_volume(): array {
	$signals = array();
	$counts  = mlab_smtp_volume_counts( time() );
	if ( null !== $counts ) {
		$stored   = get_option( MLAB_SMTP_SIGNALS_OPTION, array() );
		$baseline = mlab_smtp_volume_baseline( new DateTimeImmutable( 'today', wp_timezone() ) );
		if ( mlab_smtp_volume_is_high( $counts, $baseline, is_array( $stored ) && ! empty( $stored['volume'] ) ) ) {
			$signals['smtp_volume_high'] = max( 1, $counts['day'] );
		}
	}
	return $signals;
}

/**
 * Filter mlab_mon_signals: adds the own signals to those of other plugins.
 *
 * @param mixed $signals Signals collected so far.
 * @return mixed The input unchanged when collecting fails.
 */
function mlab_smtp_signals_collect( $signals ) {
	try {
		$own = mlab_smtp_signals();
		return is_array( $signals ) ? array_merge( $signals, $own ) : $own;
	} catch ( Throwable $e ) {
		return $signals;
	}
}

/**
 * Plans the hourly run while the monitor is there (admin_init and the daily job).
 */
function mlab_smtp_signals_schedule(): void {
	try {
		if ( function_exists( 'mlab_mon_report_soon' ) && ! wp_next_scheduled( MLAB_SMTP_SIGNALS_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', MLAB_SMTP_SIGNALS_HOOK );
		}
	} catch ( Throwable $e ) {
		unset( $e ); // The next admin request tries again.
	}
}

/**
 * Hourly run: remembers the signals and announces a change of the codes. A new count alone is not a change.
 */
function mlab_smtp_signals_tick(): void {
	try {
		if ( ! function_exists( 'mlab_mon_report_soon' ) ) {
			wp_unschedule_hook( MLAB_SMTP_SIGNALS_HOOK );
			delete_option( MLAB_SMTP_SIGNALS_OPTION ); // Old codes and flag must not count after a reinstall.
			return;
		}
		$volume_unknown = false;
		$signals        = mlab_smtp_signals( $volume_unknown );
		$codes          = array_keys( $signals );
		sort( $codes );
		$stored = get_option( MLAB_SMTP_SIGNALS_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$known  = (array) ( $stored['codes'] ?? array() );
		update_option(
			MLAB_SMTP_SIGNALS_OPTION,
			array(
				'codes'  => $codes,
				// Keeps the warning active until the numbers are clearly down again.
				'volume' => $volume_unknown ? ! empty( $stored['volume'] ) : isset( $signals['smtp_volume_high'] ),
			),
			false
		);
		if ( $codes !== $known ) {
			do_action( 'mlab_mon_signals_changed' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of MomentumLab Monitor.
		}
	} catch ( Throwable $e ) {
		unset( $e ); // The next run tries again.
	}
}
