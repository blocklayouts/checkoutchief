<?php
/**
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Formatter;
use CheckoutChief\Privacy;

defined( 'ABSPATH' ) || exit;

final class Search_Customers extends Tool {

	public function name(): string {
		return 'search_customers';
	}

	public function title(): string {
		return 'Search customers';
	}

	public function description(): string {
		return 'Find registered customers by name or email, with their order count and total spent. Guest buyers are found with search_orders instead.';
	}

	protected function properties(): array {
		return array(
			'search' => array(
				'type'        => 'string',
				'description' => 'Name or email to look for. Leave empty to list the newest customers.',
			),
			'limit'  => self::limit_prop(),
			'page'   => self::page_prop(),
		);
	}

	/**
	 * @return array
	 */
	protected function execute( array $args, array $ctx ) {
		$query = array(
			'role'    => 'customer',
			'number'  => $args['limit'],
			'paged'   => $args['page'],
			'orderby' => 'registered',
			'order'   => 'DESC',
			'fields'  => 'ID',
		);
		if ( ! empty( $args['search'] ) ) {
			$query['search']         = '*' . $args['search'] . '*';
			$query['search_columns'] = array( 'user_login', 'user_email', 'user_nicename', 'display_name' );
		}

		$users = new \WP_User_Query( $query );

		$customers = array();
		foreach ( $users->get_results() as $user_id ) {
			$customer    = new \WC_Customer( (int) $user_id );
			$last_order  = $customer->get_last_order();
			$customers[] = array_filter(
				array(
					'id'          => $customer->get_id(),
					'name'        => trim( $customer->get_first_name() . ' ' . $customer->get_last_name() ) ?: $customer->get_display_name(),
					'email'       => Privacy::email( $customer->get_email() ),
					'city'        => $customer->get_billing_city(),
					'country'     => $customer->get_billing_country(),
					'orders'      => $customer->get_order_count(),
					'total_spent' => $customer->get_total_spent(),
					'registered'  => Formatter::date( $customer->get_date_created() ),
					'last_order'  => $last_order ? Formatter::date( $last_order->get_date_created() ) : null,
				),
				static fn( $v ) => null !== $v && '' !== $v
			);
		}

		return array(
			'total'     => (int) $users->get_total(),
			'page'      => $args['page'],
			'customers' => $customers,
		);
	}
}
