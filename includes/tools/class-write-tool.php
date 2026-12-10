<?php
/**
 * Base class for tools that change the store.
 *
 * The AI can never apply a change by itself. Calling a write tool works out the changes and
 * creates an approval request (see Approvals). Only when the store owner approves on the
 * approval page does apply_approved() run, logged with undo data.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

use CheckoutChief\Approvals;
use CheckoutChief\Audit_Log;

defined( 'ABSPATH' ) || exit;

abstract class Write_Tool extends Tool {

	public function is_write(): bool {
		return true;
	}

	/**
	 * Works out what would change. Must not modify anything.
	 *
	 * @return array|\WP_Error {object_type, object_id, label, changes: array<field, array{from, to}>, notes?: string[]}
	 */
	abstract protected function plan( array $args );

	/**
	 * Applies the plan.
	 *
	 * @return array|\WP_Error {result: array, undo_data?: array, summary: string}
	 */
	abstract protected function apply( array $plan, array $args, array $ctx );

	/**
	 * A tool call from the AI: validate, preview, and ask the store owner for approval.
	 */
	protected function execute( array $args, array $ctx ) {
		$outcome = Approvals::outcome( $this, $args, $ctx );
		if ( null !== $outcome ) {
			return $outcome;
		}

		$plan = $this->plan( $args );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( empty( $plan['changes'] ) ) {
			return new \WP_Error( 'checkoutchief_no_changes', 'Nothing would change: the new values are the same as the current ones.' );
		}
		return Approvals::request( $this, $args, $ctx, $plan );
	}

	/**
	 * Runs an approved change. Called only from the approval page, after a signed-in human approved.
	 *
	 * @param array $args             Arguments stored with the approval request.
	 * @param array $ctx              {user_id, client_id} of the connection that asked.
	 * @param array $approved_changes The changes the human saw and approved.
	 * @return array|\WP_Error {summary, activity_id, can_undo, changes, result}
	 */
	public function apply_approved( array $args, array $ctx, array $approved_changes ) {
		$plan = $this->plan( $args );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		// If the store changed since the request (someone edited the product, the order moved on),
		// the approved preview no longer describes what would happen. Refuse instead of guessing.
		if ( wp_json_encode( $plan['changes'] ) !== wp_json_encode( $approved_changes ) ) {
			return new \WP_Error( 'checkoutchief_changed', __( 'The store changed after the AI asked, so this request no longer shows what would happen.', 'checkoutchief' ) );
		}

		$applied = $this->apply( $plan, $args, $ctx );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$log_id = Audit_Log::record(
			array(
				'tool'        => $this->name(),
				'args'        => $args,
				'user_id'     => (int) $ctx['user_id'],
				'client_id'   => (string) $ctx['client_id'],
				'status'      => Audit_Log::STATUS_OK,
				'summary'     => $applied['summary'],
				'object_type' => $plan['object_type'],
				'object_id'   => $plan['object_id'],
				'undo_data'   => $applied['undo_data'] ?? null,
			)
		);

		return array(
			'summary'     => $applied['summary'],
			'changes'     => $plan['changes'],
			'can_undo'    => ! empty( $applied['undo_data'] ),
			'activity_id' => $log_id,
			'result'      => $applied['result'],
		);
	}
}
