<?php
// 1.7.0: Monatsbericht (Pro): Tageszahlen ohne Personendaten, Versand, Einstellungen, Test.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/settings-helpers.php';
require dirname( __DIR__ ) . '/lib/license-helpers.php';

st_admin();
/** Nachricht im Protokoll an einem Tag relativ zu heute. */
function t_msg( int $days_ago, string $status, int $fallback = 0 ): void {
	global $wpdb;
	$id = mlab_smtp_store_create( array( 'recipients' => array( 'kunde@privat.ch' ), 'subject' => 'Geheimer Betreff' ) );
	$wpdb->update( mlab_smtp_table( 'messages' ), array( 'status' => $status, 'fallback' => $fallback, 'created_at' => ( new DateTimeImmutable( 'today 12:00', wp_timezone() ) )->modify( "-$days_ago days" )->getTimestamp() ), array( 'id' => (int) $id ) );
}
function t_today( int $days_ago = 0 ): string {
	return ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( "-$days_ago days" )->format( 'Y-m-d' );
}
/** Mails des täglichen Laufs. */
function t_run(): array {
	$GLOBALS['t_mails'] = array();
	mlab_smtp_days_run();
	mlab_smtp_report_run();
	return $GLOBALS['t_mails'];
}

$staging = get_option( MLAB_SMTP_STAGING_OPTION, array() );
mlab_smtp_staging_put( array( 'mode' => 'off' ) );
delete_option( MLAB_SMTP_OPTION );
foreach ( array( 'mlab_smtp_days', 'mlab_smtp_days_state', 'mlab_smtp_report' ) as $name ) {
	delete_option( $name );
}
mlab_smtp_log_clear();
mlab_smtp_store( array( 'provider' => 'smtp', 'smtp_host' => 'smtp.bericht.ch', 'smtp_user' => 'u', 'smtp_pass' => 'p', 'setup_done' => 1, 'from_email' => 'info@bericht.ch', 'notify_email' => 'admin@bericht.ch', 'log_retention' => 7 ) );
mlab_mail_trap();

// ---- Tageszahlen
t_msg( 2, 'accepted' );
t_msg( 2, 'delivered', 1 );
t_msg( 2, 'failed' );
mlab_license_fake( false );
t_run();
assert_same( false, get_option( 'mlab_smtp_days' ), 'without Pro: nothing is collected' );
mlab_license_fake( true );
t_run();
$days = get_option( 'mlab_smtp_days' );
assert_same( array( 2, 1, 1 ), $days[ t_today( 2 ) ], 'sent, problems, backup route per day' );
assert_same( 1, count( $days ), 'days without mail are not invented: the log may have been off' );
update_option( 'mlab_smtp_days_state', array( 'log_since' => t_today( 2 ) ) );
t_run();
assert_same( array( 0, 0, 0 ), get_option( 'mlab_smtp_days' )[ t_today( 1 ) ], 'log on all day without mail: counts as zero' );
assert_true( has_action( 'mlab_smtp_daily', 'mlab_smtp_days_run' ) < 10, 'sums are taken before the log is trimmed' );
assert_true( ! str_contains( wp_json_encode( $days ), 'privat' ) && ! str_contains( wp_json_encode( $days ), 'Betreff' ), 'no recipients, no subjects' );
// Protokoll leeren: gestern und heute gehen nicht verloren, auch bei zweimaligem Leeren.
t_msg( 1, 'accepted' );
t_msg( 0, 'accepted' );
foreach ( array( 1, 2 ) as $round ) {
	st_call( 'mlab_smtp_handle_clear_log', 'mlab_smtp_clear_log_confirmed' );
	t_msg( 0, 1 === $round ? 'failed' : 'accepted' );
}
t_run();
assert_same( array( 1, 0, 0 ), get_option( 'mlab_smtp_days' )[ t_today( 1 ) ], 'clearing keeps yesterday' );
assert_same( array( 2, 1, 0 ), mlab_smtp_days_from_log( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )[ t_today() ], 'clearing keeps the mails of today' );
mlab_smtp_log_clear();
t_run();
assert_same( array( 2, 1, 1 ), get_option( 'mlab_smtp_days' )[ t_today( 2 ) ], 'cleared log does not lower the numbers' );
update_option( 'mlab_smtp_days', get_option( 'mlab_smtp_days' ) + array( t_today( 70 ) => array( 9, 9, 9 ) ) );
t_run();
assert_true( ! isset( get_option( 'mlab_smtp_days' )[ t_today( 70 ) ] ), 'old numbers are dropped after two months' );
assert_true( false !== has_action( 'mlab_smtp_daily', 'mlab_smtp_report_run' ), 'runs with the daily job' );

mlab_smtp_store( array( 'log_enabled' => 0 ) );
update_option( 'mlab_smtp_days', array() );
t_run();
assert_same( array(), get_option( 'mlab_smtp_days' ), 'log off: no invented zeros' );
mlab_smtp_store( array( 'log_enabled' => 1 ) );

