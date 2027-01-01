<?php
// 1.6.0: Ersatzweg in drei Schritten: Zugangsdaten, Testmail, Fertig.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/ui-helpers.php';
require dirname( __DIR__ ) . '/lib/settings-helpers.php';

function v6_post( array $post ): string {
	return st_call( 'mlab_smtp_handle_fallback', 'mlab_smtp_fallback', $post );
}
function v6_flash(): array {
	return (array) get_transient( 'mlab_smtp_flash_' . get_current_user_id() );
}
function v6_step( int $step ): string {
	return ui_render( 'mlab_smtp_render_fallback_flow', array( 'step' => (string) $step ) );
}
function v6_reset( array $extra = array() ): void {
	ui_reset( array_merge( array( 'provider' => 'm365', 'm365_tenant' => 't', 'm365_client_id' => 'c', 'm365_client_secret' => 'secret-1234567890', 'fb_provider' => 'smtp', 'fb_smtp_host' => '', 'fb_smtp_user' => '', 'fb_smtp_pass' => '' ), $extra ) );
	mlab_http_reset();
	delete_transient( 'mlab_smtp_flash_' . get_current_user_id() );
}
const V6_KEY = 're_fallback_key_1234567890';

// Drei Schritte, alles Nötige auf der ersten Seite.
v6_reset();
assert_same( 3, count( mlab_smtp_fallback_steps() ), 'three steps' );
$html = v6_step( 1 );
foreach ( array( 'provider', 'fb_smtp_host', 'fb_smtp_pass', 'fb_resend_api_key', 'fb_from_email' ) as $name ) {
	assert_contains( 'name="' . $name . '"', $html, "step 1 has $name" );
}
assert_same( 1, preg_match_all( '/<button type="submit"/', $html ), 'step 1 has one button' );
assert_contains( 'Zuerst die Zugangsdaten eintragen', v6_step( 2 ), 'step 2 needs credentials' );
assert_contains( 'Schritt 3 von 3', v6_step( 9 ), 'old addresses end at the last step' );

// Klick 1: speichern und prüfen in einem.
mlab_http_mock( '#api\.resend\.com/domains#', 401, array( 'name' => 'restricted_api_key', 'message' => 'This API key is restricted to only send emails' ) );
assert_same( 'redirect:' . mlab_smtp_fallback_url( 2 ), v6_post( array( 'step' => 1, 'provider' => 'resend', 'fb_resend_api_key' => V6_KEY, 'fb_from_email' => 'web@example.ch', 'fb_smtp_host' => 'ignored.example' ) ), 'valid data lead to the test mail' );
assert_same( array( 'resend', V6_KEY, 'web@example.ch', '' ), array( mlab_smtp_get( 'fb_provider' ), mlab_smtp_get( 'fb_resend_api_key' ), mlab_smtp_get( 'fb_from_email' ), mlab_smtp_get( 'fb_smtp_host' ) ), 'only fields of the chosen provider and the sender are saved' );
assert_true( mlab_smtp_route_state( 'fallback' )['geprueft'], 'connection is checked' );
assert_same( 0, (int) mlab_smtp_get( 'fallback_enabled' ), 'not switched on yet' );

// Klick 2: Testmail, danach ist der Ersatzweg eingeschaltet.
$html = v6_step( 2 );
assert_same( 1, preg_match( '/name="activate"[^>]*checked/', $html ), 'switching on is preselected' );
assert_contains( 'web@example.ch', $html, 'step 2 names the sender' );
mlab_http_mock( '#api\.resend\.com/emails#', 200, array( 'id' => 'mail-1' ) );
assert_same( 'redirect:' . mlab_smtp_fallback_url( 3 ), v6_post( array( 'step' => 2, 'to' => 'me@example.ch', 'activate' => '1' ) ), 'accepted test mail leads to the end' );
assert_same( 1, (int) mlab_smtp_get( 'fallback_enabled' ), 'the accepted test mail switches the fallback on' );
assert_contains( 'Der Ersatzweg ist eingeschaltet', ui_text( v6_step( 3 ) ), 'step 3 confirms' );
assert_true( ! str_contains( v6_step( 2 ), 'name="activate"' ), 'no switch when it is on already' );

// Ohne Häkchen bleibt er aus und lässt sich am Schluss einschalten.
mlab_smtp_store( array( 'fallback_enabled' => 0 ) );
v6_post( array( 'step' => 2, 'to' => 'me@example.ch' ) );
assert_same( 0, (int) mlab_smtp_get( 'fallback_enabled' ), 'without the tick it stays off' );
assert_contains( 'value="activate"', v6_step( 3 ), 'step 3 offers switching on' );
v6_post( array( 'step' => 3, 'do' => 'activate' ) );
assert_same( 1, (int) mlab_smtp_get( 'fallback_enabled' ), 'switched on by hand' );

