<?php
// 1.8.0, Meldungen an MomentumLab Monitor: Zusammenstellung, stündlicher Auftrag, Ankündigen bei Änderung, Aufräumen.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/engine-helpers.php';
require dirname( __DIR__ ) . '/lib/license-helpers.php';

const HOOK = 'mlab_smtp_hourly';

$GLOBALS['t_changed'] = 0;
add_action(
	'mlab_mon_signals_changed',
	static function (): void {
		++$GLOBALS['t_changed'];
	}
);

/** Gesunde Website: eingerichtet, Versand frei, nichts wartend, keine Vergleichswerte, ohne Pro. */
function t_reset( array $settings = array() ): void {
	mlab_e_reset( $settings );
	foreach ( array( 'mlab_smtp_signals', 'mlab_smtp_monitor', 'mlab_smtp_days' ) as $option ) {
		delete_option( $option );
	}
	mlab_license_fake( false );
	$GLOBALS['t_changed'] = 0;
}

/** Wartende Mails: Alter und Abstand zum nächsten Versuch in Sekunden (negativ = überfällig). */
function t_waiting( int $count, int $age, int $next, string $status = 'temp_failed' ): void {
	for ( $i = 0; $i < $count; $i++ ) {
		mlab_t_msg(
			array(
				'status'          => $status,
				'created_at'      => time() - $age,
				'next_attempt_at' => time() + $next,
			)
		);
	}
}

/** Ein Ergebnis des Hauptwegs mit falschem Passwort. */
function t_fault( string $uuid = 'a' ): void {
	mlab_smtp_route_health_observe( array( array( 'route' => 'primary', 'class' => 'permanent', 'info' => array( 'http_status' => 401 ) ) ), array( 'track' => true, 'mode' => 'sync', 'uuid' => $uuid ) );
}

/** 35 Tage mit je zwei Mails als Vergleich. */
function t_days(): void {
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	$days  = array();
	for ( $i = 1; $i <= 35; $i++ ) {
		$days[ $today->modify( "-$i days" )->format( 'Y-m-d' ) ] = array( 2, 0, 0 );
	}
	update_option( MLAB_SMTP_DAYS_OPTION, $days, false );
}

/** Versendete Mails der letzten Stunden (nicht der letzten 60 Minuten). */
function t_sent( int $count ): void {
	t_waiting( $count, 2 * HOUR_IN_SECONDS, 0, 'accepted' );
}

/** Stand der Domain-Prüfung: je Weg Domain und Fehltage pro Eintrag. */
function t_monitor( array $routes ): void {
	$state = array( 'checked_at' => time(), 'routes' => array() );
	foreach ( $routes as $route => list( $domain, $bad ) ) {
		$records = array();
		foreach ( $bad as $type => $days ) {
			$records[ $type ] = array( 'bad' => $days, 'reported' => false );
		}
		$state['routes'][ $route ] = array( 'key' => 'k', 'domain' => $domain, 'records' => $records );
	}
	update_option( MLAB_SMTP_MONITOR_OPTION, $state, false );
}

$staging = get_option( MLAB_SMTP_STAGING_OPTION, array() );

const POLICY_MONITOR = 'Ist auf der Website das Plugin MomentumLab Monitor aktiv, übermittelt es technische Meldungen zum Mailversand an MomentumLab: eine Kennung der Störung und eine Anzahl. Empfänger, Betreffe und Inhalte werden nicht übermittelt.';

