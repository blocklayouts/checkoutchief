<?php
/**
 * Front-end paths that cannot live under /wp-json:
 * OAuth discovery documents in /.well-known/ and the browser consent page.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Oauth\Oauth_Server;

defined( 'ABSPATH' ) || exit;

final class Router {

	public function register(): void {
		// Discovery runs on setup_theme (before init), so other plugins that claim every /.well-known/ path
		// on init cannot shadow our documents. The consent and approval pages need the logged-in user and
		// WooCommerce data, so they run on init after WooCommerce has loaded.
		add_action( 'setup_theme', array( $this, 'route_discovery' ), 1 );
		add_action( 'init', array( $this, 'route_authorize' ), 20 ); // After WooCommerce registers its post types (init 5), so products and orders can load.
	}

	public static function authorize_url(): string {
		return home_url( '/checkoutchief/authorize' );
	}

	private static function request_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return untrailingslashit( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
	}

	public function route_discovery(): void {
		$path = self::request_path();
		$this->route_root_fallback( $path );
		if ( ! str_contains( $path, '/.well-known/' ) ) {
			return;
		}

		// RFC 8414 / RFC 9728 discovery. Answer only our own URLs (issuer or resource path inserted after the
		// well-known name), plus the bare root documents as a fallback for older clients. Other OAuth plugins
		// on the same site keep their own discovery URLs.
		$issuer_path   = untrailingslashit( (string) wp_parse_url( Oauth_Server::issuer(), PHP_URL_PATH ) );
		$resource_path = untrailingslashit( (string) wp_parse_url( Oauth_Server::mcp_url(), PHP_URL_PATH ) );

		$as_paths = array(
			'/.well-known/oauth-authorization-server' . $issuer_path,
			'/.well-known/openid-configuration' . $issuer_path,
			$issuer_path . '/.well-known/oauth-authorization-server',
			$issuer_path . '/.well-known/openid-configuration',
			'/.well-known/oauth-authorization-server',
		);
		if ( in_array( $path, $as_paths, true ) ) {
			Oauth_Server::send_json( Oauth_Server::authorization_server_metadata() );
		}

		$pr_paths = array( '/.well-known/oauth-protected-resource' );
		if ( '' !== $resource_path ) {
			$pr_paths[] = '/.well-known/oauth-protected-resource' . $resource_path;
		}
		if ( in_array( $path, $pr_paths, true ) ) {
			Oauth_Server::send_json( Oauth_Server::protected_resource_metadata() );
		}
	}

	/**
	 * Some AI apps ignore the discovery documents and call /authorize and /token at the site root.
	 * Answer those only for clients registered with CheckoutChief (client IDs start with cc_), so
	 * other OAuth plugins on the same site keep working.
	 */
	private function route_root_fallback( string $path ): void {
		$home   = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// phpcs:disable WordPress.Security.NonceVerification -- OAuth requests carry their own proof (PKCE, client ID).
		if ( $home . '/authorize' === $path && 'GET' === $method ) {
			$client_id = isset( $_GET['client_id'] ) ? sanitize_text_field( wp_unslash( $_GET['client_id'] ) ) : '';
			if ( str_starts_with( $client_id, 'cc_' ) && Oauth_Server::get_client( $client_id ) ) {
				$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through to our own authorize page, which validates every parameter.
				wp_safe_redirect( self::authorize_url() . ( '' !== $query ? '?' . $query : '' ), 302 );
				exit;
			}
		}

		if ( $home . '/token' === $path && 'POST' === $method ) {
			$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
			if ( str_starts_with( $client_id, 'cc_' ) ) {
				$request = new \WP_REST_Request( 'POST', '/' . Oauth_Server::REST_NAMESPACE . '/oauth/token' );
				$request->set_body_params( wp_unslash( $_POST ) );
				$response = ( new Oauth_Server() )->rest_token( $request );
				Oauth_Server::send_json( (array) $response->get_data(), $response->get_status() );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	public function route_authorize(): void {
		$path           = self::request_path();
		$authorize_path = untrailingslashit( (string) wp_parse_url( self::authorize_url(), PHP_URL_PATH ) );
		if ( '' !== $path && $path === $authorize_path ) {
			( new Oauth_Server() )->handle_authorize();
		}

		$approve_path = untrailingslashit( (string) wp_parse_url( home_url( '/checkoutchief/approve' ), PHP_URL_PATH ) );
		if ( '' !== $path && $path === $approve_path ) {
			Approvals::handle_page();
		}
	}
}
