<?php
// Assistent: neue Zugangsdaten sind ein Entwurf und gelten erst nach erfolgreicher Testmail und «Abschliessen».
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

const WD_NEW = 're_new_key_1234567890';
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
wp_set_current_user( $admin->ID );
add_filter( 'wp_redirect', static function ( $url ) { throw new RuntimeException( 'redirect:' . $url ); }, 99 );

function wd_reset( array $settings = array() ): void {
	mlab_e_reset( $settings );
	delete_option( MLAB_SMTP_READINESS_OPTION );
	foreach ( array( 'draft', 'draft_data', 'verified', 'tested', 'flash' ) as $name ) {
		delete_transient( 'mlab_smtp_' . $name . '_' . get_current_user_id() );
	}
	// Der alte Key funktioniert, der neue je nach Test.
	mlab_e_reply( '#api\.resend\.com/#', static function ( $url, $args ) {
		$key = str_replace( 'Bearer ', '', (string) ( $args['headers']['Authorization'] ?? '' ) );
		if ( in_array( $key, $GLOBALS['wd_bad'], true ) ) {
			return array( 'code' => 401, 'body' => array( 'name' => 'invalid_api_key', 'message' => 'API key is invalid' ) );
		}
		return array( 'code' => 200, 'body' => str_contains( $url, 'domains' ) ? array( 'data' => array() ) : array( 'id' => 'em_wd' ) );
	} );
}
function wd_rest( string $route, array $params ): array {
	$request = new WP_REST_Request( 'POST', '/mlab-smtp/v1/' . $route );
	$request->set_body_params( $params );
	return (array) rest_get_server()->dispatch( $request )->get_data();
}
function wd_post( string $handler, array $fields, string $nonce ): string {
	$_POST    = wp_slash( $fields );
	$_REQUEST = array_merge( $_POST, array( '_wpnonce' => wp_create_nonce( $nonce ) ) );
	try {
		$handler();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_POST    = array();
		$_REQUEST = array();
		mlab_smtp_provider_override( '' );
		mlab_smtp_draft_active( false );
	}
	return '';
}
function wd_wizard( int $step, string $do, array $fields = array(), string $provider = 'resend' ): string {
	return wd_post( 'mlab_smtp_handle_wizard', array_merge( array( 'step' => (string) $step, 'provider' => $provider, 'do' => $do ), $fields ), 'mlab_smtp_wizard' );
}
function wd_used_key(): string {
	$requests = mlab_e_resend_requests();
	return str_replace( 'Bearer ', '', mlab_e_header( (array) end( $requests ), 'Authorization' ) );
}

// Falscher Key, Abbruch: der laufende Versand benutzt weiter den alten.
$GLOBALS['wd_bad'] = array( WD_NEW );
wd_reset();
$saved = wd_rest( 'save', array( 'group' => 'resend', 'fields' => array( 'resend_api_key' => WD_NEW ), 'provider' => 'resend' ) );
assert_same( true, $saved['ok'] ?? null, 'rest save answers ok' );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'rest: live key stays untouched' );
$check = wd_rest( 'check', array( 'route' => 'primary', 'provider' => 'resend' ) );
assert_same( false, $check['ok'] ?? null, 'rest: the check uses the draft key and fails' );
assert_same( array(), mlab_smtp_readiness_get(), 'a failed draft check leaves the state of the live route alone' );
assert_same( true, wp_mail( 'kunde@example.test', 'Live', 'Text' ), 'live mail still works' );
assert_same( ENG_KEY, wd_used_key(), 'live mail uses the old key' );
wd_wizard( 2, 'check', array( 'resend_api_key' => WD_NEW ) );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'form without JavaScript: live key stays untouched' );

// Der Entwurf liegt nie im Klartext in der Datenbank.
assert_true( ! str_contains( (string) wp_json_encode( get_transient( 'mlab_smtp_draft_data_' . get_current_user_id() ) ), WD_NEW ), 'draft secret is stored encrypted' );

// Abschliessen ohne Testmail übernimmt nichts.
wd_wizard( 4, 'finish' );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'finish without a test mail changes nothing' );

// Gültiger Key: Testmail geht über den Entwurf, erst «Abschliessen» übernimmt.
$GLOBALS['wd_bad'] = array();
wd_reset( array( 'delivery_mode' => 'queue' ) );
wd_wizard( 2, 'check', array( 'resend_api_key' => WD_NEW ) );
wd_wizard( 3, 'next', array( 'from_name' => 'Neu', 'from_email' => 'neu@example.test', 'reply_to' => '', 'dkim_selector' => '' ) );
assert_same( 'info@example.test', mlab_smtp_get( 'from_email' ), 'sender of the draft is not live' );
$test = wd_rest( 'test', array( 'to' => 'me@example.test', 'provider' => 'resend' ) );
assert_same( true, $test['ok'] ?? null, 'test mail with the draft works' );
assert_same( WD_NEW, wd_used_key(), 'test mail uses the draft key' );
assert_contains( 'neu@example.test', (string) ( mlab_e_resend_requests()[0]['args']['body'] ?? '' ), 'test mail uses the draft sender' );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'still the old key before finishing' );
assert_contains( 'page=mlab-smtp', wd_wizard( 4, 'finish' ), 'finish redirects' );
assert_same( WD_NEW, mlab_smtp_get( 'resend_api_key' ), 'finish: new key is live' );
assert_same( 'neu@example.test', mlab_smtp_get( 'from_email' ), 'finish: new sender is live' );
assert_same( true, mlab_smtp_route_state( 'primary' )['getestet'], 'finish: the main route counts as tested' );
assert_same( false, get_transient( 'mlab_smtp_draft_data_' . get_current_user_id() ), 'finish: draft is gone' );

