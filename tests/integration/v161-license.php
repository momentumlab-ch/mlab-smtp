<?php
// 1.6.1: SMTP Pro nutzt den gemeinsamen Lizenzschlüssel der Website (mlab-license-client).
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/ui-helpers.php';
require dirname( __DIR__ ) . '/lib/settings-helpers.php';
require dirname( __DIR__ ) . '/lib/license-helpers.php';

const T_KEY    = 'MLAB-AAAA-BBBB-CCCC-DDDD';
const T_SHARED = 'MLAB-EEEE-FFFF-GGGG-HHHH';

/** Frischer Stand: kein gemeinsamer Schlüssel, keine Antwort des Servers gemerkt. */
function t_license_reset(): void {
	foreach ( array( 'mlab_license_key', 'mlab_license_state', 'mlab_license_ping_at', 'mlab_smtp_license_grant' ) as $name ) {
		delete_option( $name );
	}
	mlab_license_reload();
	mlab_http_reset();
}

/** Antwort des Lizenzservers. */
function t_license_server( bool $unlocked, int $code = 200 ): void {
	$body = 200 === $code
		? array( 'products' => array( array( 'slug' => 'mlab-smtp-pro', 'name' => 'SMTP Pro', 'unlocked' => $unlocked ) ) )
		: array( 'code' => 'mlab_ls_invalid_license', 'message' => 'Der Lizenzschlüssel ist nicht gültig.' );
	mlab_http_mock( '#^https://momentumlab\.ch/wp-json/mlab-ls/v1/catalog$#', $code, $body );
}

/** Stand von 1.6.0: eigener, verschlüsselter Schlüssel in den Einstellungen. */
function t_license_old( string $key ): void {
	$options                = (array) get_option( MLAB_SMTP_OPTION, array() );
	$options['license_url'] = 'https://momentumlab.ch';
	$options['license_key'] = mlab_smtp_encrypt( $key );
	update_option( MLAB_SMTP_OPTION, $options, false );
	update_option( 'mlab_smtp_license_grant', array( 'enabled' => true ), false );
}

/** Zweites Plugin mit der Bibliothek im Plugin-Ordner anlegen oder entfernen. */
function t_other_plugin( bool $exists ): void {
	$dir   = WP_PLUGIN_DIR . '/t-other-mlab';
	$files = array( $dir . '/t-other-mlab.php', $dir . '/lib/mlab-license-client/load.php' );
	if ( $exists ) {
		wp_mkdir_p( dirname( $files[1] ) );
		array_map( static fn( $file ) => file_put_contents( $file, '<?php' ), $files );
		return;
	}
	array_map( 'unlink', $files );
	array_map( 'rmdir', array( $dir . '/lib/mlab-license-client', $dir . '/lib', $dir ) );
}

/** Text der Zusammenfassung «SMTP Pro» und des aufgeklappten Bereichs. */
function t_license_section(): string {
	$html = st_render();
	return substr( $html, (int) strpos( $html, 'id="mlab-s-license"' ) );
}

/** Ob der Bereich den Link zum Anfragen von Pro zeigt (1.6.3). */
function t_license_offer(): bool {
	return str_contains( t_license_section(), 'href="https://momentumlab.ch"' );
}

set_current_screen( MLAB_SMTP_SCREEN );
ui_all_ok();
assert_true( is_admin(), 'runs as an admin request' );

// Ein Schlüssel, den ein anderes Plugin oder Core gespeichert hat, schaltet SMTP Pro frei.
t_license_reset();
assert_true( ! mlab_smtp_has_pro(), 'no key: no Pro' );
t_license_server( true );
mlab_license()->save_key( T_SHARED );
assert_true( mlab_smtp_has_pro(), 'the shared key of the website unlocks Pro' );
assert_contains( 'Pro freigeschaltet', ui_text( t_license_section() ), 'settings: unlocked' );
assert_true( ! t_license_offer(), 'Pro active: no offer' );

// Alter SMTP-Schlüssel wird einmal übernommen und danach aus den Einstellungen entfernt.
t_license_reset();
t_license_server( true );
t_license_old( strtolower( T_KEY ) . ' ' );
mlab_smtp_license_adopt();
assert_same( T_KEY, get_option( 'mlab_license_key' ), 'former SMTP key becomes the shared key' );
assert_true( mlab_smtp_has_pro(), 'and keeps Pro without typing anything' );
$options = (array) get_option( MLAB_SMTP_OPTION );
assert_true( ! isset( $options['license_key'] ) && ! isset( $options['license_url'] ), 'former settings are gone' );
assert_same( false, get_option( 'mlab_smtp_license_grant' ), 'former grant is gone' );
assert_same( 'backup.example.ch', mlab_smtp_get( 'fb_smtp_host' ), 'mail settings stay' );
mlab_license()->save_key( '' );
mlab_http_reset();
mlab_smtp_license_adopt();
assert_same( '', mlab_license()->key(), 'a removed key does not come back' );
assert_same( 0, count( mlab_http_requests() ), 'nothing left to take over: no request' );

