<?php
// 1.7.0: Protokoll als CSV (Pro).
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/settings-helpers.php';
require dirname( __DIR__ ) . '/lib/license-helpers.php';

st_admin();
/** Zeilen des Exports. */
function t_csv( array $filter = array() ): array {
	$file = fopen( 'php://temp', 'w+' );
	assert_true( mlab_smtp_log_csv_write( $file, $filter ), 'export is complete' );
	rewind( $file );
	$text = stream_get_contents( $file );
	assert_same( "\xEF\xBB\xBF", substr( $text, 0, 3 ), 'Excel recognises UTF-8' );
	rewind( $file );
	fseek( $file, 3 );
	$rows = array();
	while ( false !== ( $row = fgetcsv( $file, 0, ';', '"', '' ) ) ) {
		$rows[] = $row;
	}
	return $rows;
}
function t_log(): string {
	ob_start();
	mlab_smtp_render_log();
	return (string) ob_get_clean();
}

mlab_smtp_log_clear();
global $wpdb;
$add = static function ( string $subject, string $status = 'accepted', int $time = 1700000000 ) use ( $wpdb ): void {
	$id = mlab_smtp_store_create( array( 'recipients' => array( 'a@b.ch' ), 'subject' => $subject ) );
	$wpdb->update( mlab_smtp_table( 'messages' ), array( 'status' => $status, 'created_at' => $time ), array( 'id' => (int) $id ) );
};
$add( '=HYPERLINK("http://boese.ch")', 'failed' );
$add( "Grüezi; \"Zitat\"\nzweite Zeile" );
foreach ( array( '+1', '-1', '@SUM(A1)', "\t=1", ' =1' ) as $formula ) {
	$add( $formula, 'unclear' );
}
$add( 'Hallo,=1+1; +2, Gruss' );
$rows = t_csv();
assert_same( 9, count( $rows ), 'header and one row per mail' );
assert_same( 6, count( $rows[0] ), 'date, recipient, subject, status, route, error' );
$subjects = array_column( $rows, 2 );
assert_true( ! preg_grep( '/^\s*[=+\-@]/', array_slice( $subjects, 1 ) ), 'no cell starts a formula' );
assert_true( in_array( "Hallo,'=1+1;' +2, Gruss", $subjects, true ), 'also safe where Excel splits at other separators' );
assert_true( in_array( "'=HYPERLINK(\"http://boese.ch\")", $subjects, true ), 'text itself is kept' );
assert_true( (bool) preg_grep( '/^Grüezi; "Zitat"\s+zweite Zeile$/u', $subjects ), 'separator, quotes and umlauts survive' );
assert_same( 2, count( t_csv( array( 'status' => array( 'failed' ) ) ) ), 'filter applies' );
assert_same( 2, count( t_csv( array( 'search' => 'Grüezi' ) ) ), 'search applies' );

// Mehr Einträge als eine Seite, viele mit derselben Zeit: keiner fehlt, keiner doppelt.
mlab_smtp_log_clear();
for ( $i = 0; $i < 405; $i++ ) {
	$add( 'Mail ' . $i, 'accepted', 1700000000 + intdiv( $i, 250 ) );
}
$subjects = array_slice( array_column( t_csv(), 2 ), 1 );
assert_same( array( 405, 405 ), array( count( $subjects ), count( array_unique( $subjects ) ) ), 'all pages, none twice' );
assert_same( 'Mail 404', $subjects[0], 'newest first' );

// Ein Datenbankfehler mittendrin darf nicht wie ein vollständiger Export aussehen.
$break = static fn( $sql ) => str_contains( $sql, 'created_at < ' ) ? 'SELECT kaputt FROM gibt_es_nicht' : $sql;
add_filter( 'query', $break );
$file = fopen( 'php://temp', 'w+' );
assert_same( false, mlab_smtp_log_csv_write( $file, array() ), 'failed page: export is not complete' );
remove_filter( 'query', $break );

// ---- Oberfläche und Rechte
mlab_license_fake( true );
$_GET = array( 'status' => 'failed', 's' => 'x' );
$html = t_log();
assert_contains( 'mlab_smtp_log_csv', $html, 'Pro: button in the log' );
assert_same( 1, preg_match( '/name="action" value="mlab_smtp_log_csv".*name="status" value="failed".*name="s" value="x"/s', $html ), 'button keeps filter and search' );
assert_same( 'die:403', st_call( 'mlab_smtp_handle_log_csv', null ), 'needs a nonce' );
mlab_license_fake( false );
assert_true( ! str_contains( t_log(), 'mlab_smtp_log_csv' ), 'without Pro: no button' );
assert_same( 'die:403', st_call( 'mlab_smtp_handle_log_csv', 'mlab_smtp_log_csv' ), 'without Pro: no download' );
mlab_license_fake( true );
wp_set_current_user( 0 );
assert_same( 'die:403', st_call( 'mlab_smtp_handle_log_csv', 'mlab_smtp_log_csv' ), 'without permission: no download' );

mlab_license_fake( false );
mlab_smtp_log_clear();
t_finish();
