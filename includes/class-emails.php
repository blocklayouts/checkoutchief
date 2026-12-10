<?php
/**
 * Runs order changes without sending WooCommerce customer emails.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

final class Emails {

	const CUSTOMER_EMAIL_IDS = array(
		'customer_on_hold_order',
		'customer_processing_order',
		'customer_completed_order',
		'customer_refunded_order',
		'customer_partially_refunded_order',
		'customer_failed_order',
		'customer_cancelled_order',
		'customer_note',
	);

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function without_customer_emails( callable $callback ) {
		foreach ( self::CUSTOMER_EMAIL_IDS as $id ) {
			add_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 999 );
		}
		try {
			return $callback();
		} finally {
			foreach ( self::CUSTOMER_EMAIL_IDS as $id ) {
				remove_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 999 );
			}
		}
	}

	/**
	 * Customer emails WooCommerce would normally send for a move to this status.
	 */
	public static function emails_for_status( string $status ): array {
		$map = array(
			'on-hold'    => 'On-hold order',
			'processing' => 'Processing order',
			'completed'  => 'Completed order',
			'failed'     => 'Failed order',
			'cancelled'  => 'Cancelled order',
		);
		return isset( $map[ $status ] ) ? array( $map[ $status ] ) : array();
	}
}
