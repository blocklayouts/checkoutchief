<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Emails;
use CheckoutChief\Formatter;

defined( 'ABSPATH' ) || exit;

final class Update_Order_Status extends Write_Tool {

	public function name(): string {
		return 'update_order_status';
	}

	public function title(): string {
		return 'Change order status';
	}

	public function description(): string {
		return 'Move an order to another status, for example processing to completed. Customer emails are NOT sent unless notify_customer is true. Refunds are not done here. Needs approval from the store owner: the first call returns an approval request (an approval card in the chat, or a link for the user), nothing changes until they approve. Can be undone.';
	}

	public function is_destructive(): bool {
		return true;
	}

	public function capability(): string {
		return 'edit_shop_orders';
	}

	protected function properties(): array {
		$statuses = array_values( array_diff( Search_Orders::statuses(), array( 'refunded', 'checkout-draft' ) ) );
		return array(
			'id'              => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Order ID.',
			),
			'status'          => array(
				'type' => 'string',
				'enum' => $statuses,
			),
			'notify_customer' => array(
				'type'        => 'boolean',
				'default'     => false,
				'description' => 'Send the usual WooCommerce email to the customer. Only when the user asks for it.',
			),
			'note'            => array(
				'type'        => 'string',
				'description' => 'Optional private note to add to the order.',
			),
		);
	}

	protected function required(): array {
		return array( 'id', 'status' );
	}

	protected function plan( array $args ) {
		$order = wc_get_order( $args['id'] );
		if ( ! $order || ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'checkoutchief_not_found', 'No order with this ID.' );
		}

		$changes = array();
		if ( $order->get_status() !== $args['status'] ) {
			$changes['status'] = array(
				'from' => $order->get_status(),
				'to'   => $args['status'],
			);
		}

		$emails = Emails::emails_for_status( $args['status'] );
		$notes  = array(
			$args['notify_customer'] && $emails
				? 'The customer will receive the "' . implode( '", "', $emails ) . '" email.'
				: 'No email will be sent to the customer.',
		);
		if ( 'cancelled' === $args['status'] ) {
			$notes[] = 'Cancelling may return stock for the items in this order.';
		}

		return array(
			'object_type' => 'order',
			'object_id'   => $order->get_id(),
			'label'       => sprintf( 'Order #%s', $order->get_order_number() ),
			'changes'     => $changes,
			'notes'       => $notes,
		);
	}

	/**
	 * @return array
	 */
	protected function apply( array $plan, array $args, array $ctx ) {
		$order    = wc_get_order( $plan['object_id'] );
		$previous = $order->get_status();
		$note     = trim( ( $args['note'] ?? '' ) . ' (via CheckoutChief AI)' );

		$update = static function () use ( $order, $args, $note ) {
			$order->update_status( $args['status'], $note );
		};
		if ( $args['notify_customer'] ) {
			$update();
		} else {
			Emails::without_customer_emails( $update );
		}

		return array(
			'summary'   => sprintf( '%s changed from %s to %s%s.', $plan['label'], $previous, $args['status'], $args['notify_customer'] ? ', customer notified' : '' ),
			'undo_data' => array(
				'kind'            => 'order_status',
				'order_id'        => $order->get_id(),
				'previous_status' => $previous,
			),
			'result'    => Formatter::order( wc_get_order( $order->get_id() ) ),
		);
	}
}