// Der gemeinsame Schlüssel gewinnt.
t_license_reset();
t_license_server( true );
mlab_license()->save_key( T_SHARED );
mlab_http_reset();
t_license_old( T_KEY );
mlab_smtp_license_adopt();
assert_same( T_SHARED, mlab_license()->key(), 'an existing shared key is never replaced' );
assert_same( 0, count( mlab_http_requests() ), 'and nothing is sent' );

// Ein vom Browser eingefülltes Passwort ist kein Schlüssel: weder senden noch unverschlüsselt speichern.
foreach ( array( 'Geheim-Passwort-1', 'PASSWORT-2027', '' ) as $junk ) {
	t_license_reset();
	t_license_old( $junk );
	mlab_smtp_license_adopt();
	assert_same( '', mlab_license()->key(), 'not a license key: ' . $junk );
	assert_same( 0, count( mlab_http_requests() ), 'never sent' );
	assert_true( ! isset( get_option( MLAB_SMTP_OPTION )['license_key'] ), 'and removed' );
}

// Ein Schlüssel für einen anderen Lizenzserver geht nicht an momentumlab.ch.
t_license_reset();
t_license_old( T_KEY );
$options                = get_option( MLAB_SMTP_OPTION );
$options['license_url'] = 'https://lizenz.example.ch';
update_option( MLAB_SMTP_OPTION, $options );
mlab_smtp_license_adopt();
assert_same( array( '', 0 ), array( mlab_license()->key(), count( mlab_http_requests() ) ), 'key of another server is dropped, not sent' );

// Die Lizenzbox spricht auch in regionalen Varianten die Sprache der Seite.
foreach ( array( 'fr_CH' => 'fr_FR', 'it_CH' => 'it_IT', 'de_AT' => 'de_DE', 'de_DE_formal' => 'de_DE', 'de_CH' => 'de_CH' ) as $locale => $want ) {
	$dir = MLAB_SMTP_DIR . 'lib/mlab-license-client/languages/mlab-license-client-';
	assert_same( $dir . $want . '.mo', apply_filters( 'load_textdomain_mofile', $dir . $locale . '.mo', 'mlab-license-client' ), "license box in $locale" );
}

// Jeder Zustand sagt, was los ist.
t_license_reset();
assert_contains( 'Lizenz eintragen', ui_text( t_license_section() ), 'no key' );
assert_true( t_license_offer(), 'no key: link to momentumlab.ch' );
t_license_server( false );
mlab_license()->save_key( T_KEY );
$text = ui_text( t_license_section() );
assert_true( t_license_offer(), 'license without Pro: link to momentumlab.ch' );
assert_contains( 'SMTP Pro nicht freigeschaltet', $text, 'valid license without SMTP Pro: summary' );
assert_contains( 'Ihre Lizenz schaltet SMTP Pro nicht frei', $text, 'valid license without SMTP Pro: explanation' );
t_license_server( false, 401 );
mlab_license()->refresh( true );
$text = ui_text( t_license_section() );
assert_contains( 'Bitte prüfen', $text, 'refused: summary' );
assert_contains( 'Der Lizenzschlüssel ist nicht gültig.', $text, 'refused: reason of the server' );
assert_true( ! str_contains( $text, 'schaltet SMTP Pro nicht frei' ), 'refused: no wrong explanation' );
assert_true( ! t_license_offer(), 'refused: no offer, the key needs a check' );

// Ausfall des Servers: Pro bleibt höchstens sieben Tage.
t_license_reset();
t_license_server( true );
mlab_license()->save_key( T_KEY );
mlab_http_reset();
mlab_license()->refresh( true );
assert_true( mlab_smtp_has_pro(), 'outage keeps Pro' );
$request = mlab_http_requests()[0];
assert_same( T_KEY, $request['args']['headers']['X-MLAB-License'] ?? '', 'key travels in a header' );
assert_true( ! str_contains( $request['url'], 'MLAB-' ), 'never in the address' );
$state            = mlab_license()->state();
$state['last_ok'] = time() - 8 * DAY_IN_SECONDS;
update_option( 'mlab_license_state', $state );
mlab_license_reload();
assert_true( ! mlab_smtp_has_pro(), 'but for seven days at most' );

