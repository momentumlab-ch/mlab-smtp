<?php
// Teilversand zählt als Problem, Fehlerhilfe passt zum Anbieter, Adressen werden nie still verändert.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

mlab_e_reset();
mlab_e_queue_message( array( 'status' => 'partial', 'completed_at' => time() ) );
assert_same( 0, count( mlab_smtp_log_get( array( 'status' => 'ok' ) ) ), 'partial is not listed as ok' );
$bad = mlab_smtp_log_get( array( 'status' => 'bad' ) );
assert_same( 1, count( $bad ), 'partial is listed as a problem' );
assert_same( false, $bad[0]['ok'] ?? null, 'partial entry is not ok' );

// Unvollständige Angaben: kein Hinweis auf einen unerreichbaren Server.
mlab_e_reset( array( 'provider' => 'smtp', 'smtp_host' => '' ) );
assert_contains( 'noch nicht vollständig eingetragen', mlab_smtp_run_check( 'primary' )['message'], 'empty server field: says what is missing' );
assert_contains( 'noch nicht eingerichtet', mlab_smtp_run_test_request( 'me@example.test' )['message'], 'test without data: says what is missing' );
mlab_smtp_store( array( 'fb_provider' => 'smtp', 'fb_smtp_host' => '' ) );
assert_contains( 'noch nicht vollständig eingetragen', mlab_smtp_run_check( 'fallback' )['message'], 'fallback: says what is missing' );

// Netzwerkfehler: SMTP-Tipps nur beim eigenen Mailserver.
mlab_e_reset( array( 'provider' => 'smtp', 'smtp_host' => 'mail.example.test' ) );
assert_contains( 'Der Mailserver ist nicht erreichbar', mlab_smtp_explain_error( 'SMTP Error: Could not connect to SMTP host.' ), 'smtp keeps its hint' );
foreach ( array( 'm365', 'google', 'resend' ) as $provider ) {
	mlab_smtp_store( array( 'provider' => $provider ) );
	$hint = mlab_smtp_explain_error( 'cURL error 28: Operation timed out after 10001 milliseconds' );
	assert_contains( 'ausgehende HTTPS-Verbindungen', $hint, "$provider: hint about HTTPS" );
	assert_true( ! str_contains( $hint, 'STARTTLS' ), "$provider: no SMTP port advice" );
}

// Adressen mit Tippfehlern werden abgelehnt, nicht umgeschrieben.
mlab_e_reset();
foreach ( array( 'max muster@example.com', 'max@exam ple.com', 'max(a)@example.com' ) as $typo ) {
	$errors = mlab_smtp_save_fields( array( 'from_email' => $typo ), array( 'from_email' ) );
	assert_same( 1, count( $errors ), "settings refuse «{$typo}»" );
	assert_same( 'info@example.test', mlab_smtp_get( 'from_email' ), 'previous address stays' );
	assert_true( (bool) mlab_smtp_staging_save( array( 'mode' => 'redirect', 'test_email' => $typo ) ), "redirect refuses «{$typo}»" );
	assert_contains( 'gültige E-Mail-Adresse', mlab_smtp_run_test_request( $typo )['message'], "test mail refuses «{$typo}»" );
}
assert_same( 0, count( mlab_http_requests() ), 'no test mail left the site' );
assert_same( array(), mlab_smtp_save_fields( array( 'from_email' => ' Max.Muster+web@example.com ' ), array( 'from_email' ) ), 'outer spaces are fine' );
assert_same( 'Max.Muster+web@example.com', mlab_smtp_get( 'from_email' ), 'address is stored as typed' );
mlab_e_reset();
t_finish();
