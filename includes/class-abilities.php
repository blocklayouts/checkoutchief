<?php
/**
 * Registers every tool as a WordPress ability (Abilities API, WordPress 6.9+),
 * so other AI integrations on the site can use them with the same checks.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Tools\Tool;
use CheckoutChief\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	const CATEGORY = 'checkoutchief';

	public function __construct( private Tool_Registry $tools ) {}

	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'CheckoutChief store tools', 'checkoutchief' ),
				'description' => __( 'Safe WooCommerce store management tools from CheckoutChief.', 'checkoutchief' ),
			)
		);
	}

	public function register_abilities(): void {
		foreach ( $this->tools->all() as $tool ) {
			$this->register_tool( $tool );
		}
	}

	private function register_tool( Tool $tool ): void {
		wp_register_ability(
			'checkoutchief/' . str_replace( '_', '-', $tool->name() ),
			array(
				'label'               => $tool->title(),
				'description'         => $tool->description(),
				'category'            => self::CATEGORY,
				'input_schema'        => $tool->input_schema(),
				'execute_callback'    => static function ( $input = null ) use ( $tool ) {
					if ( ! Tool_Registry::is_enabled( $tool->name() ) ) {
						return new \WP_Error( 'checkoutchief_tool_off', __( 'This tool is turned off in CheckoutChief.', 'checkoutchief' ) );
					}
					if ( $tool->is_write() && Settings::get( 'read_only_mode' ) ) {
						return new \WP_Error( 'checkoutchief_read_only', __( 'CheckoutChief is in read-only mode.', 'checkoutchief' ) );
					}
					return $tool->run(
						is_array( $input ) ? $input : array(),
						array(
							'user_id'   => get_current_user_id(),
							'client_id' => 'abilities-api',
						)
					);
				},
				'permission_callback' => static fn() => current_user_can( $tool->capability() ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => ! $tool->is_write(),
						'destructive' => $tool->is_destructive(),
						'idempotent'  => ! $tool->is_write(),
					),
					'show_in_rest' => false,
				),
			)
		);
	}
}
