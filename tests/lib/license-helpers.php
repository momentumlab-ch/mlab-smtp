<?php
/** Die Lizenzbibliothek merkt sich den Stand pro Seitenaufruf: neu aus der Datenbank lesen. Läuft auch mit PHP 8.0. */
function mlab_license_reload(): void {
	( function () {
		$this->state = null;
	} )->call( mlab_license() );
}
