<?php
/**
 * OAuth 2.1 authorization server for MCP clients (Claude, ChatGPT, ...):
 * discovery metadata, dynamic client registration, consent page, PKCE token exchange,
 * refresh token rotation, revocation and bearer token validation.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Oauth;

use CheckoutChief\Install;
use CheckoutChief\Router;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CheckoutChief's own tables (tokens, approvals, activity log). Results must be fresh; caching auth data would be unsafe.

final class Oauth_Server {

	const REST_NAMESPACE = 'checkoutchief/v1';

	const SCOPE_READ  = 'store:read';
	const SCOPE_WRITE = 'store:write';

	const CODE_TTL    = 600;              // 10 minutes.
	const ACCESS_TTL  = HOUR_IN_SECONDS;
	const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	const REQUIRED_CAP = 'manage_woocommerce';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/* ------------------------------------------------------------------
	 * URLs and metadata
	 * ------------------------------------------------------------------ */

	/**
	 * Issuer under its own path, so discovery URLs never clash with other OAuth plugins on the site.
	 */
	public static function issuer(): string {
		return untrailingslashit( home_url( '/checkoutchief' ) );
	}

	public static function mcp_url(): string {
		return rest_url( self::REST_NAMESPACE . '/mcp' );
	}

	public static function resource_metadata_url(): string {
		return rest_url( self::REST_NAMESPACE . '/oauth/protected-resource' );
	}

	public static function authorization_server_metadata(): array {
		return array(
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => Router::authorize_url(),
			'token_endpoint'                        => rest_url( self::REST_NAMESPACE . '/oauth/token' ),
			'registration_endpoint'                 => rest_url( self::REST_NAMESPACE . '/oauth/register' ),
			'revocation_endpoint'                   => rest_url( self::REST_NAMESPACE . '/oauth/revoke' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
			'scopes_supported'                      => array( self::SCOPE_READ, self::SCOPE_WRITE ),
			'service_documentation'                 => 'https://checkoutchief.com/docs',
		);
	}

	public static function protected_resource_metadata(): array {
		return array(
			'resource'                 => self::mcp_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( self::SCOPE_READ, self::SCOPE_WRITE ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => 'CheckoutChief – ' . get_bloginfo( 'name' ),
		);
	}

	public static function send_json( array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: no-store' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* ------------------------------------------------------------------
	 * REST routes
	 * ------------------------------------------------------------------ */

	public function register_routes(): void {
		$public = '__return_true'; // These endpoints authenticate the OAuth way, not with WordPress cookies.

		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_register_client' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_token' ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_revoke' ),
				'permission_callback' => $public,
			)
		);
		// Copies of the discovery documents, for servers that block /.well-known/ paths.
		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/protected-resource',
			array(
				'methods'             => 'GET',
				'callback'            => static fn() => new WP_REST_Response( self::protected_resource_metadata() ),
				'permission_callback' => $public,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/oauth/authorization-server',
			array(
				'methods'             => 'GET',
				'callback'            => static fn() => new WP_REST_Response( self::authorization_server_metadata() ),
				'permission_callback' => $public,
			)
		);
	}

	/**
	 * Dynamic Client Registration (RFC 7591). Public clients only (PKCE, no secret).
	 */
	public function rest_register_client( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		if ( ! $this->rate_limit( 'register', 20, HOUR_IN_SECONDS ) ) {
			return self::oauth_error( 'slow_down', 'Too many client registrations. Try again later.', 429 );
		}

		$body          = $request->get_json_params() ?: $request->get_body_params();
		$redirect_uris = isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] ) ? array_values( $body['redirect_uris'] ) : array();
		if ( ! $redirect_uris || count( $redirect_uris ) > 10 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Provide between 1 and 10 redirect_uris.' );
		}
		foreach ( $redirect_uris as $uri ) {
			if ( ! is_string( $uri ) || ! self::is_allowed_redirect_uri( $uri ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Redirect URIs must use https, or http on localhost.' );
			}
		}

		$client_id   = 'cc_' . bin2hex( random_bytes( 16 ) );
		$client_name = isset( $body['client_name'] ) ? sanitize_text_field( (string) $body['client_name'] ) : '';
		$client_name = '' !== $client_name ? mb_substr( $client_name, 0, 200 ) : __( 'Unnamed AI app', 'checkoutchief' );

		$wpdb->insert(
			Install::table( 'clients' ),
			array(
				'client_id'     => $client_id,
				'client_name'   => $client_name,
				'redirect_uris' => wp_json_encode( $redirect_uris ),
				'created_at'    => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		$response = new WP_REST_Response(
			array(
				'client_id'                  => $client_id,
				'client_id_issued_at'        => time(),
				'client_name'                => $client_name,
				'redirect_uris'              => $redirect_uris,
				'grant_types'                => array( 'authorization_code', 'refresh_token' ),
				'response_types'             => array( 'code' ),
				'token_endpoint_auth_method' => 'none',
			),
			201
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Token endpoint: authorization_code (with PKCE) and refresh_token grants.
	 */
	public function rest_token( WP_REST_Request $request ): WP_REST_Response {
		$params     = array_merge( (array) $request->get_body_params(), (array) $request->get_json_params() );
		$grant_type = (string) ( $params['grant_type'] ?? '' );
		$client_id  = (string) ( $params['client_id'] ?? '' );

		if ( '' === $client_id || ! self::get_client( $client_id ) ) {
			return self::oauth_error( 'invalid_client', 'Unknown client_id.', 401 );
		}

		if ( 'authorization_code' === $grant_type ) {
			$row = self::find_token( (string) ( $params['code'] ?? '' ), 'code' );
			// Codes are single use: claim it atomically, so two requests at the same moment cannot both redeem it.
			if ( ! $row || $row['client_id'] !== $client_id || ! self::revoke_row( (int) $row['id'] ) ) {
				return self::oauth_error( 'invalid_grant', 'The authorization code is invalid or expired.' );
			}

			if ( (string) ( $params['redirect_uri'] ?? '' ) !== (string) $row['redirect_uri'] ) {
				return self::oauth_error( 'invalid_grant', 'redirect_uri does not match the authorization request.' );
			}
			$verifier = (string) ( $params['code_verifier'] ?? '' );
			if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || ! hash_equals( (string) $row['code_challenge'], self::pkce_challenge( $verifier ) ) ) {
				return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
			}
			return self::token_response( self::issue_tokens( $client_id, (int) $row['user_id'], (string) $row['scope'], $row['resource'] ) );
		}

		if ( 'refresh_token' === $grant_type ) {
			$row = self::find_token( (string) ( $params['refresh_token'] ?? '' ), 'refresh' );
			if ( ! $row || $row['client_id'] !== $client_id ) {
				return self::oauth_error( 'invalid_grant', 'The refresh token is invalid or expired.' );
			}
			$user = get_userdata( (int) $row['user_id'] );
			if ( ! $user || ! user_can( $user, self::REQUIRED_CAP ) ) {
				return self::oauth_error( 'invalid_grant', 'The user no longer has access to this store.' );
			}
			// Refresh token rotation, claimed atomically like codes.
			if ( ! self::revoke_row( (int) $row['id'] ) ) {
				return self::oauth_error( 'invalid_grant', 'The refresh token is invalid or expired.' );
			}
			return self::token_response( self::issue_tokens( $client_id, (int) $row['user_id'], (string) $row['scope'], $row['resource'] ) );
		}

		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	/**
	 * Token revocation (RFC 7009). Always answers 200.
	 */
	public function rest_revoke( WP_REST_Request $request ): WP_REST_Response {
		$params = array_merge( (array) $request->get_body_params(), (array) $request->get_json_params() );
		$token  = (string) ( $params['token'] ?? '' );
		foreach ( array( 'access', 'refresh' ) as $type ) {
			$row = self::find_token( $token, $type );
			if ( $row ) {
				self::revoke_row( (int) $row['id'] );
			}
		}
		return new WP_REST_Response( null, 200 );
	}

	/* ------------------------------------------------------------------
	 * Consent page (/checkoutchief/authorize)
	 * ------------------------------------------------------------------ */

	public function handle_authorize(): void {
		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );

		$q = self::authorize_params();

		$client = self::get_client( $q['client_id'] );
		if ( ! $client ) {
			$this->render_error( __( 'This AI app is not registered with this store. Remove the connector and add it again.', 'checkoutchief' ) );
		}
		if ( ! in_array( $q['redirect_uri'], (array) json_decode( (string) $client['redirect_uris'], true ), true ) ) {
			$this->render_error( __( 'The redirect address does not match the one this AI app registered.', 'checkoutchief' ) );
		}

		// From here on, errors go back to the client.
		if ( 'code' !== $q['response_type'] ) {
			$this->redirect_with( $q['redirect_uri'], array( 'error' => 'unsupported_response_type', 'state' => $q['state'] ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $q['code_challenge'] ) || 'S256' !== $q['code_challenge_method'] ) {
			$this->redirect_with( $q['redirect_uri'], array( 'error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.', 'state' => $q['state'] ) );
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect(); // Sends the user to wp-login.php and back here.
		}
		if ( ! current_user_can( self::REQUIRED_CAP ) ) {
			$this->render_error( __( 'Only Shop Managers and Administrators can connect AI apps to this store.', 'checkoutchief' ) );
		}

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			check_admin_referer( 'checkoutchief_authorize_' . $q['client_id'] );

			if ( ! isset( $_POST['approve'] ) ) {
				$this->redirect_with( $q['redirect_uri'], array( 'error' => 'access_denied', 'state' => $q['state'] ) );
			}

			$scopes = array( self::SCOPE_READ );
			if ( ! empty( $_POST['allow_write'] ) ) {
				$scopes[] = self::SCOPE_WRITE;
			}
			$code = self::create_code( $q['client_id'], get_current_user_id(), implode( ' ', $scopes ), $q['code_challenge'], $q['redirect_uri'], $q['resource'] );
			$this->redirect_with( $q['redirect_uri'], array( 'code' => $code, 'state' => $q['state'] ) );
		}

		$this->render_consent( $client, in_array( self::SCOPE_WRITE, explode( ' ', $q['scope'] ), true ) || '' === $q['scope'], $q['redirect_uri'] );
	}

	/**
	 * The OAuth parameters of an authorization request, each sanitized for what it may contain.
	 * Values that are not valid come back empty, and the request is then refused.
	 *
	 * @return array<string, string>
	 */
	public static function authorize_params(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth parameters arrive in the query string; the request carries its own proof (PKCE).
		$raw       = static fn( string $key ): string => isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		$client_id = $raw( 'client_id' );
		$q         = array(
			'response_type'         => $raw( 'response_type' ),
			'client_id'             => $client_id,
			'scope'                 => $raw( 'scope' ),
			'code_challenge'        => $raw( 'code_challenge' ),
			'code_challenge_method' => $raw( 'code_challenge_method' ),
			// Opaque value the AI app gets back unchanged: keep printable ASCII only (RFC 6749 allows %x20-7E).
			'state'                 => isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? substr( (string) preg_replace( '/[^\x20-\x7E]/', '', wp_unslash( $_GET['state'] ) ), 0, 1024 ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the preg_replace() allow-list on this line.
			// Allowing only the schemes this app registered keeps app addresses such as cursor:// intact.
			'redirect_uri'          => isset( $_GET['redirect_uri'] ) && is_string( $_GET['redirect_uri'] ) ? sanitize_url( wp_unslash( $_GET['redirect_uri'] ), self::client_schemes( $client_id ) ) : '',
			'resource'              => isset( $_GET['resource'] ) && is_string( $_GET['resource'] ) ? self::sanitize_resource( sanitize_url( wp_unslash( $_GET['resource'] ) ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $q;
	}

	/**
	 * URL schemes of the redirect URIs an AI app registered: https, http on localhost, or an app
	 * scheme such as cursor://. Registration already refused javascript:, data: and similar.
	 *
	 * @return string[]
	 */
	private static function client_schemes( string $client_id ): array {
		$client  = '' !== $client_id ? self::get_client( $client_id ) : null;
		$schemes = array();
		foreach ( $client ? (array) json_decode( (string) $client['redirect_uris'], true ) : array() as $uri ) {
			$scheme = strtolower( (string) wp_parse_url( (string) $uri, PHP_URL_SCHEME ) );
			if ( '' !== $scheme ) {
				$schemes[] = $scheme;
			}
		}
		return $schemes ?: array( 'https' );
	}

	/**
	 * The resource indicator (RFC 8707). Only this store's own MCP address is accepted; anything
	 * else is dropped and the token is issued for this store as usual.
	 */
	private static function sanitize_resource( string $resource ): string {
		if ( '' === $resource || strlen( $resource ) > 2000 ) {
			return '';
		}
		$parts = wp_parse_url( $resource );
		$mcp   = wp_parse_url( self::mcp_url() );
		$same  = is_array( $parts ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true )
			&& strtolower( (string) ( $parts['host'] ?? '' ) ) === strtolower( (string) ( $mcp['host'] ?? '' ) )
			&& ( $parts['port'] ?? null ) === ( $mcp['port'] ?? null );
		return $same ? $resource : '';
	}

	/**
	 * Hosts of AI apps people commonly connect. Anyone can register an app and pick its name,
	 * so the consent page shows where approval sends you and warns when it is not one of these.
	 */
	private static function is_known_redirect( string $redirect_uri ): bool {
		$parts = wp_parse_url( $redirect_uri );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
			return true; // An app on this computer (Claude Desktop, Claude Code, Cursor and similar).
		}
		$known = (array) apply_filters( 'checkoutchief_known_app_hosts', array( 'claude.ai', 'claude.com', 'anthropic.com', 'chatgpt.com', 'openai.com' ) );
		foreach ( $known as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		return false;
	}

	private function render_consent( array $client, bool $suggest_write, string $redirect_uri ): void {
		$user        = wp_get_current_user();
		$parts       = wp_parse_url( $redirect_uri );
		$destination = ! empty( $parts['host'] ) ? (string) $parts['host'] : (string) ( $parts['scheme'] ?? '' ) . '://';
		$known       = self::is_known_redirect( $redirect_uri );
		$this->page_header( __( 'Connect an AI app', 'checkoutchief' ) );
		?>
		<h1><?php esc_html_e( 'Connect an AI app to your store', 'checkoutchief' ); ?></h1>
		<p class="lead">
			<?php
			printf(
				/* translators: 1: app name, 2: site name */
				esc_html__( '%1$s wants to access %2$s.', 'checkoutchief' ),
				'<strong>' . esc_html( $client['client_name'] ) . '</strong>',
				'<strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong>'
			);
			?>
		</p>
		<?php if ( ! $known ) : ?>
			<div class="status warn">
				<?php
				printf(
					/* translators: %s: web address the app sends you to */
					esc_html__( 'This app is not a known AI app: approving sends you to %s. Only continue if you added this connector yourself just now.', 'checkoutchief' ),
					'<strong>' . esc_html( $destination ) . '</strong>'
				);
				?>
			</div>
		<?php endif; ?>
		<form method="post">
			<?php wp_nonce_field( 'checkoutchief_authorize_' . $client['client_id'] ); ?>
			<label class="perm locked">
				<?php // Always granted, so shown checked and disabled. It has no name: reading is granted on the server whatever the form sends. ?>
				<input type="checkbox" checked disabled aria-describedby="cc-read-required" />
				<strong><?php esc_html_e( 'Read store data', 'checkoutchief' ); ?></strong>
				<span><?php esc_html_e( 'Products, orders, customers and sales reports.', 'checkoutchief' ); ?> <em id="cc-read-required"><?php esc_html_e( 'Required.', 'checkoutchief' ); ?></em></span>
			</label>
			<label class="perm">
				<input type="checkbox" name="allow_write" value="1" <?php checked( $suggest_write ); ?> />
				<strong><?php esc_html_e( 'Also allow changes', 'checkoutchief' ); ?></strong>
				<span><?php esc_html_e( 'Edit products and update orders. Every change waits for your approval on this site, and you can undo changes from CheckoutChief → Activity.', 'checkoutchief' ); ?></span>
			</label>
			<p class="who">
				<?php
				printf(
					/* translators: %s: user display name */
					esc_html__( 'The app will act as %s. You can disconnect it any time.', 'checkoutchief' ),
					'<strong>' . esc_html( $user->display_name ) . '</strong>'
				);
				if ( $known ) {
					echo ' ';
					printf(
						/* translators: %s: web address the app sends you to */
						esc_html__( 'After approving, you go back to %s.', 'checkoutchief' ),
						'<strong>' . esc_html( $destination ) . '</strong>'
					);
				}
				?>
			</p>
			<div class="actions">
				<button type="submit" name="deny" value="1" class="secondary"><?php esc_html_e( 'Cancel', 'checkoutchief' ); ?></button>
				<button type="submit" name="approve" value="1" class="primary"><?php esc_html_e( 'Approve', 'checkoutchief' ); ?></button>
			</div>
		</form>
		<?php
		$this->page_footer();
		exit;
	}

	private function render_error( string $message ): void {
		status_header( 400 );
		$this->page_header( __( 'Cannot connect', 'checkoutchief' ) );
		echo '<h1>' . esc_html__( 'This connection cannot continue', 'checkoutchief' ) . '</h1><p class="lead">' . esc_html( $message ) . '</p>';
		$this->page_footer();
		exit;
	}

	private function page_header( string $title ): void {
		\CheckoutChief\Front_Page::open( $title );
	}

	private function page_footer(): void {
		\CheckoutChief\Front_Page::close();
	}

	private function redirect_with( string $redirect_uri, array $params ): void {
		$params = array_filter( $params, static fn( $v ) => '' !== $v && null !== $v );
		$sep    = str_contains( $redirect_uri, '?' ) ? '&' : '?';
		// wp_redirect() would strip some characters from third-party URLs, so send the header directly.
		header( 'Location: ' . $redirect_uri . $sep . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ), true, 302 );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Tokens
	 * ------------------------------------------------------------------ */

	public static function get_client( string $client_id ): ?array {
		global $wpdb;
		if ( '' === $client_id ) {
			return null;
		}
		$table = Install::table( 'clients' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE client_id = %s", $table, $client_id ), ARRAY_A );
		return $row ?: null;
	}

	private static function create_code( string $client_id, int $user_id, string $scope, string $challenge, string $redirect_uri, string $resource ): string {
		$code = self::random_token( 'cc_code_' );
		self::store_token( $code, 'code', $client_id, $user_id, $scope, self::CODE_TTL, $challenge, $redirect_uri, $resource );
		return $code;
	}

	private static function issue_tokens( string $client_id, int $user_id, string $scope, ?string $resource ): array {
		$access  = self::random_token( 'cc_at_' );
		$refresh = self::random_token( 'cc_rt_' );
		self::store_token( $access, 'access', $client_id, $user_id, $scope, self::ACCESS_TTL, null, null, $resource );
		self::store_token( $refresh, 'refresh', $client_id, $user_id, $scope, self::REFRESH_TTL, null, null, $resource );
		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scope,
		);
	}

	private static function store_token( string $token, string $type, string $client_id, int $user_id, string $scope, int $ttl, ?string $challenge, ?string $redirect_uri, ?string $resource ): void {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'tokens' ),
			array(
				'token_hash'     => hash( 'sha256', $token ),
				'type'           => $type,
				'client_id'      => $client_id,
				'user_id'        => $user_id,
				'scope'          => $scope,
				'code_challenge' => $challenge,
				'redirect_uri'   => $redirect_uri,
				'resource'       => '' !== (string) $resource ? $resource : null,
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Finds a live (not revoked, not expired) token of the given type.
	 */
	private static function find_token( string $token, string $type ): ?array {
		global $wpdb;
		if ( '' === $token ) {
			return null;
		}
		$table = Install::table( 'tokens' );
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE token_hash = %s AND type = %s AND revoked = 0 AND expires_at > %s",
				$table,
				hash( 'sha256', $token ),
				$type,
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
		return $row ?: null;
	}

	/**
	 * Revokes a token row. Returns true only for the one call that actually revoked it.
	 */
	private static function revoke_row( int $id ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->update(
			Install::table( 'tokens' ),
			array( 'revoked' => 1 ),
			array(
				'id'      => $id,
				'revoked' => 0,
			),
			array( '%d' ),
			array( '%d', '%d' )
		);
	}

	/**
	 * Revokes every token of one app for one user (the "Disconnect" button).
	 */
	public static function revoke_connection( string $client_id, int $user_id ): void {
		global $wpdb;
		$wpdb->update( Install::table( 'tokens' ), array( 'revoked' => 1 ), array( 'client_id' => $client_id, 'user_id' => $user_id ), array( '%d' ), array( '%s', '%d' ) );
	}

	/**
	 * Active connections: one row per app and user with a live refresh token.
	 */
	public static function connections(): array {
		global $wpdb;
		$tokens  = Install::table( 'tokens' );
		$clients = Install::table( 'clients' );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.client_id, t.user_id, MAX(t.scope) AS scope, MIN(t.created_at) AS created_at, MAX(t.last_used_at) AS last_used_at, c.client_name
				FROM %i t LEFT JOIN %i c ON c.client_id = t.client_id
				WHERE t.type IN ('access','refresh') AND t.revoked = 0 AND t.expires_at > %s
				GROUP BY t.client_id, t.user_id, c.client_name
				ORDER BY last_used_at DESC",
				$tokens,
				$clients,
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
		return $rows ?: array();
	}

	/**
	 * Validates the bearer token of the current request.
	 *
	 * @return array|null Token row, or null when missing or invalid.
	 */
	public static function authenticate_request( WP_REST_Request $request ): ?array {
		$header = (string) $request->get_header( 'authorization' );
		if ( '' === $header ) {
			// Some Apache setups only expose the header here.
			$header = isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) : '';
		}
		if ( ! preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $m ) ) {
			return null;
		}
		$row = self::find_token( $m[1], 'access' );
		if ( ! $row ) {
			return null;
		}

		// Record use at most once a minute to avoid a write on every call.
		if ( empty( $row['last_used_at'] ) || strtotime( $row['last_used_at'] . ' UTC' ) < time() - MINUTE_IN_SECONDS ) {
			global $wpdb;
			$wpdb->update( Install::table( 'tokens' ), array( 'last_used_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
		}
		return $row;
	}

	public static function has_scope( array $token, string $scope ): bool {
		return in_array( $scope, explode( ' ', (string) $token['scope'] ), true );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function random_token( string $prefix ): string {
		return $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
	}

	private static function pkce_challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	private static function is_allowed_redirect_uri( string $uri ): bool {
		$parts = wp_parse_url( $uri );
		if ( ! $parts || empty( $parts['scheme'] ) || ! empty( $parts['fragment'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return ! empty( $parts['host'] );
		}
		if ( 'http' === $parts['scheme'] ) {
			return in_array( $parts['host'] ?? '', array( 'localhost', '127.0.0.1', '[::1]' ), true );
		}
		// Native apps may use a private-use scheme such as cursor:// (RFC 8252).
		return (bool) preg_match( '/^[a-z][a-z0-9+.\-]*$/', $parts['scheme'] ) && ! in_array( $parts['scheme'], array( 'javascript', 'data', 'file', 'vbscript' ), true );
	}

	private function rate_limit( string $bucket, int $max, int $window ): bool {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'checkoutchief_rl_' . $bucket . '_' . md5( $ip );
		$hit = (int) get_transient( $key );
		if ( $hit >= $max ) {
			return false;
		}
		set_transient( $key, $hit + 1, $window );
		return true;
	}

	private static function oauth_error( string $error, string $description, int $status = 400 ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'error'             => $error,
				'error_description' => $description,
			),
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private static function token_response( array $tokens ): WP_REST_Response {
		$response = new WP_REST_Response( $tokens, 200 );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}
}
