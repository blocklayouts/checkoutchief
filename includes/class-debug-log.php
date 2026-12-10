<?php
/**
 * Optional troubleshooting log of MCP requests from AI apps (Settings → Troubleshooting).
 * Records the method, a short detail and what CheckoutChief answered. Never stores tokens,
 * secrets or tool results.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Debug_Log {

	const OPTION = 'checkoutchief_debug_log';
	const MAX    = 100;

	public static function enabled(): bool {
		return (bool) Settings::get( 'debug_log' );
	}

	public static function add( array $token, array $message, ?array $reply ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$method = (string) ( $message['method'] ?? ( isset( $message['result'] ) || isset( $message['error'] ) ? '(response from app)' : '?' ) );
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

		$entries   = (array) get_option( self::OPTION, array() );
		$entries[] = array(
			'time'      => time(),
			'client_id' => (string) $token['client_id'],
			'method'    => sanitize_text_field( $method ),
			'detail'    => sanitize_text_field( self::detail( $method, $params ) ),
			'outcome'   => sanitize_text_field( self::outcome( $method, $reply ) ),
		);
		update_option( self::OPTION, array_slice( $entries, -self::MAX ), false );
	}

	public static function entries(): array {
		return array_reverse( (array) get_option( self::OPTION, array() ) );
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}

	private static function detail( string $method, array $params ): string {
		switch ( $method ) {
			case 'initialize':
				$caps = (array) ( $params['capabilities'] ?? array() );
				$ext  = array_keys( (array) ( $caps['extensions'] ?? array() ) );
				return sprintf(
					'%s %s · MCP %s · capabilities: %s%s',
					$params['clientInfo']['name'] ?? '?',
					$params['clientInfo']['version'] ?? '',
					$params['protocolVersion'] ?? '?',
					implode( ', ', array_keys( $caps ) ) ?: 'none',
					$ext ? ' · extensions: ' . implode( ', ', $ext ) : ''
				);
			case 'tools/call':
				return (string) ( $params['name'] ?? '' );
			case 'resources/read':
				return (string) ( $params['uri'] ?? '' );
		}
		return '';
	}

	private static function outcome( string $method, ?array $reply ): string {
		if ( null === $reply ) {
			return 'accepted (notification)';
		}
		if ( isset( $reply['error'] ) ) {
			return 'error ' . ( $reply['error']['code'] ?? '' ) . ': ' . ( $reply['error']['message'] ?? '' );
		}
		$result = (array) ( $reply['result'] ?? array() );
		switch ( $method ) {
			case 'initialize':
				return 'answered MCP ' . ( $result['protocolVersion'] ?? '?' );
			case 'tools/list':
				$tools = (array) ( $result['tools'] ?? array() );
				$cards = count( array_filter( $tools, static fn( $t ) => isset( $t['_meta']['ui']['resourceUri'] ) ) );
				return sprintf( '%d tools, %d with approval card', count( $tools ), $cards );
			case 'tools/call':
				return ( ! empty( $result['isError'] ) ? 'tool error' : 'ok' ) . ( isset( $result['_meta'] ) ? ' · card data sent' : '' );
			case 'resources/list':
				return count( (array) ( $result['resources'] ?? array() ) ) . ' resources';
			case 'resources/read':
				$content = (array) ( $result['contents'][0] ?? array() );
				return ( $content['mimeType'] ?? '?' ) . ' · ' . strlen( (string) ( $content['text'] ?? '' ) ) . ' bytes';
		}
		return 'ok';
	}
}
