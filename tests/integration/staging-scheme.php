<?php
// Staging-Schutz: http und https derselben Adresse sind dieselbe Website; eigene Mails werden zurückgehalten statt gelöscht.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

$GLOBALS['ss_home'] = 'https://kunde.example';
$GLOBALS['ss_env']  = 'production';
add_filter( 'home_url', static fn() => $GLOBALS['ss_home'] );
add_filter( 'mlab_smtp_environment_type', static fn() => $GLOBALS['ss_env'] );
function ss_reset( array $staging = array() ): void {
	$GLOBALS['ss_home'] = 'https://kunde.example';
	$GLOBALS['ss_env']  = 'production';
	mlab_e_reset();
	delete_option( MLAB_SMTP_STAGING_OPTION );
	mlab_smtp_staging_init();
	if ( $staging ) {
		mlab_smtp_staging_put( $staging );
	}
	mlab_e_reply( '#api\.resend\.com/emails#', static fn() => array( 'code' => 200, 'body' => array( 'id' => 'em_s' ) ) );
}

ss_reset();
$GLOBALS['ss_home'] = 'http://kunde.example';
assert_same( 'off', mlab_smtp_staging_status()['effective'], 'https to http: not a copy' );
foreach ( array( 'http', 'https' ) as $scheme ) {
	ss_reset( array( 'fingerprint' => hash( 'sha256', $scheme . '://kunde.example' ) ) );
	assert_same( 'off', mlab_smtp_staging_status()['effective'], "fingerprint of an older version ($scheme) still matches" );
}
$GLOBALS['ss_home'] = 'https://staging.kunde.example';
assert_same( 'block', mlab_smtp_staging_status()['effective'], 'another host is still a copy' );
$GLOBALS['ss_home'] = 'https://kunde.example/test';
assert_same( 'block', mlab_smtp_staging_status()['effective'], 'another path is still a copy' );

// Umleiten: Herkunftsmarke einer älteren Version mit anderem Schema.
ss_reset( array( 'mode' => 'redirect', 'test_email' => 'test@example.test' ) );
assert_same( false, mlab_smtp_staging_blocks_stored( array( 'origin' => hash( 'sha256', 'http://kunde.example' ), 'staging' => 'redirect' ) ), 'redirect: own row of an older version passes' );

// Eigene Mail unter Schutz: bleibt blockiert, Inhalt bleibt für «Erneut versuchen» erhalten.
ss_reset();
$id = mlab_e_queue_message( array(), array( 'origin' => mlab_smtp_staging_origin_id(), 'staging' => 'off' ) );
mlab_smtp_staging_put( array( 'mode' => 'block' ) );
mlab_smtp_process_queue();
$row = mlab_smtp_store_get( $id );
assert_same( 'blocked', $row['status'], 'own row: blocked' );
assert_same( 1, (int) $row['has_payload'], 'own row: content is kept' );
assert_true( (int) $row['payload_expires_at'] > time(), 'own row: content expires' );
mlab_smtp_staging_put( array( 'mode' => 'off' ) );
mlab_smtp_process_queue();
assert_same( 0, count( mlab_e_resend_requests() ), 'nothing is sent without a decision' );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
ob_start();
mlab_smtp_render_message_actions( $row, array( 'view' => 'queue' ) );
assert_contains( 'Erneut versuchen', (string) ob_get_clean(), 'own row: retry button' );
assert_same( true, mlab_smtp_engine_run_action( 'retry', $id ), 'own row: retry is queued' );
mlab_smtp_process_queue();
assert_same( 'accepted', mlab_smtp_store_get( $id )['status'], 'own row: sent after the retry' );

// Fremde Mail einer Kopie: Inhalt wird weiterhin gelöscht.
ss_reset( array( 'mode' => 'block' ) );
$id = mlab_e_queue_message( array(), array( 'origin' => hash( 'sha256', 'https://produktion.example' ), 'staging' => 'off' ) );
mlab_smtp_process_queue();
assert_same( 0, (int) mlab_smtp_store_get( $id )['has_payload'], 'foreign row: content is removed' );

// Der Bestätigungsknopf erscheint nur, wenn er etwas bewirkt.
ss_reset( array( 'mode' => 'block' ) );
assert_true( ! str_contains( mlab_smtp_staging_banner(), 'Das ist die produktive Website' ), 'manual block: no confirm button' );
assert_true( ! str_contains( mlab_smtp_staging_banner(), 'bis ein Administrator bestätigt' ), 'manual block: text does not promise a confirmation' );
ss_reset();
$GLOBALS['ss_env'] = 'staging';
assert_contains( 'Das ist die produktive Website', mlab_smtp_staging_banner(), 'detected copy: confirm button' );

add_filter( 'wp_redirect', static function () { throw new RuntimeException( 'redirect' ); }, 99 );
foreach ( array( 'block' => 'error', 'auto' => 'success' ) as $mode => $type ) {
	ss_reset( array( 'mode' => $mode ) );
	$GLOBALS['ss_env']    = 'staging';
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'mlab_smtp_staging_confirm' );
	try {
		mlab_smtp_staging_handle_confirm();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	assert_same( $type, get_transient( 'mlab_smtp_flash_' . get_current_user_id() )['type'] ?? '', "confirm in mode $mode reports the real state" );
}
delete_transient( 'mlab_smtp_flash_' . get_current_user_id() );
delete_option( MLAB_SMTP_STAGING_OPTION );
t_finish();
