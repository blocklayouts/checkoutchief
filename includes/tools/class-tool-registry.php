<?php
/**
 * Holds every tool. Other plugins can add tools with the checkoutchief_tools filter.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

defined( 'ABSPATH' ) || exit;

final class Tool_Registry {

	/** @var array<string, Tool>|null */
	private ?array $tools = null;

	/**
	 * @return array<string, Tool>
	 */
	public function all(): array {
		if ( null === $this->tools ) {
			$list = array(
				new Search_Products(),
				new Get_Product(),
				new Low_Stock(),
				new Search_Orders(),
				new Get_Order(),
				new Search_Customers(),
				new Sales_Summary(),
				new Update_Product(),
				new Update_Order_Status(),
				new Add_Order_Note(),
			);

			/**
			 * Filters the tools CheckoutChief exposes to AI apps.
			 *
			 * @param array $list Tools. Entries that are not Tool objects are ignored.
			 */
			$list = apply_filters( 'checkoutchief_tools', $list );

			$this->tools = array();
			foreach ( $list as $tool ) {
				if ( $tool instanceof Tool ) {
					$this->tools[ $tool->name() ] = $tool;
				}
			}
		}
		return $this->tools;
	}

	/** Option holding the names of tools the store owner turned off. */
	const DISABLED_OPTION = 'checkoutchief_disabled_tools';

	/** @return string[] Names of the tools that are turned off. */
	public static function disabled_names(): array {
		$names = get_option( self::DISABLED_OPTION, array() );
		return is_array( $names ) ? array_values( array_filter( array_map( 'strval', $names ) ) ) : array();
	}

	public static function is_enabled( string $name ): bool {
		return ! in_array( $name, self::disabled_names(), true );
	}

	/**
	 * Tools the store owner has not turned off on the Tools page.
	 *
	 * @return array<string, Tool>
	 */
	public function enabled(): array {
		return array_filter( $this->all(), static fn( Tool $t ) => self::is_enabled( $t->name() ) );
	}

	public function get( string $name ): ?Tool {
		return $this->all()[ $name ] ?? null;
	}
}
