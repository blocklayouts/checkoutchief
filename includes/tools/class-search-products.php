<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;

defined( 'ABSPATH' ) || exit;

final class Search_Products extends Tool {

	public function name(): string {
		return 'search_products';
	}

	public function title(): string {
		return 'Search products';
	}

	public function description(): string {
		return 'Find products by keyword, SKU, category, status or stock status. Returns price, stock and sales for each product.';
	}

	protected function properties(): array {
		return array(
			'search'       => array(
				'type'        => 'string',
				'description' => 'Words to look for in the product name or description.',
			),
			'sku'          => array(
				'type'        => 'string',
				'description' => 'Exact or partial SKU.',
			),
			'category'     => array(
				'type'        => 'string',
				'description' => 'Category slug.',
			),
			'status'       => array(
				'type'    => 'string',
				'enum'    => array( 'any', 'publish', 'draft', 'pending', 'private' ),
				'default' => 'any',
			),
			'stock_status' => array(
				'type' => 'string',
				'enum' => array( 'instock', 'outofstock', 'onbackorder' ),
			),
			'orderby'      => array(
				'type'        => 'string',
				'enum'        => array( 'date', 'name', 'price', 'popularity' ),
				'default'     => 'date',
				'description' => 'popularity = best sellers first.',
			),
			'limit'        => self::limit_prop(),
			'page'         => self::page_prop(),
		);
	}

	/**
	 * @return array
	 */
	protected function execute( array $args, array $ctx ) {
		$query = array(
			'status'   => 'any' === $args['status'] ? array( 'publish', 'draft', 'pending', 'private' ) : $args['status'],
			'limit'    => $args['limit'],
			'page'     => $args['page'],
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		);
		if ( ! empty( $args['search'] ) ) {
			$query['s'] = $args['search'];
		}
		if ( ! empty( $args['sku'] ) ) {
			$query['sku'] = $args['sku'];
		}
		if ( ! empty( $args['category'] ) ) {
			$query['category'] = array( $args['category'] );
		}
		if ( ! empty( $args['stock_status'] ) ) {
			$query['stock_status'] = $args['stock_status'];
		}
		switch ( $args['orderby'] ) {
			case 'name':
				$query['orderby'] = 'title';
				$query['order']   = 'ASC';
				break;
			case 'price':
				$query['orderby'] = 'price';
				$query['order']   = 'ASC';
				break;
			case 'popularity':
				$query['orderby'] = 'popularity';
				break;
		}

		$result = wc_get_products( $query );

		return array(
			'total'    => (int) $result->total,
			'page'     => $args['page'],
			'pages'    => (int) $result->max_num_pages,
			'products' => array_map( array( Formatter::class, 'product' ), $result->products ),
		);
	}
}