// 1. Ohne Monitor: kein Auftrag, ein vorhandener wird entfernt.
t_reset();
assert_same( false, function_exists( 'mlab_mon_report_soon' ), 'the monitor is not present' );
assert_true( ! str_contains( mlab_smtp_privacy_policy_text(), 'MomentumLab Monitor' ), 'without monitor: the privacy text does not mention it' );
wp_unschedule_hook( HOOK );
mlab_smtp_signals_schedule();
assert_same( false, wp_next_scheduled( HOOK ), 'without monitor: nothing is scheduled' );
wp_schedule_event( time() + 60, 'hourly', HOOK );
update_option( 'mlab_smtp_signals', array( 'codes' => array( 'smtp_volume_high' ), 'volume' => true ), false );
t_fault();
$GLOBALS['t_changed'] = 0;
do_action( HOOK );
assert_same( false, wp_next_scheduled( HOOK ), 'without monitor: the next run removes the job' );
assert_same( false, get_option( 'mlab_smtp_signals' ), 'without monitor: the run removes the stored option' );
assert_same( 0, $GLOBALS['t_changed'], 'without monitor: the run announces nothing' );

// Ab hier ist der Monitor da.
if ( ! function_exists( 'mlab_mon_report_soon' ) ) {
	function mlab_mon_report_soon(): void {}
}
assert_true( str_contains( mlab_smtp_privacy_policy_text(), POLICY_MONITOR ), 'with monitor: the privacy text names what is transmitted' );

// 2. Auftrag.
assert_true( false !== has_action( 'admin_init', 'mlab_smtp_signals_schedule' ), 'scheduled on admin_init' );
assert_true( false !== has_action( 'mlab_smtp_daily', 'mlab_smtp_signals_schedule' ), 'scheduled with the daily job' );
assert_true( false !== has_action( HOOK, 'mlab_smtp_signals_tick' ), 'the hourly job runs the tick' );
mlab_smtp_signals_schedule();
$first = wp_next_scheduled( HOOK );
assert_true( false !== $first, 'with monitor: job is scheduled' );
assert_same( 'hourly', wp_get_schedule( HOOK ), 'every hour' );
mlab_smtp_signals_schedule();
assert_same( $first, wp_next_scheduled( HOOK ), 'scheduled only once' );

// 3. Zusammenstellung.
t_reset();
assert_same( array(), mlab_smtp_signals(), 'healthy site' );

mlab_smtp_store( array( 'setup_done' => 0 ) );
t_fault();
t_waiting( 3, 2 * HOUR_IN_SECONDS, -2 * HOUR_IN_SECONDS );
assert_same( array( 'smtp_inactive' => 1 ), mlab_smtp_signals(), 'not set up: only smtp_inactive' );

t_reset();
t_fault();
mlab_smtp_staging_put( array( 'mode' => 'block' ) );
assert_same( array( 'smtp_inactive' => 1 ), mlab_smtp_signals(), 'staging block: only smtp_inactive' );
mlab_smtp_staging_put( array( 'mode' => 'redirect', 'test_email' => 'test@example.test' ) );
assert_same( array( 'smtp_inactive' => 1 ), mlab_smtp_signals(), 'staging redirect: only smtp_inactive' );

t_reset();
t_fault( 'a' );
t_fault( 'b' );
assert_same( array( 'smtp_send_failing' => 2 ), mlab_smtp_signals(), 'wrong password: number of failures' );
mlab_smtp_route_health_observe( array( array( 'route' => 'fallback', 'class' => 'accepted', 'info' => array() ) ), array( 'track' => true, 'mode' => 'sync', 'uuid' => 'c' ) );
assert_same( array( 'smtp_fallback_active' => 2 ), mlab_smtp_signals(), 'fallback delivers' );

// 4. Warteschlange.
t_reset();
t_waiting( 1, 40 * MINUTE_IN_SECONDS, -29 * MINUTE_IN_SECONDS );
assert_same( array(), mlab_smtp_signals(), 'one mail overdue 29 minutes: nothing' );
t_reset();
t_waiting( 1, 40 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS, 'queued' );
assert_same( array( 'smtp_queue_stalled' => 1 ), mlab_smtp_signals(), 'one mail overdue 31 minutes' );

