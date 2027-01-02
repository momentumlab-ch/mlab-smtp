<?php
// Der Ersatzweg verändert die Nachricht des Hauptwegs nicht: Absender, Umschlag und Antwortadresse bleiben.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

$down = static fn() => array( 'code' => 503, 'body' => array( 'name' => 'service_unavailable', 'message' => 'down' ) );
$fb   = array( 'fb_from_email' => 'backup@other.test', 'fb_reply_to' => 'fbreply@other.test' );

mlab_e_reset( array( 'retry_in_background' => 1 ) );
mlab_e_with_fallback( $fb );
mlab_e_reply( '#api\.resend\.com/emails#', $down );
wp_mail( 'kunde@example.test', 'Anfrage', 'Text', array( 'Reply-To: besucher@example.test' ) );
$bodies = array_map( static fn( $r ) => json_decode( (string) $r['args']['body'], true ), mlab_e_resend_requests() );
assert_contains( 'backup@other.test', (string) $bodies[1]['from'], 'fallback uses its own sender' );
$snap = mlab_smtp_store_get_payload( (int) mlab_e_last_row()['id'] );
assert_same( 'info@example.test', $snap['from'], 'background retry keeps the original sender' );
assert_true( 'backup@other.test' !== $snap['sender'], 'background retry keeps the original envelope sender' );
assert_same( array( 'besucher@example.test' ), array_column( $snap['reply_to'], 0 ), 'background retry keeps the reply address' );

// Nächste Mail derselben Anfrage.
mlab_e_reset();
mlab_e_with_fallback( $fb );
mlab_e_reply( '#api\.resend\.com/emails#', $down );
wp_mail( 'kunde@example.test', 'Eins', 'Text' );
wp_mail( 'kunde@example.test', 'Zwei', 'Text' );
assert_true( 'backup@other.test' !== $GLOBALS['phpmailer']->Sender, 'next mail does not inherit the envelope sender' );

// Umgekehrte Reihenfolge (Filter): der Hauptweg sendet mit seinem eigenen Absender.
mlab_e_reset();
mlab_e_with_fallback( $fb );
mlab_e_reply( '#api\.resend\.com/emails#', $down );
add_filter( 'mlab_smtp_route_candidates', 'array_reverse' );
wp_mail( 'kunde@example.test', 'Anfrage', 'Text', array( 'Reply-To: besucher@example.test' ) );
remove_filter( 'mlab_smtp_route_candidates', 'array_reverse' );
$main = json_decode( (string) mlab_e_resend_requests()[1]['args']['body'], true );
assert_contains( 'info@example.test', (string) $main['from'], 'main route after the fallback: own sender' );
assert_contains( 'besucher@example.test', (string) wp_json_encode( $main['reply_to'] ?? '' ), 'main route after the fallback: reply address of the visitor' );

// Teilversand sperrt jede Wiederholung, auch zusammen mit einem unklaren Ergebnis.
$row = static fn( string $route, string $provider, string $class ): array => array( 'route' => $route, 'provider' => $provider, 'class' => $class, 'error' => 'x', 'info' => array(), 'provider_msg_id' => '', 'retry_after' => 0 );
$out = mlab_smtp_engine_outcome( array( $row( 'primary', 'resend', 'unclear' ), $row( 'fallback', 'smtp', 'partial' ) ) );
assert_same( false, $out['retryable'], 'unclear plus partial: never repeated' );
assert_same( 'partial', $out['status'], 'unclear plus partial: shown as partial' );

// SMTP nach DATA: eine klare Ablehnung erlaubt den Ersatzweg, ein Abbruch ohne Antwort nicht.
function ri_info( string $error, int $code ): array {
	$m    = mlab_smtp_engine_mailer_from_snapshot( array( 'from' => 'info@example.test', 'to' => array( array( 'a@example.test', '' ) ), 'subject' => 'S', 'body' => 'B', 'message_id' => '<m@example.test>' ) );
	$prop = new ReflectionProperty( \PHPMailer\PHPMailer\SMTP::class, 'error' );
	if ( PHP_VERSION_ID < 80100 ) {
		$prop->setAccessible( true );
	}
	$prop->setValue( $m->getSMTPInstance(), array( 'error' => $error, 'detail' => 'x', 'smtp_code' => (string) $code, 'smtp_code_ex' => '' ) );
	$method = new ReflectionMethod( $m, 'smtp_info' );
	if ( PHP_VERSION_ID < 80100 ) {
		$method->setAccessible( true );
	}
	return $method->invoke( $m, new \PHPMailer\PHPMailer\Exception( 'SMTP Error: data not accepted.' ) );
}
foreach ( array( array( 'DATA END command failed', 554, false ), array( 'DATA END command failed', 452, false ), array( 'DATA command failed', 451, false ), array( 'DATA END command failed', 0, true ) ) as $case ) {
	assert_same( $case[2], ri_info( $case[0], $case[1] )['no_fallback'], "{$case[0]} ({$case[1]}): fallback " . ( $case[2] ? 'blocked' : 'allowed' ) );
}
mlab_e_reset();
t_finish();
