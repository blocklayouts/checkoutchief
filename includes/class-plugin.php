<?php
/**
 * Main plugin class: wires everything together.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Admin\Admin;
use CheckoutChief\Mcp\Mcp_Server;
use CheckoutChief\Oauth\Oauth_Server;
use CheckoutChief\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	private ?Tool_Registry $tools = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		Install::maybe_upgrade();

		( new Router() )->register();
		( new Oauth_Server() )->register();
		( new Mcp_Server( $this->tools() ) )->register();
		( new Abilities( $this->tools() ) )->register();
		( new Diagnostics() )->register();
		Audit_Log::register_cleanup();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
	}

	public function tools(): Tool_Registry {
		if ( null === $this->tools ) {
			$this->tools = new Tool_Registry();
		}
		return $this->tools;
	}

	public function notice_missing_woocommerce(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'CheckoutChief needs WooCommerce to be installed and active.', 'checkoutchief' ) . '</p></div>';
	}
}
