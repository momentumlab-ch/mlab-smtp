<?php
// 1.8.0, Zustand des Hauptwegs: Wegfehler und Mailfehler, Wartefrist bei geplanter Wiederholung, Ersatzweg, echte Versände.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';

const T = 1800000000;

// 1. Reine Regel: die erste zutreffende Zeile gilt.
$faults = array(
	array( array( 'smtp_phase' => 'connect', 'smtp_code' => 535 ), true ),
	array( array( 'smtp_phase' => 'command', 'smtp_code' => 550 ), false ),
	array( array( 'smtp_phase' => 'command', 'smtp_code' => 451 ), false ),
	array( array( 'http_status' => 0, 'transport' => true ), true ),
	array( array( 'http_status' => 401 ), true ),
	array( array( 'http_status' => 403 ), true ),
	array( array( 'http_status' => 408 ), true ),
	array( array( 'http_status' => 425 ), true ),
	array( array( 'http_status' => 429 ), true ),
	array( array( 'http_status' => 503 ), true ),
	array( array( 'http_status' => 422 ), false ),
	array( array( 'http_status' => 400 ), false ),
	array( array( 'http_status' => 400, 'route_fault' => true ), true ),
	array( array( 'http_status' => 0, 'local_failure' => true ), false ),
	array( array( 'local_failure' => true, 'route_fault' => true ), true ),
);
foreach ( $faults as $i => list( $info, $expected ) ) {
	assert_same( $expected, mlab_smtp_route_is_fault( $info ), 'fault rule ' . $i );
}

// 2. Verlauf, direkt über observe().
/** Ein Ergebnis des Hauptwegs (und weitere) beobachten. */
function t_see( string $class, array $info, string $uuid, int $now, array $extra = array(), array $more = array() ): void {
	$results = array_merge( array( array( 'route' => 'primary', 'class' => $class, 'info' => $info ) ), $more );
	mlab_smtp_route_health_observe( $results, array_merge( array( 'track' => true, 'mode' => 'sync', 'uuid' => $uuid ), $extra ), $now );
}
function t_backup( string $class ): array {
	return array( array( 'route' => 'fallback', 'class' => $class, 'info' => array() ) );
}
function t_stored() {
	return get_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, false );
}
$p401   = array( 'http_status' => 401 );
$p503   = array( 'http_status' => 503 );
$p550   = array( 'smtp_phase' => 'command', 'smtp_code' => 550 );
$queued = array( 'mode' => 'queued' );

mlab_e_reset();
assert_same(
	array( 'fails' => 0, 'fault_since' => 0, 'final' => false, 'rejected' => array(), 'last_reject' => 0, 'backup' => false ),
	mlab_smtp_route_health_get(),
	'empty state has all fields'
);
assert_same( '', mlab_smtp_route_signal( T ), 'empty state: no signal' );
t_see( 'accepted', array(), 'a', T );
assert_same( false, t_stored(), 'accepted on an empty state writes nothing' );

// wrong password at once
mlab_e_reset();
t_see( 'permanent', $p401, 'a', T );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'wrong password at once' );
assert_same( 1, mlab_smtp_route_health_get()['fails'], 'wrong password at once: fails 1' );
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", MLAB_SMTP_ROUTE_HEALTH_OPTION ) );
assert_true( in_array( $autoload, array( 'no', 'off' ), true ), 'option is not autoloaded' );

// planned retry waits
mlab_e_reset();
t_see( 'temporary', $p503, 'a', T, $queued );
assert_same( '', mlab_smtp_route_signal( T ), 'planned retry waits: at 0 s' );
assert_same( '', mlab_smtp_route_signal( T + 1799 ), 'planned retry waits: at 1799 s' );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T + 1800 ), 'planned retry waits: at 1800 s' );
t_see( 'temporary', $p503, 'a', T + 600, $queued );
assert_same( T, mlab_smtp_route_health_get()['fault_since'], 'fault_since keeps the first time' );