// Dieselbe Grenze samt Filter wie beim Webhook.
$resolve = static fn( $pre, $host ) => 'hook.example.test' === $host ? array( '93.184.216.34' ) : $pre;
add_filter( 'mlab_smtp_resolve_host', $resolve, 10, 2 );
/** Gemeldete Anzahlen des Webhooks. */
function t_webhook(): array {
	$hooks = array_filter( mlab_http_requests(), static fn( array $r ): bool => str_contains( $r['url'], 'hook.example.test' ) );
	return array_values( array_map( static fn( array $r ): int => json_decode( $r['args']['body'], true )['counts']['affected'], $hooks ) );
}
t_reset();
delete_option( MLAB_SMTP_ALERTS_STATE );
mlab_http_mock( '#hook\.example\.test#', 200, array() );
assert_same( array(), mlab_smtp_alerts_save( array( 'url' => 'https://hook.example.test/alarm', 'events' => array( 'queue_stalled' => 1 ) ) ), 'webhook set up' );
t_waiting( 1, 20 * MINUTE_IN_SECONDS, -11 * MINUTE_IN_SECONDS );
mlab_smtp_alerts_check_queue();
assert_same( array( array(), array() ), array( mlab_smtp_signals(), t_webhook() ), 'below 30 minutes: neither signal nor webhook' );
$shorter = static fn(): int => 10 * MINUTE_IN_SECONDS;
add_filter( 'mlab_smtp_alert_stalled_after', $shorter );
mlab_smtp_alerts_check_queue();
assert_same( array( array( 'smtp_queue_stalled' => 1 ), array( 1 ) ), array( mlab_smtp_signals(), t_webhook() ), 'the filter applies to both' );
remove_filter( 'mlab_smtp_alert_stalled_after', $shorter );
delete_option( MLAB_SMTP_ALERTS_OPTION );
delete_option( MLAB_SMTP_ALERTS_STATE );
remove_filter( 'mlab_smtp_resolve_host', $resolve, 10 );

t_reset();
t_waiting( 2, 61 * MINUTE_IN_SECONDS, 600 );
assert_same( array(), mlab_smtp_signals(), 'two mails waiting 61 minutes: nothing' );
t_waiting( 1, 61 * MINUTE_IN_SECONDS, 600, 'queued' );
assert_same( array( 'smtp_queue_stalled' => 3 ), mlab_smtp_signals(), 'three mails waiting 61 minutes, retry in future' );
t_fault();
assert_same( array( 'smtp_send_failing' => 1 ), mlab_smtp_signals(), 'same with disturbed route: only smtp_send_failing' );
t_waiting( 1, 61 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS );
assert_same( array( 'smtp_send_failing' => 1, 'smtp_queue_stalled' => 1 ), mlab_smtp_signals(), 'an overdue mail is reported with a disturbed route too' );

t_reset();
t_waiting( 3, 59 * MINUTE_IN_SECONDS, 600 );
t_waiting( 3, 2 * HOUR_IN_SECONDS, 600, 'accepted' );
assert_same( array(), mlab_smtp_signals(), 'young or finished mails do not wait' );

// 5. Domain-Einträge (Pro).
t_reset( array( 'notify_enabled' => 0 ) );
mlab_license_fake( true );
t_monitor( array( 'primary' => array( 'monitor.ch', array( 'SPF' => 1, 'DKIM' => 0 ) ) ) );
assert_same( array(), mlab_smtp_signals(), 'one bad day: nothing' );
t_monitor( array( 'primary' => array( 'monitor.ch', array( 'SPF' => 2 ) ), 'fallback' => array( 'monitor.ch', array( 'SPF' => 3 ) ) ) );
assert_same( array( 'smtp_domain_record' => 1 ), mlab_smtp_signals(), 'same domain on both routes, SPF two days bad; notifications off change nothing' );
t_monitor( array( 'primary' => array( 'monitor.ch', array( 'SPF' => 2, 'DMARC' => 2 ) ), 'fallback' => array( 'other.ch', array( 'SPF' => 2 ) ) ) );
assert_same( array( 'smtp_domain_record' => 3 ), mlab_smtp_signals(), 'pairs of domain and record' );
mlab_license_fake( false );
assert_same( array(), mlab_smtp_signals(), 'without Pro: no domain signal' );

