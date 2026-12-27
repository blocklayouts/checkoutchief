<?php
/**
 * CheckoutChief admin: its own top-level menu with four pages
 * (Overview, Connected apps, Activity, Settings), styled with the CheckoutChief design system.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Admin;

use CheckoutChief\Approvals;
use CheckoutChief\Audit_Log;
use CheckoutChief\Diagnostics;
use CheckoutChief\Oauth\Oauth_Server;
use CheckoutChief\Plugin;
use CheckoutChief\Settings;
use CheckoutChief\Tools\Tool;
use CheckoutChief\Tools\Tool_Registry;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const SLUG = 'checkoutchief';
	const CAP  = 'manage_woocommerce';

	/** Where people can read about CheckoutChief Pro. A plain link: nothing is sent or loaded from it. */
	const PRO_URL = 'https://checkoutchief.com/pricing/';

	/** Pages with the sidebar. Activity and Tools use the full width. */
	const SIDEBAR_PAGES = array( 'overview', 'apps', 'settings' );

	/** Key of the page being shown, set by open(). */
	private string $current_page = '';

	/** Page key => [slug, menu title]. */
	const PAGES = array(
		'overview' => array( 'checkoutchief', 'Overview' ),
		'apps'     => array( 'checkoutchief-apps', 'Connected apps' ),
		'activity' => array( 'checkoutchief-activity', 'Activity' ),
		'tools'    => array( 'checkoutchief-tools', 'Tools' ),
		'settings' => array( 'checkoutchief-settings', 'Settings' ),
	);

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'admin_post_checkoutchief_revoke', array( $this, 'handle_revoke' ) );
		add_action( 'admin_post_checkoutchief_undo', array( $this, 'handle_undo' ) );
		add_action( 'admin_post_checkoutchief_diagnose', array( $this, 'handle_diagnose' ) );
		add_action( 'admin_post_checkoutchief_save_tools', array( $this, 'handle_save_tools' ) );
		add_action( 'admin_post_checkoutchief_clear_debug', array( $this, 'handle_clear_debug' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CHECKOUTCHIEF_FILE ), array( $this, 'action_links' ) );
	}

	/* ------------------------------------------------------------------
	 * Menu, assets, URLs
	 * ------------------------------------------------------------------ */

	public function menu(): void {
		add_menu_page(
			'CheckoutChief',
			'CheckoutChief',
			self::CAP,
			self::SLUG,
			array( $this, 'render_overview' ),
			self::menu_icon(),
			56 // Right below WooCommerce and Products.
		);
		$titles = array(
			'overview' => __( 'Overview', 'checkoutchief' ),
			'apps'     => __( 'Connected apps', 'checkoutchief' ),
			'activity' => __( 'Activity', 'checkoutchief' ),
			'tools'    => __( 'Tools', 'checkoutchief' ),
			'settings' => __( 'Settings', 'checkoutchief' ),
		);
		foreach ( self::PAGES as $key => $page ) {
			add_submenu_page( self::SLUG, $titles[ $key ] . ' ‹ CheckoutChief', $titles[ $key ], self::CAP, $page[0], array( $this, 'render_' . $key ) );
		}
	}

	public static function is_our_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $page, array_column( self::PAGES, 0 ), true );
	}

	public function enqueue(): void {
		if ( ! self::is_our_screen() ) {
			return;
		}
		wp_enqueue_style( 'checkoutchief-admin', CHECKOUTCHIEF_URL . 'assets/css/checkoutchief-admin.css', array(), CHECKOUTCHIEF_VERSION );
		wp_register_script( 'checkoutchief-admin', false, array(), CHECKOUTCHIEF_VERSION, true ); // Inline script only.
		wp_enqueue_script( 'checkoutchief-admin' );
		wp_add_inline_script(
			'checkoutchief-admin',
			'(function(){function closeAll(){document.querySelectorAll(\'.cc-setup\').forEach(function(p){p.hidden=true;});document.querySelectorAll(\'[data-cc-setup]\').forEach(function(x){x.setAttribute(\'aria-expanded\',\'false\');var c=x.closest(\'.cc-appcard\');if(c)c.classList.remove(\'is-active\');});}function closePanel(panel){var btn=document.querySelector(\'[aria-controls="\'+panel.id+\'"]\');closeAll();if(btn)btn.focus();}document.addEventListener(\'click\',function(e){var b=e.target.closest(\'[data-cc-copy],[data-cc-copy-value]\');if(b){var v=b.getAttribute(\'data-cc-copy-value\');if(v===null){var i=document.getElementById(b.getAttribute(\'data-cc-copy\'));if(!i)return;v=i.value;}navigator.clipboard.writeText(v).then(function(){if(b.hasAttribute(\'data-cc-copy-value\'))return;var t=b.innerHTML;b.textContent=' . wp_json_encode( __( 'Copied', 'checkoutchief' ) ) . ';setTimeout(function(){b.innerHTML=t;},1600);});return;}var s=e.target.closest(\'[data-cc-setup]\');if(s){var p=document.getElementById(s.getAttribute(\'aria-controls\'));var open=s.getAttribute(\'aria-expanded\')===\'true\';closeAll();if(!open&&p){p.hidden=false;s.setAttribute(\'aria-expanded\',\'true\');s.closest(\'.cc-appcard\').classList.add(\'is-active\');var h=p.querySelector(\'h3\');if(h)h.focus({preventScroll:true});p.scrollIntoView({behavior:\'smooth\',block:\'nearest\'});}return;}var c=e.target.closest(\'[data-cc-setup-close]\');if(c)closePanel(c.closest(\'.cc-setup\'));});document.addEventListener(\'keydown\',function(e){if(\'Escape\'!==e.key)return;var p=e.target.closest&&e.target.closest(\'.cc-setup\');if(p)closePanel(p);});})();'
		);
	}

	public function body_class( string $classes ): string {
		return self::is_our_screen() ? $classes . ' cc-wp-page' : $classes;
	}

	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'checkoutchief' ) . '</a>' );
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect AI', 'checkoutchief' ) . '</a>' );
		return $links;
	}

	public static function url( string $page = 'overview', array $args = array() ): string {
		$slug = self::PAGES[ $page ][0] ?? self::SLUG;
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Menu icon as a data URI. WordPress recolors it to match the admin color scheme.
	 */
	private static function menu_icon(): string {
		$svg = (string) file_get_contents( CHECKOUTCHIEF_DIR . 'assets/images/checkoutchief-menu-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$svg = str_replace( '#4E4BF8', 'black', trim( $svg ) );
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public function register_settings(): void {
		register_setting(
			'checkoutchief',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Actions
	 * ------------------------------------------------------------------ */

	public function handle_revoke(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'checkoutchief' ), 403 );
		}
		$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$user_id   = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		check_admin_referer( 'checkoutchief_revoke_' . $client_id . '_' . $user_id );

		Oauth_Server::revoke_connection( $client_id, $user_id );
		wp_safe_redirect( self::url( 'apps', array( 'cc_msg' => 'revoked' ) ) );
		exit;
	}

	public function handle_undo(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'checkoutchief' ), 403 );
		}
		$id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		check_admin_referer( 'checkoutchief_undo_' . $id );

		$result = Audit_Log::undo( $id );
		wp_safe_redirect( self::url( 'activity', array( 'cc_msg' => is_wp_error( $result ) ? 'undo_failed' : 'undone' ) ) );
		exit;
	}

	public function handle_clear_debug(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'checkoutchief' ), 403 );
		}
		check_admin_referer( 'checkoutchief_clear_debug' );
		\CheckoutChief\Debug_Log::clear();
		wp_safe_redirect( self::url( 'apps' ) . '#cc-debug' );
		exit;
	}

	public function handle_save_tools(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'checkoutchief' ), 403 );
		}
		check_admin_referer( 'checkoutchief_save_tools' );

		$known   = array_keys( Plugin::instance()->tools()->all() );
		$listed  = isset( $_POST['tools_listed'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['tools_listed'] ) ) : array();
		$enabled = isset( $_POST['enabled_tools'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['enabled_tools'] ) ) : array();
		$listed  = array_intersect( $listed, $known );

		// Tools that were not on the page (for example locked Pro tools) keep their state.
		$disabled = array_diff( Tool_Registry::disabled_names(), $listed );
		$disabled = array_merge( $disabled, array_diff( $listed, $enabled ) );
		update_option( Tool_Registry::DISABLED_OPTION, array_values( array_unique( $disabled ) ), false );

		wp_safe_redirect( self::url( 'tools', array( 'cc_msg' => 'tools_saved' ) ) );
		exit;
	}

	public function handle_diagnose(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'checkoutchief' ), 403 );
		}
		check_admin_referer( 'checkoutchief_diagnose' );
		Diagnostics::run();
		wp_safe_redirect( self::url( 'overview' ) . '#cc-check' );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Layout
	 * ------------------------------------------------------------------ */

	private function open( string $current, string $title, string $subtitle ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'checkoutchief' ), 403 );
		}
		$this->current_page = $current;

		$connections = count( Oauth_Server::connections() );
		$read_only   = (bool) Settings::get( 'read_only_mode' );
		$labels      = array(
			'overview' => __( 'Overview', 'checkoutchief' ),
			'apps'     => __( 'Connected apps', 'checkoutchief' ),
			'activity' => __( 'Activity', 'checkoutchief' ),
			'tools'    => __( 'Tools', 'checkoutchief' ),
			'settings' => __( 'Settings', 'checkoutchief' ),
		);
		?>
		<div class="wrap cc-app">
			<header class="cc-header">
				<div class="cc-brand">
					<span class="cc-brand__logo"><?php echo self::logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own static SVG file. ?></span>
					<span class="cc-brand__name">CheckoutChief</span>
					<span class="cc-badge cc-badge--outline"><?php echo esc_html( 'v' . CHECKOUTCHIEF_VERSION ); ?></span>
				</div>
				<div class="cc-header__meta">
					<?php if ( $read_only ) : ?>
						<span class="cc-status cc-status--warning"><?php esc_html_e( 'Read-only mode', 'checkoutchief' ); ?></span>
					<?php endif; ?>
					<span class="cc-status <?php echo $connections ? 'cc-status--success' : ''; ?>">
						<?php
						/* translators: %d: number of connected apps */
						echo esc_html( sprintf( _n( '%d app connected', '%d apps connected', $connections, 'checkoutchief' ), $connections ) );
						?>
					</span>
				</div>
			</header>
			<nav class="cc-nav" aria-label="<?php esc_attr_e( 'CheckoutChief pages', 'checkoutchief' ); ?>">
				<?php foreach ( $labels as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="<?php echo $key === $current ? 'is-active' : ''; ?>" <?php echo $key === $current ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
						<?php if ( 'apps' === $key && $connections ) : ?>
							<span class="cc-nav__count"><?php echo esc_html( (string) $connections ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php $this->flash(); ?>
			<div class="cc-page-title">
				<div>
					<h1><?php echo esc_html( $title ); ?></h1>
					<p><?php echo esc_html( $subtitle ); ?></p>
				</div>
			</div>
			<div class="cc-layout<?php echo in_array( $current, self::SIDEBAR_PAGES, true ) ? ' cc-layout--sidebar' : ''; ?>">
			<div class="cc-layout__main cc-stack">
		<?php
	}

	private function close(): void {
		echo '</div>';
		if ( in_array( $this->current_page, self::SIDEBAR_PAGES, true ) ) {
			$this->render_sidebar();
		}
		echo '</div></div>';
	}

	private function flash(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['cc_msg'] ) ? sanitize_key( wp_unslash( $_GET['cc_msg'] ) ) : '';
		if ( isset( $_GET['settings-updated'] ) ) {
			$msg = 'saved';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$messages = array(
			'revoked'     => array( 'success', __( 'The app was disconnected. It can no longer reach your store.', 'checkoutchief' ) ),
			'undone'      => array( 'success', __( 'The change was undone.', 'checkoutchief' ) ),
			'undo_failed' => array( 'danger', __( 'This change could not be undone. The product or order may no longer exist.', 'checkoutchief' ) ),
			'saved'       => array( 'success', __( 'Settings saved.', 'checkoutchief' ) ),
			'tools_saved' => array( 'success', __( 'Tools saved. AI apps see the change the next time they load their tools.', 'checkoutchief' ) ),
		);
		if ( isset( $messages[ $msg ] ) ) {
			$this->notice( $messages[ $msg ][1], $messages[ $msg ][0] );
			echo '<div style="height:16px"></div>';
		}
	}

	private function notice( string $text, string $type = 'info' ): void {
		$icon = 'success' === $type ? 'check' : ( 'info' === $type ? 'info' : 'alert' );
		printf(
			'<div class="cc-notice %1$s" role="%2$s">%3$s<div>%4$s</div></div>',
			'info' === $type ? '' : 'cc-notice--' . esc_attr( $type ),
			'danger' === $type ? 'alert' : 'status',
			self::icon( $icon ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html( $text )
		);
	}

	/* ------------------------------------------------------------------
	 * Overview
	 * ------------------------------------------------------------------ */

	public function render_overview(): void {
		$url       = Oauth_Server::mcp_url();
		$host      = (string) wp_parse_url( $url, PHP_URL_HOST );
		$reachable = str_starts_with( $url, 'https://' ) && ! preg_match( '/(^localhost$|\.local$|\.test$|^127\.)/', $host );
		$tools     = Plugin::instance()->tools()->enabled();
		$writes    = array_values( array_map( static fn( Tool $t ) => $t->name(), array_filter( $tools, static fn( Tool $t ) => $t->is_write() ) ) );
		$week      = Audit_Log::counts( 7, $writes );
		$apps      = count( Oauth_Server::connections() );

		$this->open( 'overview', __( 'Connect your store to AI', 'checkoutchief' ), __( 'Let Claude, ChatGPT and other AI apps help run your store, with your approval for every change.', 'checkoutchief' ) );

		if ( Settings::get( 'read_only_mode' ) ) {
			$this->notice( __( 'Read-only mode is on. AI apps can look at your store but cannot change anything. Turn it off in Settings.', 'checkoutchief' ), 'warning' );
		}
		$waiting = count( Approvals::pending() );
		if ( $waiting ) {
			/* translators: %d: number of changes waiting */
			$this->notice( sprintf( _n( '%d change is waiting for your approval. Review it on the Activity page.', '%d changes are waiting for your approval. Review them on the Activity page.', $waiting, 'checkoutchief' ), $waiting ), 'warning' );
		}
		?>
		<?php $this->render_connect_apps( $url, $reachable ); ?>

		<?php $this->render_check(); ?>

		<div class="cc-stats">
			<?php
			$this->stat( __( 'Connected apps', 'checkoutchief' ), $apps );
			$this->stat( __( 'AI requests, last 7 days', 'checkoutchief' ), $week['actions'] );
			$this->stat( __( 'Changes made, last 7 days', 'checkoutchief' ), $week['changes'] );
			?>
		</div>

		<div class="cc-grid cc-grid--2">
			<section class="cc-card">
				<div class="cc-card__header"><h3><?php esc_html_e( 'How it works', 'checkoutchief' ); ?></h3></div>
				<div class="cc-card__body">
					<ol class="cc-steps">
						<li><strong><?php esc_html_e( 'Add the connector', 'checkoutchief' ); ?></strong><span><?php esc_html_e( 'Pick your app under Connect an AI app and follow its steps.', 'checkoutchief' ); ?></span></li>
						<li><strong><?php esc_html_e( 'Approve access', 'checkoutchief' ); ?></strong><span><?php esc_html_e( 'Sign in to this site and choose read only, or read and change.', 'checkoutchief' ); ?></span></li>
						<li><strong><?php esc_html_e( 'Ask about your store', 'checkoutchief' ); ?></strong><span><?php esc_html_e( '"How were sales this week?" Before any change, the AI shows a preview and asks.', 'checkoutchief' ); ?></span></li>
					</ol>
				</div>
			</section>
			<section class="cc-card">
				<div class="cc-card__header">
					<h3><?php esc_html_e( 'What the AI can do', 'checkoutchief' ); ?></h3>
					<p><?php esc_html_e( 'Highlighted tools change your store and always ask first.', 'checkoutchief' ); ?></p>
				</div>
				<div class="cc-card__body">
					<div class="cc-chips">
						<?php foreach ( $tools as $tool ) : ?>
							<span class="cc-chip <?php echo $tool->is_write() ? 'cc-chip--write' : ''; ?>"><?php echo esc_html( $tool->title() ); ?></span>
						<?php endforeach; ?>
					</div>
				</div>
			</section>
		</div>
		<?php
		$this->close();
	}

	/**
	 * "Connect an AI app": app cards in two columns. "Set up" opens that app's steps below the cards,
	 * with a one-click button where the app supports an install link, and the manual steps.
	 */
	private function render_connect_apps( string $url, bool $reachable = true ): void {
		$json    = JSON_UNESCAPED_SLASHES;
		$claude  = add_query_arg(
			array(
				'modal'         => 'add-custom-connector',
				'connectorName' => rawurlencode( 'CheckoutChief' ),
				'connectorUrl'  => rawurlencode( $url ),
			),
			'https://claude.ai/customize/connectors'
		);
		$cursor  = 'cursor://anysphere.cursor-deeplink/mcp/install?name=checkoutchief&config=' . rawurlencode( base64_encode( (string) wp_json_encode( array( 'url' => $url ), $json ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Cursor's install link format.
		$vscode  = 'vscode:mcp/install?' . rawurlencode( (string) wp_json_encode( array( 'name' => 'checkoutchief', 'type' => 'http', 'url' => $url ), $json ) );
		$signin  = __( 'Sign in to this site when asked, then choose what the app may do: read only, or read and change.', 'checkoutchief' );
		$address = array( 'copy' => $url );

		$apps = array(
			'claude'      => array(
				'name'    => 'Claude',
				'desc'    => __( 'Claude.ai, Claude Desktop and the mobile apps.', 'checkoutchief' ),
				'icon'    => 'claude',
				'oneclick' => array( $claude, 'https', __( 'Add to Claude', 'checkoutchief' ), __( 'Opens Claude with this store filled in. Click Add, then Connect.', 'checkoutchief' ) ),
				'steps'   => array(
					array( 'text' => __( 'In Claude, open Customize, then Connectors, and click Add custom connector.', 'checkoutchief' ) ),
					array( 'text' => __( 'Name it CheckoutChief and paste this address:', 'checkoutchief' ) ) + $address,
					array( 'text' => __( 'Click Add, then Connect.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
				'note'    => __( 'Free Claude plans can add one custom connector.', 'checkoutchief' ),
			),
			'chatgpt'     => array(
				'name'    => 'ChatGPT',
				'desc'    => __( 'ChatGPT on the web and desktop.', 'checkoutchief' ),
				'icon'    => 'openai',
				'oneclick' => array( 'https://chatgpt.com/', 'https', __( 'Copy address and open ChatGPT', 'checkoutchief' ), __( 'ChatGPT has no install link yet, so this copies the address for you to paste.', 'checkoutchief' ), true ),
				'steps'   => array(
					array( 'text' => __( 'In ChatGPT, open Settings and find the place to add your own MCP server (called Plugins, Apps or Connectors, depending on your version).', 'checkoutchief' ) ),
					array( 'text' => __( 'Choose Add, then add a custom MCP server, and paste this address:', 'checkoutchief' ) ) + $address,
					array( 'text' => __( 'Choose OAuth as the sign-in method and save.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
				'note'    => __( 'Custom MCP servers may need a paid ChatGPT plan, and a workspace admin can turn them off.', 'checkoutchief' ),
			),
			'claude-code' => array(
				'name'    => 'Claude Code',
				'desc'    => __( 'Claude in your terminal.', 'checkoutchief' ),
				'icon'    => 'claude',
				'steps'   => array(
					array(
						'text' => __( 'Run this command in your terminal:', 'checkoutchief' ),
						'copy' => 'claude mcp add --transport http checkoutchief ' . $url,
					),
					array( 'text' => __( 'Start Claude Code, type /mcp, choose checkoutchief and pick Authenticate.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
			),
			'cursor'      => array(
				'name'    => 'Cursor',
				'desc'    => __( 'The AI code editor.', 'checkoutchief' ),
				'icon'    => 'cursor',
				'oneclick' => array( $cursor, 'cursor', __( 'Add to Cursor', 'checkoutchief' ), __( 'Opens Cursor and asks to install the server.', 'checkoutchief' ) ),
				'steps'   => array(
					array( 'text' => __( 'In Cursor, open Settings, then MCP, and click Add new MCP server.', 'checkoutchief' ) ),
					array(
						'text' => __( 'Add this to the mcp.json file that opens, and save:', 'checkoutchief' ),
						'copy' => (string) wp_json_encode( array( 'mcpServers' => array( 'checkoutchief' => array( 'url' => $url ) ) ), $json ),
					),
					array( 'text' => __( 'Click Connect next to checkoutchief in the MCP list.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
			),
			'vscode'      => array(
				'name'    => 'VS Code',
				'desc'    => __( 'GitHub Copilot chat in VS Code.', 'checkoutchief' ),
				'icon'    => 'vscode',
				'oneclick' => array( $vscode, 'vscode', __( 'Add to VS Code', 'checkoutchief' ), __( 'Opens VS Code and asks to install the server.', 'checkoutchief' ) ),
				'steps'   => array(
					array( 'text' => __( 'Open the Command Palette and run MCP: Add Server.', 'checkoutchief' ) ),
					array( 'text' => __( 'Choose HTTP and paste this address:', 'checkoutchief' ) ) + $address,
					array( 'text' => __( 'Name it checkoutchief and choose where to save it.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
			),
			'other'       => array(
				'name'    => __( 'Other AI apps', 'checkoutchief' ),
				'desc'    => __( 'Any app that supports remote MCP servers.', 'checkoutchief' ),
				'icon'    => 'mcp',
				'steps'   => array(
					array( 'text' => __( 'In the app, add a remote MCP server (it may be called a connector, an integration or an HTTP server).', 'checkoutchief' ) ),
					array( 'text' => __( 'Paste this address:', 'checkoutchief' ) ) + $address,
					array( 'text' => __( 'If the app asks how to sign in, choose OAuth. There is no API key to paste.', 'checkoutchief' ) ),
					array( 'text' => $signin ),
				),
			),
		);
		?>
		<section class="cc-card" id="cc-connect">
			<div class="cc-card__header">
				<h2><?php esc_html_e( 'Connect an AI app', 'checkoutchief' ); ?></h2>
				<p><?php esc_html_e( 'Pick your app to see how to add this store. It takes about a minute.', 'checkoutchief' ); ?></p>
			</div>
			<div class="cc-card__body">
				<?php if ( ! $reachable ) : ?>
					<div class="cc-connect__warning"><?php $this->notice( __( 'Claude.ai and ChatGPT connect over the internet and need a public https address. This site is local or uses http, so web apps cannot reach it yet. Use a tunnel such as Cloudflare Tunnel or ngrok, or a desktop app such as Claude Desktop.', 'checkoutchief' ), 'warning' ); ?></div>
				<?php endif; ?>
				<div class="cc-apps">
					<?php foreach ( $apps as $key => $app ) : ?>
						<div class="cc-appcard" data-cc-app="<?php echo esc_attr( $key ); ?>">
							<span class="cc-appcard__logo cc-appcard__logo--<?php echo esc_attr( $app['icon'] ); ?>"><?php echo self::app_icon( $app['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own static SVG files. ?></span>
							<span class="cc-appcard__text">
								<span class="cc-appcard__name"><?php echo esc_html( $app['name'] ); ?></span>
								<span class="cc-appcard__desc"><?php echo esc_html( $app['desc'] ); ?></span>
							</span>
							<button type="button" class="cc-btn cc-btn--sm" data-cc-setup aria-expanded="false" aria-controls="cc-setup-<?php echo esc_attr( $key ); ?>">
								<?php
								/* translators: %s: app name */
								echo '<span class="screen-reader-text">' . esc_html( sprintf( __( '%s:', 'checkoutchief' ), $app['name'] ) ) . ' </span>';
								esc_html_e( 'Set up', 'checkoutchief' );
								?>
							</button>
						</div>
					<?php endforeach; ?>
				</div>

				<?php foreach ( $apps as $key => $app ) : ?>
					<div class="cc-setup" id="cc-setup-<?php echo esc_attr( $key ); ?>" role="region" aria-labelledby="cc-setup-title-<?php echo esc_attr( $key ); ?>" hidden>
						<div class="cc-setup__head">
							<span class="cc-appcard__logo cc-appcard__logo--<?php echo esc_attr( $app['icon'] ); ?>"><?php echo self::app_icon( $app['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
							<h3 id="cc-setup-title-<?php echo esc_attr( $key ); ?>" tabindex="-1">
								<?php
								/* translators: %s: app name */
								echo esc_html( sprintf( __( 'Set up %s', 'checkoutchief' ), $app['name'] ) );
								?>
							</h3>
							<button type="button" class="cc-btn cc-btn--ghost cc-btn--sm cc-setup__close" data-cc-setup-close><?php esc_html_e( 'Close', 'checkoutchief' ); ?></button>
						</div>

						<?php if ( ! empty( $app['oneclick'] ) ) : ?>
							<?php list( $href, $scheme, $label, $help ) = $app['oneclick']; ?>
							<div class="cc-setup__quick">
								<div>
									<p class="cc-setup__label"><?php esc_html_e( 'Quickest way', 'checkoutchief' ); ?></p>
									<p class="cc-setup__help"><?php echo esc_html( $help ); ?></p>
								</div>
								<a class="cc-btn cc-btn--primary" href="<?php echo esc_url( $href, array( $scheme ) ); ?>"<?php echo 'https' === $scheme ? ' target="_blank" rel="noopener noreferrer"' : ''; ?><?php echo ! empty( $app['oneclick'][4] ) ? ' data-cc-copy-value="' . esc_attr( $url ) . '"' : ''; ?>><?php echo self::app_icon( $app['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php echo esc_html( $label ); ?></a>
							</div>
							<p class="cc-setup__label"><?php esc_html_e( 'Or set it up by hand', 'checkoutchief' ); ?></p>
						<?php else : ?>
							<p class="cc-setup__label"><?php esc_html_e( 'Steps', 'checkoutchief' ); ?></p>
						<?php endif; ?>

						<ol class="cc-steps">
							<?php foreach ( $app['steps'] as $i => $step ) : ?>
								<li>
									<span><?php echo esc_html( $step['text'] ); ?></span>
									<?php if ( isset( $step['copy'] ) ) : ?>
										<?php $field = 'cc-setup-' . $key . '-' . $i; ?>
										<div class="cc-copy cc-setup__copy">
											<input type="text" readonly class="cc-input cc-input--mono" id="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $step['copy'] ); ?>" onclick="this.select()" aria-label="<?php echo esc_attr( $step['text'] ); ?>" />
											<button type="button" class="cc-btn" data-cc-copy="<?php echo esc_attr( $field ); ?>"><?php echo self::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Copy', 'checkoutchief' ); ?></button>
										</div>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ol>
						<?php if ( ! empty( $app['note'] ) ) : ?>
							<p class="cc-setup__help cc-setup__note"><?php echo esc_html( $app['note'] ); ?></p>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	/** Inline app logo from assets/images/apps. */
	private static function app_icon( string $slug ): string {
		$file = CHECKOUTCHIEF_DIR . 'assets/images/apps/' . sanitize_file_name( $slug ) . '.svg';
		$svg  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		return str_replace( '<svg ', '<svg aria-hidden="true" focusable="false" ', $svg );
	}

	private function render_check(): void {
		$last   = Diagnostics::last();
		$badges = array(
			Diagnostics::PASS => array( 'cc-badge--success', __( 'OK', 'checkoutchief' ) ),
			Diagnostics::WARN => array( 'cc-badge--warning', __( 'Check', 'checkoutchief' ) ),
			Diagnostics::FAIL => array( 'cc-badge--danger', __( 'Problem', 'checkoutchief' ) ),
		);
		?>
		<section class="cc-card" id="cc-check">
			<div class="cc-card__header" style="display:flex;justify-content:space-between;align-items:center;gap:16px">
				<div>
					<h2><?php esc_html_e( 'Connection check', 'checkoutchief' ); ?></h2>
					<p>
						<?php
						if ( $last ) {
							/* translators: %s: time ago */
							echo esc_html( sprintf( __( 'Last run %s ago. Tests the usual reasons AI apps cannot connect.', 'checkoutchief' ), human_time_diff( (int) $last['time'] ) ) );
						} else {
							esc_html_e( 'Tests the usual reasons AI apps cannot connect: blocked addresses, hidden sign-in headers, caching and more.', 'checkoutchief' );
						}
						?>
					</p>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="checkoutchief_diagnose" />
					<?php wp_nonce_field( 'checkoutchief_diagnose' ); ?>
					<button type="submit" class="cc-btn"><?php echo $last ? esc_html__( 'Run again', 'checkoutchief' ) : esc_html__( 'Run check', 'checkoutchief' ); ?></button>
				</form>
			</div>
			<?php if ( $last ) : ?>
				<div class="cc-card__body" style="padding:0">
					<table class="cc-table">
						<tbody>
						<?php foreach ( (array) $last['checks'] as $check ) : ?>
							<?php $badge = $badges[ $check['status'] ] ?? $badges[ Diagnostics::WARN ]; ?>
							<tr>
								<td style="width:96px"><span class="cc-badge <?php echo esc_attr( $badge[0] ); ?>"><?php echo esc_html( $badge[1] ); ?></span></td>
								<td>
									<span class="cc-cell-strong"><?php echo esc_html( $check['label'] ); ?></span>
									<span class="cc-cell-sub" style="color:var(--cc-text-secondary)"><?php echo esc_html( $check['message'] ); ?></span>
									<?php if ( ! empty( $check['fix'] ) && Diagnostics::PASS !== $check['status'] ) : ?>
										<span class="cc-cell-sub"><?php echo esc_html__( 'Fix:', 'checkoutchief' ) . ' ' . esc_html( $check['fix'] ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function stat( string $label, int $value ): void {
		printf(
			'<div class="cc-stat"><div class="cc-stat__label">%1$s</div><div class="cc-stat__value">%2$s</div></div>',
			esc_html( $label ),
			esc_html( number_format_i18n( $value ) )
		);
	}

	/* ------------------------------------------------------------------
	 * Connected apps
	 * ------------------------------------------------------------------ */

	public function render_apps(): void {
		$connections = Oauth_Server::connections();
		$this->open( 'apps', __( 'Connected apps', 'checkoutchief' ), __( 'AI apps that can reach your store. Disconnect one to stop it right away.', 'checkoutchief' ) );

		if ( ! $connections ) {
			$this->empty_state( 'plug', __( 'No AI apps connected yet', 'checkoutchief' ), __( 'Copy your connector address into Claude, ChatGPT or another AI app to get started.', 'checkoutchief' ), __( 'Connect an app', 'checkoutchief' ), self::url() );
			$this->render_debug_log();
			$this->close();
			return;
		}
		?>
		<section class="cc-card cc-card--flush">
			<div class="cc-card__body">
				<table class="cc-table">
					<thead><tr>
						<th><?php esc_html_e( 'App', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'Acts as', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'Access', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'Approval card', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'Last used', 'checkoutchief' ); ?></th>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'checkoutchief' ); ?></span></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $connections as $c ) : ?>
						<?php
						$user  = get_userdata( (int) $c['user_id'] );
						$write = str_contains( (string) $c['scope'], Oauth_Server::SCOPE_WRITE );
						?>
						<tr>
							<td>
								<span class="cc-cell-strong"><?php echo esc_html( $c['client_name'] ?: $c['client_id'] ); ?></span>
								<?php /* translators: %s: time ago */ ?>
								<span class="cc-cell-sub"><?php echo esc_html( sprintf( __( 'Connected %s', 'checkoutchief' ), self::human_time( $c['created_at'] ) ) ); ?></span>
							</td>
							<td><?php echo esc_html( $user ? $user->display_name : '#' . $c['user_id'] ); ?></td>
							<td>
								<?php if ( $write ) : ?>
									<span class="cc-badge cc-badge--brand"><?php esc_html_e( 'Read and change', 'checkoutchief' ); ?></span>
								<?php else : ?>
									<span class="cc-badge"><?php esc_html_e( 'Read only', 'checkoutchief' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php
								$seen = ( (array) get_option( 'checkoutchief_clients_seen', array() ) )[ $c['client_id'] ] ?? null;
								if ( ! $seen ) {
									echo '<span class="cc-secondary">' . esc_html__( 'Not known yet', 'checkoutchief' ) . '</span>';
								} elseif ( ! empty( $seen['cards'] ) ) {
									echo '<span class="cc-badge cc-badge--success">' . esc_html__( 'Supported', 'checkoutchief' ) . '</span>';
								} else {
									echo '<span class="cc-badge">' . esc_html__( 'Link only', 'checkoutchief' ) . '</span>';
								}
								if ( $seen && '' !== trim( (string) $seen['app'] ) ) {
									echo '<span class="cc-cell-sub">' . esc_html( trim( (string) $seen['app'] ) . ( $seen['protocol'] ? ' · MCP ' . $seen['protocol'] : '' ) ) . '</span>';
								}
								?>
							</td>
							<td class="cc-secondary cc-nowrap"><?php echo esc_html( $c['last_used_at'] ? self::human_time( $c['last_used_at'] ) : __( 'Not yet', 'checkoutchief' ) ); ?></td>
							<td class="cc-cell-actions">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Disconnect this app? It will lose access to your store right away.', 'checkoutchief' ) ) ); ?>)">
									<input type="hidden" name="action" value="checkoutchief_revoke" />
									<input type="hidden" name="client_id" value="<?php echo esc_attr( $c['client_id'] ); ?>" />
									<input type="hidden" name="user_id" value="<?php echo esc_attr( $c['user_id'] ); ?>" />
									<?php wp_nonce_field( 'checkoutchief_revoke_' . $c['client_id'] . '_' . $c['user_id'] ); ?>
									<button type="submit" class="cc-btn cc-btn--danger cc-btn--sm"><?php esc_html_e( 'Disconnect', 'checkoutchief' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
		$this->render_debug_log();
		$this->close();
	}

	/**
	 * Troubleshooting: recent MCP requests, shown when the log is on or has entries.
	 */
	private function render_debug_log(): void {
		$entries = \CheckoutChief\Debug_Log::entries();
		if ( ! $entries && ! \CheckoutChief\Debug_Log::enabled() ) {
			return;
		}
		$names = array();
		?>
		<section class="cc-card" id="cc-debug">
			<div class="cc-card__header" style="display:flex;justify-content:space-between;align-items:center;gap:16px">
				<div>
					<h2><?php esc_html_e( 'Recent requests from AI apps', 'checkoutchief' ); ?></h2>
					<p>
						<?php
						echo \CheckoutChief\Debug_Log::enabled()
							? esc_html__( 'Troubleshooting log is on. It records what AI apps ask for and what the store answered, without tokens or store data.', 'checkoutchief' )
							: esc_html__( 'Troubleshooting log is off. These are older entries.', 'checkoutchief' );
						?>
					</p>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="checkoutchief_clear_debug" />
					<?php wp_nonce_field( 'checkoutchief_clear_debug' ); ?>
					<button type="submit" class="cc-btn cc-btn--sm"><?php esc_html_e( 'Clear', 'checkoutchief' ); ?></button>
				</form>
			</div>
			<div class="cc-card__body" style="padding:0">
				<?php if ( ! $entries ) : ?>
					<p style="padding:16px" class="cc-secondary"><?php esc_html_e( 'No requests yet. Use the AI app, then reload this page.', 'checkoutchief' ); ?></p>
				<?php else : ?>
					<table class="cc-table">
						<thead><tr>
							<th><?php esc_html_e( 'When', 'checkoutchief' ); ?></th>
							<th><?php esc_html_e( 'App', 'checkoutchief' ); ?></th>
							<th><?php esc_html_e( 'Request', 'checkoutchief' ); ?></th>
							<th><?php esc_html_e( 'Store answered', 'checkoutchief' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( array_slice( $entries, 0, 50 ) as $e ) : ?>
							<?php
							if ( ! isset( $names[ $e['client_id'] ] ) ) {
								$client                   = Oauth_Server::get_client( (string) $e['client_id'] );
								$names[ $e['client_id'] ] = $client ? $client['client_name'] : (string) $e['client_id'];
							}
							?>
							<tr>
								<td class="cc-secondary cc-nowrap"><?php echo esc_html( wp_date( 'H:i:s', (int) $e['time'] ) ); ?></td>
								<td class="cc-nowrap"><?php echo esc_html( $names[ $e['client_id'] ] ); ?></td>
								<td><code><?php echo esc_html( $e['method'] ); ?></code><?php if ( '' !== $e['detail'] ) : ?><span class="cc-cell-sub"><?php echo esc_html( $e['detail'] ); ?></span><?php endif; ?></td>
								<td><?php echo esc_html( $e['outcome'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Activity
	 * ------------------------------------------------------------------ */

	public function render_activity(): void {
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per  = 50;
		$data = Audit_Log::query( $page, $per );

		$statuses = array(
			Audit_Log::STATUS_OK      => array( __( 'Done', 'checkoutchief' ), 'cc-badge--success' ),
			Audit_Log::STATUS_PREVIEW => array( __( 'Preview', 'checkoutchief' ), 'cc-badge--brand' ),
			Audit_Log::STATUS_ERROR   => array( __( 'Error', 'checkoutchief' ), 'cc-badge--danger' ),
			Audit_Log::STATUS_DENIED  => array( __( 'Blocked', 'checkoutchief' ), 'cc-badge--warning' ),
			Audit_Log::STATUS_UNDONE   => array( __( 'Undone', 'checkoutchief' ), '' ),
			Audit_Log::STATUS_AWAITING => array( __( 'Waiting for approval', 'checkoutchief' ), 'cc-badge--warning' ),
			Audit_Log::STATUS_APPROVED => array( __( 'Approved', 'checkoutchief' ), 'cc-badge--brand' ),
			Audit_Log::STATUS_EXPIRED  => array( __( 'Expired', 'checkoutchief' ), '' ),
		);

		$this->open( 'activity', __( 'Activity', 'checkoutchief' ), __( 'Everything AI apps did in your store. Changes marked Done can be undone.', 'checkoutchief' ) );
		$this->render_waiting();

		if ( ! $data['rows'] ) {
			$this->empty_state( 'list', __( 'No activity yet', 'checkoutchief' ), __( 'When an AI app reads or changes your store, it shows up here.', 'checkoutchief' ) );
			$this->close();
			return;
		}

		$clients = array();
		?>
		<section class="cc-card cc-card--flush">
			<div class="cc-card__body">
				<table class="cc-table">
					<thead><tr>
						<th><?php esc_html_e( 'What happened', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'App', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'Status', 'checkoutchief' ); ?></th>
						<th><?php esc_html_e( 'When', 'checkoutchief' ); ?></th>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'checkoutchief' ); ?></span></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $data['rows'] as $row ) : ?>
						<?php
						if ( $row['client_id'] && ! isset( $clients[ $row['client_id'] ] ) ) {
							$client                       = Oauth_Server::get_client( $row['client_id'] );
							$clients[ $row['client_id'] ] = $client ? $client['client_name'] : $row['client_id'];
						}
						$user   = get_userdata( (int) $row['user_id'] );
						$status = $statuses[ $row['status'] ] ?? array( $row['status'], '' );
						?>
						<tr>
							<td>
								<span class="cc-cell-strong"><?php echo esc_html( $row['summary'] ); ?></span>
								<span class="cc-cell-sub"><code><?php echo esc_html( $row['tool'] ); ?></code></span>
							</td>
							<td class="cc-nowrap">
								<?php echo esc_html( $clients[ $row['client_id'] ] ?? __( 'Admin', 'checkoutchief' ) ); ?>
								<span class="cc-cell-sub"><?php echo esc_html( $user ? $user->display_name : '' ); ?></span>
							</td>
							<td><span class="cc-badge <?php echo esc_attr( $status[1] ); ?>"><?php echo esc_html( $status[0] ); ?></span></td>
							<td class="cc-secondary cc-nowrap"><?php echo esc_html( self::human_time( $row['created_at'] ) ); ?></td>
							<td class="cc-cell-actions">
								<?php if ( Audit_Log::can_undo( $row ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Undo this change?', 'checkoutchief' ) ) ); ?>)">
										<input type="hidden" name="action" value="checkoutchief_undo" />
										<input type="hidden" name="log_id" value="<?php echo esc_attr( $row['id'] ); ?>" />
										<?php wp_nonce_field( 'checkoutchief_undo_' . $row['id'] ); ?>
										<button type="submit" class="cc-btn cc-btn--sm"><?php echo self::icon( 'undo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Undo', 'checkoutchief' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php
				$pages = (int) ceil( $data['total'] / $per );
				if ( $pages > 1 ) {
					echo '<div class="cc-pagination">';
					echo wp_kses_post(
						(string) paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%', self::url( 'activity' ) ),
								'format'    => '',
								'current'   => $page,
								'total'     => $pages,
								'prev_text' => '‹',
								'next_text' => '›',
							)
						)
					);
					echo '</div>';
				}
				?>
			</div>
		</section>
		<?php
		$this->close();
	}

	private function render_waiting(): void {
		$pending = Approvals::pending();
		if ( ! $pending ) {
			return;
		}
		?>
		<section class="cc-card">
			<div class="cc-card__header">
				<h2><?php esc_html_e( 'Waiting for your approval', 'checkoutchief' ); ?></h2>
				<p><?php esc_html_e( 'Nothing changes until you approve. Requests expire after 30 minutes.', 'checkoutchief' ); ?></p>
			</div>
			<div class="cc-card__body" style="padding:0">
				<table class="cc-table">
					<tbody>
					<?php foreach ( $pending as $row ) : ?>
						<?php
						$client  = Oauth_Server::get_client( (string) $row['client_id'] );
						$changes = array_keys( (array) ( $row['preview_data']['changes'] ?? array() ) );
						?>
						<tr>
							<td>
								<span class="cc-cell-strong"><?php echo esc_html( (string) ( $row['preview_data']['label'] ?? $row['tool'] ) ); ?></span>
								<span class="cc-cell-sub"><?php echo esc_html( implode( ', ', array_map( static fn( $c ) => str_replace( '_', ' ', (string) $c ), $changes ) ) ); ?></span>
							</td>
							<td class="cc-nowrap"><?php echo esc_html( $client ? $client['client_name'] : __( 'AI app', 'checkoutchief' ) ); ?></td>
							<td class="cc-secondary cc-nowrap"><?php echo esc_html( self::human_time( $row['created_at'] ) ); ?></td>
							<td class="cc-cell-actions"><a class="cc-btn cc-btn--primary cc-btn--sm" href="<?php echo esc_url( Approvals::url( $row['approval_id'] ) ); ?>"><?php esc_html_e( 'Review', 'checkoutchief' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public function render_tools(): void {
		$tools     = Plugin::instance()->tools()->all();
		$read_only = (bool) Settings::get( 'read_only_mode' );
		$groups = array(
			array(
				false,
				__( 'Read your store', 'checkoutchief' ),
				__( 'Look up products, orders, customers and sales. These tools never change anything.', 'checkoutchief' ),
				array_filter( $tools, static fn( Tool $t ) => ! $t->is_write() ),
			),
			array(
				$read_only,
				__( 'Change your store', 'checkoutchief' ),
				__( 'Make changes to your store. Every change still waits for your approval.', 'checkoutchief' ),
				array_filter( $tools, static fn( Tool $t ) => $t->is_write() ),
			),
		);
		$this->open( 'tools', __( 'Tools', 'checkoutchief' ), __( 'Choose which tools AI apps can use. A tool that is off is hidden from AI apps and cannot be used.', 'checkoutchief' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="checkoutchief_save_tools" />
			<?php wp_nonce_field( 'checkoutchief_save_tools' ); ?>
			<?php foreach ( $groups as list( $blocked, $title, $desc, $list ) ) : ?>
				<?php
				if ( ! $list ) {
					continue;
				}
				?>
				<section class="cc-section">
					<?php if ( $blocked ) : ?>
						<div class="cc-section__notice"><?php $this->notice( __( 'Read-only mode is on, so the tools that change your store are blocked whatever you choose here.', 'checkoutchief' ), 'warning' ); ?></div>
					<?php endif; ?>
					<div class="cc-section__intro">
						<h2><?php echo esc_html( $title ); ?></h2>
						<p><?php echo esc_html( $desc ); ?></p>
					</div>
					<div class="cc-card">
						<?php foreach ( $list as $tool ) : ?>
							<?php
							$field  = 'cc-tool-' . $tool->name();
							$locked = $read_only && $tool->is_write(); // Read-only mode blocks every change tool.
							?>
							<div class="cc-setting<?php echo $locked ? ' is-disabled' : ''; ?>">
								<div class="cc-setting__text">
									<label class="cc-setting__title" for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $tool->title() ); ?></label>
									<p class="cc-setting__desc"><?php echo esc_html( self::tool_summary( $tool ) ); ?></p>
									<p class="cc-setting__desc"><code><?php echo esc_html( $tool->name() ); ?></code></p>
								</div>
								<div class="cc-setting__control">
									<?php if ( ! $locked ) : // A disabled switch is not sent, so a locked tool keeps its saved state. ?>
										<input type="hidden" name="tools_listed[]" value="<?php echo esc_attr( $tool->name() ); ?>" />
									<?php endif; ?>
									<label class="cc-switch"><input id="<?php echo esc_attr( $field ); ?>" type="checkbox" name="enabled_tools[]" value="<?php echo esc_attr( $tool->name() ); ?>" <?php checked( Tool_Registry::is_enabled( $tool->name() ) ); ?> <?php disabled( $locked ); ?> /><span></span></label>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				</section>
			<?php endforeach; ?>

			<div class="cc-form-actions">
				<button type="submit" class="cc-btn cc-btn--primary"><?php esc_html_e( 'Save tools', 'checkoutchief' ); ?></button>
			</div>
		</form>
		<?php
		$this->close();
	}

	/** First sentence of a tool's description, which is written for the AI. */
	/** Whether to mention Pro. Never when Pro is already active. */
	private static function show_pro(): bool {
		return ! defined( 'CHECKOUTCHIEF_PRO_VERSION' );
	}

	/** Link to another site, opened in a new tab. */
	private static function external_link( string $url, string $label, string $css = '' ): void {
		printf(
			'<a class="%1$s" href="%2$s" target="_blank" rel="noopener">%3$s<span class="screen-reader-text"> %4$s</span></a>',
			esc_attr( $css ),
			esc_url( $url ),
			esc_html( $label ),
			esc_html__( '(opens in a new tab)', 'checkoutchief' )
		);
	}

	/** Sidebar: store address, Pro and links. */
	private function render_sidebar(): void {
		$extras = array(
			__( 'Bulk price and stock edits', 'checkoutchief' ),
			__( 'Scheduled reports and exports by email', 'checkoutchief' ),
			__( 'Coupons and refunds', 'checkoutchief' ),
			__( 'New products and customer edits', 'checkoutchief' ),
		);
		$links  = array(
			array( 'rocket', 'https://checkoutchief.com/docs/getting-started/', __( 'Getting started', 'checkoutchief' ) ),
			array( 'book', 'https://checkoutchief.com/docs/', __( 'Documentation', 'checkoutchief' ) ),
			array( 'help', 'https://wordpress.org/support/plugin/checkoutchief/', __( 'Support', 'checkoutchief' ) ),
			array( 'clock', 'https://checkoutchief.com/changelog/', __( 'Changelog', 'checkoutchief' ) ),
			array( 'star', 'https://wordpress.org/support/plugin/checkoutchief/reviews/', __( 'Leave a review', 'checkoutchief' ) ),
		);
		?>
		<aside class="cc-layout__side" aria-label="<?php esc_attr_e( 'Store address and links', 'checkoutchief' ); ?>">
			<section class="cc-card cc-side">
				<h2><label for="cc-side-url"><?php esc_html_e( 'MCP URL', 'checkoutchief' ); ?></label></h2>
				<p><?php esc_html_e( 'Paste this address into any AI app to connect it to your store.', 'checkoutchief' ); ?></p>
				<div class="cc-copy">
					<input type="text" readonly class="cc-input cc-input--mono" id="cc-side-url" value="<?php echo esc_attr( Oauth_Server::mcp_url() ); ?>" onclick="this.select()" />
					<button type="button" class="cc-btn" data-cc-copy="cc-side-url"><?php esc_html_e( 'Copy', 'checkoutchief' ); ?></button>
				</div>
			</section>

			<?php if ( self::show_pro() ) : ?>
				<section class="cc-card cc-side cc-side--pro">
					<h2><?php esc_html_e( 'CheckoutChief Pro', 'checkoutchief' ); ?></h2>
					<p><?php esc_html_e( 'Put 50 products on sale with one approval, and more:', 'checkoutchief' ); ?></p>
					<ul class="cc-side__checks">
						<?php foreach ( $extras as $extra ) : ?>
							<li>
								<?php echo self::icon( 'tick' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own static SVG. ?>
								<span><?php echo esc_html( $extra ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php self::external_link( self::PRO_URL, __( 'See CheckoutChief Pro', 'checkoutchief' ), 'cc-btn cc-btn--primary' ); ?>
				</section>
			<?php endif; ?>

			<section class="cc-card cc-side">
				<h2><?php esc_html_e( 'Links', 'checkoutchief' ); ?></h2>
				<ul class="cc-side__links">
					<?php foreach ( $links as list( $icon, $href, $label ) ) : ?>
						<li>
							<?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own static SVG. ?>
							<?php self::external_link( $href, $label ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		</aside>
		<?php
	}

	private static function tool_summary( Tool $tool ): string {
		$parts = preg_split( '/(?<=\.)\s+/', $tool->description(), 2 );
		return (string) ( $parts[0] ?? '' );
	}

	public function render_settings(): void {
		$s    = Settings::all();
		$name = Settings::OPTION;
		$this->open( 'settings', __( 'Settings', 'checkoutchief' ), __( 'Decide what AI apps may do in your store and what they may see.', 'checkoutchief' ) );
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'checkoutchief' ); ?>

			<section class="cc-section">
				<div class="cc-section__intro">
					<h2><?php esc_html_e( 'Safety', 'checkoutchief' ); ?></h2>
					<p><?php esc_html_e( 'Control whether AI apps can change your store.', 'checkoutchief' ); ?></p>
				</div>
				<div class="cc-card">
					<div class="cc-setting">
						<div class="cc-setting__text">
							<label class="cc-setting__title" for="cc-read-only"><?php esc_html_e( 'Read-only mode', 'checkoutchief' ); ?></label>
							<p class="cc-setting__desc"><?php esc_html_e( 'Block every change from AI apps, even for connections approved to make changes. Useful during sales or audits.', 'checkoutchief' ); ?></p>
						</div>
						<div class="cc-setting__control">
							<label class="cc-switch"><input id="cc-read-only" type="checkbox" name="<?php echo esc_attr( $name ); ?>[read_only_mode]" value="1" <?php checked( $s['read_only_mode'] ); ?> /><span></span></label>
						</div>
					</div>
					<div class="cc-setting">
						<div class="cc-setting__text">
							<span class="cc-setting__title"><?php esc_html_e( 'Approve every change', 'checkoutchief' ); ?></span>
							<p class="cc-setting__desc"><?php esc_html_e( 'When the AI wants to change a product or order, you see exactly what will change and approve or deny it: in an approval card in the chat, or on an approval page on this site. Nothing changes until you approve. This cannot be turned off.', 'checkoutchief' ); ?></p>
						</div>
						<div class="cc-setting__control">
							<span class="cc-badge cc-badge--success"><?php esc_html_e( 'Always on', 'checkoutchief' ); ?></span>
						</div>
					</div>
				</div>
			</section>

			<section class="cc-section">
				<div class="cc-section__intro">
					<h2><?php esc_html_e( 'Customer privacy', 'checkoutchief' ); ?></h2>
					<p><?php esc_html_e( 'Choose what customer data AI apps can see.', 'checkoutchief' ); ?></p>
				</div>
				<div class="cc-card">
					<div class="cc-setting">
						<div class="cc-setting__text">
							<label class="cc-setting__title" for="cc-share"><?php esc_html_e( 'Share customer contact details', 'checkoutchief' ); ?></label>
							<p class="cc-setting__desc"><?php esc_html_e( 'When off, emails and phone numbers are masked and only name, city and country are shared. Turn on only if your AI provider agreement covers personal data.', 'checkoutchief' ); ?></p>
						</div>
						<div class="cc-setting__control">
							<label class="cc-switch"><input id="cc-share" type="checkbox" name="<?php echo esc_attr( $name ); ?>[share_contact_details]" value="1" <?php checked( $s['share_contact_details'] ); ?> /><span></span></label>
						</div>
					</div>
				</div>
			</section>

			<section class="cc-section">
				<div class="cc-section__intro">
					<h2><?php esc_html_e( 'Activity log', 'checkoutchief' ); ?></h2>
					<p><?php esc_html_e( 'How long the record of AI actions is kept.', 'checkoutchief' ); ?></p>
				</div>
				<div class="cc-card">
					<div class="cc-setting">
						<div class="cc-setting__text">
							<label class="cc-setting__title" for="cc-retention"><?php esc_html_e( 'Keep activity for', 'checkoutchief' ); ?></label>
							<p class="cc-setting__desc"><?php esc_html_e( 'Older entries are deleted automatically, and changes can only be undone while their entry is kept. 7 to 3650 days.', 'checkoutchief' ); ?></p>
						</div>
						<div class="cc-setting__control">
							<input id="cc-retention" type="number" min="7" max="3650" class="cc-input cc-input--narrow" name="<?php echo esc_attr( $name ); ?>[log_retention_days]" value="<?php echo esc_attr( (string) $s['log_retention_days'] ); ?>" />
							<span class="cc-secondary"><?php esc_html_e( 'days', 'checkoutchief' ); ?></span>
						</div>
					</div>
				</div>
			</section>

			<section class="cc-section">
				<div class="cc-section__intro">
					<h2><?php esc_html_e( 'Troubleshooting', 'checkoutchief' ); ?></h2>
					<p><?php esc_html_e( 'Tools for finding out why an AI app does not work as expected.', 'checkoutchief' ); ?></p>
				</div>
				<div class="cc-card">
					<div class="cc-setting">
						<div class="cc-setting__text">
							<label class="cc-setting__title" for="cc-debug-log"><?php esc_html_e( 'Log AI app requests', 'checkoutchief' ); ?></label>
							<p class="cc-setting__desc"><?php esc_html_e( 'Records the last 100 requests from AI apps and what the store answered, shown on the Connected apps page. No tokens or store data are stored. Turn it off when you are done.', 'checkoutchief' ); ?></p>
						</div>
						<div class="cc-setting__control">
							<label class="cc-switch"><input id="cc-debug-log" type="checkbox" name="<?php echo esc_attr( $name ); ?>[debug_log]" value="1" <?php checked( $s['debug_log'] ); ?> /><span></span></label>
						</div>
					</div>
				</div>
			</section>

			<div class="cc-form-actions">
				<button type="submit" class="cc-btn cc-btn--primary"><?php esc_html_e( 'Save settings', 'checkoutchief' ); ?></button>
			</div>
		</form>
		<?php
		$this->close();
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private function empty_state( string $icon, string $title, string $text, string $cta = '', string $cta_url = '' ): void {
		?>
		<section class="cc-card">
			<div class="cc-empty">
				<div class="cc-empty__icon"><?php echo self::icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
				<h3><?php echo esc_html( $title ); ?></h3>
				<p><?php echo esc_html( $text ); ?></p>
				<?php if ( $cta ) : ?>
					<a class="cc-btn cc-btn--primary" href="<?php echo esc_url( $cta_url ); ?>"><?php echo esc_html( $cta ); ?></a>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	public static function logo(): string {
		static $svg = null;
		if ( null === $svg ) {
			$svg = trim( (string) file_get_contents( CHECKOUTCHIEF_DIR . 'assets/images/checkoutchief.svg' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$svg = preg_replace( '/<svg\b/', '<svg aria-hidden="true" focusable="false"', $svg, 1 );
		}
		return $svg;
	}

	/**
	 * Small line icons (24px grid, 2px stroke).
	 */
	private static function icon( string $name ): string {
		$paths = array(
			'copy'  => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
			'check' => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.5 2.5L16 9.5"/>',
			'tick'  => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
			'info'  => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
			'alert' => '<path d="M12 3l9.5 17h-19z"/><path d="M12 10v4M12 17h.01"/>',
			'plug'  => '<path d="M9 2v5M15 2v5M6 7h12v4a6 6 0 0 1-12 0zM12 17v5"/>',
			'list'  => '<path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01"/>',
			'undo'  => '<path d="M9 14L4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/>',
			'rocket' => '<path d="M12 15l-3-3c1-4 4-8 11-9-1 7-5 10-8 12z"/><path d="M9 12H5l2-4h4M12 15v4l4-2v-4M6 16c-1.5 1-2 4-2 4s3-.5 4-2"/>',
			'book'  => '<path d="M12 6.5C10 5 7 4.5 3 5v13c4-.5 7 0 9 1.5 2-1.5 5-2 9-1.5V5c-4-.5-7 0-9 1.5zM12 6.5v13"/>',
			'help'  => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .8-1 1.700M12 16.5h.01"/>',
			'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'star'  => '<path d="M12 3.5l2.600 5.3 5.900.9-4.3 4.100 1 5.800-5.200-2.700-5.200 2.700 1-5.800L3.5 9.700l5.900-.9z"/>',
		);
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( $paths[ $name ] ?? '' ) . '</svg>';
	}

	private static function human_time( string $gmt ): string {
		$ts = strtotime( $gmt . ' UTC' );
		/* translators: %s: time difference, e.g. "5 mins" */
		return $ts ? sprintf( __( '%s ago', 'checkoutchief' ), human_time_diff( $ts ) ) : '';
	}
}
