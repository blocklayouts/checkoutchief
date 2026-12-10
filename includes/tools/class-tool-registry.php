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

	public function get( string $name ): ?Tool {
		return $this->all()[ $name ] ?? null;
	}
}
