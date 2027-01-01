<?php
/**
 * SMTP Pro: the log as a CSV file with the current filter. Never contains contents or attachments.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_mlab_smtp_log_csv', 'mlab_smtp_handle_log_csv' );

/**
 * Button that downloads the entries of the current filter and search.
 *
 * @param string $status Active filter.
 * @param string $search Search text.
 */
function mlab_smtp_render_log_csv( string $status, string $search ): void {
	if ( ! mlab_smtp_has_pro() ) {
		return;
	}
	mlab_smtp_ui_form_open( 'mlab_smtp_log_csv' );
	echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '"><input type="hidden" name="s" value="' . esc_attr( $search ) . '">';
	echo '<button type="submit" class="button">' . esc_html__( 'Als CSV herunterladen', 'mlab-smtp' ) . '</button>';
	mlab_smtp_ui_form_close();
}

/**
 * Admin-post handler: builds the file first, so a failure never ends in a cut-off download.
 */
function mlab_smtp_handle_log_csv(): void {
	mlab_smtp_guard_pro( 'mlab_smtp_log_csv' );
	$input  = mlab_smtp_post_input();
	$status = sanitize_key( (string) ( $input['status'] ?? '' ) );
	$filter = mlab_smtp_log_filters()[ $status ][1] ?? array();
	$search = sanitize_text_field( (string) ( $input['s'] ?? '' ) );
	$file   = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Temporary stream, no file of the website.
	if ( ! $file || ! mlab_smtp_log_csv_write( $file, $filter + array( 'search' => $search ) ) ) {
		mlab_smtp_flash( 'error', __( 'Das Protokoll konnte nicht vollständig gelesen werden. Bitte nochmals versuchen oder mit einem Filter weniger Einträge auswählen.', 'mlab-smtp' ) );
		mlab_smtp_back( array( 'view' => 'log' ) );
	}
	rewind( $file );
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: attachment; filename="mlab-smtp-protokoll-' . wp_date( 'Y-m-d' ) . '.csv"' );
	fpassthru( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fpassthru -- See above.
	exit;
}

/**
 * Writes the entries, newest first. Each page starts after the last written entry, so mails that arrive meanwhile
 * neither repeat nor hide an entry.
 *
 * @param resource $file   Writable stream.
 * @param array    $filter status and search, see mlab_smtp_store_where().
 * @return bool False when not all entries could be read.
 */
function mlab_smtp_log_csv_write( $file, array $filter ): bool {
	fwrite( $file, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Temporary stream. Excel needs the mark to read umlauts.
	$header = array( __( 'Datum', 'mlab-smtp' ), __( 'Empfänger', 'mlab-smtp' ), __( 'Betreff', 'mlab-smtp' ), __( 'Status', 'mlab-smtp' ), __( 'Versandweg', 'mlab-smtp' ), __( 'Fehler', 'mlab-smtp' ) );
	mlab_smtp_log_csv_line( $file, $header );
	do {
		$rows = mlab_smtp_store_part( $filter, 200 );
		$more = 200 === count( $rows ?? array() );
		foreach ( $rows ?? array() as $row ) {
			mlab_smtp_log_csv_line( $file, mlab_smtp_log_csv_cells( mlab_smtp_log_entry( $row ) ) );
			$filter['after'] = array( (int) $row['created_at'], (int) $row['id'] );
		}
	} while ( $more );
	return null !== $rows;
}

/**
 * Cells of one entry.
 *
 * @param array $entry Log entry.
 * @return string[]
 */
function mlab_smtp_log_csv_cells( array $entry ): array {
	return array(
		(string) wp_date( 'Y-m-d H:i:s', $entry['time'] ),
		$entry['to'],
		$entry['subject'],
		mlab_smtp_ui_message_status( $entry['status'] )['label'],
		mlab_smtp_log_route_label( $entry ),
		mlab_smtp_redact( $entry['error'] ),
	);
}

/**
 * Writes one line with the separator Excel expects here. Anyone can send a subject through a contact form, so a
 * text that a spreadsheet would run as a formula gets a leading apostrophe. This includes text after a separator
 * inside a cell, because Excel splits at commas in some countries.
 *
 * @param resource $file  Writable stream.
 * @param string[] $cells Cells.
 */
function mlab_smtp_log_csv_line( $file, array $cells ): void {
	// Broken UTF-8 makes the pattern fail: such a cell gets the apostrophe in any case.
	$safe = static fn( string $cell ): string => preg_replace( '/(^|[,;\t\r\n])(?=[\s\p{Z}\p{C}]*[=+\-@＝＋－＠])/u', "$1'", $cell ) ?? "'" . $cell;
	fputcsv( $file, array_map( $safe, $cells ), ';', '"', '' );
}
