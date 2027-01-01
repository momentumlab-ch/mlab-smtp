<?php
/** Die Lizenzbibliothek merkt sich den Stand pro Seitenaufruf: neu aus der Datenbank lesen. Läuft auch mit PHP 8.0. */
function mlab_license_reload(): void {
	( function () {
		$this->state = null;
	} )->call( mlab_license() );
}

/** Pro ein- oder ausschalten, ohne den Lizenzserver zu fragen. */
function mlab_license_fake( bool $pro ): void {
	update_option( 'mlab_license_key', $pro ? 'MLAB-AAAA-BBBB-CCCC-DDDD' : '' );
	update_option(
		'mlab_license_state',
		array(
			'status'   => $pro ? 'valid' : 'none',
			'products' => array( array( 'slug' => 'mlab-smtp-pro', 'name' => '', 'description' => '', 'version' => '', 'main_file' => '', 'unlocked' => $pro ) ),
		)
	);
	mlab_license_reload();
}

/** Fängt Mails ab, bevor sie versendet werden. $ok bestimmt das Ergebnis je Empfänger. */
function mlab_mail_trap( ?callable $ok = null ): void {
	$GLOBALS['t_mails'] = array();
	remove_all_filters( 'pre_wp_mail' );
	add_filter(
		'pre_wp_mail',
		static function ( $pre, $mail ) use ( $ok ) {
			$sent = null === $ok || $ok( (string) $mail['to'] );
			if ( $sent ) {
				$GLOBALS['t_mails'][] = $mail;
			}
			return $sent;
		},
		10,
		2
	);
}
