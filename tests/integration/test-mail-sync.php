<?php
// Testmails werden immer sofort gesendet, nie eingereiht, und melden nur eine echte Annahme als Erfolg.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

mlab_e_reset( array( 'delivery_mode' => 'queue' ) );
mlab_e_reply( '#api\.resend\.com/emails#', static fn() => array( 'code' => 200, 'body' => array( 'id' => 'em_t' ) ) );
$result = mlab_smtp_run_test_request( 'me@example.test' );
assert_same( true, $result['ok'], 'queue mode: test mail accepted' );
assert_same( 1, count( mlab_e_resend_requests() ), 'queue mode: the provider was really asked' );
assert_same( 'accepted', mlab_e_last_row()['status'] ?? '', 'queue mode: row is accepted, not queued' );

foreach ( array( array( 'delivery_mode' => 'queue' ), array( 'retry_in_background' => 1 ) ) as $setting ) {
	$name = (string) key( $setting );
	mlab_e_reset( $setting );
	mlab_e_reply( '#api\.resend\.com/emails#', static fn() => array( 'code' => 503, 'body' => array( 'name' => 'service_unavailable', 'message' => 'down' ) ) );
	$result = mlab_smtp_run_test_request( 'me@example.test' );
	assert_same( false, $result['ok'], "$name: a failing provider is reported as failed" );
	assert_same( 'failed', mlab_e_last_row()['status'] ?? '', "$name: nothing is left for a later try" );
	assert_same( false, mlab_smtp_route_state( 'primary' )['getestet'], "$name: main route is not tested" );
}

// Normale Mails werden weiterhin eingereiht.
mlab_e_reset( array( 'delivery_mode' => 'queue' ) );
wp_mail( 'kunde@example.test', 'Betreff', 'Text' );
assert_same( 'queued', mlab_e_last_row()['status'] ?? '', 'ordinary mail is still queued' );
mlab_e_reset();
t_finish();
