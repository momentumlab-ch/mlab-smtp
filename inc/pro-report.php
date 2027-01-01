<?php
/**
 * SMTP Pro: monthly report by mail. It is built from daily sums without recipients or subjects, because the log
 * may be kept for a few days only.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

// Date => array( sent, problems, sent by the backup route ). Days without reliable numbers are missing.
const MLAB_SMTP_DAYS_OPTION = 'mlab_smtp_days';
// Since when the log is known to be on, and the sums of the day on which it was cleared.
const MLAB_SMTP_DAYS_STATE = 'mlab_smtp_days_state';
// Month of the last report and the recipients that are done.
const MLAB_SMTP_REPORT_OPTION = 'mlab_smtp_report';
// Days the sums are kept: the previous month and the start of the current one.
const MLAB_SMTP_DAYS_KEPT = 62;

// Before the log is trimmed (10).
add_action( MLAB_SMTP_CRON_HOOK, 'mlab_smtp_days_run', 6 );
// After the domain check (15).
add_action( MLAB_SMTP_CRON_HOOK, 'mlab_smtp_report_run', 16 );
add_action( 'admin_post_mlab_smtp_report_test', 'mlab_smtp_report_test' );

/**
 * Daily job: records the sums.
 */
function mlab_smtp_days_run(): void {
	if ( mlab_smtp_pro_active() ) {
		mlab_smtp_days_collect();
	}
}

/**
 * Daily job: sends the report of the previous month once.
 */
function mlab_smtp_report_run(): void {
	if ( ! mlab_smtp_pro_active() ) {
		return;
	}
	if ( ! mlab_smtp_get( 'report_enabled' ) ) {
		delete_option( MLAB_SMTP_REPORT_OPTION );
		return;
	}
	$month = wp_date( 'Y-m' );
	$state = get_option( MLAB_SMTP_REPORT_OPTION );
	if ( ! is_array( $state ) ) {
		// Just switched on: the first report follows next month.
		$state = array(
			'month' => $month,
			'done'  => array( 'own', 'extra' ),
		);
	} elseif ( $month !== $state['month'] ) {
		$state = array(
			'month' => $month,
			'done'  => array(),
		);
	}
	mlab_smtp_report_deliver( $state );
}

/**
 * Sends the report to everyone who has not received it. A failed address is tried again on the next day.
 *
 * @param array{month:string, done:string[]} $state Month in which the report is due and finished recipients.
 */
function mlab_smtp_report_deliver( array $state ): void {
	$own        = mlab_smtp_notify_recipient();
	$recipients = array(
		'own'   => $own,
		'extra' => (string) mlab_smtp_get( 'report_email' ),
	);
	foreach ( array_diff_key( $recipients, array_flip( $state['done'] ) ) as $who => $to ) {
		$skip = 'extra' === $who && ( '' === $to || 0 === strcasecmp( $to, $own ) );
		if ( $skip || mlab_smtp_report_send( mlab_smtp_report_previous_month(), $to ) ) {
			$state['done'][] = $who;
		}
		update_option( MLAB_SMTP_REPORT_OPTION, $state, false );
	}
	update_option( MLAB_SMTP_REPORT_OPTION, $state, false );
}

/**
 * The previous month as YYYY-MM in the time zone of the site.
 */
function mlab_smtp_report_previous_month(): string {
	return ( new DateTimeImmutable( 'first day of last month', wp_timezone() ) )->format( 'Y-m' );
}

/**
 * Adds the finished days that the log still holds completely to the stored sums.
 */
function mlab_smtp_days_collect(): void {
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	$days  = (array) get_option( MLAB_SMTP_DAYS_OPTION, array() );
	if ( mlab_smtp_days_log_ran( $today ) ) {
		$days += array( $today->modify( '-1 day' )->format( 'Y-m-d' ) => array( 0, 0, 0 ) );
	}
	if ( mlab_smtp_get( 'log_enabled' ) ) {
		foreach ( mlab_smtp_days_from_log( $today ) as $date => $sums ) {
			// Deleted entries must not lower the numbers. A changed status (accepted, later returned) replaces them.
			if ( $sums[0] + $sums[1] >= array_sum( array_slice( $days[ $date ] ?? array(), 0, 2 ) ) ) {
				$days[ $date ] = $sums;
			}
		}
	}
	$oldest = $today->modify( '-' . MLAB_SMTP_DAYS_KEPT . ' days' )->format( 'Y-m-d' );
	$days   = array_filter( $days, static fn( $date ): bool => (string) $date >= $oldest, ARRAY_FILTER_USE_KEY );
	ksort( $days );
	update_option( MLAB_SMTP_DAYS_OPTION, $days, false );
}

