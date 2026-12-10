<?php
/**
 * Plugin Name:       CheckoutChief – AI Connector for WooCommerce
 * Plugin URI:        https://checkoutchief.com
 * Description:       Run your WooCommerce store from Claude, ChatGPT and other MCP clients, with guardrails: one-click OAuth connect, confirmations before changes, an activity log and undo.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            BlockLayouts
 * Author URI:        https://blocklayouts.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       checkoutchief
 * WC requires at least: 9.0
 *
 * @package CheckoutChief
 */

defined( 'ABSPATH' ) || exit;

define( 'CHECKOUTCHIEF_VERSION', '1.0.0' );
define( 'CHECKOUTCHIEF_FILE', __FILE__ );
define( 'CHECKOUTCHIEF_DIR', plugin_dir_path( __FILE__ ) );
define( 'CHECKOUTCHIEF_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoloader: CheckoutChief\Tools\Search_Products -> includes/tools/class-search-products.php
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'CheckoutChief\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class, strlen( $prefix ) ) );
		$name  = array_pop( $parts );
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = CHECKOUTCHIEF_DIR . 'includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Protect our own endpoints from stray output, hidden auth headers and page caches. Must run early.
\CheckoutChief\Request_Guard::boot();

register_activation_hook( __FILE__, array( \CheckoutChief\Install::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \CheckoutChief\Install::class, 'deactivate' ) );

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		\CheckoutChief\Plugin::instance()->boot();
	}
);
