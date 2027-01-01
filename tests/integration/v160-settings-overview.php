<?php
// 1.6.0: aufgeräumte Einstellungen, Übersicht ohne Wiederholungen und ohne Netzabfragen beim Seitenaufbau.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/ui-helpers.php';
require dirname( __DIR__ ) . '/lib/settings-helpers.php';
ui_all_ok();
delete_option( 'mlab_smtp_license_grant' );
delete_option( MLAB_SMTP_ALERTS_OPTION );
foreach ( array( 'primary', 'fallback' ) as $route ) {
	delete_transient( mlab_smtp_domain_report_key( $route ) );
}
mlab_smtp_store( array( 'license_url' => 'https://license.example.com', 'license_key' => 'MLAB-test-license-12345' ) );

/** DNS-Abfragen laufen immer zuerst über den Zwischenspeicher: jeder Zugriff darauf zählt als Abfrage. */
$lookups = 0;
add_filter( 'query', static function ( $sql ) use ( &$lookups ) {
	$lookups += str_contains( $sql, '_transient_mlab_smtp_dns_' ) ? 1 : 0;
	return $sql;
} );
add_filter( 'pre_option', static function ( $pre, $name ) use ( &$lookups ) {
	$lookups += str_contains( $name, '_transient_mlab_smtp_dns_' ) && ! str_contains( $name, 'timeout' ) ? 1 : 0;
	return $pre;
}, 10, 2 );

// Einstellungen.
mlab_http_reset();
$lookups = 0;
$html    = st_render();
assert_same( 0, count( mlab_http_requests() ), 'settings: no HTTP request while the page is built' );
assert_same( 0, $lookups, 'settings: no DNS lookup while the page is built' );
$advanced = strpos( $html, 'id="mlab-advanced"' );
assert_true( false !== $advanced, 'advanced area exists' );
foreach ( array( 'connection', 'sender', 'fallback', 'notify', 'log' ) as $id ) {
	assert_true( strpos( $html, 'id="mlab-s-' . $id . '"' ) < $advanced, "$id is visible at once" );
}
foreach ( array( 'delivery', 'webhooks', 'staging', 'alerts', 'privacy', 'encryption' ) as $id ) {
	assert_true( strpos( $html, 'id="mlab-s-' . $id . '"' ) > $advanced, "$id is advanced" );
}
assert_same( 0, preg_match( '/<details[^>]*id="mlab-advanced"[^>]* open/', $html ), 'advanced area starts closed' );
assert_true( ! str_contains( $html, 'name="fb_smtp_host"' ) && ! str_contains( $html, 'name="fallback_enabled"' ), 'fallback data are edited in one place only' );
mlab_smtp_staging_put( array( 'mode' => 'block' ) );
assert_same( 1, preg_match( '/<details[^>]*id="mlab-advanced"[^>]* open/', st_render() ), 'blocked sending opens the advanced area' );
mlab_smtp_staging_put( array( 'mode' => 'off' ) );

// Speichern lässt den Ersatzweg in Ruhe, obwohl seine Felder nicht mehr im Formular sind.
st_call( 'mlab_smtp_handle_save_settings', 'mlab_smtp_save_settings', array( 'log_enabled' => '1', 'from_email' => 'info@example.ch', 'notify_enabled' => '1' ) );
assert_same( array( 1, 'backup.example.ch', 'pw-one' ), array( (int) mlab_smtp_get( 'fallback_enabled' ), mlab_smtp_get( 'fb_smtp_host' ), mlab_smtp_get( 'fb_smtp_pass' ) ), 'saving the settings keeps the fallback' );
assert_true( mlab_smtp_route_state( 'fallback' )['getestet'], 'and its test' );