// Nach der Testmail geändert: «Abschliessen» verlangt eine neue.
wd_reset();
wd_wizard( 2, 'check', array( 'resend_api_key' => WD_NEW ) );
wd_rest( 'test', array( 'to' => 'me@example.test', 'provider' => 'resend' ) );
wd_rest( 'save', array( 'group' => 'resend', 'fields' => array( 'resend_api_key' => 're_other_key_1234567890' ), 'provider' => 'resend' ) );
wd_wizard( 4, 'finish' );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'draft changed after the test mail: not applied' );

// Anbieterwechsel: Reste eines anderen Anbieters im Entwurf werden nicht übernommen.
wd_reset( array( 'smtp_host' => 'mail.alt.test' ) );
wd_rest( 'save', array( 'group' => 'smtp', 'fields' => array( 'smtp_host' => 'mail.neu.test', 'smtp_port' => '587', 'smtp_secure' => 'tls' ), 'provider' => 'smtp' ) );
wd_wizard( 2, 'check', array( 'resend_api_key' => WD_NEW ) );
wd_rest( 'test', array( 'to' => 'me@example.test', 'provider' => 'resend' ) );
wd_wizard( 4, 'finish' );
assert_same( WD_NEW, mlab_smtp_get( 'resend_api_key' ), 'finished provider is applied' );
assert_same( 'mail.alt.test', mlab_smtp_get( 'smtp_host' ), 'draft data of another provider is dropped' );

// Google-Rückkehr: Verbindung und Absender landen im Entwurf.
wd_reset( array( 'google_client_id' => 'cid', 'google_client_secret' => 'old-secret', 'google_refresh_token' => 'old-refresh' ) );
$jwt = 'x.' . rtrim( strtr( base64_encode( wp_json_encode( array( 'email' => 'konto@example.test' ) ) ), '+/', '-_' ), '=' ) . '.y';
mlab_e_reply( '#oauth2\.googleapis\.com/token#', static fn() => array( 'code' => 200, 'body' => array( 'access_token' => 'a', 'expires_in' => 3600, 'refresh_token' => 'new-refresh', 'id_token' => $jwt ) ) );
$state = mlab_smtp_google_new_state();
$_GET  = array( 'state' => $state['state'], 'code' => 'abc' );
wd_post( 'mlab_smtp_google_callback', array(), 'x' );
$_GET = array();
assert_same( 'old-refresh', mlab_smtp_get( 'google_refresh_token' ), 'google: live connection stays' );
assert_same( 'info@example.test', mlab_smtp_get( 'from_email' ), 'google: live sender stays' );
mlab_smtp_draft_active( true );
assert_same( 'new-refresh', mlab_smtp_get( 'google_refresh_token' ), 'google: draft holds the new connection' );
assert_same( 'konto@example.test', mlab_smtp_get( 'from_email' ), 'google: draft holds the account as sender' );
mlab_smtp_draft_active( false );

// Hinweis im Assistenten und Verwerfen.
$_GET = array( 'view' => 'wizard', 'step' => '2', 'provider' => 'google' );
ob_start();
mlab_smtp_render_wizard();
$html = (string) ob_get_clean();
mlab_smtp_provider_override( '' );
mlab_smtp_draft_active( false );
$_GET = array();
assert_contains( 'Änderungen verwerfen', $html, 'wizard offers to discard the draft' );
assert_contains( 'bisherige Verbindung', $html, 'wizard says that the live connection stays in use' );
wd_post( 'mlab_smtp_handle_wizard_discard', array(), 'mlab_smtp_wizard_discard' );
mlab_smtp_draft_active( true );
assert_same( 'old-refresh', mlab_smtp_get( 'google_refresh_token' ), 'discard removes the draft' );
mlab_smtp_draft_active( false );

// Erste Einrichtung: es gibt keinen laufenden Versand, Eingaben bleiben dauerhaft gespeichert.
wd_reset( array( 'setup_done' => 0, 'provider' => '' ) );
wd_rest( 'save', array( 'group' => 'resend', 'fields' => array( 'resend_api_key' => WD_NEW ), 'provider' => 'resend' ) );
assert_same( WD_NEW, mlab_smtp_get( 'resend_api_key' ), 'first setup stores directly' );

// Ein anderer Administrator sieht den Entwurf nicht.
wd_reset();
wd_rest( 'save', array( 'group' => 'resend', 'fields' => array( 'resend_api_key' => WD_NEW ), 'provider' => 'resend' ) );
$other = wp_insert_user( array( 'user_login' => 'wd_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
wp_set_current_user( $other );
mlab_smtp_draft_active( true );
assert_same( ENG_KEY, mlab_smtp_get( 'resend_api_key' ), 'draft belongs to one user' );
mlab_smtp_draft_active( false );
wp_set_current_user( $admin->ID );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $other );
wd_reset();
t_finish();
