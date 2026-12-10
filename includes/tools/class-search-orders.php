<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;

defined( 'ABSPATH' ) || exit;

final class Search_Orders extends Tool {

	public function name(): string {
		return 'search_orders';
	}

	public function title(): string {
		return 'Search orders';
	}

	public function description(): string {
		return 'List orders, newest first, filtered by status, customer (email or customer ID) and date range.';
	}

	public static function statuses(): array {
		return array_map( static fn( $s ) => substr( $s, 3 ), array_keys( wc_get_order_statuses() ) );
	}

	protected function properties(): array {
		return array(
			'status'      => array(
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => self::statuses(),
				),
				'description' => 'Order statuses to include. Leave empty for all.',
			),
			'customer'    => array(
				'type'        => 'string',
				'description' => 'Customer billing email or customer ID.',
			),
			'date_after'  => self::date_prop( 'Only orders created on or after this date.' ),
			'date_before' => self::date_prop( 'Only orders created on or before this date.' ),
			'limit'       => self::limit_prop(),
			'page'        => self::page_prop(),
		);
	}

	/**
	 * @return array
	 */
	protected function execute( array $args, array $ctx ) {
		$query = array(
			'type'     => 'shop_order',
			'limit'    => $args['limit'],
			'page'     => $args['page'],
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $args['status'] ) ) {
			$query['status'] = array_map( static fn( $s ) => 'wc-' . $s, $args['status'] );
		}
		if ( ! empty( $args['customer'] ) ) {
			if ( ctype_digit( $args['customer'] ) ) {
				$query['customer_id'] = (int) $args['customer'];
			} else {
				$query['billing_email'] = sanitize_email( $args['customer'] );
			}
		}

		$after  = $args['date_after'] ?? '';
		$before = $args['date_before'] ?? '';
		if ( $after || $before ) {
			$tz   = wp_timezone();
			$from = $after ? ( new \DateTimeImmutable( $after . ' 00:00:00', $tz ) )->getTimestamp() : 0;
			$to   = $before ? ( new \DateTimeImmutable( $before . ' 23:59:59', $tz ) )->getTimestamp() : time();
			$query['date_created'] = $from . '...' . $to;
		}

		$result = wc_get_orders( $query );

		return array(
			'total'  => (int) $result->total,
			'page'   => $args['page'],
			'pages'  => (int) $result->max_num_pages,
			'orders' => array_map( array( Formatter::class, 'order' ), $result->orders ),
		);
	}
}