// 6. Menge (Pro).
t_reset( array( 'log_enabled' => 1 ) );
mlab_license_fake( true );
t_days();
t_sent( 60 );
assert_same( array( 'smtp_volume_high' => 60 ), mlab_smtp_signals(), 'volume with Pro: 60 mails at a median of 2' );
mlab_license_fake( false );
assert_same( array(), mlab_smtp_signals(), 'volume without Pro: nothing' );

// Hysterese: die gemeldete Warnung bleibt über der Entwarnungsgrenze, ohne Pro verschwindet sie samt Merker.
t_reset( array( 'log_enabled' => 1 ) );
mlab_license_fake( true );
t_days();
t_sent( 45 );
assert_same( array(), mlab_smtp_signals(), '45 mails without an active warning: nothing' );
t_sent( 15 );
do_action( HOOK );
assert_same( array( 'codes' => array( 'smtp_volume_high' ), 'volume' => true ), get_option( 'mlab_smtp_signals' ), 'the run stores codes and flag' );
mlab_t_reset_store();
t_sent( 45 );
assert_same( array( 'smtp_volume_high' => 45 ), mlab_smtp_signals(), 'an active warning stays at 45' );
mlab_license_fake( false );
do_action( HOOK );
assert_same( array( 'codes' => array(), 'volume' => false ), get_option( 'mlab_smtp_signals' ), 'Pro gone: the warning and its flag are gone' );
assert_same( 2, $GLOBALS['t_changed'], 'Pro gone: announced' );

// 7. Filter des Monitors.
t_reset();
assert_same( array( 'seo_new_404' => 3 ), apply_filters( 'mlab_mon_signals', array( 'seo_new_404' => 3 ) ), 'other plugins are kept' );
t_fault();
assert_same( array( 'seo_new_404' => 3, 'smtp_send_failing' => 1 ), apply_filters( 'mlab_mon_signals', array( 'seo_new_404' => 3 ) ), 'own signals are added' );
assert_same( array( 'smtp_send_failing' => 1 ), apply_filters( 'mlab_mon_signals', null ), 'input that is no array' );

// Fehler im Kern: nichts wird verändert oder gespeichert.
t_reset();
t_fault();
$boom = static function () {
	throw new Error( 'boom' );
};
add_filter( 'pre_option_mlab_smtp_route_health', $boom );
$thrown = false;
$out    = array();
try {
	$out = array( apply_filters( 'mlab_mon_signals', array( 'seo_new_404' => 3 ) ), apply_filters( 'mlab_mon_signals', 'kein Array' ) );
	do_action( HOOK );
} catch ( Throwable $e ) {
	$thrown = true;
}
remove_filter( 'pre_option_mlab_smtp_route_health', $boom );
assert_same( false, $thrown, 'error while collecting: no exception' );
assert_same( array( array( 'seo_new_404' => 3 ), 'kein Array' ), $out, 'error while collecting: input unchanged' );
assert_same( false, get_option( 'mlab_smtp_signals' ), 'error while collecting: the run stores nothing' );

// Fehler in einem Pro-Teil: Hauptweg und die übrigen Teile bleiben.
/** Pro, Hauptweg gestört, SPF fehlt und ungewöhnlich viele Mails. */
function t_all(): void {
	t_reset( array( 'log_enabled' => 1 ) );
	mlab_license_fake( true );
	t_days();
	t_sent( 60 );
	t_monitor( array( 'primary' => array( 'monitor.ch', array( 'SPF' => 2 ) ) ) );
	t_fault();
	$GLOBALS['t_changed'] = 0;
}
$without_volume = array( 'smtp_send_failing' => 1, 'smtp_domain_record' => 1 );
$limits         = array(
	'volume filter throws'          => $boom,
	'volume filter: unusable value' => static fn(): array => array( 'day_median' => 'viel' ),
);
foreach ( $limits as $label => $broken ) {
	t_all();
	add_filter( 'mlab_smtp_volume_limits', $broken );
	assert_same( array( 'seo_new_404' => 3 ) + $without_volume, apply_filters( 'mlab_mon_signals', array( 'seo_new_404' => 3 ) ), "$label: the other signals are reported" );
	do_action( HOOK );
	remove_filter( 'mlab_smtp_volume_limits', $broken );
	assert_same( array( 'codes' => array( 'smtp_domain_record', 'smtp_send_failing' ), 'volume' => false ), get_option( 'mlab_smtp_signals' ), "$label: the run stores" );
	assert_same( 1, $GLOBALS['t_changed'], "$label: the run announces" );
}

