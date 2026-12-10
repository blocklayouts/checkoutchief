<?php
/**
 * Activity log of every AI tool call, with undo for supported changes.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CheckoutChief's own tables (tokens, approvals, activity log). Results must be fresh; caching auth data would be unsafe.

final class Audit_Log {

	const CLEANUP_HOOK = 'checkoutchief_log_cleanup';

	const STATUS_OK      = 'ok';
	const STATUS_PREVIEW = 'preview';
	const STATUS_ERROR   = 'error';
	const STATUS_DENIED  = 'denied';
	const STATUS_UNDONE  = 'undone';
	const STATUS_AWAITING = 'awaiting'; // A change waiting for the store owner's approval.
	const STATUS_APPROVED = 'approved'; // The store owner approved it; the applied change has its own entry.
	const STATUS_EXPIRED  = 'expired';  // Nobody decided in time.

	public static function register_cleanup(): void {
		add_action( self::CLEANUP_HOOK, array( self::class, 'cleanup' ) );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * @param array $entry {tool, status, summary, args?, object_type?, object_id?, undo_data?, user_id?, client_id?}
	 */
	public static function record( array $entry ): int {
		global $wpdb;
		$wpdb->insert(
			Install::table( 'log' ),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => (int) ( $entry['user_id'] ?? get_current_user_id() ),
				'client_id'   => (string) ( $entry['client_id'] ?? '' ),
				'tool'        => (string) $entry['tool'],
				'status'      => (string) $entry['status'],
				'summary'     => (string) ( $entry['summary'] ?? '' ),
				'args'        => isset( $entry['args'] ) ? wp_json_encode( $entry['args'] ) : null,
				'object_type' => (string) ( $entry['object_type'] ?? '' ),
				'object_id'   => (int) ( $entry['object_id'] ?? 0 ),
				'undo_data'   => isset( $entry['undo_data'] ) ? wp_json_encode( $entry['undo_data'] ) : null,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	public static function query( int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$table  = Install::table( 'log' );
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per_page, $offset ), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) );
		return array(
			'rows'  => $rows ?: array(),
			'total' => $total,
		);
	}

	/**
	 * Activity counts for the last N days: all tool calls, and changes actually applied.
	 */
	public static function counts( int $days, array $write_tools ): array {
		global $wpdb;
		$table = Install::table( 'log' );
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$actions = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at >= %s AND client_id <> ''", $table, $since ) );
		$changes = 0;
		if ( $write_tools ) {
			$in      = implode( ',', array_fill( 0, count( $write_tools ), '%s' ) );
			$changes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at >= %s AND status IN ('ok','undone') AND tool IN ({$in})", $table, array_merge( array( $table, $since ), $write_tools ) ) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'actions' => $actions,
			'changes' => $changes,
		);
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$table = Install::table( 'log' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $table, $id ), ARRAY_A );
		return $row ?: null;
	}

	public static function can_undo( array $row ): bool {
		return self::STATUS_OK === $row['status'] && ! empty( $row['undo_data'] );
	}

	/**
	 * Reverts a logged change. Returns a human-readable result or WP_Error.
	 *
	 * @return string|\WP_Error
	 */
	public static function undo( int $id ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row || ! self::can_undo( $row ) ) {
			return new \WP_Error( 'checkoutchief_cannot_undo', __( 'This change cannot be undone.', 'checkoutchief' ) );
		}
		$data = json_decode( (string) $row['undo_data'], true );

		switch ( $data['kind'] ?? '' ) {
			case 'product_fields':
				$product = wc_get_product( (int) $data['product_id'] );
				if ( ! $product ) {
					return new \WP_Error( 'checkoutchief_missing', __( 'The product no longer exists.', 'checkoutchief' ) );
				}
				Product_Fields::apply( $product, (array) $data['before'] );
				$product->save();
				/* translators: %s: product name */
				$message = sprintf( __( 'Restored previous values of "%s".', 'checkoutchief' ), $product->get_name() );
				break;

			case 'order_status':
				$order = wc_get_order( (int) $data['order_id'] );
				if ( ! $order ) {
					return new \WP_Error( 'checkoutchief_missing', __( 'The order no longer exists.', 'checkoutchief' ) );
				}
				Emails::without_customer_emails(
					static function () use ( $order, $data ) {
						$order->update_status( (string) $data['previous_status'], __( 'Status change reverted from the CheckoutChief activity log.', 'checkoutchief' ) );
					}
				);
				/* translators: 1: order number, 2: status */
				$message = sprintf( __( 'Order #%1$s set back to %2$s.', 'checkoutchief' ), $order->get_order_number(), wc_get_order_status_name( (string) $data['previous_status'] ) );
				break;

			default:
				return new \WP_Error( 'checkoutchief_cannot_undo', __( 'This change cannot be undone.', 'checkoutchief' ) );
		}

		$wpdb->update( Install::table( 'log' ), array( 'status' => self::STATUS_UNDONE ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		self::record(
			array(
				'tool'        => 'undo',
				'status'      => self::STATUS_OK,
				'summary'     => $message,
				'object_type' => $row['object_type'],
				'object_id'   => (int) $row['object_id'],
			)
		);
		return $message;
	}

	public static function set_status( int $id, string $status, string $summary ): void {
		global $wpdb;
		if ( $id > 0 ) {
			$wpdb->update( Install::table( 'log' ), array( 'status' => $status, 'summary' => $summary ), array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
		}
	}

	public static function cleanup(): void {
		global $wpdb;
		$days  = (int) Settings::get( 'log_retention_days' );
		$table = Install::table( 'log' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created_at < %s", $table, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );

		$tokens = Install::table( 'tokens' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE expires_at < %s", $tokens, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );

		Approvals::cleanup( $days );

		// App registrations with no live tokens, older than 30 days.
		$clients = Install::table( 'clients' );
		$wpdb->query( $wpdb->prepare( "DELETE c FROM %i c LEFT JOIN %i t ON t.client_id = c.client_id WHERE t.id IS NULL AND c.created_at < %s", $clients, $tokens, gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}
}