// DNS-Prüfung auf Knopfdruck, das Ergebnis bleibt bis zur nächsten Änderung sichtbar.
$empty = static fn() => array( 'status' => 'ok', 'records' => array() );
foreach ( array( 'example.ch', '_dmarc.example.ch' ) as $host ) {
	add_filter( 'pre_transient_mlab_smtp_dns_' . md5( DNS_TXT . '|' . $host ), $empty );
}
assert_contains( 'Noch nicht geprüft', ui_text( ui_render( 'mlab_smtp_render_domain_checks' ) ), 'DNS: not checked yet' );
st_call( 'mlab_smtp_handle_domain_recheck', 'mlab_smtp_domain_recheck', array( 'route' => 'fallback' ) );
assert_contains( 'Eintrag fehlt', ui_text( ui_render( 'mlab_smtp_render_domain_checks' ) ), 'DNS: result is shown' );
mlab_smtp_store( array( 'fb_from_email' => 'web@other.example' ) );
assert_true( ! str_contains( ui_text( ui_render( 'mlab_smtp_render_domain_checks' ) ), 'Eintrag fehlt' ), 'DNS: a result of another sender is not shown' );

// Lizenz wird täglich im Hintergrund geprüft.
mlab_http_reset();
mlab_http_mock( '#license\.example\.com/#', 200, array( 'products' => array( array( 'slug' => 'mlab-smtp-pro', 'unlocked' => true ) ) ) );
mlab_smtp_license_daily();
assert_true( mlab_smtp_has_pro(), 'daily job renews the licence' );
mlab_smtp_store( array( 'license_url' => '', 'license_key' => '' ) );
mlab_http_reset();
mlab_smtp_license_daily();
assert_same( 0, count( mlab_http_requests() ), 'without a licence nothing is sent' );
assert_true( false !== has_action( 'mlab_smtp_daily', 'mlab_smtp_license_daily' ), 'hooked to the daily job' );

// Übersicht.
mlab_smtp_store( array( 'fb_from_email' => 'web@example.ch' ) );
mlab_smtp_readiness_record( 'fallback', 'check', true );
mlab_smtp_readiness_record( 'fallback', 'test', true, 'a@example.ch' );
mlab_http_reset();
$lookups = 0;
$html    = ui_render( 'mlab_smtp_render_overview' );
$text    = ui_text( $html );
assert_same( 0, count( mlab_http_requests() ), 'overview: no HTTP request while the page is built' );
assert_same( 0, $lookups, 'overview: no DNS lookup while the page is built' );
assert_contains( 'data-mlab-health', $html, 'overview: checks are loaded afterwards' );
assert_contains( 'checks=1', $html, 'overview: a link replaces JavaScript' );
assert_true( ! str_contains( $text, 'Was muss ich tun?' ), 'overview: no empty to-do list' );
assert_true( ! str_contains( $text, 'Ist der Ersatzweg tatsächlich getestet?' ), 'overview: fallback state is said once' );
assert_same( 1, substr_count( $html, 'web@example.ch' ), 'overview: fallback card shows its own sender' );

// Fehler stehen an einer Stelle mit Zahl, die Karte zählt nur Wartendes.
mlab_t_msg( array( 'status' => 'failed', 'last_error' => 'x' ) );
$card = ui_text( ui_render( 'mlab_t_queue_card' ) );
assert_true( ! str_contains( $card, 'fehlgeschlagen' ) && str_contains( $card, 'Wartend' ), 'queue card counts only waiting mail' );
assert_contains( 'Mit Problem, 7 Tage', ui_text( ui_render( 'mlab_smtp_render_overview' ) ), 'key figure names its period' );
mlab_t_reset_store(); // Die Zeile einer fehlgeschlagenen Mail hat einen eigenen Link.
mlab_smtp_state_set( array( 'failing_since' => time() - 600, 'failures_since' => 3, 'last_error' => 'invalid_grant' ) );
$text = ui_text( ui_render( 'mlab_smtp_render_overview' ) );
assert_contains( 'Nein, Mails werden nicht gesendet', $text, 'broken route: answer' );
assert_same( 1, substr_count( $text, 'Fehler beheben' ), 'broken route: said once' );

// Getestet, aber aus: die Aufgabe heisst «einschalten», nicht «testen».
mlab_smtp_state_set( array( 'failing_since' => 0, 'failures_since' => 0 ) );
mlab_smtp_store( array( 'fallback_enabled' => 0 ) );
$html = ui_render( 'mlab_smtp_render_overview' );
assert_contains( 'Der Ersatzweg ist noch nicht eingeschaltet', $html, 'tested but off: to-do names the missing step' );
assert_contains( esc_url( mlab_smtp_fallback_url( 3 ) ), $html, 'tested but off: leads to the switch' );
mlab_smtp_store( array( 'fallback_enabled' => 1 ) );