// Ein Fehler allein löscht den Merker der Mengenwarnung nicht.
t_all();
do_action( HOOK );
assert_same( true, get_option( 'mlab_smtp_signals' )['volume'], 'warning active' );
add_filter( 'mlab_smtp_volume_limits', $boom );
do_action( HOOK );
remove_filter( 'mlab_smtp_volume_limits', $boom );
assert_same( array( 'codes' => array( 'smtp_domain_record', 'smtp_send_failing' ), 'volume' => true ), get_option( 'mlab_smtp_signals' ), 'volume part fails: the flag is kept' );

t_all();
add_filter( 'pre_option_mlab_smtp_monitor', $boom );
assert_same( array( 'smtp_send_failing' => 1, 'smtp_volume_high' => 60 ), mlab_smtp_signals(), 'domain check throws: the rest is reported' );
remove_filter( 'pre_option_mlab_smtp_monitor', $boom );

t_all();
do_action( HOOK );
add_filter( 'pre_option_mlab_license_state', $boom );
mlab_license_reload();
assert_same( array( 'smtp_send_failing' => 1 ), mlab_smtp_signals(), 'license check throws: route signal survives' );
do_action( HOOK );
remove_filter( 'pre_option_mlab_license_state', $boom );
mlab_license_reload();
assert_same( array( 'codes' => array( 'smtp_send_failing' ), 'volume' => true ), get_option( 'mlab_smtp_signals' ), 'license check throws: the run stores, the flag is kept' );

wp_unschedule_hook( HOOK );
add_filter( 'pre_option_cron', $boom );
$thrown = false;
try {
	mlab_smtp_signals_schedule();
} catch ( Throwable $e ) {
	$thrown = true;
}
remove_filter( 'pre_option_cron', $boom );
assert_same( false, $thrown, 'scheduling never throws' );

// 8. Nur Kennung und Anzahl, und nur lesend.
t_reset( array( 'log_enabled' => 1 ) );
mlab_license_fake( true );
t_days();
t_sent( 60 );
t_fault();
t_waiting( 1, 61 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS );
t_monitor( array( 'primary' => array( 'monitor.ch', array( 'SPF' => 2 ) ) ) );
$writes = array();
$spy    = static function ( string $sql ) use ( &$writes ): string {
	if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $sql ) ) {
		$writes[] = $sql;
	}
	return $sql;
};
add_filter( 'query', $spy );
$signals = mlab_smtp_signals();
remove_filter( 'query', $spy );
assert_same( array(), $writes, 'collecting writes nothing' );
assert_same( array( 'smtp_send_failing', 'smtp_queue_stalled', 'smtp_domain_record', 'smtp_volume_high' ), array_keys( $signals ), 'all signals together' );
assert_same( array(), preg_grep( '/^smtp_[a-z_]{1,35}$/D', array_keys( $signals ), PREG_GREP_INVERT ), 'keys are codes' );
assert_same( array(), array_filter( $signals, static fn( $n ): bool => ! is_int( $n ) || $n < 1 ), 'values are integers above 0' );

