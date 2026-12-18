<?php
/**
 * Protects CheckoutChief's own requests from problems common on real hosting.
 *
 * Runs as soon as the plugin file loads, before other plugins, and only for CheckoutChief
 * URLs (MCP and OAuth endpoints, discovery documents, consent and approval pages):
 *
 * - Throws away stray output (PHP notices, blank lines, BOMs, debug echoes from other plugins)
 *   before the REST API sends our JSON, so it cannot corrupt what an AI app reads. The output
 *   buffer this opens is always closed: when the REST API serves the response, or at shutdown.
 * - Recovers the Authorization header on hosts that hide it from PHP (common with Apache + CGI).
 * - Tells page caches never to cache these responses.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Request_Guard {

	/** Output buffer level we opened, or 0. */
	private static int $buffer_level = 0;

	/** Where the bearer token was found, for diagnostics. */
	private static string $auth_source = '';

	public static function boot(): void {
		if ( ! self::is_own_request() ) {
			return;
		}


		self::recover_authorization_header();

		// Standard "do not cache" signals read by WP Super Cache, W3 Total Cache, WP Rocket and others.
		// They must keep these exact names, so they cannot carry our prefix.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! defined( 'DONOTCACHEDB' ) ) {
			define( 'DONOTCACHEDB', true );
		}
		if ( ! defined( 'DONOTCACHEOBJECT' ) ) {
			define( 'DONOTCACHEOBJECT', true );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

		ob_start();
		self::$buffer_level = ob_get_level();
		add_filter( 'rest_pre_serve_request', array( self::class, 'discard_stray_output' ), 0 );
		add_action( 'shutdown', array( self::class, 'close_buffer' ), 0 );
		add_filter( 'rest_post_dispatch', array( self::class, 'no_store_headers' ), 10, 3 );
	}

	/**
	 * Is this request for one of CheckoutChief's URLs?
	 */
	public static function is_own_request(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
		foreach ( array( '/checkoutchief/v1/', 'rest_route=/checkoutchief/', '/.well-known/oauth-', '/.well-known/openid-configuration', '/checkoutchief/authorize', '/checkoutchief/approve' ) as $needle ) {
			if ( false !== strpos( $uri, $needle ) ) {
				return true;
			}
		}
		// Older AI apps that ignore the discovery documents and call /authorize or /token at the site root.
		$path = rtrim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		return in_array( $path, array( '/authorize', '/token' ), true );
	}

	/**
	 * Copies the Authorization header into $_SERVER when the web server hid it from PHP.
	 */
	private static function recover_authorization_header(): void {
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			self::$auth_source = 'HTTP_AUTHORIZATION';
			return;
		}
		if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$_SERVER['HTTP_AUTHORIZATION'] = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
			self::$auth_source             = 'REDIRECT_HTTP_AUTHORIZATION';
			return;
		}
		$headers = array();
		if ( function_exists( 'getallheaders' ) ) {
			$headers = (array) getallheaders();
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$headers = (array) apache_request_headers();
		}
		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) && '' !== (string) $value ) {
				$_SERVER['HTTP_AUTHORIZATION'] = sanitize_text_field( (string) $value );
				self::$auth_source             = 'getallheaders';
				return;
			}
		}
	}

	public static function auth_source(): string {
		return self::$auth_source;
	}

	/**
	 * Drops anything printed before the REST API sends our JSON and closes the buffer we opened.
	 * Only touches our own buffer, and only when no other buffer was opened on top of it.
	 *
	 * @param mixed $served Passed through unchanged.
	 * @return mixed
	 */
	public static function discard_stray_output( $served ) {
		if ( self::$buffer_level > 0 && ob_get_level() === self::$buffer_level ) {
			ob_end_clean();
			self::$buffer_level = 0;
		}
		return $served;
	}

	/**
	 * Closes our buffer, keeping its output, on requests that did not go through the REST API
	 * (consent and approval pages, discovery documents).
	 */
	public static function close_buffer(): void {
		if ( self::$buffer_level > 0 && ob_get_level() === self::$buffer_level ) {
			ob_end_flush();
		}
		self::$buffer_level = 0;
	}

	/**
	 * @param mixed            $response Usually a WP_REST_Response, but other plugins can change it.
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public static function no_store_headers( $response, $server, $request ) {
		if ( $response instanceof \WP_REST_Response && 0 === strpos( (string) $request->get_route(), '/checkoutchief/' ) ) {
			$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		}
		return $response;
	}
}
