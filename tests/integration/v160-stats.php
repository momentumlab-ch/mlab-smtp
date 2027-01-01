<?php
// 1.6.0: Kennzahlen kommen aus einer Abfrage, stimmen auch über 5000 Zeilen und folgen den Kalendertagen der Website.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/ui-helpers.php';
global $wpdb;
ui_all_ok();

$base = mlab_t_msg( array( 'status' => 'accepted', 'created_at' => time() - HOUR_IN_SECONDS ) );
mlab_t_msg( array( 'status' => 'failed', 'created_at' => time() - 2 * HOUR_IN_SECONDS ) );
mlab_t_msg( array( 'status' => 'accepted', 'fallback' => true, 'created_at' => time() - 3 * DAY_IN_SECONDS ) );
mlab_t_msg( array( 'status' => 'failed', 'created_at' => time() - 10 * DAY_IN_SECONDS ) );
mlab_t_msg( array( 'status' => 'accepted', 'created_at' => time() - 40 * DAY_IN_SECONDS ) );
$queries = $wpdb->num_queries;
$stats   = mlab_smtp_stats();
assert_same( 1, $wpdb->num_queries - $queries, 'one query' );
assert_same( array( 2, 1, 1 ), array( $stats['sent'], $stats['failed'], $stats['fallback'] ), '7 days: accepted, problems, fallback' );
assert_same( 14, count( $stats['daily'] ), '14 days' );
assert_same( array( 4, 2 ), array( array_sum( $stats['daily'] ), array_sum( $stats['daily_failed'] ) ), 'daily series covers 14 days and nothing older' );

// Kalendertage der Website, auch mit Zeitzonen neben der vollen Stunde.
update_option( 'timezone_string', 'Asia/Kathmandu' );
mlab_t_reset_store();
$midnight = ( new DateTimeImmutable( 'yesterday', wp_timezone() ) )->getTimestamp();
mlab_t_msg( array( 'status' => 'accepted', 'created_at' => $midnight - 1 ) );
mlab_t_msg( array( 'status' => 'accepted', 'created_at' => $midnight ) );
mlab_t_msg( array( 'status' => 'accepted', 'created_at' => $midnight + 1 ) );
$stats = mlab_smtp_stats();
assert_same( array( 1, 2, 0 ), array_slice( $stats['daily'], -3 ), 'mails are counted on the day of the site' );
update_option( 'timezone_string', '' );

// Mehr als 5000 Zeilen.
mlab_t_reset_store();
$table = mlab_smtp_table( 'messages' );
mlab_t_msg( array( 'status' => 'accepted', 'created_at' => time() - 60 ) );
$row = $wpdb->get_row( "SELECT * FROM `$table` LIMIT 1", ARRAY_A );
unset( $row['id'] );
for ( $i = 0; $i < 53; $i++ ) {
	$values = array();
	for ( $j = 0; $j < 100; $j++ ) {
		$row['uuid'] = wp_generate_uuid4();
		$values[]    = '(' . implode( ',', array_map( static fn( $v ) => null === $v ? 'NULL' : "'" . esc_sql( (string) $v ) . "'", $row ) ) . ')';
	}
	$wpdb->query( "INSERT INTO `$table` (`" . implode( '`,`', array_keys( $row ) ) . '`) VALUES ' . implode( ',', $values ) );
}
assert_same( 5301, mlab_smtp_stats()['sent'], 'more than 5000 mails are counted completely' );
mlab_t_reset_store();
t_finish();