// 9. Nur bei Änderung ankündigen.
t_reset();
do_action( HOOK );
do_action( HOOK );
assert_same( 0, $GLOBALS['t_changed'], 'healthy site: nothing to announce' );
t_waiting( 1, 40 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS );
do_action( HOOK );
do_action( HOOK );
assert_same( 1, $GLOBALS['t_changed'], 'two runs without a change: one action' );
t_waiting( 1, 40 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS );
do_action( HOOK );
assert_same( 1, $GLOBALS['t_changed'], 'another count: no action' );
mlab_smtp_store( array( 'setup_done' => 0 ) );
do_action( HOOK );
assert_same( 2, $GLOBALS['t_changed'], 'a new code: one action' );
assert_same( array( 'smtp_inactive' ), get_option( 'mlab_smtp_signals' )['codes'], 'codes are stored' );
mlab_smtp_store( array( 'setup_done' => 1 ) );
mlab_t_reset_store();
do_action( HOOK );
assert_same( 3, $GLOBALS['t_changed'], 'all-clear: one action' );
global $wpdb;
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'mlab_smtp_signals' ) );
assert_true( in_array( $autoload, array( 'no', 'off' ), true ), 'option is not autoloaded' );
t_fault();
t_waiting( 1, 40 * MINUTE_IN_SECONDS, -31 * MINUTE_IN_SECONDS );
do_action( HOOK );
assert_same( array( 'smtp_queue_stalled', 'smtp_send_failing' ), get_option( 'mlab_smtp_signals' )['codes'], 'codes are sorted' );

// 10. Ein Fehler beim Versand wird sofort angekündigt.
t_reset();
mlab_e_reply( '#api\.resend\.com/emails#', static fn( $url, $args, $n ): array => $n < 3 ? array( 'code' => 401, 'body' => array() ) : array( 'code' => 200, 'body' => array( 'id' => 'em_ok' ) ) );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 1, $GLOBALS['t_changed'], 'wp_mail with 401: one action' );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 1, $GLOBALS['t_changed'], 'second mail with 401: no further action' );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 2, $GLOBALS['t_changed'], 'accepted again: announced' );
wp_mail( 'user@example.test', 'Betreff', 'Text' );
assert_same( 2, $GLOBALS['t_changed'], 'healthy sending announces nothing' );

// Der Ersatzweg übernimmt nach dem Fehler: andere Kennung.
t_reset();
t_fault();
mlab_smtp_route_health_observe( array( array( 'route' => 'fallback', 'class' => 'accepted', 'info' => array() ) ), array( 'track' => true, 'mode' => 'sync', 'uuid' => 'b' ) );
assert_same( 2, $GLOBALS['t_changed'], 'fallback takes over: announced' );

// Ein Fehler eines Empfängers der Ankündigung stört den Versand nicht.
t_reset();
add_action( 'mlab_mon_signals_changed', $boom );
$thrown = false;
try {
	t_fault();
} catch ( Throwable $e ) {
	$thrown = true;
}
remove_action( 'mlab_mon_signals_changed', $boom );
assert_same( false, $thrown, 'announcing never throws' );
assert_same( 1, mlab_smtp_route_health_get()['fails'], 'the state is written before the announcement' );

// 11. Deaktivieren und Löschen.
t_reset();
t_fault();
mlab_smtp_signals_schedule();
do_action( HOOK );
mlab_smtp_engine_deactivate();
assert_same( false, wp_next_scheduled( HOOK ), 'deactivation removes the job' );

mlab_smtp_signals_schedule();
define( 'WP_UNINSTALL_PLUGIN', 'mlab-smtp/mlab-smtp.php' );
require MLAB_SMTP_DIR . 'uninstall.php';
assert_same( false, wp_next_scheduled( HOOK ), 'uninstall removes the job' );
assert_same( array( false, false ), array( get_option( 'mlab_smtp_signals' ), get_option( 'mlab_smtp_route_health' ) ), 'uninstall removes both options' );

// Testumgebung für die folgenden Dateien wiederherstellen.
mlab_smtp_db_activate();
mlab_license_fake( false );
update_option( MLAB_SMTP_STAGING_OPTION, $staging );
delete_option( MLAB_SMTP_OPTION );
t_finish();
