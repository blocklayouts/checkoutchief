<?php
/**
 * "Check connection": tests the usual reasons AI apps fail to connect to a store, from the store
 * itself (loopback requests), and explains how to fix each one.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Oauth\Oauth_Server;

defined( 'ABSPATH' ) || exit;

final class Diagnostics {

	const RESULTS_KEY = 'checkoutchief_diagnostics';
	const PROBE_KEY   = 'checkoutchief_header_probe';
	const TIMEOUT     = 10;

	const PASS = 'pass';
	const WARN = 'warn';
	const FAIL = 'fail';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		// Answers only while a check is running, and only says whether the secret arrived.
		register_rest_route(
			Oauth_Server::REST_NAMESPACE,
			'/diagnostics/header-probe',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'header_probe' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function header_probe( \WP_REST_Request $request ): \WP_REST_Response {
		$secret = (string) get_transient( self::PROBE_KEY );
		if ( '' === $secret ) {
			return new \WP_REST_Response( array( 'active' => false ), 404 );
		}
		$header = (string) $request->get_header( 'authorization' );
		return new \WP_REST_Response(
			array(
				'active'   => true,
				'received' => '' !== $header,
				'match'    => hash_equals( 'Bearer ' . $secret, trim( $header ) ),
				'source'   => Request_Guard::auth_source(),
			)
		);
	}

	/**
	 * Last results, or null if the check has not run yet.
	 */
	public static function last(): ?array {
		$saved = get_transient( self::RESULTS_KEY );
		return is_array( $saved ) ? $saved : null;
	}

	/**
	 * Runs every check and saves the results for a day.
	 */
	public static function run(): array {
		$checks = array(
			self::check_address(),
			self::check_endpoint(),
			self::check_auth_header(),
			self::check_discovery(),
			self::check_sign_in_page(),
			self::check_permalinks(),
		);
		$notes  = self::check_plugins();
		if ( $notes ) {
			$checks[] = $notes;
		}

		$results = array(
			'time'   => time(),
			'checks' => $checks,
		);
		set_transient( self::RESULTS_KEY, $results, DAY_IN_SECONDS );
		return $results;
	}

	/* ------------------------------------------------------------------
	 * Checks
	 * ------------------------------------------------------------------ */

	private static function is_local(): bool {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return (bool) preg_match( '/(^localhost$|\.local$|\.test$|\.localhost$|^127\.|^10\.|^192\.168\.)/', $host );
	}

	private static function check_address(): array {
		$url = Oauth_Server::mcp_url();
		if ( self::is_local() ) {
			return self::result( 'address', __( 'Public address', 'checkoutchief' ), self::WARN, __( 'This site runs on a local address. Claude.ai and ChatGPT connect over the internet, so they cannot reach it.', 'checkoutchief' ), __( 'For testing, put a tunnel such as Cloudflare Tunnel or ngrok in front of the site. Live stores need a public https address.', 'checkoutchief' ) );
		}
		if ( ! str_starts_with( $url, 'https://' ) ) {
			return self::result( 'address', __( 'Public address', 'checkoutchief' ), self::FAIL, __( 'The site does not use https. AI apps only connect to https addresses.', 'checkoutchief' ), __( 'Turn on SSL with your host, then set the WordPress Address and Site Address to https in Settings → General.', 'checkoutchief' ) );
		}
		return self::result( 'address', __( 'Public address', 'checkoutchief' ), self::PASS, __( 'The site uses a public https address.', 'checkoutchief' ) );
	}

	private static function check_endpoint(): array {
		$label    = __( 'Connector address', 'checkoutchief' );
		$response = wp_remote_post(
			Oauth_Server::mcp_url(),
			self::request_args(
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'jsonrpc' => '2.0',
							'id'      => 1,
							'method'  => 'ping',
						)
					),
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::loopback_failed( 'endpoint', $label, $response );
		}

		$code      = (int) wp_remote_retrieve_response_code( $response );
		$challenge = (string) wp_remote_retrieve_header( $response, 'www-authenticate' );
		$body      = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code && str_contains( $challenge, 'resource_metadata=' ) && is_array( $body ) ) {
			return self::result( 'endpoint', $label, self::PASS, __( 'The connector address answers and asks AI apps to sign in, as it should.', 'checkoutchief' ) );
		}
		if ( 401 === $code && is_array( $body ) ) {
			return self::result( 'endpoint', $label, self::FAIL, __( 'The connector address answers, but the sign-in instructions for AI apps are missing from the reply.', 'checkoutchief' ), __( 'A proxy or security plugin removes the WWW-Authenticate header. Allow it for /wp-json/checkoutchief/.', 'checkoutchief' ) );
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return self::result( 'endpoint', $label, self::FAIL, __( 'Something blocks the connector address before CheckoutChief can answer.', 'checkoutchief' ), __( 'A security plugin or firewall may block the REST API for visitors who are not signed in. Allow /wp-json/checkoutchief/ in its settings.', 'checkoutchief' ) );
		}
		if ( 404 === $code ) {
			return self::result( 'endpoint', $label, self::FAIL, __( 'The connector address was not found.', 'checkoutchief' ), __( 'The WordPress REST API may be disabled. Check for plugins that disable the REST API, then save Settings → Permalinks once.', 'checkoutchief' ) );
		}
		/* translators: %d: HTTP status code */
		return self::result( 'endpoint', $label, self::FAIL, sprintf( __( 'The connector address gave an unexpected answer (HTTP %d).', 'checkoutchief' ), $code ), __( 'Another plugin may print output that breaks the reply. Check the PHP error log.', 'checkoutchief' ) );
	}

	private static function check_auth_header(): array {
		$label  = __( 'Sign-in token reaches WordPress', 'checkoutchief' );
		$secret = wp_generate_password( 32, false );
		set_transient( self::PROBE_KEY, $secret, 2 * MINUTE_IN_SECONDS );

		$response = wp_remote_get(
			rest_url( Oauth_Server::REST_NAMESPACE . '/diagnostics/header-probe' ),
			self::request_args( array( 'headers' => array( 'Authorization' => 'Bearer ' . $secret ) ) )
		);
		delete_transient( self::PROBE_KEY );

		if ( is_wp_error( $response ) ) {
			return self::loopback_failed( 'auth_header', $label, $response );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['active'] ) ) {
			return self::result( 'auth_header', $label, self::WARN, __( 'This check could not run, because the test address did not answer as expected.', 'checkoutchief' ) );
		}
		if ( ! empty( $body['match'] ) ) {
			if ( in_array( $body['source'] ?? '', array( 'REDIRECT_HTTP_AUTHORIZATION', 'getallheaders' ), true ) ) {
				return self::result( 'auth_header', $label, self::PASS, __( 'Your server hides the Authorization header from WordPress, but CheckoutChief recovers it, so sign-in works.', 'checkoutchief' ) );
			}
			return self::result( 'auth_header', $label, self::PASS, __( 'AI apps\' sign-in tokens reach WordPress.', 'checkoutchief' ) );
		}
		return self::result(
			'auth_header',
			$label,
			self::FAIL,
			__( 'Your server removes the Authorization header, so AI apps get "not signed in" errors even after approving.', 'checkoutchief' ),
			__( 'On Apache, add this line to the top of your .htaccess file: SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1 — or ask your host to pass the Authorization header to PHP.', 'checkoutchief' )
		);
	}

	private static function check_discovery(): array {
		$label         = __( 'Discovery documents', 'checkoutchief' );
		$resource_path = (string) wp_parse_url( Oauth_Server::mcp_url(), PHP_URL_PATH );
		$issuer_path   = (string) wp_parse_url( Oauth_Server::issuer(), PHP_URL_PATH );
		$origin        = self::origin();

		$resource = wp_remote_get( $origin . '/.well-known/oauth-protected-resource' . $resource_path, self::request_args() );
		$server   = wp_remote_get( $origin . '/.well-known/oauth-authorization-server' . $issuer_path, self::request_args() );
		if ( is_wp_error( $resource ) ) {
			return self::loopback_failed( 'discovery', $label, $resource );
		}

		$resource_ok = str_ends_with( (string) ( json_decode( (string) wp_remote_retrieve_body( $resource ), true )['resource'] ?? '' ), '/checkoutchief/v1/mcp' );
		$server_ok   = ! is_wp_error( $server ) && Oauth_Server::issuer() === ( json_decode( (string) wp_remote_retrieve_body( $server ), true )['issuer'] ?? '' );

		if ( $resource_ok && $server_ok ) {
			return self::result( 'discovery', $label, self::PASS, __( 'AI apps can find out how to sign in to this store.', 'checkoutchief' ) );
		}
		return self::result( 'discovery', $label, self::WARN, __( 'The standard /.well-known/ addresses do not return CheckoutChief\'s documents. Apps that follow the link in the connector\'s reply still work, but some apps may not.', 'checkoutchief' ), __( 'Your web server or another plugin may handle /.well-known/ itself. Ask your host to pass /.well-known/oauth-* requests to WordPress.', 'checkoutchief' ) );
	}

	private static function check_sign_in_page(): array {
		$label    = __( 'Approval and sign-in pages', 'checkoutchief' );
		$response = wp_remote_get( Router::authorize_url(), self::request_args( array( 'redirection' => 0 ) ) );
		if ( is_wp_error( $response ) ) {
			return self::loopback_failed( 'sign_in', $label, $response );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( 400 === $code && str_contains( $body, 'CheckoutChief' ) ) {
			return self::result( 'sign_in', $label, self::PASS, __( 'The pages where you approve AI apps and changes are reachable.', 'checkoutchief' ) );
		}
		if ( $code >= 300 && $code < 400 ) {
			return self::result( 'sign_in', $label, self::FAIL, __( 'Visitors to the approval pages are redirected somewhere else.', 'checkoutchief' ), __( 'A maintenance or "coming soon" mode, or a redirect plugin, catches /checkoutchief/ pages. Exclude /checkoutchief/ from it.', 'checkoutchief' ) );
		}
		return self::result( 'sign_in', $label, self::FAIL, __( 'The approval pages do not load. You would not be able to approve AI apps or changes.', 'checkoutchief' ), __( 'A page cache may serve an old copy. Exclude /checkoutchief/ from page caching, then clear the cache.', 'checkoutchief' ) );
	}

	private static function check_permalinks(): array {
		$label = __( 'Permalinks', 'checkoutchief' );
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return self::result( 'permalinks', $label, self::WARN, __( 'Plain permalinks are on, so the connector address contains ?rest_route=, which some AI apps handle badly.', 'checkoutchief' ), __( 'Choose any other option in Settings → Permalinks.', 'checkoutchief' ) );
		}
		return self::result( 'permalinks', $label, self::PASS, __( 'Pretty permalinks are on.', 'checkoutchief' ) );
	}

	/**
	 * Lists active plugins and services known to block or cache API requests. Information only.
	 */
	private static function check_plugins(): ?array {
		$found = array();
		$known = array(
			'Wordfence'                 => defined( 'WORDFENCE_VERSION' ),
			'Solid Security'            => class_exists( 'ITSEC_Core' ),
			'All-In-One Security'       => class_exists( 'AIO_WP_Security' ),
			'Disable REST API'          => class_exists( 'Disable_REST_API' ) || defined( 'DRA_VERSION' ),
			'WP Rocket'                 => defined( 'WP_ROCKET_VERSION' ),
			'LiteSpeed Cache'           => defined( 'LSCWP_V' ),
			'W3 Total Cache'            => defined( 'W3TC' ),
			'WP Super Cache'            => defined( 'WPCACHEHOME' ),
			'Cloudflare'                => defined( 'CLOUDFLARE_PLUGIN_DIR' ) || isset( $_SERVER['HTTP_CF_RAY'] ),
		);
		foreach ( $known as $name => $active ) {
			if ( $active ) {
				$found[] = $name;
			}
		}
		if ( ! $found ) {
			return null;
		}
		return self::result(
			'plugins',
			__( 'Security and cache tools', 'checkoutchief' ),
			self::WARN,
			/* translators: %s: list of plugin names */
			sprintf( __( 'Found: %s. These sometimes block or cache AI app requests.', 'checkoutchief' ), implode( ', ', $found ) ),
			__( 'If an AI app cannot connect, allow /wp-json/checkoutchief/ and /checkoutchief/ in these tools and never cache them. On Cloudflare, make sure Bot Fight Mode does not block the Claude-User and ChatGPT-User agents.', 'checkoutchief' )
		);
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function request_args( array $extra = array() ): array {
		return array_merge(
			array(
				'timeout'   => self::TIMEOUT,
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, used the same way as Site Health loopback checks.
				'headers'   => array(),
			),
			$extra
		);
	}

	private static function origin(): string {
		$parts = wp_parse_url( home_url() );
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	private static function loopback_failed( string $id, string $label, \WP_Error $error ): array {
		return self::result(
			$id,
			$label,
			self::WARN,
			/* translators: %s: error message */
			sprintf( __( 'The site could not reach itself to run this check (%s).', 'checkoutchief' ), $error->get_error_message() ),
			self::is_local()
				? __( 'Local development sites often run only a few PHP workers, so the site cannot always call itself while it shows this page. Run the check again, or on your live site.', 'checkoutchief' )
				: __( 'This does not always mean AI apps are blocked. Some hosts block a site from calling itself. Check Tools → Site Health for loopback errors.', 'checkoutchief' )
		);
	}

	private static function result( string $id, string $label, string $status, string $message, string $fix = '' ): array {
		return compact( 'id', 'label', 'status', 'message', 'fix' );
	}
}
