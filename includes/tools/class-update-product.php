<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;
use CheckoutChief\Product_Fields;

defined( 'ABSPATH' ) || exit;

final class Update_Product extends Write_Tool {

	public function name(): string {
		return 'update_product';
	}

	public function title(): string {
		return 'Update product';
	}

	public function description(): string {
		return 'Change a product\'s name, regular price, sale price, stock quantity, stock status or publish status. Works for simple products and single variations. Needs approval from the store owner: the first call returns an approval request (an approval card in the chat, or a link for the user), nothing changes until they approve. Changes can be undone.';
	}

	public function capability(): string {
		return 'edit_products';
	}

	protected function properties(): array {
		return array(
			'id'             => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Product or variation ID.',
			),
			'name'           => array( 'type' => 'string' ),
			'regular_price'  => array(
				'type'        => 'string',
				'pattern'     => '^\d+(\.\d+)?$',
				'description' => 'New regular price, e.g. "29.90".',
			),
			'sale_price'     => array(
				'type'        => 'string',
				'pattern'     => '^(\d+(\.\d+)?)?$',
				'description' => 'New sale price. An empty string removes the sale.',
			),
			'stock_quantity' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'New stock level. Turns on stock management for the product.',
			),
			'stock_status'   => array(
				'type' => 'string',
				'enum' => array( 'instock', 'outofstock', 'onbackorder' ),
			),
			'status'         => array(
				'type' => 'string',
				'enum' => array( 'publish', 'draft', 'private', 'pending' ),
			),
		);
	}

	protected function required(): array {
		return array( 'id' );
	}

	protected function validate( array $args ) {
		$had_sale = array_key_exists( 'sale_price', $args ) && '' === $args['sale_price'];
		$out      = parent::validate( $args );
		if ( ! is_wp_error( $out ) && $had_sale ) {
			$out['sale_price'] = ''; // Keep the explicit "remove sale" value.
		}
		return $out;
	}

	protected function plan( array $args ) {
		$product = wc_get_product( $args['id'] );
		if ( ! $product ) {
			return new \WP_Error( 'checkoutchief_not_found', 'No product with this ID.' );
		}
		if ( $product->is_type( 'variable' ) && ( isset( $args['regular_price'] ) || isset( $args['sale_price'] ) ) ) {
			return new \WP_Error( 'checkoutchief_variable', 'Variable products get their prices from variations. Update each variation ID instead (see get_product).' );
		}
		if ( $product->is_type( 'variation' ) && isset( $args['status'] ) && ! in_array( $args['status'], array( 'publish', 'private' ), true ) ) {
			return new \WP_Error( 'checkoutchief_variation_status', 'A variation can only be enabled (publish) or disabled (private).' );
		}

		$current = Product_Fields::read( $product );
		$changes = array();
		foreach ( Product_Fields::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $args ) ) {
				continue;
			}
			$to = 'regular_price' === $field || ( 'sale_price' === $field && '' !== $args[ $field ] ) ? wc_format_decimal( $args[ $field ] ) : $args[ $field ];
			if ( (string) $current[ $field ] !== (string) $to ) {
				$changes[ $field ] = array(
					'from' => $current[ $field ],
					'to'   => $to,
				);
			}
		}

		$regular = $changes['regular_price']['to'] ?? $current['regular_price'];
		$sale    = $changes['sale_price']['to'] ?? $current['sale_price'];
		if ( '' !== (string) $sale && '' !== (string) $regular && (float) $sale >= (float) $regular ) {
			return new \WP_Error( 'checkoutchief_sale_price', 'The sale price must be lower than the regular price.' );
		}

		$notes = array();
		if ( isset( $changes['stock_quantity'] ) && null === $current['stock_quantity'] ) {
			$notes[] = 'Stock management will be turned on for this product.';
		}
		if ( isset( $changes['status'] ) && 'publish' !== $changes['status']['to'] && 'publish' === $current['status'] ) {
			$notes[] = 'The product will no longer be visible in the shop.';
		}

		return array(
			'object_type' => 'product',
			'object_id'   => $product->get_id(),
			'label'       => sprintf( 'Product #%d "%s"', $product->get_id(), $product->get_name() ),
			'changes'     => $changes,
			'notes'       => $notes,
			'before'      => array_intersect_key( $current, $changes ),
		);
	}

	/**
	 * @return array
	 */
	protected function apply( array $plan, array $args, array $ctx ) {
		$product = wc_get_product( $plan['object_id'] );
		Product_Fields::apply( $product, array_map( static fn( $c ) => $c['to'], $plan['changes'] ) );
		$product->save();

		return array(
			'summary'   => sprintf( 'Updated %s: %s.', $plan['label'], implode( ', ', array_keys( $plan['changes'] ) ) ),
			'undo_data' => array(
				'kind'       => 'product_fields',
				'product_id' => $product->get_id(),
				'before'     => $plan['before'],
			),
			'result'    => Formatter::product( wc_get_product( $product->get_id() ) ),
		);
	}
}
