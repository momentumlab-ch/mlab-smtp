<?php
/**
 * REST routes of the admin pages: save, check connection, test mail.
 *
 * Wizard step 2 calls /save first (explicit key group, same lists as the admin-post handlers), then /check. Both answer HTTP 200 with ok true or false so admin.js has one path.
 *
 * @package mlab-smtp
 */

defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', 'mlab_smtp_register_routes' );

/**
 * Route definitions: path => callback and argument schema.
 *
 * @return array<string, array>
 */
function mlab_smtp_route_definitions(): array {
	return array(
		'/save'   => array(
			'callback' => 'mlab_smtp_rest_save',
			'args'     => array(
				'group'    => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array_merge( mlab_smtp_choices()['provider'], array( 'sender' ) ),
				),
				'fields'   => array(
					'type'     => 'object',
					'required' => true,
				),
				'provider' => array(
					'type' => 'string',
					'enum' => mlab_smtp_choices()['provider'],
				),
			),
		),
		'/check'  => array(
			'callback' => 'mlab_smtp_rest_check',
			'args'     => array(
				'route'    => array(
					'type'    => 'string',
					'default' => 'primary',
					'enum'    => array( 'primary', 'fallback' ),
				),
				'provider' => array(
					'type' => 'string',
					'enum' => mlab_smtp_choices()['provider'],
				),
			),
		),
		'/test'   => array(
			'callback' => 'mlab_smtp_rest_test',
			'args'     => array(
				'to'       => array(
					'type'     => 'string',
					'required' => true,
				),
				'provider' => array(
					'type' => 'string',
					'enum' => mlab_smtp_choices()['provider'],
				),
			),
		),
		'/health' => array(
			'callback' => 'mlab_smtp_rest_health',
			'args'     => array(),
		),
	);
}

/**
 * Registers the routes below mlab-smtp/v1.
 */
function mlab_smtp_register_routes(): void {
	foreach ( mlab_smtp_route_definitions() as $path => $route ) {
		register_rest_route(
			'mlab-smtp/v1',
			$path,
			array_merge(
				$route,
				array(
					'methods'             => 'POST',
					'permission_callback' => 'mlab_smtp_rest_permission',
				)
			)
		);
	}
}

/**
 * Only administrators may call the routes; the wp_rest nonce is checked by core.
 */
function mlab_smtp_rest_permission(): bool {
	return current_user_can( mlab_smtp_capability() );
}

/**
 * POST /save: saves one key group. The wizard passes its provider and saves into the draft.
 *
 * @param WP_REST_Request $request Request with group, fields and optional provider.
 */
function mlab_smtp_rest_save( WP_REST_Request $request ): array {
	$errors = mlab_smtp_with_draft(
		(string) $request['provider'],
		static fn(): array => mlab_smtp_save_group( (string) $request['group'], (array) $request['fields'] )
	);
	return array(
		'ok'      => ! $errors,
		'message' => implode( ' ', $errors ),
	);
}

/**
 * POST /check: checks the connection of one route without sending a mail. The wizard passes the draft provider.
 *
 * @param WP_REST_Request $request Request with route and optional provider.
 */
function mlab_smtp_rest_check( WP_REST_Request $request ): array {
	$route = (string) $request['route'];
	return mlab_smtp_with_draft(
		(string) $request['provider'],
		static function () use ( $route ): array {
			return mlab_smtp_run_check( $route );
		}
	);
}

/**
 * POST /test: sends a test mail. The wizard passes the draft provider.
 *
 * @param WP_REST_Request $request Request with to and optional provider.
 */
function mlab_smtp_rest_test( WP_REST_Request $request ): array {
	$to = (string) $request['to'];
	return mlab_smtp_with_draft(
		(string) $request['provider'],
		static function () use ( $to ): array {
			return mlab_smtp_run_test_request( $to );
		}
	);
}

/**
 * POST /health: the checks of the overview as finished HTML. They may ask DNS and the provider, so the page loads them
 * after it is visible.
 */