// Fehlschläge schalten nie ein.
mlab_smtp_store( array( 'fallback_enabled' => 0 ) );
delete_option( MLAB_SMTP_READINESS_OPTION );
mlab_http_reset();
mlab_http_mock( '#api\.resend\.com/emails#', 403, array( 'name' => 'validation_error', 'message' => 'The example.ch domain is not verified.' ) );
assert_same( 'redirect:' . mlab_smtp_fallback_url( 2 ), v6_post( array( 'step' => 2, 'to' => 'me@example.ch', 'activate' => '1' ) ), 'rejected test mail stays on step 2' );
assert_same( 'redirect:' . mlab_smtp_fallback_url( 2 ), v6_post( array( 'step' => 2, 'to' => 'kaputt', 'activate' => '1' ) ), 'invalid address stays on step 2' );
assert_same( 0, (int) mlab_smtp_get( 'fallback_enabled' ), 'a failure never switches on' );

// Fehler auf Schritt 1 nennen die fehlende Angabe und behalten die Wahl.
v6_reset();
assert_same( 'redirect:' . mlab_smtp_fallback_url( 1 ), v6_post( array( 'step' => 1, 'provider' => 'smtp', 'fb_smtp_host' => '' ) ), 'missing server stays on step 1' );
assert_same( 'error', v6_flash()['type'], 'with an error' );
assert_same( 'redirect:' . mlab_smtp_fallback_url( 1 ), v6_post( array( 'step' => 1, 'provider' => 'm365' ) ), 'an impossible provider is refused' );
assert_same( 'smtp', mlab_smtp_get( 'fb_provider' ), 'and not stored' );

// Nach einer Änderung genügt eine neue Testmail: die alte Verbindungsprüfung hält den Ablauf nicht in einer Schleife.
function v6_working( array $extra = array() ): void {
	v6_reset( array_merge( array( 'fb_provider' => 'resend', 'fb_resend_api_key' => V6_KEY, 'from_email' => 'info@example.ch' ), $extra ) );
	mlab_http_mock( '#api\.resend\.com/domains#', 200, array( 'data' => array() ) );
	mlab_http_mock( '#api\.resend\.com/emails#', 200, array( 'id' => 'mail-1' ) );
	mlab_smtp_readiness_record( 'fallback', 'check', true );
	mlab_smtp_readiness_record( 'fallback', 'test', true, 'me@example.ch' );
}
v6_working();
mlab_smtp_store( array( 'from_email' => 'neu@example.ch' ) );
assert_true( ! mlab_smtp_fallback_tested_answer()['tested'], 'a changed sender needs a new test' );
v6_post( array( 'step' => 2, 'to' => 'me@example.ch', 'activate' => '1' ) );
assert_true( mlab_smtp_fallback_tested_answer()['tested'], 'the new test mail is enough' );
assert_same( 1, (int) mlab_smtp_get( 'fallback_enabled' ), 'and switches the fallback on' );

// Ein eingeschalteter Ersatzweg bleibt unverändert, bis die neuen Angaben funktionieren.
function v6_live(): array {
	return array( mlab_smtp_get( 'fb_provider' ), mlab_smtp_get( 'fb_resend_api_key' ), mlab_smtp_get( 'fb_smtp_host' ), (int) mlab_smtp_get( 'fallback_enabled' ), mlab_smtp_fallback_tested_answer()['tested'] );
}
v6_working( array( 'fallback_enabled' => 1 ) );
$live = v6_live();
v6_post( array( 'step' => 1, 'provider' => 'smtp', 'fb_smtp_host' => '' ) );
assert_same( $live, v6_live(), 'an empty server does not replace a working fallback' );
assert_contains( 'bisherige Ersatzweg bleibt', v6_flash()['message'], 'and the message says so' );
v6_post( array( 'step' => 1, 'provider' => 'smtp', 'fb_smtp_host' => 'smtp.example.net', 'fb_from_email' => 'kaputt' ) );
assert_same( $live, v6_live(), 'invalid data do not replace it' );
mlab_http_reset();
mlab_http_mock( '#api\.resend\.com/domains#', 401, array( 'name' => 'invalid_api_key', 'message' => 'API key is invalid' ) );
v6_post( array( 'step' => 1, 'provider' => 'resend', 'fb_resend_api_key' => 're_wrong_key_123456789012' ) );
assert_same( $live, v6_live(), 'a refused key does not replace it' );

// Nur der geführte Ablauf mit Testmail schaltet ein, kein Speichern über REST.
assert_true( ! isset( mlab_smtp_key_groups()['fallback'] ), 'no save group switches the fallback on without a test' );

// Ein Weg, ein Text: Einstellungen, Übersicht und Prüfungen nennen denselben nächsten Schritt.
v6_working();
assert_same( mlab_smtp_fallback_url( 3 ), mlab_smtp_fallback_next_step()['url'], 'tested but off: switch on' );
foreach ( array( 'mlab_smtp_render_overview', 'mlab_smtp_render_settings' ) as $view ) {
	$html = ui_render( $view );
	assert_contains( esc_url( mlab_smtp_fallback_url( 3 ) ), $html, "$view leads to the switch" );
	assert_true( ! str_contains( $html, esc_url( mlab_smtp_fallback_url( 2 ) ) ), "$view does not ask for another test" );
}
assert_same( mlab_smtp_fallback_url( 3 ), mlab_smtp_health_fallback()['action_url'], 'checks: same step' );

delete_option( MLAB_SMTP_OPTION );
delete_option( MLAB_SMTP_READINESS_OPTION );
t_finish();
