<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

defined( 'ABSPATH' ) || exit;

final class Add_Order_Note extends Write_Tool {

	public function name(): string {
		return 'add_order_note';
	}

	public function title(): string {
		return 'Add order note';
	}

	public function description(): string {
		return 'Add a note to an order. Private by default; with for_customer=true the customer gets it by email. Needs approval from the store owner: the first call returns an approval request (an approval card in the chat, or a link for the user), nothing changes until they approve.';
	}

	public function capability(): string {
		return 'edit_shop_orders';
	}

	protected function properties(): array {
		return array(
			'id'           => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Order ID.',
			),
			'note'         => array(
				'type'        => 'string',
				'description' => 'Note text.',
			),
			'for_customer' => array(
				'type'        => 'boolean',
				'default'     => false,
				'description' => 'Email the note to the customer.',
			),
		);
	}

	protected function required(): array {
		return array( 'id', 'note' );
	}

	protected function plan( array $args ) {
		$order = wc_get_order( $args['id'] );
		if ( ! $order || ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'checkoutchief_not_found', 'No order with this ID.' );
		}
		return array(
			'object_type' => 'order',
			'object_id'   => $order->get_id(),
			'label'       => sprintf( 'Order #%s', $order->get_order_number() ),
			'changes'     => array(
				'note' => array(
					'from' => null,
					'to'   => $args['note'],
				),
			),
			'notes'       => array( $args['for_customer'] ? 'The customer will receive this note by email.' : 'Private note: the customer will not see it.' ),
		);
	}

	/**
	 * @return array
	 */
	protected function apply( array $plan, array $args, array $ctx ) {
		$order   = wc_get_order( $plan['object_id'] );
		$note_id = $order->add_order_note( $args['note'], $args['for_customer'] ? 1 : 0, true );
		return array(
			'summary' => sprintf( 'Added a %s note to %s.', $args['for_customer'] ? 'customer' : 'private', $plan['label'] ),
			'result'  => array( 'note_id' => $note_id ),
		);
	}
}
