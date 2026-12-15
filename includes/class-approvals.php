<?php
/**
 * Human approval for every change.
 *
 * A write tool never changes the store when the AI calls it. The call stores an approval request
 * and returns a link. The store owner approves in the in-chat approval card (MCP Apps hosts) or on
 * the approval page on this site, after seeing the exact changes. The change then runs, logged with
 * undo. The AI cannot approve on its own: the page needs a signed-in WordPress session and a nonce,
 * and the card needs a one-time secret that is kept out of the AI's context.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief;

use CheckoutChief\Oauth\Oauth_Server;
use CheckoutChief\Tools\Write_Tool;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- CheckoutChief's own tables (tokens, approvals, activity log). Results must be fresh; caching auth data would be unsafe.

final class Approvals {

	const TTL         = 30 * MINUTE_IN_SECONDS; // How long a request waits for a decision.
	const REPLAY      = 30 * MINUTE_IN_SECONDS; // How long the AI can fetch the result by calling again.
	const DENY_MEMORY = 5 * MINUTE_IN_SECONDS;  // How long a denial is reported before a new request is allowed.

	const PENDING = 'pending';
	const DONE    = 'done';
	const DENIED  = 'denied';
	const FAILED  = 'failed';
	const EXPIRED = 'expired';
	const RUNNING = 'running'; // Claimed by one approval submission while the change is applied.

	/** Key of the approval data in a tool result's _meta, read by the in-chat approval card. */
	const META_KEY = 'checkoutchief/approval';

	public static function url( string $approval_id ): string {
		return add_query_arg( 'id', rawurlencode( $approval_id ), home_url( '/checkoutchief/approve' ) );
	}

	/* ------------------------------------------------------------------
	 * Request (called by write tools)
	 * ------------------------------------------------------------------ */

	/**
	 * What happened to an earlier request for this exact call, if anything is worth reporting:
	 * still waiting, approved and applied (the result), or denied. Checked before the tool works
	 * out its changes, because after an approved change the store already has the new values.
	 */
	public static function outcome( Write_Tool $tool, array $args, array $ctx ): ?array {
		$row = self::latest( (int) $ctx['user_id'], (string) $ctx['client_id'], $tool->name(), self::hash( $tool->name(), $args ) );

		if ( $row ) {
			$row = self::expire_if_due( $row );
			$age = time() - strtotime( ( $row['decided_at'] ?: $row['created_at'] ) . ' UTC' );

			if ( self::PENDING === $row['status'] ) {
				return self::pending_reply( $row, ! empty( $ctx['ui'] ) );
			}
			if ( self::DONE === $row['status'] && $age < self::REPLAY ) {
				$result = json_decode( (string) $row['result'], true );
				return array(
					'status'  => 'done',
					'message' => 'The store owner approved this change and it has been applied. Do not call this tool again for the same change.',
				) + ( is_array( $result ) ? $result : array() );
			}
			if ( self::DENIED === $row['status'] && $age < self::DENY_MEMORY ) {
				return array(
					'status'  => 'denied',
					'message' => 'The store owner denied this change. Nothing was changed. Do not ask again unless the user asks for it.',
				);
			}
		}
		return null;
	}

	/**
	 * Creates a new approval request for a write call and returns the reply for the AI.
	 */
	public static function request( Write_Tool $tool, array $args, array $ctx, array $plan ): array {
		return self::pending_reply( self::create( $tool, $args, $ctx, $plan, self::hash( $tool->name(), $args ) ), ! empty( $ctx['ui'] ) );
	}

	private static function create( Write_Tool $tool, array $args, array $ctx, array $plan, string $hash ): array {
		global $wpdb;
		$preview = array(
			'label'   => $plan['label'],
			'changes' => $plan['changes'],
			'notes'   => $plan['notes'] ?? array(),
		);
		$log_id  = Audit_Log::record(
			array(
				'tool'        => $tool->name(),
				'args'        => $args,
				'user_id'     => (int) $ctx['user_id'],
				'client_id'   => (string) $ctx['client_id'],
				'status'      => Audit_Log::STATUS_AWAITING,
				'summary'     => 'Waiting for approval: ' . $plan['label'],
				'object_type' => $plan['object_type'],
				'object_id'   => $plan['object_id'],
			)
		);
		$row     = array(
			'approval_id' => wp_generate_uuid4(),
			'tool'        => $tool->name(),
			'args'        => wp_json_encode( $args ),
			'args_hash'   => $hash,
			'user_id'     => (int) $ctx['user_id'],
			'client_id'   => (string) $ctx['client_id'],
			'preview'     => wp_json_encode( $preview ),
			'status'      => self::PENDING,
			'log_id'      => $log_id,
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + self::TTL ),
		);
		$wpdb->insert( Install::table( 'approvals' ), $row );
		return self::find( $row['approval_id'] ) ?? $row;
	}

	/**
	 * The reply for a pending request. With $card, the AI app can show the in-chat approval card:
	 * a fresh one-time secret goes into the result's _meta, which MCP Apps hosts pass to the card
	 * and keep out of the AI's context. Only the card can then approve, through an app-only tool.
	 */
	private static function pending_reply( array $row, bool $card = false ): array {
		$preview = (array) json_decode( (string) $row['preview'], true );
		$url     = self::url( $row['approval_id'] );
		$reply   = array(
			'status'       => 'approval_required',
			'message'      => ( $card
				? 'Nothing has been changed yet. The store owner must approve this change. An approval card with Approve and Deny buttons is shown to the user in this chat; they can also open this link: ' . $url
				: 'Nothing has been changed yet. The store owner must approve this change on their WordPress site. Show the user this link and ask them to open it: ' . $url )
				. ' . When they approve, the change is applied right away. After they say they approved, call this tool again with exactly the same arguments to get the result. Do not say the change is done before that. You cannot approve it yourself.',
			'approval_url' => $url,
			'expires_at'   => get_date_from_gmt( $row['expires_at'], 'Y-m-d H:i' ),
			'target'       => $preview['label'] ?? '',
			'changes'      => $preview['changes'] ?? array(),
			'notes'        => $preview['notes'] ?? array(),
		);

		if ( $card ) {
			global $wpdb;
			$secret = bin2hex( random_bytes( 24 ) );
			$wpdb->update( Install::table( 'approvals' ), array( 'card_secret_hash' => hash( 'sha256', $secret ) ), array( 'approval_id' => $row['approval_id'] ) );
			$reply['_meta'] = array(
				self::META_KEY => array(
					'id'          => $row['approval_id'],
					'status'      => 'pending',
					'secret'      => $secret,
					'label'       => $preview['label'] ?? '',
					'changes'     => $preview['changes'] ?? array(),
					'notes'       => $preview['notes'] ?? array(),
					'expires_at'  => get_date_from_gmt( $row['expires_at'], get_option( 'time_format' ) ),
					'approve_url' => $url,
				),
			);
		}
		return $reply;
	}

	/**
	 * A decision from the in-chat approval card (the app-only tool). Same rules as the approval
	 * page: same connection and user, still pending, read-only mode and capabilities respected.
	 *
	 * @param array $ctx {user_id, client_id} of the authenticated connection making the call.
	 * @return array{ok: bool, status: string, message: string}
	 */
	public static function decide_from_card( array $ctx, string $approval_id, string $secret, bool $approve ): array {
		$row = preg_match( '/^[0-9a-f-]{36}$/', $approval_id ) ? self::find( $approval_id ) : null;
		if ( ! $row || (int) $row['user_id'] !== (int) $ctx['user_id'] || (string) $row['client_id'] !== (string) $ctx['client_id'] ) {
			return array( 'ok' => false, 'status' => 'unknown', 'message' => 'This approval request was not found for this connection.' );
		}
		if ( '' === (string) $row['card_secret_hash'] || ! hash_equals( (string) $row['card_secret_hash'], hash( 'sha256', $secret ) ) ) {
			return array( 'ok' => false, 'status' => 'refused', 'message' => 'This approval card is out of date. Use the newest card or the approval link.' );
		}
		$row = self::expire_if_due( $row );
		if ( self::PENDING !== $row['status'] ) {
			return array( 'ok' => false, 'status' => (string) $row['status'], 'message' => 'This request was already decided or has expired.' );
		}

		// The card secret works once: clear it before acting.
		global $wpdb;
		$wpdb->update( Install::table( 'approvals' ), array( 'card_secret_hash' => null ), array( 'approval_id' => $row['approval_id'] ) );

		if ( ! $approve ) {
			self::deny( $row );
			return array( 'ok' => true, 'status' => self::DENIED, 'message' => 'Denied. Nothing was changed.' );
		}

		$tool = Plugin::instance()->tools()->get( (string) $row['tool'] );
		if ( ! $tool instanceof Write_Tool ) {
			return array( 'ok' => false, 'status' => 'unknown', 'message' => 'This change can no longer be made.' );
		}
		$row    = self::approve( $row, $tool );
		$result = (array) json_decode( (string) $row['result'], true );
		if ( self::DONE === $row['status'] ) {
			return array( 'ok' => true, 'status' => self::DONE, 'message' => (string) ( $result['summary'] ?? 'Change applied.' ) );
		}
		return array( 'ok' => false, 'status' => (string) $row['status'], 'message' => (string) ( $result['error'] ?? 'The change was not applied.' ) );
	}

	/* ------------------------------------------------------------------
	 * Approval page (/checkoutchief/approve?id=...)
	 * ------------------------------------------------------------------ */

	public static function handle_page(): void {
		$id  = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$row = preg_match( '/^[0-9a-f-]{36}$/', $id ) ? self::find( $id ) : null;
		if ( ! $row ) {
			Front_Page::message( __( 'Request not found', 'checkoutchief' ), __( 'This approval link is not valid. Ask the AI to make the change again.', 'checkoutchief' ), 404 );
		}

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
		if ( get_current_user_id() !== (int) $row['user_id'] ) {
			$owner = get_userdata( (int) $row['user_id'] );
			Front_Page::message(
				__( 'Sign in as the right user', 'checkoutchief' ),
				/* translators: %s: user display name */
				sprintf( __( 'This request was made through the connection of %s. Sign in as that user to review it.', 'checkoutchief' ), $owner ? $owner->display_name : '#' . $row['user_id'] ),
				403
			);
		}

		$row  = self::expire_if_due( $row );
		$tool = Plugin::instance()->tools()->get( (string) $row['tool'] );

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) && self::PENDING === $row['status'] ) {
			check_admin_referer( 'checkoutchief_approve_' . $row['approval_id'] );
			$row = isset( $_POST['approve'] ) && $tool instanceof Write_Tool ? self::approve( $row, $tool ) : self::deny( $row );
		}

		self::render( $row, $tool );
	}

	private static function approve( array $row, Write_Tool $tool ): array {
		if ( ! Tools\Tool_Registry::is_enabled( $tool->name() ) ) {
			return self::decide( $row, self::FAILED, array( 'error' => __( 'This tool is turned off on the Tools page, so the change was not made.', 'checkoutchief' ) ) );
		}
		if ( Settings::get( 'read_only_mode' ) ) {
			return self::decide( $row, self::FAILED, array( 'error' => __( 'Read-only mode is on, so no changes can be made. Turn it off in CheckoutChief settings first.', 'checkoutchief' ) ) );
		}
		if ( ! current_user_can( $tool->capability() ) ) {
			return self::decide( $row, self::FAILED, array( 'error' => __( 'Your account is not allowed to make this change.', 'checkoutchief' ) ) );
		}

		// Claim the request so a double submit can never apply the change twice.
		if ( ! self::transition( $row, self::PENDING, self::RUNNING ) ) {
			return self::find( $row['approval_id'] ) ?? $row;
		}

		$preview = (array) json_decode( (string) $row['preview'], true );
		$result  = $tool->apply_approved(
			(array) json_decode( (string) $row['args'], true ),
			array(
				'user_id'   => (int) $row['user_id'],
				'client_id' => (string) $row['client_id'],
			),
			(array) ( $preview['changes'] ?? array() )
		);

		if ( is_wp_error( $result ) ) {
			Audit_Log::set_status( (int) $row['log_id'], Audit_Log::STATUS_ERROR, 'Approved but not applied: ' . $result->get_error_message() );
			return self::decide( $row, self::FAILED, array( 'error' => $result->get_error_message() ), self::RUNNING );
		}

		Audit_Log::set_status( (int) $row['log_id'], Audit_Log::STATUS_APPROVED, 'Approved: ' . ( $preview['label'] ?? '' ) );
		return self::decide( $row, self::DONE, $result, self::RUNNING );
	}

	private static function deny( array $row ): array {
		$preview = (array) json_decode( (string) $row['preview'], true );
		Audit_Log::set_status( (int) $row['log_id'], Audit_Log::STATUS_DENIED, 'Denied by the store owner: ' . ( $preview['label'] ?? '' ) );
		return self::decide( $row, self::DENIED );
	}

	private static function render( array $row, $tool ): void {
		$preview = (array) json_decode( (string) $row['preview'], true );
		$client  = Oauth_Server::get_client( (string) $row['client_id'] );
		$app     = $client ? $client['client_name'] : __( 'An AI app', 'checkoutchief' );
		$result  = (array) json_decode( (string) $row['result'], true );

		Front_Page::open( __( 'Approve a change', 'checkoutchief' ) );

		switch ( $row['status'] ) {
			case self::DONE:
				echo '<h1>' . esc_html__( 'Change applied', 'checkoutchief' ) . '</h1>';
				echo '<div class="status ok">' . esc_html( (string) ( $result['summary'] ?? '' ) ) . '</div>';
				/* translators: %s: AI app name */
				echo '<p class="lead">' . esc_html( sprintf( __( 'You can go back to %s now. You can undo this change from the CheckoutChief activity page.', 'checkoutchief' ), $app ) ) . '</p>';
				echo '<div class="actions"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=checkoutchief-activity' ) ) . '">' . esc_html__( 'Open activity', 'checkoutchief' ) . '</a></div>';
				break;

			case self::DENIED:
				echo '<h1>' . esc_html__( 'Change denied', 'checkoutchief' ) . '</h1>';
				/* translators: %s: AI app name */
				echo '<p class="lead">' . esc_html( sprintf( __( 'Nothing was changed. You can go back to %s now.', 'checkoutchief' ), $app ) ) . '</p>';
				break;

			case self::FAILED:
				echo '<h1>' . esc_html__( 'The change was not applied', 'checkoutchief' ) . '</h1>';
				echo '<div class="status bad">' . esc_html( (string) ( $result['error'] ?? __( 'Something went wrong.', 'checkoutchief' ) ) ) . '</div>';
				echo '<p class="lead">' . esc_html__( 'Nothing was changed. Ask the AI to try again.', 'checkoutchief' ) . '</p>';
				break;

			case self::EXPIRED:
				echo '<h1>' . esc_html__( 'This request has expired', 'checkoutchief' ) . '</h1>';
				echo '<p class="lead">' . esc_html__( 'Requests wait 30 minutes for a decision. Nothing was changed. Ask the AI to make the change again.', 'checkoutchief' ) . '</p>';
				break;

			default:
				echo '<h1>' . esc_html__( 'Approve this change?', 'checkoutchief' ) . '</h1>';
				/* translators: %s: AI app name */
				echo '<p class="lead">' . esc_html( sprintf( __( '%s wants to make this change in your store. Nothing changes until you approve.', 'checkoutchief' ), $app ) ) . '</p>';
				echo '<p class="target">' . esc_html( (string) ( $preview['label'] ?? '' ) ) . '</p>';
				echo '<table><thead><tr><th>' . esc_html__( 'Field', 'checkoutchief' ) . '</th><th>' . esc_html__( 'Now', 'checkoutchief' ) . '</th><th>' . esc_html__( 'After', 'checkoutchief' ) . '</th></tr></thead><tbody>';
				foreach ( (array) ( $preview['changes'] ?? array() ) as $field => $change ) {
					printf(
						'<tr><td>%1$s</td><td class="from">%2$s</td><td class="to">%3$s</td></tr>',
						esc_html( ucfirst( str_replace( '_', ' ', (string) $field ) ) ),
						esc_html( self::show( $change['from'] ?? null ) ),
						esc_html( self::show( $change['to'] ?? null ) )
					);
				}
				echo '</tbody></table>';
				if ( ! empty( $preview['notes'] ) ) {
					echo '<ul class="notes">';
					foreach ( (array) $preview['notes'] as $note ) {
						echo '<li>' . esc_html( (string) $note ) . '</li>';
					}
					echo '</ul>';
				}
				/* translators: %s: time */
				echo '<p class="meta">' . esc_html( sprintf( __( 'This request expires at %s.', 'checkoutchief' ), get_date_from_gmt( $row['expires_at'], get_option( 'time_format' ) ) ) ) . '</p>';
				echo '<form method="post">';
				wp_nonce_field( 'checkoutchief_approve_' . $row['approval_id'] );
				echo '<div class="actions"><button type="submit" name="deny" value="1" class="danger">' . esc_html__( 'Deny', 'checkoutchief' ) . '</button>';
				echo '<button type="submit" name="approve" value="1" class="primary">' . esc_html__( 'Approve and apply', 'checkoutchief' ) . '</button></div>';
				echo '</form>';
		}

		Front_Page::close();
		exit;
	}

	private static function show( $value ): string {
		if ( null === $value || '' === $value ) {
			return '—';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}

	/* ------------------------------------------------------------------
	 * Admin listing
	 * ------------------------------------------------------------------ */

	/**
	 * Pending requests, newest first.
	 */
	public static function pending( int $limit = 20 ): array {
		global $wpdb;
		$table = Install::table( 'approvals' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = %s AND expires_at > %s ORDER BY id DESC LIMIT %d", $table, self::PENDING, gmdate( 'Y-m-d H:i:s' ), $limit ), ARRAY_A );
		return array_map(
			static function ( $row ) {
				$row['preview_data'] = (array) json_decode( (string) $row['preview'], true );
				return $row;
			},
			$rows ?: array()
		);
	}

	public static function cleanup( int $days ): void {
		global $wpdb;
		$table = Install::table( 'approvals' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created_at < %s", $table, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	/* ------------------------------------------------------------------
	 * Storage helpers
	 * ------------------------------------------------------------------ */

	private static function hash( string $tool, array $args ): string {
		ksort( $args );
		return hash( 'sha256', $tool . '|' . wp_json_encode( $args ) );
	}

	public static function find( string $approval_id ): ?array {
		global $wpdb;
		$table = Install::table( 'approvals' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE approval_id = %s", $table, $approval_id ), ARRAY_A );
		return $row ?: null;
	}

	private static function latest( int $user_id, string $client_id, string $tool, string $hash ): ?array {
		global $wpdb;
		$table = Install::table( 'approvals' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE user_id = %d AND client_id = %s AND tool = %s AND args_hash = %s ORDER BY id DESC LIMIT 1", $table, $user_id, $client_id, $tool, $hash ), ARRAY_A );
		return $row ?: null;
	}

	private static function expire_if_due( array $row ): array {
		if ( self::PENDING === $row['status'] && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			Audit_Log::set_status( (int) $row['log_id'], Audit_Log::STATUS_EXPIRED, 'Approval request expired' );
			return self::decide( $row, self::EXPIRED );
		}
		return $row;
	}

	/**
	 * Moves a request from one status to the next. Only one writer can win the move.
	 */
	private static function transition( array $row, string $from, string $to ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->update(
			Install::table( 'approvals' ),
			array( 'status' => $to ),
			array(
				'approval_id' => $row['approval_id'],
				'status'      => $from,
			)
		);
	}

	/**
	 * Moves a request to its final status (from pending, or from running after an approval).
	 */
	private static function decide( array $row, string $status, ?array $result = null, string $from = self::PENDING ): array {
		global $wpdb;
		$wpdb->update(
			Install::table( 'approvals' ),
			array(
				'status'     => $status,
				'result'     => null === $result ? null : wp_json_encode( $result ),
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'approval_id' => $row['approval_id'],
				'status'      => $from,
			)
		);
		return self::find( $row['approval_id'] ) ?? $row;
	}
}
