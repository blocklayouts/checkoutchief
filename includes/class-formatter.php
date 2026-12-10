<?php
/**
 * Compact, token-friendly representations of WooCommerce objects.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Formatter {

	public static function date( $date ): ?string {
		return $date instanceof \WC_DateTime ? $date->date( 'Y-m-d H:i' ) : null;
	}

	public static function product( \WC_Product $p ): array {
		return array_filter(
			array(
				'id'             => $p->get_id(),
				'name'           => $p->get_name(),
				'type'           => $p->get_type(),
				'status'         => $p->get_status(),
				'sku'            => $p->get_sku(),
				'price'          => $p->get_price(),
				'regular_price'  => $p->get_regular_price(),
				'sale_price'     => $p->get_sale_price(),
				'on_sale'        => $p->is_on_sale(),
				'stock_status'   => $p->get_stock_status(),
				'stock_quantity' => $p->get_manage_stock() ? $p->get_stock_quantity() : null,
				'total_sales'    => (int) $p->get_total_sales(),
				'categories'     => wp_list_pluck( wc_get_product_terms( $p->get_id(), 'product_cat' ), 'name' ),
				'url'            => $p->get_permalink(),
			),
			static fn( $v ) => null !== $v && '' !== $v && array() !== $v
		);
	}

	public static function order( \WC_Order $o ): array {
		return array(
			'id'             => $o->get_id(),
			'number'         => $o->get_order_number(),
			'status'         => $o->get_status(),
			'date_created'   => self::date( $o->get_date_created() ),
			'total'          => $o->get_total(),
			'currency'       => $o->get_currency(),
			'items'          => $o->get_item_count(),
			'payment_method' => $o->get_payment_method_title(),
			'customer'       => array_filter(
				array(
					'id'    => $o->get_customer_id() ?: null,
					'name'  => trim( $o->get_formatted_billing_full_name() ),
					'email' => Privacy::email( $o->get_billing_email() ),
				)
			),
			'edit_url'       => $o->get_edit_order_url(),
		);
	}
}
