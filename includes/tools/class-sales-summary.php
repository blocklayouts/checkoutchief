<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

defined( 'ABSPATH' ) || exit;

final class Sales_Summary extends Tool {

	const MAX_ORDERS = 5000;

	public function name(): string {
		return 'sales_summary';
	}

	public function title(): string {
		return 'Sales summary';
	}

	public function description(): string {
		return 'Sales for a period: revenue, refunds, net revenue, order count, average order value, items sold and top products, compared with the previous period of the same length. Counts paid orders (processing and completed).';
	}

	protected function properties(): array {
		return array(
			'period'    => array(
				'type'        => 'string',
				'enum'        => array( 'today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'custom' ),
				'default'     => 'last_7_days',
				'description' => 'Use custom with date_from and date_to.',
			),
			'date_from' => self::date_prop( 'Start of a custom period.' ),
			'date_to'   => self::date_prop( 'End of a custom period (inclusive).' ),
			'top'       => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 20,
				'default' => 5,
				'description' => 'How many top products to return.',
			),
		);
	}

	protected function execute( array $args, array $ctx ) {
		$range = $this->range( $args );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		list( $from, $to ) = $range;

		$length    = $to->getTimestamp() - $from->getTimestamp() + 1;
		$prev_to   = $from->modify( '-1 second' );
		$prev_from = $prev_to->setTimestamp( $prev_to->getTimestamp() - $length + 1 );

		$current  = $this->aggregate( $from, $to, (int) $args['top'] );
		$previous = $this->aggregate( $prev_from, $prev_to, 0 );

		$change = static function ( float $now, float $before ): ?float {
			return $before > 0 ? round( ( $now - $before ) / $before * 100, 1 ) : null;
		};

		return array(
			'currency'        => get_woocommerce_currency(),
			'period'          => array(
				'from' => $from->format( 'Y-m-d H:i' ),
				'to'   => $to->format( 'Y-m-d H:i' ),
			),
			'current'         => $current,
			'previous_period' => array(
				'from'        => $prev_from->format( 'Y-m-d H:i' ),
				'to'          => $prev_to->format( 'Y-m-d H:i' ),
				'net_revenue' => $previous['net_revenue'],
				'orders'      => $previous['orders'],
			),
			'change_percent'  => array(
				'net_revenue' => $change( $current['net_revenue'], $previous['net_revenue'] ),
				'orders'      => $change( $current['orders'], $previous['orders'] ),
			),
		);
	}

	/**
	 * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|\WP_Error
	 */
	private function range( array $args ) {
		$tz    = wp_timezone();
		$today = new \DateTimeImmutable( 'today', $tz );
		$end   = static fn( \DateTimeImmutable $d ) => $d->setTime( 23, 59, 59 );

		switch ( $args['period'] ) {
			case 'today':
				return array( $today, $end( $today ) );
			case 'yesterday':
				$y = $today->modify( '-1 day' );
				return array( $y, $end( $y ) );
			case 'last_7_days':
				return array( $today->modify( '-6 days' ), $end( $today ) );
			case 'last_30_days':
				return array( $today->modify( '-29 days' ), $end( $today ) );
			case 'this_month':
				return array( $today->modify( 'first day of this month' ), $end( $today ) );
			case 'last_month':
				return array( $today->modify( 'first day of last month' ), $end( $today->modify( 'last day of last month' ) ) );
			case 'this_year':
				return array( $today->setDate( (int) $today->format( 'Y' ), 1, 1 ), $end( $today ) );
			case 'custom':
				if ( empty( $args['date_from'] ) || empty( $args['date_to'] ) ) {
					return $this->invalid( 'A custom period needs date_from and date_to.' );
				}
				$from = new \DateTimeImmutable( $args['date_from'], $tz );
				$to   = $end( new \DateTimeImmutable( $args['date_to'], $tz ) );
				if ( $to < $from ) {
					return $this->invalid( 'date_to must be on or after date_from.' );
				}
				return array( $from, $to );
		}
		return $this->invalid( 'Unknown period.' );
	}

	private function aggregate( \DateTimeImmutable $from, \DateTimeImmutable $to, int $top ): array {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_map( static fn( $s ) => 'wc-' . $s, wc_get_is_paid_statuses() ),
				'date_created' => $from->getTimestamp() . '...' . $to->getTimestamp(),
				'limit'        => self::MAX_ORDERS,
			)
		);

		$revenue  = 0.0;
		$refunds  = 0.0;
		$items    = 0;
		$products = array();

		foreach ( $orders as $order ) {
			$revenue += (float) $order->get_total();
			$refunds += (float) $order->get_total_refunded();
			foreach ( $order->get_items() as $item ) {
				/** @var \WC_Order_Item_Product $item */
				$qty    = (int) $item->get_quantity();
				$items += $qty;
				if ( $top > 0 ) {
					$pid = $item->get_product_id();
					if ( ! isset( $products[ $pid ] ) ) {
						$products[ $pid ] = array(
							'product_id' => $pid,
							'name'       => $item->get_name(),
							'quantity'   => 0,
							'revenue'    => 0.0,
						);
					}
					$products[ $pid ]['quantity'] += $qty;
					$products[ $pid ]['revenue']  += (float) $item->get_total();
				}
			}
		}

		$count = count( $orders );
		$net   = round( $revenue - $refunds, 2 );

		$result = array(
			'orders'              => $count,
			'gross_revenue'       => round( $revenue, 2 ),
			'refunds'             => round( $refunds, 2 ),
			'net_revenue'         => $net,
			'average_order_value' => $count ? round( $revenue / $count, 2 ) : 0,
			'items_sold'          => $items,
		);

		if ( $top > 0 ) {
			usort( $products, static fn( $a, $b ) => $b['revenue'] <=> $a['revenue'] );
			$result['top_products'] = array_map(
				static function ( $p ) {
					$p['revenue'] = round( $p['revenue'], 2 );
					return $p;
				},
				array_slice( $products, 0, $top )
			);
		}
		if ( self::MAX_ORDERS === $count ) {
			$result['note'] = 'Only the first ' . self::MAX_ORDERS . ' orders were counted. Use a shorter period for exact totals.';
		}
		return $result;
	}
}
