<?php
/**
 * MCP server over Streamable HTTP (JSON responses), at /wp-json/checkoutchief/v1/mcp.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Mcp;

use CheckoutChief\Audit_Log;
use CheckoutChief\Oauth\Oauth_Server;
use CheckoutChief\Settings;
use CheckoutChief\Tools\Tool;
use CheckoutChief\Tools\Tool_Registry;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Mcp_Server {

	const SUPPORTED_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );
	const DEFAULT_VERSION    = '2025-06-18';

	/** WordPress filters that choose how wp_die() ends a request. */
	const DIE_FILTERS = array( 'wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler', 'wp_die_xml_handler' );

	/** JSON-RPC id of the tool call in progress, for the fatal error handler. */
	private static $call_id = null;
	private static bool $in_call = false;
	private static bool $shutdown_registered = false;

	public function __construct( private Tool_Registry $tools ) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			Oauth_Server::REST_NAMESPACE,
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle' ),
					'permission_callback' => '__return_true', // Bearer token checked in handle() so we can answer with WWW-Authenticate.
				),
				array(
					'methods'             => array( 'GET', 'DELETE' ),
					'callback'            => static function () {
						$response = new WP_REST_Response( null, 405 );
						$response->header( 'Allow', 'POST' );
						return $response;
					},
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		$token = Oauth_Server::authenticate_request( $request );
		if ( ! $token ) {
			return $this->unauthorized( '' !== (string) $request->get_header( 'authorization' ) );
		}

		wp_set_current_user( (int) $token['user_id'] );
		if ( ! current_user_can( Oauth_Server::REQUIRED_CAP ) ) {
			return new WP_REST_Response( array( 'error' => 'insufficient_scope' ), 403 );
		}

		$message = json_decode( $request->get_body(), true );
		if ( ! is_array( $message ) ) {
			return new WP_REST_Response( $this->error( null, -32700, 'Parse error' ), 400 );
		}

		// Older clients may batch messages; answer each request in the batch.
		if ( array_is_list( $message ) ) {
			$replies = array_values( array_filter( array_map( fn( $m ) => is_array( $m ) ? $this->dispatch( $m, $token ) : null, $message ) ) );
			return $replies ? new WP_REST_Response( $replies, 200 ) : new WP_REST_Response( null, 202 );
		}

		$reply = $this->dispatch( $message, $token );
		return null === $reply ? new WP_REST_Response( null, 202 ) : new WP_REST_Response( $reply, 200 );
	}

	/**
	 * @return array|null Reply, or null for notifications and responses.
	 */
	private function dispatch( array $message, array $token ): ?array {
		if ( ! isset( $message['method'] ) || ! array_key_exists( 'id', $message ) ) {
			return null; // Notification (e.g. notifications/initialized) or a response from the client.
		}
		$id     = $message['id'];
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

		switch ( $message['method'] ) {
			case 'initialize':
				return $this->result( $id, $this->initialize( $params ) );
			case 'ping':
				return $this->result( $id, new \stdClass() );
			case 'tools/list':
				return $this->result(
					$id,
					array( 'tools' => array_map( static fn( Tool $t ) => $t->definition(), $this->available_tools( $token ) ) )
				);
			case 'tools/call':
				return $this->call_tool( $id, $params, $token );
			default:
				return $this->error( $id, -32601, 'Method not found' );
		}
	}

	private function initialize( array $params ): array {
		$requested = (string) ( $params['protocolVersion'] ?? '' );
		return array(
			'protocolVersion' => in_array( $requested, self::SUPPORTED_VERSIONS, true ) ? $requested : self::DEFAULT_VERSION,
			'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
			'serverInfo'      => array(
				'name'    => 'checkoutchief',
				'title'   => 'CheckoutChief',
				'version' => CHECKOUTCHIEF_VERSION,
			),
			'instructions'    => sprintf(
				'You are connected to the WooCommerce store "%1$s" (%2$s). Prices are in %3$s and dates in the store time zone (%4$s). '
				. 'Tools that change the store never apply changes directly: they return an approval link. Show the user the changes and the link, and ask them to approve on their WordPress site. After they approve, call the same tool again with the same arguments to get the result. Never say a change is done until a call returns status done. '
				. 'Never send customer emails unless the user asks for it. Customer contact details may be masked for privacy.',
				get_bloginfo( 'name' ),
				home_url(),
				get_woocommerce_currency(),
				wp_timezone_string()
			),
		);
	}

	/**
	 * @return Tool[]
	 */
	private function available_tools( array $token ): array {
		$can_write = Oauth_Server::has_scope( $token, Oauth_Server::SCOPE_WRITE ) && ! Settings::get( 'read_only_mode' );
		return array_values( array_filter( $this->tools->all(), static fn( Tool $t ) => $can_write || ! $t->is_write() ) );
	}

	private function call_tool( $id, array $params, array $token ): array {
		$name = (string) ( $params['name'] ?? '' );
		$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		$tool = $this->tools->get( $name );
		if ( ! $tool ) {
			return $this->error( $id, -32602, 'Unknown tool: ' . $name );
		}

		$log = array(
			'tool'      => $name,
			'args'      => $args,
			'user_id'   => (int) $token['user_id'],
			'client_id' => (string) $token['client_id'],
		);

		if ( $tool->is_write() && ! in_array( $tool, $this->available_tools( $token ), true ) ) {
			$reason = Settings::get( 'read_only_mode' )
				? 'The store owner has turned on read-only mode, so no changes can be made.'
				: 'This connection was approved for reading only. Reconnect the app and tick "Also allow changes" to make changes.';
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_DENIED, 'summary' => $reason ) );
			return $this->result( $id, $this->tool_error( $reason ) );
		}

		if ( ! current_user_can( $tool->capability() ) ) {
			$reason = 'Your WordPress account is not allowed to use this tool.';
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_DENIED, 'summary' => $reason ) );
			return $this->result( $id, $this->tool_error( $reason ) );
		}

		$ctx = array(
			'user_id'   => (int) $token['user_id'],
			'client_id' => (string) $token['client_id'],
		);

		// A tool (or a plugin hooked into WooCommerce) may call wp_die() or hit a fatal error.
		// Turn both into a normal MCP tool error instead of an HTML page the AI app cannot read.
		$die_handler = static function () {
			return static function ( $message ) {
				$text = is_wp_error( $message ) ? $message->get_error_message() : ( is_scalar( $message ) ? (string) $message : '' );
				throw new \RuntimeException( trim( wp_strip_all_tags( $text ) ) ?: 'WordPress stopped the request.' );
			};
		};
		foreach ( self::DIE_FILTERS as $filter ) {
			add_filter( $filter, $die_handler, 999 );
		}
		self::$call_id = $id;
		self::$in_call = true;
		if ( ! self::$shutdown_registered ) {
			register_shutdown_function( array( self::class, 'on_shutdown' ) );
			self::$shutdown_registered = true;
		}

		try {
			$output = $tool->run( $args, $ctx );
		} catch ( \Throwable $e ) {
			$output = new \WP_Error( 'checkoutchief_exception', $e->getMessage() );
		} finally {
			self::$in_call = false;
			foreach ( self::DIE_FILTERS as $filter ) {
				remove_filter( $filter, $die_handler, 999 );
			}
		}

		if ( is_wp_error( $output ) ) {
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_ERROR, 'summary' => $output->get_error_message() ) );
			return $this->result( $id, $this->tool_error( $output->get_error_message() ) );
		}

		// Write tools log their own entry (with undo data); reads are logged here.
		if ( ! $tool->is_write() ) {
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_OK, 'summary' => $tool->title() ) );
		}

		return $this->result(
			$id,
			array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => wp_json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
					),
				),
				'structuredContent' => (object) $output,
				'isError'           => false,
			)
		);
	}

	/**
	 * If a fatal PHP error ended the request during a tool call, answer with a JSON-RPC tool error
	 * instead of a blank or HTML response. The full error stays in the site's PHP error log.
	 */
	public static function on_shutdown(): void {
		$error = error_get_last();
		if ( ! self::$in_call || ! $error || ! ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ) {
			return;
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: no-store' );
		}
		echo wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => self::$call_id,
				'result'  => array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'A PHP error on the store stopped this tool. Nothing more was done. The store owner can find the details in the PHP error log.',
						),
					),
					'isError' => true,
				),
			)
		);
	}

	private function tool_error( string $message ): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $message,
				),
			),
			'isError' => true,
		);
	}

	private function unauthorized( bool $token_sent ): WP_REST_Response {
		$challenge = sprintf( 'Bearer realm="CheckoutChief", resource_metadata="%s"', Oauth_Server::resource_metadata_url() );
		if ( $token_sent ) {
			$challenge .= ', error="invalid_token", error_description="The access token is invalid or expired"';
		}
		$response = new WP_REST_Response(
			array(
				'error'             => 'invalid_token',
				'error_description' => 'Authorization required. Connect this app to the store first.',
			),
			401
		);
		$response->header( 'WWW-Authenticate', $challenge );
		return $response;
	}

	private function result( $id, $result ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	private function error( $id, int $code, string $message ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}
