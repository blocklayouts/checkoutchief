<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;

defined( 'ABSPATH' ) || exit;

final class Get_Product extends Tool {

	public function name(): string {
		return 'get_product';
	}

	public function title(): string {
		return 'Get product details';
	}

	public function description(): string {
		return 'Full details of one product: descriptions, attributes, dates and, for variable products, each variation with its price and stock.';
	}

	protected function properties(): array {
		return array(
			'id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Product ID.',
			),
		);
	}

	protected function required(): array {
		return array( 'id' );
	}

	protected function execute( array $args, array $ctx ) {
		$product = wc_get_product( $args['id'] );
		if ( ! $product ) {
			return new \WP_Error( 'checkoutchief_not_found', 'No product with this ID.' );
		}

		$data                      = Formatter::product( $product );
		$data['short_description'] = wp_strip_all_tags( $product->get_short_description() );
		$data['description']       = mb_substr( trim( wp_strip_all_tags( $product->get_description() ) ), 0, 1500 );
		$data['date_created']      = Formatter::date( $product->get_date_created() );
		$data['date_modified']     = Formatter::date( $product->get_date_modified() );
		$data['tags']              = wp_list_pluck( wc_get_product_terms( $product->get_id(), 'product_tag' ), 'name' );
		$data['edit_url']          = get_edit_post_link( $product->get_id(), 'raw' );

		$attributes = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$attributes[ wc_attribute_label( $attribute->get_name() ) ] = $attribute->is_taxonomy()
					? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
					: $attribute->get_options();
			}
		}
		$data['attributes'] = $attributes;

		if ( $product->is_type( 'variable' ) ) {
			$variations = array();
			foreach ( array_slice( $product->get_children(), 0, 50 ) as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( $variation ) {
					$variations[] = array(
						'id'             => $variation->get_id(),
						'attributes'     => $variation->get_attributes(),
						'sku'            => $variation->get_sku(),
						'price'          => $variation->get_price(),
						'regular_price'  => $variation->get_regular_price(),
						'sale_price'     => $variation->get_sale_price(),
						'stock_status'   => $variation->get_stock_status(),
						'stock_quantity' => $variation->get_manage_stock() ? $variation->get_stock_quantity() : null,
					);
				}
			}
			$data['variations']       = $variations;
			$data['variations_total'] = count( $product->get_children() );
		}

		return $data;
	}
}
