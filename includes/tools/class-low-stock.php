<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads WooCommerce's product lookup table, which has no API for a stock threshold query. Results must be current.

final class Low_Stock extends Tool {

	public function name(): string {
		return 'low_stock_report';
	}

	public function title(): string {
		return 'Low stock report';
	}

	public function description(): string {
		return 'Products and variations that are out of stock or at or below the low-stock threshold, lowest stock first.';
	}

	protected function properties(): array {
		return array(
			'threshold' => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Stock level to report at or below. Defaults to the store low-stock setting.',
			),
			'limit'     => self::limit_prop( 30, 100 ),
		);
	}

	/**
	 * @return array
	 */
	protected function execute( array $args, array $ctx ) {
		global $wpdb;
		$threshold = $args['threshold'] ?? (int) get_option( 'woocommerce_notify_low_stock_amount', 2 );

		// The product lookup table is kept in sync by WooCommerce and is fast to query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.product_id, l.stock_quantity, l.stock_status, p.post_title, p.post_parent, p.post_type
				FROM {$wpdb->prefix}wc_product_meta_lookup l
				INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id
				WHERE p.post_status = 'publish' AND p.post_type IN ('product','product_variation')
				AND ( l.stock_status = 'outofstock' OR ( l.stock_quantity IS NOT NULL AND l.stock_quantity <= %d ) )
				ORDER BY l.stock_quantity IS NULL, l.stock_quantity ASC
				LIMIT %d",
				$threshold,
				$args['limit']
			),
			ARRAY_A
		);

		$items = array();
		foreach ( (array) $rows as $row ) {
			$product = wc_get_product( (int) $row['product_id'] );
			if ( ! $product || $product->is_type( 'variable' ) ) {
				continue; // Variable parents are reported through their variations.
			}
			$items[] = array(
				'id'             => (int) $row['product_id'],
				'name'           => $product->get_name(),
				'sku'            => $product->get_sku(),
				'stock_quantity' => null === $row['stock_quantity'] ? null : (int) $row['stock_quantity'],
				'stock_status'   => $row['stock_status'],
				'parent_id'      => (int) $row['post_parent'] ?: null,
			);
		}

		return array(
			'threshold' => $threshold,
			'count'     => count( $items ),
			'items'     => $items,
		);
	}
}
