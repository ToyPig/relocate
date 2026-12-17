<?php
/**
 * Site-to-site push over the REST API, signed with a shared key.
 *
 * @package Relocate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Remote push and receive.
 */
class Relocate_Remote {

	const SETTINGS  = 'relocate_settings';
	const NAMESPACE = 'relocate/v1';
	const MAX_SKEW  = 300;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{receive_enabled:bool,receive_key:string,remote_url:string,remote_key:string}
	 */
	public static function settings() {
		$s = get_option( self::SETTINGS, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'receive_enabled' => false,
				'receive_key'     => '',
				'remote_url'      => '',
				'remote_key'      => '',
			)
		);
	}

	/**
	 * Saves settings.
	 *
	 * @param array $changes Changes.
	 */
	public static function save_settings( array $changes ) {
		update_option( self::SETTINGS, array_merge( self::settings(), $changes ), false );
	}

	/**
	 * New connection key.
	 *
	 * @return string
	 */
	public static function new_key() {
		return 'rlk_' . Relocate_Files::token( 24 );
	}

	/**
	 * Registers routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NAMESPACE,
			'/ping',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_ping' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_settings' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/receive',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_receive' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
	}

	/**
	 * String that gets signed.
	 *
	 * @param string $route Route, e.g. /relocate/v1/receive.
	 * @param string $time  Unix time.
	 * @param string $body  Raw body.
	 * @return string
	 */
	private static function signing_string( $route, $time, $body ) {
		return 'POST' . "\n" . $route . "\n" . $time . "\n" . hash( 'sha256', $body );
	}

	/**
	 * Checks the signature on an incoming request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify( WP_REST_Request $request ) {
		$s = self::settings();
		if ( ! $s['receive_enabled'] || ! $s['receive_key'] ) {
			return new WP_Error( 'relocate_off', __( 'Receiving changes is turned off on this site.', 'toypig-relocate' ), array( 'status' => 403 ) );
		}
		$time = (string) $request->get_header( 'x_relocate_time' );
		$sig  = (string) $request->get_header( 'x_relocate_signature' );
		if ( ! ctype_digit( $time ) || abs( time() - (int) $time ) > self::MAX_SKEW ) {
			return new WP_Error( 'relocate_time', __( 'Request too old or clocks out of sync.', 'toypig-relocate' ), array( 'status' => 401 ) );
		}
		$expected = hash_hmac( 'sha256', self::signing_string( $request->get_route(), $time, $request->get_body() ), $s['receive_key'] );
		if ( ! hash_equals( $expected, $sig ) ) {
			return new WP_Error( 'relocate_signature', __( 'The connection key does not match.', 'toypig-relocate' ), array( 'status' => 401 ) );
		}
		// Each signature works once.
		$seen = 'relocate_sig_' . substr( $sig, 0, 40 );
		if ( get_transient( $seen ) ) {
			return new WP_Error( 'relocate_replay', __( 'This request was already used.', 'toypig-relocate' ), array( 'status' => 401 ) );
		}
		set_transient( $seen, 1, self::MAX_SKEW * 2 );
		return true;
	}

	/**
	 * Ping handler.
	 *
	 * @return array
	 */
	public static function rest_ping() {
		return array(
			'name'    => get_bloginfo( 'name' ),
			'home'    => home_url(),
			'version' => RELOCATE_VERSION,
			'theme'   => get_stylesheet(),
		);
	}

	/**
	 * Settings handler: imports settings sent by the connected site.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function rest_settings( WP_REST_Request $request ) {
		try {
			$saved = Relocate_Settings::import( json_decode( $request->get_body(), true ) );
			return array(
				'ok'       => true,
				'excludes' => count( $saved['excludes'] ),
			);
		} catch ( Throwable $e ) {
			return new WP_Error( 'relocate_settings', $e->getMessage(), array( 'status' => 400 ) );
		}
	}

	/**
	 * Receive handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function rest_receive( WP_REST_Request $request ) {
		$path = Relocate_Storage::path( 'incoming_' . Relocate_Files::token( 8 ) . '.zip' );
		file_put_contents( $path, $request->get_body() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		try {
			return Relocate_Receiver::apply_file( $path );
		} catch ( Throwable $e ) {
			return new WP_Error( 'relocate_apply', $e->getMessage(), array( 'status' => 500 ) );
		} finally {
			wp_delete_file( $path );
		}
	}

	/**
	 * Sends a signed request to the connected site.
	 *
	 * @param string $endpoint "ping", "settings" or "receive".
	 * @param string $body     Body.
	 * @return array Decoded response.
	 * @throws RuntimeException On failure.
	 */
	public static function call( $endpoint, $body = '' ) {
		$s = self::settings();
		if ( ! $s['remote_url'] || ! $s['remote_key'] ) {
			throw new RuntimeException( esc_html__( 'Add the other site\'s address and connection key first.', 'toypig-relocate' ) );
		}
		$route = '/' . self::NAMESPACE . '/' . $endpoint;
		$base  = untrailingslashit( $s['remote_url'] );
		$urls  = array( $base . '/wp-json' . $route, add_query_arg( 'rest_route', $route, $base . '/' ) );

		$last = '';
		foreach ( $urls as $url ) {
			$time     = (string) time();
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => 'receive' === $endpoint ? 600 : 30,
					'headers' => array(
						'Content-Type'         => 'receive' === $endpoint ? 'application/zip' : ( 'settings' === $endpoint ? 'application/json' : 'text/plain' ),
						'X-Relocate-Time'      => $time,
						'X-Relocate-Signature' => hash_hmac( 'sha256', self::signing_string( $route, $time, $body ), $s['remote_key'] ),
					),
					'body'    => $body,
				)
			);
			if ( is_wp_error( $response ) ) {
				throw new RuntimeException( esc_html( $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === $code && is_array( $data ) ) {
				return $data;
			}
			$last = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : sprintf( 'HTTP %d', $code );
			if ( 404 !== $code && is_array( $data ) ) {
				break; // Retry the plain-permalink URL only when the route was not found or the reply was not JSON.
			}
		}
		/* translators: %s: error */
		throw new RuntimeException( sprintf( esc_html__( 'The other site said: %s', 'toypig-relocate' ), esc_html( $last ) ) );
	}

	/**
	 * Pushes a bundle file.
	 *
	 * @param string $path Bundle.
	 * @return array Receiver report.
	 */
	public static function push( $path ) {
		return self::call( 'receive', (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Sends this site's settings to the connected site.
	 *
	 * @return array Response.
	 */
	public static function push_settings() {
		return self::call( 'settings', (string) wp_json_encode( Relocate_Settings::export() ) );
	}
}
