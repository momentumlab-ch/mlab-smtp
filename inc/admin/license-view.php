<?php
/**
 * Section «SMTP Pro» of the settings. Key, check and messages come from the shared license box.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collapsible section. It is open right after a check, because the license box shows the result inside.
 */
function mlab_smtp_render_license(): void {
	$labels  = array(
		'pro'     => __( 'Pro freigeschaltet', 'mlab-smtp' ),
		'none'    => __( 'Lizenz eintragen', 'mlab-smtp' ),
		'missing' => __( 'SMTP Pro nicht freigeschaltet', 'mlab-smtp' ),
		'refused' => __( 'Bitte prüfen', 'mlab-smtp' ),
	);
	$status  = mlab_smtp_license_status();
	$checked = false !== get_transient( 'mlab_license_notice_' . get_current_user_id() );
	mlab_smtp_render_set_more( 'mlab-s-license', 'SMTP Pro', $labels[ $status ], $checked );
	echo '<section class="mlab-card mlab-stack"><p>' . esc_html__( 'Pro prüft Ihre Absender-Domain täglich und meldet, wenn ein Eintrag fehlt. Dazu kommen ein Monatsbericht per E-Mail, das Protokoll als CSV-Datei und die technischen DNS-Einträge. Versand, Ersatzweg und DNS-Warnungen funktionieren auch ohne Lizenz.', 'mlab-smtp' ) . '</p>';
	if ( 'missing' === $status ) {
		mlab_smtp_ui_hint( 'warn', __( 'Ihre Lizenz schaltet SMTP Pro nicht frei', 'mlab-smtp' ), __( 'Sie enthält SMTP Pro nicht oder ist abgelaufen. Bitte MomentumLab kontaktieren. Nach der Freischaltung wird Pro automatisch aktiv, ein neuer Schlüssel ist nicht nötig.', 'mlab-smtp' ) );
	}
	if ( in_array( $status, array( 'none', 'missing' ), true ) ) {
		echo '<p><a class="button" href="' . esc_url( MLAB_SMTP_PRO_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Pro auf momentumlab.ch anfragen', 'mlab-smtp' ) . mlab_smtp_ui_svg( 'external' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
	}
	mlab_license()->render_box( MLAB_SMTP_PRO_PRODUCT );
	echo '<p class="mlab-muted mlab-small">' . esc_html__( 'Zum Prüfen der Lizenz erhält momentumlab.ch den Lizenzschlüssel und die Adresse dieser Website.', 'mlab-smtp' ) . '</p></section></details>';
}