/**
 * Whether the log was on during the whole previous day. Only then a day without mail is a real zero.
 *
 * @param DateTimeImmutable $today Start of the current day.
 */
function mlab_smtp_days_log_ran( DateTimeImmutable $today ): bool {
	$state = (array) get_option( MLAB_SMTP_DAYS_STATE, array() );
	$since = (string) ( $state['log_since'] ?? '' );
	$on    = mlab_smtp_get( 'log_enabled' ) && mlab_smtp_db_ready();
	if ( ( '' !== $since ) !== $on ) {
		$state['log_since'] = $on ? $today->format( 'Y-m-d' ) : '';
		update_option( MLAB_SMTP_DAYS_STATE, $state, false );
	}
	return $on && '' !== $since && $since < $today->modify( '-1 day' )->format( 'Y-m-d' );
}

/**
 * Sums of the finished days in the log. The oldest day is left out, the log may hold only a part of it.
 *
 * @param DateTimeImmutable $today Start of the current day.
 * @return array<string, array{0:int, 1:int, 2:int}>
 */
function mlab_smtp_days_from_log( DateTimeImmutable $today ): array {
	$dates  = array();
	$starts = array();
	for ( $ago = (int) mlab_smtp_get( 'log_retention' ) - 1; $ago >= 0; $ago-- ) {
		$day      = $today->modify( '-' . $ago . ' days' );
		$dates[]  = $day->format( 'Y-m-d' );
		$starts[] = $day->getTimestamp();
	}
	$sums = (array) ( get_option( MLAB_SMTP_DAYS_STATE, array() )['cleared'] ?? array() );
	foreach ( mlab_smtp_store_daily( $starts, time() ) as $row ) {
		$date = $dates[ (int) $row['day_no'] ] ?? '';
		if ( '' !== $date ) {
			$kept          = $sums[ $date ] ?? array( 0, 0, 0 );
			$sums[ $date ] = array( $kept[0] + (int) $row['sent'], $kept[1] + (int) $row['bad'], $kept[2] + (int) $row['sent_fallback'] );
		}
	}
	unset( $sums[ $today->format( 'Y-m-d' ) ] );
	return $sums;
}

/**
 * Clears the log without losing its mails for the report: finished days are recorded first, the sums of today are
 * kept and added to the mails that follow.
 */
function mlab_smtp_days_clear_log(): bool {
	if ( ! mlab_smtp_pro_active() ) {
		return mlab_smtp_log_clear();
	}
	mlab_smtp_days_collect();
	$date    = wp_date( 'Y-m-d' );
	$sums    = mlab_smtp_days_from_log( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )[ $date ] ?? array( 0, 0, 0 );
	$cleared = mlab_smtp_log_clear();
	if ( $cleared ) {
		$state            = (array) get_option( MLAB_SMTP_DAYS_STATE, array() );
		$state['cleared'] = array( $date => $sums );
		update_option( MLAB_SMTP_DAYS_STATE, $state, false );
	}
	return $cleared;
}

/**
 * Sends the report of a month.
 *
 * @param string $month Month as YYYY-MM.
 * @param string $to    Recipient.
 */
function mlab_smtp_report_send( string $month, string $to ): bool {
	/* translators: 1: site name, 2: month and year */
	$subject = sprintf( __( '[%1$s] E-Mail-Bericht %2$s', 'mlab-smtp' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), mlab_smtp_report_month_name( $month ) );
	return mlab_smtp_send_notification( $subject, mlab_smtp_report_body( $month ), false, $to );
}

/**
 * Month and year in words.
 *
 * @param string $month Month as YYYY-MM.
 */
function mlab_smtp_report_month_name( string $month ): string {
	return (string) wp_date( 'F Y', ( new DateTimeImmutable( $month . '-01 12:00', wp_timezone() ) )->getTimestamp() );
}

/**
 * Text of the report.
 *
 * @param string $month Month as YYYY-MM.
 */
