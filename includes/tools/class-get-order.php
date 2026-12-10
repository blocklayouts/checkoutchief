<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;
use CheckoutChief\Privacy;

defined( 'ABSPATH' ) || exit;

final class Get_Order extends Tool {

	public function name(): string {
		return 'get_order';
	}

	public function title(): string {
		return 'Get order details';
	}

	public function description(): string {
		return 'Full details of one order: items, totals, refunds, shipping, coupons, addresses and the latest order notes.';
	}

	protected function properties(): array {
		return array(
			'id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Order ID.',
			),
		);
	}

	protected function required(): array {
		return array( 'id' );
	}

	protected function execute( array $args, array $ctx ) {
		$order = wc_get_order( $args['id'] );
		if ( ! $order || ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'checkoutchief_not_found', 'No order with this ID.' );
		}

		$data = Formatter::order( $order );

		$data['line_items'] = array();
		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$data['line_items'][] = array_filter(
				array(
					'name'         => $item->get_name(),
					'product_id'   => $item->get_product_id(),
					'variation_id' => $item->get_variation_id() ?: null,
					'quantity'     => $item->get_quantity(),
					'subtotal'     => $item->get_subtotal(),
					'total'        => $item->get_total(),
				),
				static fn( $v ) => null !== $v
			);
		}

		$data['totals'] = array(
			'subtotal' => $order->get_subtotal(),
			'discount' => $order->get_total_discount(),
			'shipping' => $order->get_shipping_total(),
			'tax'      => $order->get_total_tax(),
			'total'    => $order->get_total(),
			'refunded' => $order->get_total_refunded(),
		);
		$data['coupons']          = $order->get_coupon_codes();
		$data['shipping_methods'] = array_values( array_map( static fn( $s ) => $s->get_name(), $order->get_shipping_methods() ) );
		$data['date_paid']        = Formatter::date( $order->get_date_paid() );
		$data['date_completed']   = Formatter::date( $order->get_date_completed() );
		$data['customer_note']    = $order->get_customer_note();
		$data['billing_address']  = Privacy::address( $order->get_address( 'billing' ) );
		$data['shipping_address'] = Privacy::address( $order->get_address( 'shipping' ) );
		if ( $order->get_billing_phone() ) {
			$data['billing_address']['phone'] = Privacy::phone( $order->get_billing_phone() );
		}
		unset( $data['billing_address']['email'] );

		$data['notes'] = array_map(
			static fn( $note ) => array(
				'date'          => Formatter::date( $note->date_created ),
				'note'          => wp_strip_all_tags( $note->content ),
				'customer_note' => (bool) $note->customer_note,
				'added_by'      => $note->added_by,
			),
			wc_get_order_notes(
				array(
					'order_id' => $order->get_id(),
					'limit'    => 10,
				)
			)
		);

		return $data;
	}
}
