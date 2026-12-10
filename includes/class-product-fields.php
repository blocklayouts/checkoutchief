<?php
/**
 * The product fields AI tools may change, read and written only through WooCommerce's CRUD API
 * so the price, stock status and lookup tables stay in sync.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Product_Fields {

	const FIELDS = array( 'name', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status' );

	public static function read( \WC_Product $product ): array {
		return array(
			'name'           => $product->get_name(),
			'regular_price'  => $product->get_regular_price(),
			'sale_price'     => $product->get_sale_price(),
			'stock_quantity' => $product->get_manage_stock() ? $product->get_stock_quantity() : null,
			'stock_status'   => $product->get_stock_status(),
			'status'         => $product->get_status(),
		);
	}

	public static function apply( \WC_Product $product, array $values ): void {
		foreach ( $values as $field => $value ) {
			switch ( $field ) {
				case 'name':
					$product->set_name( (string) $value );
					break;
				case 'regular_price':
					$product->set_regular_price( (string) $value );
					break;
				case 'sale_price':
					$product->set_sale_price( (string) $value );
					break;
				case 'stock_quantity':
					if ( null === $value ) {
						$product->set_manage_stock( false );
					} else {
						$product->set_manage_stock( true );
						$product->set_stock_quantity( (int) $value );
					}
					break;
				case 'stock_status':
					$product->set_stock_status( (string) $value );
					break;
				case 'status':
					$product->set_status( (string) $value );
					break;
			}
		}
	}
}
