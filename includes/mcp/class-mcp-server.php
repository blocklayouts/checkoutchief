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

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CheckoutChief's own tables (tokens, approvals, activity log). Results must be fresh; caching auth data would be unsafe.

final class Mcp_Server {

	const SUPPORTED_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05' );
	const DEFAULT_VERSION    = '2025-06-18';

	/** MCP Apps: the in-chat approval card. */
	const UI_EXTENSION = 'io.modelcontextprotocol/ui';
	const CARD_URI     = 'ui://checkoutchief/approval-card';
	const CARD_MIME    = 'text/html;profile=mcp-app';
	const DECIDE_TOOL  = 'checkoutchief_decide_approval';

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
			if ( count( $message ) > 20 ) {
				return new WP_REST_Response( $this->error( null, -32600, 'Too many messages in one batch (at most 20).' ), 400 );
			}
			$replies = array();
			foreach ( $message as $m ) {
				if ( is_array( $m ) ) {
					$r = $this->dispatch( $m, $token );
					\CheckoutChief\Debug_Log::add( $token, $m, $r );
					if ( null !== $r ) {
						$replies[] = $r;
					}
				}
			}
			return $replies ? new WP_REST_Response( $replies, 200 ) : new WP_REST_Response( null, 202 );
		}

		$reply = $this->dispatch( $message, $token );
		\CheckoutChief\Debug_Log::add( $token, $message, $reply );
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
				return $this->result( $id, $this->initialize( $params, $token ) );
			case 'ping':
				return $this->result( $id, new \stdClass() );
			case 'tools/list':
				return $this->result( $id, array( 'tools' => $this->list_tools( $token ) ) );
			case 'tools/call':
				return $this->call_tool( $id, $params, $token );
			case 'resources/templates/list':
				// The official SDK always answers this when a server offers resources.
				return $this->result( $id, array( 'resourceTemplates' => array() ) );
			case 'prompts/list':
				return $this->result( $id, array( 'prompts' => array() ) );
			case 'resources/list':
				return $this->result( $id, array( 'resources' => array( $this->card_resource() ) ) );
			case 'resources/read':
				return $this->read_resource( $id, (string) ( $params['uri'] ?? '' ) );
			default:
				return $this->error( $id, -32601, 'Method not found' );
		}
	}

	private function initialize( array $params, array $token ): array {
		$requested = (string) ( $params['protocolVersion'] ?? '' );

		// Remember whether this AI app can show MCP Apps cards (Claude, ChatGPT and others announce it here).
		$extensions = (array) ( $params['capabilities']['extensions'] ?? array() );
		$cards      = array_key_exists( self::UI_EXTENSION, $extensions );
		if ( $cards ) {
			set_transient( self::cards_key( $token ), 1, 30 * DAY_IN_SECONDS );
		} else {
			delete_transient( self::cards_key( $token ) );
		}

		// Keep a short record of what the app announced, shown on the Connected apps page.
		$seen = (array) get_option( 'checkoutchief_clients_seen', array() );
		$seen[ (string) $token['client_id'] ] = array(
			'app'        => sanitize_text_field( (string) ( $params['clientInfo']['name'] ?? '' ) . ' ' . (string) ( $params['clientInfo']['version'] ?? '' ) ),
			'protocol'   => sanitize_text_field( $requested ),
			'cards'      => $cards,
			'extensions' => array_map( 'sanitize_text_field', array_keys( $extensions ) ),
			'time'       => time(),
		);
		update_option( 'checkoutchief_clients_seen', array_slice( $seen, -50, null, true ), false );

		return array(
			'protocolVersion' => in_array( $requested, self::SUPPORTED_VERSIONS, true ) ? $requested : self::DEFAULT_VERSION,
			'capabilities'    => array(
				'tools'      => array( 'listChanged' => false ),
				'resources'  => array( 'listChanged' => false ),
				'extensions' => array( self::UI_EXTENSION => new \stdClass() ),
			),
			'serverInfo'      => array(
				'name'    => 'checkoutchief',
				'title'   => 'CheckoutChief',
				'version' => CHECKOUTCHIEF_VERSION,
			),
			'instructions'    => sprintf(
				'You are connected to the WooCommerce store "%1$s" (%2$s). Prices are in %3$s and dates in the store time zone (%4$s). '
				. 'Tools that change the store never apply changes directly. They return an approval request: the user approves in an approval card shown in the chat, or through an approval link on their WordPress site. Show the user the changes and the link. You cannot approve changes yourself. After the user approves, call the same tool again with the same arguments to get the result. Never say a change is done until a call returns status done. '
				. 'Never send customer emails unless the user asks for it. Customer contact details may be masked for privacy.',
				get_bloginfo( 'name' ),
				home_url(),
				get_woocommerce_currency(),
				wp_timezone_string()
			),
		);
	}

	private static function cards_key( array $token ): string {
		return 'checkoutchief_cards_' . md5( $token['client_id'] . '|' . $token['user_id'] );
	}

	private static function supports_cards( array $token ): bool {
		return (bool) get_transient( self::cards_key( $token ) );
	}

	/**
	 * Tool definitions for tools/list. For AI apps that show MCP Apps cards, write tools point to the
	 * approval card, and the app-only decision tool is added. Hosts must hide app-only tools from the
	 * AI and only let the card call them (MCP Apps spec, visibility "app").
	 */
	private function list_tools( array $token ): array {
		$cards = self::supports_cards( $token );
		$defs  = array();
		foreach ( $this->available_tools( $token ) as $tool ) {
			$def = $tool->definition();
			// Always attach the card to write tools: AI apps keep the tool list they fetched when the
			// connector was added, and apps without card support ignore it. The older "ui/resourceUri"
			// key is sent too, for apps that still read it.
			if ( $tool->is_write() ) {
				$def['_meta'] = array(
					'ui'             => array( 'resourceUri' => self::CARD_URI ),
					'ui/resourceUri' => self::CARD_URI,
				);
			}
			$defs[] = $def;
		}
		if ( $cards && Oauth_Server::has_scope( $token, Oauth_Server::SCOPE_WRITE ) ) {
			$defs[] = array(
				'name'        => self::DECIDE_TOOL,
				'title'       => 'Approve or deny a change',
				'description' => 'Used only by the CheckoutChief approval card when the store owner clicks Approve or Deny.',
				'inputSchema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'approval_id' => array( 'type' => 'string' ),
						'secret'      => array( 'type' => 'string' ),
						'decision'    => array(
							'type' => 'string',
							'enum' => array( 'approve', 'deny' ),
						),
					),
					'required'             => array( 'approval_id', 'secret', 'decision' ),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readOnlyHint'    => false,
					'destructiveHint' => true,
					'openWorldHint'   => false,
				),
				'_meta'       => array( 'ui' => array( 'visibility' => array( 'app' ) ) ),
			);
		}
		return $defs;
	}

	/**
	 * The approval card's decision, sent by the card (never listed for the AI). The one-time secret
	 * only exists in the _meta of the approval request, which hosts give to the card, not to the AI.
	 */
	private function decide_from_card( $id, array $args, array $token ): array {
		if ( ! Oauth_Server::has_scope( $token, Oauth_Server::SCOPE_WRITE ) ) {
			return $this->result( $id, $this->tool_error( 'This connection was approved for reading only.' ) );
		}
		$decision = (string) ( $args['decision'] ?? '' );
		if ( ! in_array( $decision, array( 'approve', 'deny' ), true ) ) {
			return $this->result( $id, $this->tool_error( 'Unknown decision.' ) );
		}
		$outcome = \CheckoutChief\Approvals::decide_from_card(
			array(
				'user_id'   => (int) $token['user_id'],
				'client_id' => (string) $token['client_id'],
			),
			(string) ( $args['approval_id'] ?? '' ),
			(string) ( $args['secret'] ?? '' ),
			'approve' === $decision
		);
		return $this->result(
			$id,
			array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => $outcome['message'],
					),
				),
				'structuredContent' => (object) $outcome,
				'isError'           => ! $outcome['ok'],
			)
		);
	}

	private function card_resource(): array {
		return array(
			'uri'         => self::CARD_URI,
			'name'        => 'Approval card',
			'description' => 'Shows a requested store change with Approve and Deny buttons.',
			'mimeType'    => self::CARD_MIME,
			'_meta'       => array( 'ui' => array( 'prefersBorder' => true ) ),
		);
	}

	private function read_resource( $id, string $uri ): array {
		if ( self::CARD_URI !== $uri ) {
			return $this->error( $id, -32002, 'Resource not found: ' . $uri );
		}
		$html = (string) file_get_contents( CHECKOUTCHIEF_DIR . 'assets/approval-card.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin-owned static asset.
		return $this->result(
			$id,
			array(
				'contents' => array(
					array(
						'uri'      => self::CARD_URI,
						'mimeType' => self::CARD_MIME,
						'text'     => $html,
						'_meta'    => array(
							'ui' => array(
								'csp'           => new \stdClass(),
								'prefersBorder' => true,
							),
						),
					),
				),
			)
		);
	}

	/**
	 * @return Tool[]
	 */
	private function available_tools( array $token ): array {
		$can_write = Oauth_Server::has_scope( $token, Oauth_Server::SCOPE_WRITE ) && ! Settings::get( 'read_only_mode' );
		return array_values( array_filter( $this->tools->enabled(), static fn( Tool $t ) => $can_write || ! $t->is_write() ) );
	}

	private function call_tool( $id, array $params, array $token ): array {
		$name = (string) ( $params['name'] ?? '' );
		$args = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();
		if ( self::DECIDE_TOOL === $name ) {
			return $this->decide_from_card( $id, $args, $token );
		}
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

		if ( ! Tool_Registry::is_enabled( $name ) ) {
			$reason = 'The store owner has turned off this tool in CheckoutChief, so it cannot be used.';
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_DENIED, 'summary' => $reason ) );
			return $this->result( $id, $this->tool_error( $reason ) );
		}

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
			'ui'        => self::supports_cards( $token ),
		);

		// A tool (or a plugin hooked into WooCommerce) may call wp_die() or hit a fatal error.
		// Turn both into a normal MCP tool error instead of an HTML page the AI app cannot read.
		$die_handler = static function () {
			return static function ( $message ) {
				$text = is_wp_error( $message ) ? $message->get_error_message() : ( is_scalar( $message ) ? (string) $message : '' );
				throw new \RuntimeException( esc_html( trim( wp_strip_all_tags( $text ) ) ?: 'WordPress stopped the request.' ) );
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

		// _meta (the approval card's data and one-time secret) goes to the card only, never into the
		// text or structured content the AI reads.
		$meta = isset( $output['_meta'] ) && is_array( $output['_meta'] ) ? $output['_meta'] : null;
		unset( $output['_meta'] );

		$result = array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => wp_json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				),
			),
			'structuredContent' => (object) $output,
			'isError'           => false,
		);
		if ( $meta ) {
			$result['_meta'] = $meta;
		}
		return $this->result( $id, $result );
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
