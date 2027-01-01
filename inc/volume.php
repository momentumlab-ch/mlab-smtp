<?php
/**
 * Mengenregel: Wann sind es ungewöhnlich viele Mails? Vergleichswerte aus den Tagessummen, Anzahl aus dem Protokoll.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

/**
 * The numbers of the rule, in one place.
 *
 * Keys: days are the calendar days compared with. learn_days is the number of days with numbers needed before the
 * comparison counts, until then only learn_max in 24 hours. With day_min, day_median and day_peak, 24 hours must reach
 * the minimum and this multiple of the median, and exceed this multiple of the busiest day. With hour_min, 60 minutes
 * must reach it and exceed the busiest day. With clear_below and clear_median, an active warning ends below this number
 * or at this multiple of the median.
 *
 * @return array<string, int|float>
 */
function mlab_smtp_volume_limits(): array {
	$defaults = array(
		'days'         => 35,
		'learn_days'   => 14,
		'learn_max'    => 200,
		'day_min'      => 50,
		'day_median'   => 5,
		'day_peak'     => 1.5,
		'hour_min'     => 30,
		'clear_below'  => 30,
		'clear_median' => 2,
	);
	/**
	 * Changes the limits of the warning about an unusual number of mails.
	 *
	 * @param array $defaults Limits by name.
	 */
	return array_merge( $defaults, (array) apply_filters( 'mlab_smtp_volume_limits', $defaults ) );
}

/**
 * What is usual for this site: the stored daily sums (sent plus problems) of the days before today.
 *
 * @param DateTimeImmutable $today Start of the current day in the time zone of the website.
 * @return array{days:int, median:float, peak:int} days is the number of days with numbers.
 */
function mlab_smtp_volume_baseline( DateTimeImmutable $today ): array {
	$first  = $today->modify( '-' . (int) mlab_smtp_volume_limits()['days'] . ' days' )->format( 'Y-m-d' );
	$end    = $today->format( 'Y-m-d' );
	$totals = array();
	foreach ( (array) get_option( MLAB_SMTP_DAYS_OPTION, array() ) as $date => $sums ) {
		if ( (string) $date >= $first && (string) $date < $end && is_numeric( $sums[0] ?? null ) && is_numeric( $sums[1] ?? null ) ) {
			$totals[] = (int) $sums[0] + (int) $sums[1];
		}
	}
	sort( $totals );
	$days = count( $totals );
	return array(
		'days'   => $days,
		// Even number of days: the mean of the two middle values.
		'median' => $days ? (float) ( $totals[ intdiv( $days - 1, 2 ) ] + $totals[ intdiv( $days, 2 ) ] ) / 2 : 0.0,
		'peak'   => $days ? $totals[ $days - 1 ] : 0,
	);
}

/**
 * Mails of the last 24 hours and 60 minutes in the log, held back ones (blocked) left out.
 *
 * @param int $now Current time.
 * @return array{day:int, hour:int}|null Null when the log is off or cannot be read.
 */
function mlab_smtp_volume_counts( int $now ): ?array {
	if ( ! mlab_smtp_get( 'log_enabled' ) ) {
		return null;
	}
	return mlab_smtp_store_run(
		static function () use ( $now ): ?array {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, current numbers.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS day_count, SUM(CASE WHEN created_at >= %d THEN 1 ELSE 0 END) AS hour_count FROM %i WHERE created_at >= %d AND status <> %s', $now - HOUR_IN_SECONDS, mlab_smtp_table( 'messages' ), $now - DAY_IN_SECONDS, 'blocked' ), ARRAY_A );
			return is_array( $row ) ? array(
				'day'  => (int) $row['day_count'],
				'hour' => (int) $row['hour_count'],
			) : null;
		},
		null
	);
}

/**
 * Whether the warning about an unusual number of mails applies.
 *
 * @param array $counts   Result of mlab_smtp_volume_counts().
 * @param array $baseline Result of mlab_smtp_volume_baseline().
 * @param bool  $active   Whether the warning is active already.
 */
function mlab_smtp_volume_is_high( array $counts, array $baseline, bool $active ): bool {
	$limits = mlab_smtp_volume_limits();
	$day    = $counts['day'];
	$hour   = $counts['hour'];
	if ( $baseline['days'] < $limits['learn_days'] ) {
		return $day >= $limits['learn_max'];
	}
	$day_high  = $day >= $limits['day_min'] && $day >= $limits['day_median'] * $baseline['median'] && $day > $limits['day_peak'] * $baseline['peak'];
	$hour_high = $hour >= $limits['hour_min'] && $hour > $baseline['peak'];
	if ( $day_high || $hour_high ) {
		return true;
	}
	return $active && $day >= $limits['clear_below'] && $day > $limits['clear_median'] * $baseline['median'];
}