// retry planned by «retry in background», but not for a forced (test) mail
mlab_e_reset( array( 'retry_in_background' => 1 ) );
t_see( 'temporary', $p503, 'a', T );
assert_same( '', mlab_smtp_route_signal( T ), 'sync with background retry waits' );
mlab_e_reset( array( 'retry_in_background' => 1 ) );
mlab_smtp_flag( 'force', true );
t_see( 'temporary', $p503, 'a', T );
mlab_smtp_flag( 'force', false );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'forced mail: no retry planned' );
mlab_e_reset( array( 'retry_in_background' => 0 ) );
t_see( 'temporary', $p503, 'a', T );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'sync without background retry: at once' );
mlab_e_reset();
t_see( 'permanent', $p401, 'a', T, $queued, t_backup( 'temporary' ) );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'class of the main route counts: 401 is final' );
t_see( 'temporary', $p503, 'b', T + 1, $queued );
assert_same( true, mlab_smtp_route_health_get()['final'], 'final stays true' );

// retry succeeds
mlab_e_reset();
t_see( 'temporary', $p503, 'a', T, $queued );
t_see( 'accepted', array(), 'a', T + 300, $queued );
assert_same( false, t_stored(), 'retry succeeds: option deleted' );
assert_same( '', mlab_smtp_route_signal( T + 1800 ), 'retry succeeds: no signal later' );

// rejected mails
mlab_e_reset();
t_see( 'permanent', $p550, 'a', T );
t_see( 'permanent', $p550, 'b', T );
assert_same( '', mlab_smtp_route_signal( T ), 'two rejected addresses stay silent' );
t_see( 'permanent', $p550, 'c', T );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'three rejected in a row' );
t_see( 'permanent', $p550, 'd', T );
assert_same( array( 'b', 'c', 'd' ), mlab_smtp_route_health_get()['rejected'], 'only the last three are kept' );

mlab_e_reset();
foreach ( array( 1, 2, 3 ) as $n ) {
	t_see( 'temporary', array( 'smtp_phase' => 'command', 'smtp_code' => 451 ), 'a', T + $n, $queued );
}
assert_same( '', mlab_smtp_route_signal( T + 3600 ), 'one mail retried counts once' );
assert_same( array( 'a' ), mlab_smtp_route_health_get()['rejected'], 'one mail retried: one entry' );

mlab_e_reset();
t_see( 'permanent', $p550, 'a', T );
t_see( 'permanent', $p550, 'b', T );
t_see( 'accepted', array(), 'x', T );
t_see( 'permanent', $p550, 'c', T );
assert_same( '', mlab_smtp_route_signal( T ), 'success in between' );

mlab_e_reset();
foreach ( array( 'a', 'b', 'c' ) as $uuid ) {
	t_see( 'permanent', $p550, $uuid, T );
}
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T + 7 * DAY_IN_SECONDS ), 'rejections last seven days' );
assert_same( '', mlab_smtp_route_signal( T + 7 * DAY_IN_SECONDS + 1 ), 'rejections expire' );
t_see( 'permanent', $p550, 'd', T + 8 * DAY_IN_SECONDS );
assert_same( '', mlab_smtp_route_signal( T + 8 * DAY_IN_SECONDS ), 'after expiry the count starts again' );

// route faults
mlab_e_reset();
t_see( 'permanent', $p401, 'a', T );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T + 30 * DAY_IN_SECONDS ), 'route fault does not expire' );

mlab_e_reset();
t_see( 'permanent', $p401, 'a', T, array(), t_backup( 'accepted' ) );
assert_same( 'smtp_fallback_active', mlab_smtp_route_signal( T ), 'backup delivers' );

mlab_e_reset();
t_see( 'temporary', $p503, 'a', T, $queued, t_backup( 'accepted' ) );
assert_same( 'smtp_fallback_active', mlab_smtp_route_signal( T ), 'backup delivers after a temporary fault' );

mlab_e_reset();
t_see( 'permanent', $p401, 'a', T, array(), t_backup( 'permanent' ) );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal( T ), 'backup fails too' );

// without a result of the main route only «backup» follows, and only with a stored fault
mlab_e_reset();
mlab_smtp_route_health_observe( t_backup( 'accepted' ), array( 'track' => true, 'mode' => 'queued', 'uuid' => 'a' ), T );
assert_same( false, t_stored(), 'backup only, empty state: nothing written' );
t_see( 'permanent', $p401, 'a', T );
mlab_smtp_route_health_observe( t_backup( 'accepted' ), array( 'track' => true, 'mode' => 'queued', 'uuid' => 'b' ), T + 5 );
assert_same( 'smtp_fallback_active', mlab_smtp_route_signal( T + 5 ), 'backup only: backup delivers' );
assert_same( 1, mlab_smtp_route_health_get()['fails'], 'backup only: fails unchanged' );

