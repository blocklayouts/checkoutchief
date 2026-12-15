<?php
/**
 * Removes CheckoutChief data when the plugin is deleted.
 *
 * @package CheckoutChief
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removing the plugin's own tables and options on uninstall.

foreach ( array( 'clients', 'tokens', 'log', 'approvals' ) as $checkoutchief_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . 'checkoutchief_' . $checkoutchief_table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

delete_option( 'checkoutchief_settings' );
delete_option( 'checkoutchief_disabled_tools' );
delete_option( 'checkoutchief_db_version' );
delete_option( 'checkoutchief_clients_seen' );
delete_option( 'checkoutchief_debug_log' );
delete_transient( 'checkoutchief_diagnostics' );
// Per-connection card support flags and rate limit counters.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_checkoutchief\\_%' OR option_name LIKE '\\_transient\\_timeout\\_checkoutchief\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_clear_scheduled_hook( 'checkoutchief_log_cleanup' );
