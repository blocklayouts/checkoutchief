<?php
/**
 * Plugin settings stored in one option.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'checkoutchief_settings';

	public static function defaults(): array {
		return array(
			'read_only_mode'        => false, // Blocks every write tool, whatever the token allows.
			'share_contact_details' => false, // Send full emails, phones and street addresses to the AI.
			'log_retention_days'    => 90,
			'debug_log'             => false, // Record MCP requests for troubleshooting.
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		return array(
			'read_only_mode'        => ! empty( $input['read_only_mode'] ),
			'share_contact_details' => ! empty( $input['share_contact_details'] ),
			'log_retention_days'    => max( 7, min( 3650, absint( $input['log_retention_days'] ?? 90 ) ) ),
			'debug_log'             => ! empty( $input['debug_log'] ),
		);
	}
}