function mlab_smtp_rest_health(): array {
	ob_start();
	mlab_smtp_render_health_checks();
	return array(
		'ok'   => true,
		'html' => (string) ob_get_clean(),
	);
}

/**
 * Checks a connection and turns the backend result into a message for the UI.
 *
 * @param string $route primary or fallback.
 * @return array{ok:bool, message:string, detail:string}
 */
function mlab_smtp_run_check( string $route ): array {
	$route  = 'fallback' === $route ? 'fallback' : 'primary';
	$result = mlab_smtp_check_connection( $route );
	if ( 'primary' === $route ) {
		mlab_smtp_wizard_flag( 'verified', true === $result );
	}
	if ( mlab_smtp_route_filled( $route ) ) {
		mlab_smtp_readiness_record( $route, 'check', true === $result );
	}
	if ( true === $result ) {
		return array(
			'ok'      => true,
			'message' => mlab_smtp_check_success_text( $route ),
			'detail'  => '',
		);
	}
	$texts = 'mlab_smtp_incomplete' === $result->get_error_code()
		? array(
			'message' => $result->get_error_message(),
			'detail'  => '',
		)
		: mlab_smtp_route_error_texts( $result->get_error_message(), $route );
	return array(
		'ok'      => false,
		'message' => $texts['message'],
		'detail'  => $texts['detail'],
	);
}

/**
 * Success text of a connection check.
 *
 * @param string $route primary or fallback.
 */
function mlab_smtp_check_success_text( string $route ): string {
	if ( 'fallback' === $route ) {
		return mlab_smtp_ui_providers()[ (string) mlab_smtp_get( 'fb_provider' ) ]['fb_success'] ?? '';
	}
	$providers = mlab_smtp_ui_providers();
	$success   = ( $providers[ (string) mlab_smtp_get( 'provider' ) ] ?? $providers['smtp'] )['success'];
	return $success instanceof Closure ? $success() : $success;
}

/**
 * Sends a test mail and turns the backend result into a message for the UI.
 *
 * @param string $to Recipient as typed.
 * @return array{ok:bool, message:string, detail:string}
 */
function mlab_smtp_run_test_request( string $to ): array {
	$to = mlab_smtp_clean_email( $to );
	if ( '' === $to ) {
		return array(
			'ok'      => false,
			'message' => __( 'Bitte geben Sie eine gültige E-Mail-Adresse ein.', 'mlab-smtp' ),
			'detail'  => '',
		);
	}
	$result = mlab_smtp_run_test( $to );
	if ( $result['sent'] && 'fallback' === $result['via'] ) {
		// Delivered, but not by the main route: the setup must not count as tested.
		mlab_smtp_wizard_flag( 'tested', false );
		mlab_smtp_readiness_record( 'primary', 'test', false );
		return array(
			'ok'      => false,
			'message' => __( 'Die Testmail wurde nur vom Ersatzweg angenommen. Der Hauptweg funktioniert nicht. Bitte beheben Sie zuerst den Fehler und senden Sie die Testmail erneut.', 'mlab-smtp' ),
			'detail'  => $result['error'],
		);
	}
	if ( $result['sent'] ) {
		mlab_smtp_wizard_flag( 'tested', true );
		mlab_smtp_readiness_record( 'primary', 'test', true, $to );
		return array(
			'ok'      => true,
			/* translators: %s: recipient address */
			'message' => sprintf( __( 'Testmail an %s versendet. Bitte prüfen Sie den Posteingang. Nicht da? Schauen Sie auch im Spam-Ordner.', 'mlab-smtp' ), $to ),
			'detail'  => '',
		);
	}
	mlab_smtp_wizard_flag( 'tested', false );
	mlab_smtp_readiness_record( 'primary', 'test', false );
	return array(
		'ok'      => false,
		'message' => '' !== $result['hint'] ? $result['hint'] : $result['error'],
		'detail'  => trim( $result['error'] . "\n" . $result['debug'] ),
	);
}
