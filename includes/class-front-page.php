<?php
/**
 * Shared layout for the standalone pages people see outside wp-admin:
 * the OAuth consent page and the change approval page. Styled like the WooCommerce admin.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Admin\Admin;

defined( 'ABSPATH' ) || exit;

final class Front_Page {

	public static function open( string $title ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $title . ' · CheckoutChief' ); ?></title>
<style>
	body{margin:0;background:#f6f7f7;font:13px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif;color:#1e1e1e}
	.card{max-width:520px;margin:8vh auto;background:#fff;border-radius:4px;padding:32px;box-shadow:0 0 0 1px rgba(0,0,0,.1)}
	.brand{display:flex;align-items:center;gap:10px;font-weight:600;font-size:16px;margin-bottom:24px}.brand svg{width:36px;height:36px}
	h1{font-size:20px;font-weight:600;margin:0 0 8px;line-height:1.3}.lead{color:#50575e;margin:0 0 20px;font-size:14px}
	.perm{display:grid;grid-template-columns:16px 1fr;column-gap:10px;align-items:center;box-shadow:0 0 0 1px #e0e0e0;border-radius:2px;padding:12px 14px;margin-bottom:10px}
	.perm input{margin:0;width:16px;height:16px}.perm span{grid-column:2;color:#50575e;margin-top:2px}
	label.perm{cursor:pointer}label.perm.locked{cursor:default}.perm input[disabled]{-webkit-appearance:none;appearance:none;border-radius:3px;cursor:not-allowed;background:#a7a5fb url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M4 8.5l2.5 2.5L12 5.5' fill='none' stroke='%23fff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/14px no-repeat}.perm em{font-style:normal;color:#757575}.who,.meta{color:#50575e}
	.actions{display:flex;gap:8px;justify-content:flex-end;margin-top:24px}
	button,.button{font:600 13px/1 inherit;font-family:inherit;height:36px;padding:0 14px;border-radius:2px;cursor:pointer;border:0;background:transparent;color:#4e4bf8;box-shadow:inset 0 0 0 1px #4e4bf8;text-decoration:none;display:inline-flex;align-items:center}
	button.primary,.button.primary{background:#4e4bf8;color:#fff;box-shadow:none}button.primary:hover,.button.primary:hover{background:#3b37e0}
	button.danger{color:#d63638;box-shadow:inset 0 0 0 1px #d63638}
	input[type=checkbox]{accent-color:#4e4bf8}
	table{width:100%;border-collapse:collapse;margin:4px 0 16px;box-shadow:0 0 0 1px #e0e0e0;border-radius:2px}
	th,td{text-align:left;padding:10px 12px;border-bottom:1px solid #e0e0e0;vertical-align:top}th{font-weight:400;color:#757575;font-size:12px}
	tr:last-child td{border-bottom:0}td.to{font-weight:600}td.from{color:#757575;text-decoration:line-through}
	.target{font-weight:600;font-size:14px;margin:0 0 8px}
	.notes{margin:0 0 8px;padding:10px 12px 10px 28px;background:#fcf9e8;border-left:4px solid #dba617}.notes li{margin:2px 0}
	.status{padding:12px 14px;border-left:4px solid #4e4bf8;background:#eeeeff;margin:0 0 16px;font-size:14px}
	.status.ok{border-color:#00a32a;background:#edfaef}.status.bad{border-color:#d63638;background:#fcf0f1}.status.warn{border-color:#dba617;background:#fcf9e8}
	a{color:#4e4bf8}
</style>
</head>
<body><div class="card"><div class="brand"><?php echo Admin::logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static plugin file. ?>CheckoutChief</div>
		<?php
	}

	public static function close(): void {
		echo '</div></body></html>';
	}

	/**
	 * A complete page with a heading and one message, then stop.
	 */
	public static function message( string $title, string $text, int $status = 200 ): void {
		status_header( $status );
		self::open( $title );
		echo '<h1>' . esc_html( $title ) . '</h1><p class="lead">' . esc_html( $text ) . '</p>';
		self::close();
		exit;
	}
}
