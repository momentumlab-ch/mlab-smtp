<?php
// 1.8.0, Mengenwarnung: Regel, Vergleichswerte aus den Tagessummen, Zählung der letzten 24 Stunden und 60 Minuten.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

// 1. Regel.
$is   = static fn( int $day, int $hour, float $median, int $peak, bool $active = false, int $days = 35 ): bool => mlab_smtp_volume_is_high( array( 'day' => $day, 'hour' => $hour ), array( 'days' => $days, 'median' => $median, 'peak' => $peak ), $active );
$rows = array(
	array( false, $is( 49, 10, 2, 5 ), 'below the minimum' ),
	array( true, $is( 50, 10, 2, 5 ), 'minimum reached' ),
	array( false, $is( 99, 10, 20, 30 ), 'below five times the median' ),
	array( true, $is( 100, 10, 20, 30 ), 'five times the median' ),
	array( false, $is( 300, 10, 10, 200 ), 'not above 1.5 times the peak' ),
	array( true, $is( 301, 10, 10, 200 ), 'above 1.5 times the peak' ),
	array( false, $is( 29, 29, 1, 5 ), 'hour below the minimum' ),
	array( true, $is( 30, 30, 1, 5 ), 'hour minimum reached' ),
	array( false, $is( 40, 40, 20, 40 ), 'hour not above the peak' ),
	array( true, $is( 31, 31, 10, 20, true ), 'stays while a rule still fires' ),
	array( true, $is( 45, 0, 10, 20, true ), 'stays above the all-clear' ),
	array( false, $is( 29, 0, 10, 20, true ), 'clears below 30' ),
	array( false, $is( 40, 0, 20, 30, true ), 'clears at twice the median' ),
	array( true, $is( 30, 0, 10, 20, true ), 'stays at 30' ),
	array( false, $is( 199, 150, 0, 0, false, 13 ), 'learning: below 200' ),
	array( true, $is( 200, 0, 0, 0, false, 13 ), 'learning: 200' ),
	array( false, $is( 199, 0, 0, 0, true, 13 ), 'learning: clears below 200' ),
);
foreach ( $rows as list( $expected, $actual, $label ) ) {
	assert_same( $expected, $actual, $label );
}
assert_same( false, $is( 49, 0, 0, 0, false, 14 ), 'after 14 days 49 is below the normal minimum' );
assert_same( true, $is( 50, 0, 0, 0, false, 14 ), 'after 14 days the normal rule counts' );

// 2. Grenzwerte: eine Quelle, Filter, entfernte Werte fallen zurück.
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
assert_same( $defaults, mlab_smtp_volume_limits(), 'default limits' );
$filter = static fn(): array => array( 'day_min' => 10 );
add_filter( 'mlab_smtp_volume_limits', $filter );
assert_same( array_merge( $defaults, array( 'day_min' => 10 ) ), mlab_smtp_volume_limits(), 'removed limits fall back to the defaults' );
assert_same( true, $is( 10, 0, 1, 1 ), 'the rule uses the filtered limit' );
remove_filter( 'mlab_smtp_volume_limits', $filter );

// 3. Vergleichswerte.
$today = new DateTimeImmutable( 'today', wp_timezone() );
$day   = static fn( int $ago ): string => $today->modify( '-' . $ago . ' days' )->format( 'Y-m-d' );
$none  = array( 'days' => 0, 'median' => 0.0, 'peak' => 0 );

delete_option( MLAB_SMTP_DAYS_OPTION );
assert_same( $none, mlab_smtp_volume_baseline( $today ), 'no option' );
update_option( MLAB_SMTP_DAYS_OPTION, array(), false );
assert_same( $none, mlab_smtp_volume_baseline( $today ), 'empty option' );

// Sent plus bad; the fallback share is not added again.
update_option( MLAB_SMTP_DAYS_OPTION, array( $day( 1 ) => array( 1, 0, 1 ), $day( 2 ) => array( 1, 1, 0 ), $day( 3 ) => array( 3, 0, 0 ), $day( 4 ) => array( 6, 4, 2 ) ), false );
assert_same( array( 'days' => 4, 'median' => 2.5, 'peak' => 10 ), mlab_smtp_volume_baseline( $today ), 'median of 1, 2, 3, 10' );

update_option( MLAB_SMTP_DAYS_OPTION, array( $day( 0 ) => array( 900, 0, 0 ), $day( 1 ) => array( 7, 0, 0 ), $day( 2 ) => array( 1, 0, 0 ), $day( 35 ) => array( 4, 0, 0 ), $day( 36 ) => array( 800, 0, 0 ) ), false );
assert_same( array( 'days' => 3, 'median' => 4.0, 'peak' => 7 ), mlab_smtp_volume_baseline( $today ), 'today and day 36 do not count' );

update_option( MLAB_SMTP_DAYS_OPTION, 'broken', false );
assert_same( $none, mlab_smtp_volume_baseline( $today ), 'damaged option: text' );
update_option( MLAB_SMTP_DAYS_OPTION, array( $day( 1 ) => 'x', $day( 2 ) => array(), $day( 3 ) => array( array(), 1 ), $day( 4 ) => array( 5, 0, 0 ), 7 => array( 9, 9 ) ), false );
assert_same( array( 'days' => 1, 'median' => 5.0, 'peak' => 5 ), mlab_smtp_volume_baseline( $today ), 'damaged entries are skipped' );
delete_option( MLAB_SMTP_DAYS_OPTION );

// 4. Zählung.
const T = 1800000000;

mlab_e_reset( array( 'log_enabled' => 1 ) );
assert_same( array( 'day' => 0, 'hour' => 0 ), mlab_smtp_volume_counts( T ), 'empty log: zero' );
foreach ( array( 59 * MINUTE_IN_SECONDS, 61 * MINUTE_IN_SECONDS, 23 * HOUR_IN_SECONDS, 25 * HOUR_IN_SECONDS ) as $ago ) {
	mlab_t_msg( array( 'created_at' => T - $ago ) );
}
mlab_t_msg( array( 'created_at' => T - MINUTE_IN_SECONDS, 'status' => 'blocked' ) );
mlab_t_msg( array( 'created_at' => T - 2 * MINUTE_IN_SECONDS, 'status' => 'failed' ) );
assert_same( array( 'day' => 4, 'hour' => 2 ), mlab_smtp_volume_counts( T ), 'last 24 hours and 60 minutes without blocked' );

// A failed query is not a zero.
$break = static fn( string $sql ): string => str_contains( $sql, 'hour_count' ) ? 'SELECT nothing FROM mlab_missing_table' : $sql;
add_filter( 'query', $break );
assert_same( null, mlab_smtp_volume_counts( T ), 'failed query' );
remove_filter( 'query', $break );

$version = get_option( 'mlab_smtp_db_version' );
update_option( 'mlab_smtp_db_version', '0' );
assert_same( null, mlab_smtp_volume_counts( T ), 'tables missing' );
update_option( 'mlab_smtp_db_version', $version );

mlab_smtp_store( array( 'log_enabled' => 0 ) );
assert_same( null, mlab_smtp_volume_counts( T ), 'log switched off' );

mlab_e_reset();
t_finish();
