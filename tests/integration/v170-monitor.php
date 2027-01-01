<?php
// 1.7.0: tägliche Domain-Prüfung (Pro) meldet verschwundene Einträge nach zwei Tagen und gibt Entwarnung.
require dirname( __DIR__ ) . '/bootstrap-wp.php';
require dirname( __DIR__ ) . '/lib/license-helpers.php';

$GLOBALS['t_dns'] = array();
foreach ( array( 'monitor.ch', '_dmarc.monitor.ch', 'web._domainkey.monitor.ch' ) as $host ) {
	foreach ( array( DNS_TXT, DNS_CNAME ) as $type ) {
		add_filter(
			'pre_transient_mlab_smtp_dns_' . md5( $type . '|' . $host ),
			static function () use ( $host, $type ) {
				$value = DNS_TXT === $type ? ( $GLOBALS['t_dns'][ $host ] ?? '' ) : '';
				return null === $value ? array( 'status' => 'fail' ) : array( 'status' => 'ok', 'records' => '' === $value ? array() : array( array( 'txt' => $value ) ) );
			}
		);
	}
}
/** DNS der Domain; null = DNS antwortet nicht. */
function t_dns( ?string $spf = 'v=spf1 -all', ?string $dkim = 'v=DKIM1; p=YWJjZA==', ?string $dmarc = 'v=DMARC1; p=none' ): void {
	$GLOBALS['t_dns'] = array( 'monitor.ch' => $spf, 'web._domainkey.monitor.ch' => $dkim, '_dmarc.monitor.ch' => $dmarc );
}
/** Ein Tag später: täglicher Lauf. */
function t_day(): array {
	$state               = get_option( 'mlab_smtp_monitor', array() );
	$state['checked_at'] = time() - 21 * HOUR_IN_SECONDS;
	update_option( 'mlab_smtp_monitor', $state );
	$GLOBALS['t_mails'] = array();
	mlab_smtp_monitor_run();
	return $GLOBALS['t_mails'];
}

$staging = get_option( MLAB_SMTP_STAGING_OPTION, array() );
mlab_smtp_staging_put( array( 'mode' => 'off' ) );
delete_option( MLAB_SMTP_OPTION );
delete_option( 'mlab_smtp_monitor' );
mlab_smtp_store( array( 'provider' => 'smtp', 'smtp_host' => 'smtp.monitor.ch', 'smtp_user' => 'u', 'smtp_pass' => 'p', 'setup_done' => 1, 'from_email' => 'info@monitor.ch', 'dkim_selector' => 'web', 'notify_email' => 'admin@monitor.ch' ) );
mlab_mail_trap();
t_dns();

mlab_license_fake( false );
mlab_smtp_monitor_run();
assert_same( false, get_option( 'mlab_smtp_monitor' ), 'without Pro: no check' );

mlab_license_fake( true );
assert_true( false !== has_action( 'mlab_smtp_daily', 'mlab_smtp_monitor_run' ), 'runs with the daily job' );
assert_same( 0, count( t_day() ), 'all good: no mail' );
assert_same( 'found', mlab_smtp_domain_last_report( 'primary' )['SPF'], 'settings show the result of the daily check' );

t_dns( '' );
assert_same( 0, count( t_day() ), 'first bad day: no mail yet' );
mlab_smtp_monitor_run();
assert_same( 0, count( $GLOBALS['t_mails'] ), 'a second run within hours does not count, even after midnight' );
$mails = t_day();
assert_same( 1, count( $mails ), 'second bad day: one mail' );
assert_same( 'admin@monitor.ch', $mails[0]['to'], 'to the notification address' );
assert_contains( 'SPF', $mails[0]['message'], 'names the record' );
assert_contains( 'monitor.ch', $mails[0]['message'], 'names the domain' );
assert_true( ! str_contains( $mails[0]['message'], 'DMARC' ), 'and only the missing one' );
assert_same( 0, count( t_day() ), 'no daily repetition' );
t_dns( null );
assert_same( 0, count( t_day() ), 'DNS does not answer: neither alarm nor all-clear' );
t_dns();
$mails = t_day();
assert_same( 1, count( $mails ), 'record is back: all-clear' );
assert_contains( 'wieder in Ordnung', $mails[0]['subject'] . $mails[0]['message'], 'all-clear says so' );
assert_same( 0, count( t_day() ), 'all-clear only once' );

