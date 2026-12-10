<?php
/**
 * Removes CheckoutChief data when the plugin is deleted.
 *
 * @package CheckoutChief
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'clients', 'tokens', 'log' ) as $checkoutchief_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . 'checkoutchief_' . $checkoutchief_table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

delete_option( 'checkoutchief_settings' );
delete_option( 'checkoutchief_db_version' );
wp_clear_scheduled_hook( 'checkoutchief_log_cleanup' );