// unclear and partial change nothing
mlab_e_reset();
t_see( 'permanent', $p401, 'a', T );
$before = t_stored();
t_see( 'unclear', array( 'http_status' => 0, 'transport' => true ), 'b', T + 10, array(), t_backup( 'accepted' ) );
assert_same( $before, t_stored(), 'unclear changes nothing' );
t_see( 'partial', array( 'partial' => true ), 'c', T + 20 );
assert_same( $before, t_stored(), 'partial changes nothing' );

// untracked mail
mlab_e_reset();
t_see( 'permanent', $p401, 'a', T, array( 'track' => false ) );
assert_same( false, t_stored(), 'untracked mail: no option' );

// an accepted mail clears a fault that another request stored after this one had looked
mlab_e_reset();
assert_same( false, t_stored(), 'stored by another request: this request has seen no option' );
$wpdb->insert(
	$wpdb->options,
	array(
		'option_name'  => MLAB_SMTP_ROUTE_HEALTH_OPTION,
		'option_value' => maybe_serialize( array( 'fails' => 1, 'fault_since' => T, 'final' => true ) ),
		'autoload'     => 'off',
	)
);
$count = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", MLAB_SMTP_ROUTE_HEALTH_OPTION ) );
assert_same( array( 1, false ), array( $count(), t_stored() ), 'stored by another request: row there, cache unaware' );
t_see( 'accepted', array(), 'a', T );
assert_same( 0, $count(), 'stored by another request: accepted mail deletes the row' );

// a damaged list of refused mails keeps only its strings
mlab_e_reset();
update_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, array( 'rejected' => array( 'a', array( 'x' ), 5, null, 'b' ) ) );
assert_same( array( 'a', 'b' ), mlab_smtp_route_health_get()['rejected'], 'damaged option: only strings are kept' );

// a broken stored value or result must not throw
mlab_e_reset();
update_option( MLAB_SMTP_ROUTE_HEALTH_OPTION, 'kaputt' );
assert_same( '', mlab_smtp_route_signal( T ), 'broken option: no signal' );
$boom = static function () {
	throw new RuntimeException( 'boom' );
};
add_filter( 'pre_option_' . MLAB_SMTP_ROUTE_HEALTH_OPTION, $boom );
$thrown = false;
try {
	t_see( 'permanent', $p401, 'a', T );
} catch ( Throwable $e ) {
	$thrown = true;
}
remove_filter( 'pre_option_' . MLAB_SMTP_ROUTE_HEALTH_OPTION, $boom );
assert_same( false, $thrown, 'observe never throws' );

// 3. Echte Versände.
$reply = static fn( int $code ): callable => static fn(): array => array( 'code' => $code, 'body' => 200 === $code ? array( 'id' => 'em_ok' ) : array( 'message' => 'nein' ) );

foreach ( array( 1, 0 ) as $log ) {
	mlab_e_reset( array( 'log_enabled' => $log ) );
	mlab_e_reply( '#api\.resend\.com/emails#', $reply( 401 ) );
	wp_mail( 'user@example.test', 'Betreff', 'Text' );
	assert_same( 'smtp_send_failing', mlab_smtp_route_signal(), "wp_mail 401, log_enabled $log" );
	assert_same( 1, mlab_smtp_state_get()['failures_since'], "wp_mail 401, log_enabled $log: state counts one failure as before" );
	$state = get_option( 'mlab_smtp_state' );
	mlab_smtp_route_health_observe( array( array( 'route' => 'primary', 'class' => 'permanent', 'info' => $p401 ) ), array( 'track' => true, 'mode' => 'sync', 'uuid' => 'z' ) );
	assert_same( $state, get_option( 'mlab_smtp_state' ), "log_enabled $log: observe leaves mlab_smtp_state alone" );
	mlab_http_reset();
	foreach ( $GLOBALS['mlab_e_filters'] as $cb ) {
		remove_filter( 'pre_http_request', $cb, 11 );
	}
	mlab_e_reply( '#api\.resend\.com/emails#', $reply( 200 ) );
	wp_mail( 'user@example.test', 'Betreff', 'Text' );
	assert_same( '', mlab_smtp_route_signal(), "wp_mail 200 clears, log_enabled $log" );
	assert_same( false, t_stored(), "wp_mail 200 deletes the option, log_enabled $log" );
}