// Kurzer Ausfall: ein schlechter Tag, dann wieder gut.
t_dns( 'v=spf1 -all', '' );
t_day();
t_dns();
assert_same( 0, count( t_day() ), 'one bad day alone stays silent' );

// Ein Eintrag, den es nie gab, ist kein Alarm.
delete_option( 'mlab_smtp_monitor' );
t_dns( 'v=spf1 -all', 'v=DKIM1; p=YWJjZA==', '' );
t_day();
t_day();
assert_same( 0, count( t_day() ), 'never had DMARC: no alarm' );

// Ein neues Passwort ändert die Domain nicht: Warnung und Entwarnung bleiben bestehen.
delete_option( 'mlab_smtp_monitor' );
t_dns();
t_day();
t_dns( '' );
t_day();
mlab_smtp_store( array( 'smtp_pass' => 'neu' ) );
assert_same( 1, count( t_day() ), 'new password: warning still comes' );
mlab_smtp_store( array( 'smtp_pass' => 'neu2' ) );
t_dns();
assert_same( 1, count( t_day() ), 'new password: all-clear still comes' );
mlab_smtp_store( array( 'dkim_selector' => 'anderer' ) );
assert_same( 0, count( t_day() ), 'other selector: new history' );
mlab_smtp_store( array( 'dkim_selector' => 'web' ) );
assert_true( has_action( 'mlab_smtp_daily', 'mlab_smtp_monitor_run' ) > 10, 'log retention does not wait for DNS' );

// Nicht verschickte Warnung wird am nächsten Tag wiederholt.
delete_option( 'mlab_smtp_monitor' );
t_dns();
t_day();
t_dns( '' );
t_day();
mlab_mail_trap( static fn() => false );
t_day();
mlab_mail_trap();
assert_same( 1, count( t_day() ), 'failed warning is sent the next day' );

// Ausgeschaltete Benachrichtigung bleibt ausgeschaltet.
delete_option( 'mlab_smtp_monitor' );
mlab_smtp_store( array( 'notify_enabled' => 0 ) );
t_dns();
t_day();
t_dns( '' );
t_day();
assert_same( 0, count( t_day() ), 'notifications off: no mail' );
mlab_smtp_store( array( 'notify_enabled' => 1 ) );

// Eine Staging-Kopie prüft und meldet nichts.
delete_option( 'mlab_smtp_monitor' );
mlab_smtp_staging_put( array( 'mode' => 'block' ) );
mlab_smtp_monitor_run();
assert_same( false, get_option( 'mlab_smtp_monitor' ), 'staging copy stays silent' );
mlab_smtp_staging_put( array( 'mode' => 'off' ) );

// Der aktive Ersatzweg mit eigener Domain wird mitgeprüft, ein ausgeschalteter nicht.
mlab_smtp_store( array( 'fb_provider' => 'smtp', 'fb_smtp_host' => 'smtp.monitor.ch', 'fb_smtp_user' => 'u', 'fb_smtp_pass' => 'p', 'fb_from_email' => 'info@monitor.ch', 'fb_dkim_selector' => 'web', 'fallback_enabled' => 1 ) );
t_dns();
t_day();
t_dns( '' );
t_day();
$mails = t_day();
assert_same( 1, count( $mails ), 'both routes: one mail' );
assert_same( 1, substr_count( $mails[0]['message'], 'SPF' ), 'same domain is named once' );
mlab_smtp_store( array( 'fallback_enabled' => 0 ) );
t_day();
assert_same( array( 'primary' ), array_keys( get_option( 'mlab_smtp_monitor' )['routes'] ), 'inactive backup route is not checked' );

mlab_license_fake( false );
delete_option( 'mlab_smtp_monitor' );
update_option( MLAB_SMTP_STAGING_OPTION, $staging );
delete_option( MLAB_SMTP_OPTION );
t_finish();
