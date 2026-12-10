<?php
/**
 * Activation, database tables and upgrades.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CheckoutChief's own tables (tokens, approvals, activity log). Results must be fresh; caching auth data would be unsafe.

final class Install {

	const DB_VERSION        = '3';
	const DB_VERSION_OPTION = 'checkoutchief_db_version';

	public static function activate(): void {
		self::create_tables();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Audit_Log::CLEANUP_HOOK );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'checkoutchief_' . $name;
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$clients = self::table( 'clients' );
		$tokens  = self::table( 'tokens' );
		$log     = self::table( 'log' );

		dbDelta(
			"CREATE TABLE {$clients} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				client_id varchar(64) NOT NULL,
				client_name varchar(200) NOT NULL DEFAULT '',
				redirect_uris text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY client_id (client_id)
			) {$charset};"
		);

		// One table for authorization codes, access tokens and refresh tokens. Only hashes are stored.
		dbDelta(
			"CREATE TABLE {$tokens} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token_hash char(64) NOT NULL,
				type varchar(16) NOT NULL,
				client_id varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				scope varchar(191) NOT NULL DEFAULT '',
				code_challenge varchar(128) DEFAULT NULL,
				redirect_uri text DEFAULT NULL,
				resource text DEFAULT NULL,
				expires_at datetime NOT NULL,
				revoked tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				last_used_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token_hash (token_hash),
				KEY client_user (client_id, user_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client_id varchar(64) NOT NULL DEFAULT '',
				tool varchar(100) NOT NULL,
				status varchar(20) NOT NULL,
				summary text NOT NULL,
				args longtext DEFAULT NULL,
				object_type varchar(20) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				undo_data longtext DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at)
			) {$charset};"
		);

		// Changes waiting for, or decided by, a human on the approval page.
		$approvals = self::table( 'approvals' );
		dbDelta(
			"CREATE TABLE {$approvals} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				approval_id char(36) NOT NULL,
				tool varchar(100) NOT NULL,
				args longtext NOT NULL,
				args_hash char(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL,
				client_id varchar(64) NOT NULL DEFAULT '',
				preview longtext NOT NULL,
				status varchar(16) NOT NULL,
				result longtext DEFAULT NULL,
				log_id bigint(20) unsigned NOT NULL DEFAULT 0,
				card_secret_hash char(64) DEFAULT NULL,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				decided_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY approval_id (approval_id),
				KEY lookup (user_id, client_id, tool, args_hash),
				KEY status (status, expires_at)
			) {$charset};"
		);
	}
}