// fallback delivers
mlab_e_reset();
mlab_e_with_fallback();
mlab_e_reply(
	'#api\.resend\.com/emails#',
	static fn( $url, $args ): array => 'Bearer ' . ENG_KEY === $args['headers']['Authorization'] ? array( 'code' => 401, 'body' => array() ) : array( 'code' => 200, 'body' => array( 'id' => 'em_ok' ) )
);
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 'smtp_fallback_active', mlab_smtp_route_signal(), 'wp_mail: fallback delivers' );

// temporary fault with background retry: silent, the worker delivers later
mlab_e_reset( array( 'retry_in_background' => 1 ) );
mlab_e_reply( '#api\.resend\.com/emails#', static fn( $url, $args, $n ): array => 1 === $n ? array( 'code' => 503, 'body' => array() ) : array( 'code' => 200, 'body' => array( 'id' => 'em_ok' ) ) );
assert_same( true, wp_mail( 'user@example.test', 'Betreff', 'Text' ), 'wp_mail 503 with retry: accepted for later' );
assert_same( 1, mlab_smtp_route_health_get()['fails'], 'wp_mail 503 with retry: counted' );
assert_same( '', mlab_smtp_route_signal(), 'wp_mail 503 with retry: silent' );
// The worker delivers it later: the fault is gone.
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_attempt_at = 0', mlab_smtp_table( 'messages' ) ) );
assert_same( array( 'accepted' => 1 ), mlab_smtp_process_queue(), 'worker retry: delivered' );
assert_same( false, t_stored(), 'worker retry: the state is gone' );

// a test mail (forced, tracked) that is accepted clears a fault
mlab_e_reset();
mlab_e_reply( '#api\.resend\.com/emails#', static fn( $url, $args, $n ): array => 1 === $n ? array( 'code' => 401, 'body' => array() ) : array( 'code' => 200, 'body' => array( 'id' => 'em_ok' ) ) );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal(), 'test mail: fault before' );
assert_same( true, mlab_smtp_run_test( 'user@example.test' )['sent'], 'test mail: accepted' );
assert_same( false, t_stored(), 'test mail: the state is gone' );

// missing credentials
mlab_e_reset( array( 'resend_api_key' => '' ) );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 'smtp_send_failing', mlab_smtp_route_signal(), 'wp_mail without credentials' );

// worker
mlab_e_reset();
mlab_e_reply( '#api\.resend\.com/emails#', $reply( 401 ) );
mlab_e_queue_message();
mlab_smtp_process_queue();
assert_same( 'smtp_send_failing', mlab_smtp_route_signal(), 'worker: 401 from the queue' );

// Google und Microsoft 365: HTTP 400 vom Token-Endpunkt
$providers = array(
	'google' => array( '#oauth2\.googleapis\.com/token#', array( 'google_client_id' => 'cid', 'google_client_secret' => 'sec', 'google_refresh_token' => 'ref' ) ),
	'm365'   => array( '#login\.microsoftonline\.com#', array( 'm365_tenant' => 'ten', 'm365_client_id' => 'cid', 'm365_client_secret' => 'sec' ) ),
);
foreach ( $providers as $provider => list( $pattern, $settings ) ) {
	mlab_e_reset( array_merge( array( 'provider' => $provider ), $settings ) );
	mlab_smtp_clear_tokens();
	mlab_http_mock( $pattern, 400, array( 'error' => 'invalid_grant' ) );
	wp_mail( 'user@example.test', 'Betreff', 'Text' );
	assert_same( 'smtp_send_failing', mlab_smtp_route_signal(), "$provider: token endpoint 400" );

	// Bestehende Angaben des Fehlers bleiben neben dem Kennzeichen erhalten.
	$error = call_user_func( mlab_smtp_provider_def( $provider )['token'], true );
	$data  = (array) $error->get_error_data();
	assert_same( 400, $data['status'] ?? 0, "$provider: status kept" );
	assert_same( true, $data['route_fault'] ?? false, "$provider: marked as route fault" );
	mlab_http_reset();
	$data = (array) call_user_func( mlab_smtp_provider_def( $provider )['token'], true )->get_error_data();
	assert_same( true, $data['transport'] ?? false, "$provider: transport kept" );
}
mlab_e_reset( array( 'provider' => 'google', 'google_refresh_token' => '' ) );
$data = (array) mlab_smtp_google_token()->get_error_data();
assert_same( true, $data['route_fault'] ?? false, 'google not connected: marked as route fault' );

mlab_e_reset();
t_finish();
