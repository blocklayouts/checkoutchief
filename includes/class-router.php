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
		// on init cannot shadow our documents. The consent page needs the logged-in user, so it runs on init.
		add_action( 'setup_theme', array( $this, 'route_discovery' ), 1 );
		add_action( 'init', array( $this, 'route_authorize' ), 1 );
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

	public function route_authorize(): void {
		$path           = self::request_path();
		$authorize_path = untrailingslashit( (string) wp_parse_url( self::authorize_url(), PHP_URL_PATH ) );
		if ( '' !== $path && $path === $authorize_path ) {
			( new Oauth_Server() )->handle_authorize();
		}
	}
}