function mlab_smtp_report_body( string $month ): string {
	/* translators: 1: website address, 2: month and year */
	$parts  = array( sprintf( __( 'E-Mail-Versand der Website %1$s im %2$s', 'mlab-smtp' ), home_url(), mlab_smtp_report_month_name( $month ) ) );
	$parts  = array_merge( $parts, mlab_smtp_report_numbers( $month ) );
	$domain = mlab_smtp_report_domains();
	if ( $domain ) {
		$parts[] = __( 'Absender-Domain:', 'mlab-smtp' ) . "\n" . implode( "\n", $domain );
	}
	return implode( "\n\n", $parts );
}

/**
 * Paragraphs with the numbers of a month and what they mean.
 *
 * @param string $month Month as YYYY-MM.
 * @return string[]
 */
function mlab_smtp_report_numbers( string $month ): array {
	$days = mlab_smtp_report_days( $month );
	if ( ! $days ) {
		return array( __( 'Für diesen Monat liegen keine Zahlen vor. Sie werden gesammelt, solange das Protokoll eingeschaltet ist.', 'mlab-smtp' ) );
	}
	$sum   = static fn( int $column ): string => number_format_i18n( array_sum( array_column( $days, $column ) ) );
	$parts = array(
		__( 'Versendet:', 'mlab-smtp' ) . ' ' . $sum( 0 ) . "\n"
			. __( 'Fehlgeschlagen oder unklar:', 'mlab-smtp' ) . ' ' . $sum( 1 ) . "\n"
			. __( 'Über den Ersatzweg versendet:', 'mlab-smtp' ) . ' ' . $sum( 2 ),
		__( '«Versendet» heisst: vom Mailanbieter angenommen. Ob eine Mail im Posteingang oder im Spam landet, entscheidet der Empfänger.', 'mlab-smtp' ),
	);
	$total = (int) ( new DateTimeImmutable( $month . '-01', wp_timezone() ) )->format( 't' );
	if ( count( $days ) < $total ) {
		/* translators: 1: days with numbers, 2: days of the month */
		$parts[] = sprintf( __( 'Die Zahlen umfassen %1$d von %2$d Tagen.', 'mlab-smtp' ), count( $days ), $total );
	}
	return $parts;
}

/**
 * Stored sums of a month.
 *
 * @param string $month Month as YYYY-MM.
 * @return array<string, int[]>
 */
function mlab_smtp_report_days( string $month ): array {
	return array_filter( (array) get_option( MLAB_SMTP_DAYS_OPTION, array() ), static fn( $date ): bool => str_starts_with( (string) $date, $month . '-' ), ARRAY_FILTER_USE_KEY );
}

/**
 * One line per checked sender domain.
 *
 * @return string[]
 */
function mlab_smtp_report_domains(): array {
	$labels = array(
		'ok'      => __( 'in Ordnung', 'mlab-smtp' ),
		'bad'     => __( 'bitte prüfen', 'mlab-smtp' ),
		'unknown' => __( 'nicht beurteilbar', 'mlab-smtp' ),
	);
	$lines  = array();
	foreach ( mlab_smtp_active_routes() as $route ) {
		$report = mlab_smtp_domain_last_report( $route );
		if ( ! $report ) {
			continue;
		}
		$states = array();
		foreach ( array( 'SPF', 'DKIM', 'DMARC' ) as $type ) {
			$states[] = $type . ' ' . $labels[ mlab_smtp_domain_verdict( $report[ $type ] ) ];
		}
		$lines[] = $report['domain'] . ': ' . implode( ', ', $states );
	}
	return array_unique( $lines );
}

/**
 * Admin-post handler: sends a report to the own address only, with the current month when the previous one is empty.
 */
function mlab_smtp_report_test(): void {
	mlab_smtp_guard_pro( 'mlab_smtp_report_test' );
	mlab_smtp_days_collect();
	$month = mlab_smtp_report_previous_month();
	$month = mlab_smtp_report_days( $month ) ? $month : wp_date( 'Y-m' );
	$to    = mlab_smtp_notify_recipient();
	if ( mlab_smtp_report_send( $month, $to ) ) {
		/* translators: %s: e-mail address */
		mlab_smtp_flash( 'success', sprintf( __( 'Der Bericht wurde an %s gesendet.', 'mlab-smtp' ), $to ) );
	} else {
		mlab_smtp_flash( 'error', __( 'Der Bericht konnte nicht gesendet werden. Bitte auf der Übersicht eine Testmail senden, sie zeigt den Grund.', 'mlab-smtp' ) );
	}
	mlab_smtp_back( array( 'view' => 'settings' ) );
}