// 1.6.2: Blockiert eine Firewall vor dem Lizenzserver die Abfrage, bleibt Pro an. Eine echte Absage gilt sofort.
t_license_reset();
t_license_server( true );
mlab_license()->save_key( T_KEY );
mlab_http_reset();
mlab_http_mock( '#mlab-ls/v1/catalog#', 403, '<html><h1>403 Forbidden</h1></html>' );
mlab_license()->refresh( true );
assert_same( array( 1, true, 'pro' ), array( count( mlab_http_requests() ), mlab_smtp_has_pro(), mlab_smtp_license_status() ), 'firewall page keeps Pro' );
mlab_http_reset();
t_license_server( false, 401 );
mlab_license()->refresh( true );
assert_same( 'refused', mlab_smtp_license_status(), 'refusal of the license server ends Pro at once' );

// Ohne Schlüssel sendet ein einzeln installiertes SMTP nichts an den Lizenzserver, auch nicht im Hintergrund.
$refresh = array( mlab_license(), 'refresh' );
t_license_reset();
do_action( 'mlab_license_refresh' );
assert_same( 0, count( mlab_http_requests() ), 'background job without a key: no request' );
add_action( 'mlab_license_refresh', $refresh );
mlab_license()->save_key( T_KEY );
update_option( 'mlab_license_state', array() );
mlab_license_reload();
mlab_http_reset();
do_action( 'mlab_license_refresh' );
assert_same( 1, count( mlab_http_requests() ), 'background job with a key: checked' );
t_other_plugin( true );
$active = static fn( $plugins ) => array_merge( (array) $plugins, array( 't-other-mlab/t-other-mlab.php' ) );
add_filter( 'option_active_plugins', $active );
t_license_reset();
do_action( 'mlab_license_refresh' );
assert_same( 1, count( mlab_http_requests() ), 'other MomentumLab plugins keep their background job' );
remove_filter( 'option_active_plugins', $active );
t_other_plugin( false );

// Die Meldung nach dem Prüfen steht im Bereich, darum ist er dann offen. Ein eigenes Formular gibt es nicht mehr.
assert_same( 0, preg_match( '/^id="mlab-s-license"[^>]* open/', t_license_section() ), 'section starts closed' );
set_transient( 'mlab_license_notice_' . get_current_user_id(), array( 'type' => 'error', 'message' => 'Lizenz-Meldung' ), 60 );
$section = t_license_section();
assert_same( 1, preg_match( '/^id="mlab-s-license"[^>]* open/', $section ), 'section is open after a check' );
assert_contains( 'Lizenz-Meldung', $section, 'with the message inside' );
assert_true( ! str_contains( $section, 'name="license_url"' ) && ! has_action( 'admin_post_mlab_smtp_license' ), 'no separate SMTP license form' );
mlab_http_reset();
st_render();
assert_same( 0, count( mlab_http_requests() ), 'building the page never waits for the server' );

// Mit MomentumLab Core: nur ein Link auf die zentrale Seite.
$central = static fn() => admin_url( 'admin.php?page=mlab-core' );
add_filter( 'mlab_license_admin_url', $central );
$section = t_license_section();
assert_true( str_contains( $section, 'page=mlab-core' ) && ! str_contains( $section, 'mlab-license-key' ), 'Core manages the key' );
remove_filter( 'mlab_license_admin_url', $central );

// Eine bisher in wp-config.php festgelegte SMTP-Lizenz gilt weiter.
t_license_reset();
t_license_server( true );
define( 'MLAB_SMTP_LICENSE_KEY', T_KEY );
define( 'MLAB_SMTP_LICENSE_URL', 'https://www.momentumlab.ch/' );
mlab_smtp_license_adopt();
assert_true( mlab_smtp_has_pro(), 'former constants keep Pro' );

// Beim Löschen von SMTP bleibt der Schlüssel nur, wenn ein anderes MomentumLab-Plugin ihn braucht.
define( 'WP_UNINSTALL_PLUGIN', 'mlab-smtp/mlab-smtp.php' );
t_other_plugin( true );
require MLAB_SMTP_DIR . 'uninstall.php';
assert_same( T_KEY, get_option( 'mlab_license_key' ), 'uninstall: key stays for another plugin' );
t_other_plugin( false );
wp_schedule_event( time() + 60, 'twicedaily', 'mlab_license_refresh' );
mlab_smtp_uninstall_license();
assert_same( array( false, false, false ), array( get_option( 'mlab_license_key' ), get_option( 'mlab_license_state' ), wp_next_scheduled( 'mlab_license_refresh' ) ), 'uninstall: last plugin leaves nothing behind' );
mlab_smtp_db_activate();

// Ein neu in wp-config.php gesetzter gemeinsamer Schlüssel wird beim nächsten Aufruf geprüft, nicht erst im Hintergrund.
t_license_reset();
t_license_server( true );
define( 'MLAB_LICENSE_KEY', T_SHARED );
mlab_smtp_license_check_fixed();
assert_true( mlab_smtp_has_pro(), 'constant: checked at once' );
mlab_smtp_license_check_fixed();
assert_same( 1, count( mlab_http_requests() ), 'constant: only once' );

t_license_reset();
t_finish();