// ---- Versand
$last = ( new DateTimeImmutable( 'first day of last month', wp_timezone() ) )->format( 'Y-m' );
update_option( 'mlab_smtp_days', array( $last . '-03' => array( 120, 2, 3 ), $last . '-04' => array( 5, 0, 0 ) ) );
assert_same( 0, count( t_run() ), 'report is off by default' );
mlab_smtp_store( array( 'report_enabled' => 1 ) );
assert_same( 0, count( t_run() ), 'just switched on: the first report comes next month' );
mlab_smtp_store( array( 'report_email' => 'kunde@firma.ch' ) );
assert_same( 0, count( t_run() ), 'a new second address does not trigger an old report' );
update_option( 'mlab_smtp_report', array( 'month' => '2000-01', 'done' => array( 'own', 'extra' ) ) );
$mails = t_run();
assert_same( array( 'admin@bericht.ch', 'kunde@firma.ch' ), array_column( $mails, 'to' ), 'new month: one mail to each address' );
assert_same( 1, preg_match( '/125.*\n.*2.*\n.*3/', $mails[0]['message'] ), 'sum of the month: sent, problems, backup route' );
assert_contains( 'vom Mailanbieter angenommen', $mails[0]['message'], 'explains what sent means' );
assert_same( 1, preg_match( '/umfassen [234] von \d\d Tagen/', $mails[0]['message'] ), 'says that not all days are covered' );
assert_same( 0, count( t_run() ), 'only once per month' );

// Scheitert eine Adresse, wird nur diese am nächsten Tag nochmals versucht.
update_option( 'mlab_smtp_report', array( 'month' => '2000-01', 'done' => array() ) );
mlab_mail_trap( static fn( string $to ) => 'kunde@firma.ch' !== $to );
t_run();
mlab_mail_trap();
assert_same( array( 'kunde@firma.ch' ), array_column( t_run(), 'to' ), 'only the failed address is tried again' );

// Gleiche Adresse zweimal: ein Bericht.
mlab_smtp_store( array( 'report_email' => 'admin@bericht.ch' ) );
update_option( 'mlab_smtp_report', array( 'month' => '2000-01', 'done' => array() ) );
assert_same( 1, count( t_run() ), 'same address twice: one mail' );

// Aus und wieder an: kein alter Bericht.
mlab_smtp_store( array( 'report_enabled' => 0 ) );
t_run();
mlab_smtp_store( array( 'report_enabled' => 1 ) );
assert_same( 0, count( t_run() ), 'switched off and on again: no old report' );

// Ohne Zahlen sagt der Bericht das.
update_option( 'mlab_smtp_days', array() );
assert_contains( 'keine Zahlen', mlab_smtp_report_body( $last ), 'no data: no invented zeros' );

// ---- Test und Einstellungen
mlab_smtp_store( array( 'report_email' => 'kunde@firma.ch' ) );
$GLOBALS['t_mails'] = array();
st_call( 'mlab_smtp_report_test', 'mlab_smtp_report_test' );
assert_same( array( 'admin@bericht.ch' ), array_column( $GLOBALS['t_mails'], 'to' ), 'test goes to the own address only' );
assert_same( 'die:403', st_call( 'mlab_smtp_report_test', null ), 'test needs a nonce' );
assert_contains( 'name="report_enabled"', st_render(), 'Pro: setting is shown' );
assert_same( 1, count( mlab_smtp_save_group( 'settings', array( 'report_enabled' => '1', 'report_email' => 'kaputt' ) ) ), 'invalid address is refused' );
mlab_license_fake( false );
assert_true( ! str_contains( st_render(), 'name="report_enabled"' ), 'without Pro: setting is hidden' );
mlab_smtp_save_group( 'settings', array( 'notify_email' => 'admin@bericht.ch' ) );
assert_same( array( 1, 'kunde@firma.ch' ), array( (int) mlab_smtp_get( 'report_enabled' ), mlab_smtp_get( 'report_email' ) ), 'saving without Pro keeps the Pro settings' );
update_option( 'mlab_smtp_report', array( 'month' => '2000-01', 'done' => array() ) );
assert_same( 0, count( t_run() ), 'without Pro: no report' );
$GLOBALS['t_mails'] = array();
assert_same( 'die:403', st_call( 'mlab_smtp_report_test', 'mlab_smtp_report_test' ), 'without Pro: no test' );

mlab_smtp_log_clear();
delete_option( MLAB_SMTP_OPTION );
foreach ( array( 'mlab_smtp_days', 'mlab_smtp_days_state', 'mlab_smtp_report' ) as $name ) {
	delete_option( $name );
}
update_option( MLAB_SMTP_STAGING_OPTION, $staging );
t_finish();