// Nachgeladene Prüfungen.
mlab_smtp_state_set( array( 'failing_since' => 0, 'failures_since' => 0 ) );
mlab_http_mock( '#api\.resend\.com/domains#', 200, array( 'data' => array( array( 'id' => 'd1', 'name' => 'example.ch', 'status' => 'verified' ) ) ) );
do_action( 'rest_api_init' );
$answer = mlab_smtp_rest_health();
assert_true( $answer['ok'] && str_contains( $answer['html'], 'DMARC' ), 'REST delivers the checks' );
assert_true( ! str_contains( $answer['html'], 'Endgültige Fehler' ), 'without repeating what the page says above' );
assert_contains( 'DMARC', ui_render( 'mlab_smtp_render_overview', array( 'checks' => '1' ) ), 'without JavaScript the link shows the checks' );
wp_set_current_user( 0 );
$request = new WP_REST_Request( 'POST', '/mlab-smtp/v1/health' );
assert_true( in_array( rest_do_request( $request )->get_status(), array( 401, 403 ), true ), 'checks need the capability' );

delete_option( MLAB_SMTP_OPTION );
delete_option( MLAB_SMTP_READINESS_OPTION );
// Ein Bericht gilt nur für das Konto, mit dem er entstand.
mlab_smtp_store( array( 'provider' => 'resend', 'resend_api_key' => 're_first_account_1234567' ) );
$first = mlab_smtp_domain_report_key( 'primary' );
mlab_smtp_store( array( 'resend_api_key' => 're_second_account_123456' ) );
assert_true( mlab_smtp_domain_report_key( 'primary' ) !== $first, 'another account needs a new domain report' );

// Die Rückmeldung der Domain-Prüfung steht bei der Prüfung, nicht ausser Sicht am Seitenanfang.
mlab_smtp_flash( 'success', 'DNS-Meldung' );
$_GET['feedback'] = 'domain';
ob_start();
mlab_smtp_render_header( 'settings' );
$head = (string) ob_get_clean();
$body = ui_render( 'mlab_smtp_render_settings', array( 'feedback' => 'domain' ) );
unset( $_GET['feedback'] );
assert_true( ! str_contains( $head, 'DNS-Meldung' ) && str_contains( substr( $body, (int) strpos( $body, 'id="mlab-s-domain"' ) ), 'DNS-Meldung' ), 'domain feedback is shown inside its section' );

// Die Lizenz gilt weiter, wenn sie im Hintergrund über http statt https erneuert wird.
mlab_smtp_store( array( 'license_url' => 'https://license.example.com', 'license_key' => 'MLAB-test-license-12345' ) );
delete_option( 'mlab_smtp_license_grant' );
mlab_http_reset();
mlab_http_mock( '#license\.example\.com/#', 200, array( 'products' => array( array( 'slug' => 'mlab-smtp-pro', 'unlocked' => true ) ) ) );
$scheme = 'https';
$home   = static function () use ( &$scheme ): string {
	return $scheme . '://example.test';
};
add_filter( 'home_url', $home );
mlab_smtp_license_refresh();
$scheme = 'http';
assert_true( mlab_smtp_has_pro(), 'licence is valid for both schemes' );
mlab_smtp_license_daily();
$sites = array_map( static fn( $r ) => $r['args']['headers']['X-MLAB-Site'] ?? '', mlab_http_requests() );
assert_same( array( 'https://example.test', 'https://example.test' ), $sites, 'the server always sees the same address' );
$scheme = 'https';
assert_true( mlab_smtp_has_pro(), 'still valid after the background renewal' );
remove_filter( 'home_url', $home );

delete_option( 'mlab_smtp_license_grant' );
t_finish();

/** Karte der Warteschlange mit der aktuellen Zusammenfassung. */
function mlab_t_queue_card(): void {
	mlab_smtp_render_queue_card( mlab_smtp_health_engine( true ) );
}
