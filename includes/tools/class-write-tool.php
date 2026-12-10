<?php
/**
 * Base class for tools that change the store.
 *
 * Every write runs in two steps: without confirm=true the tool only returns a preview of the
 * changes; with confirm=true it applies them, logs them, and stores what is needed to undo.
 *
 * @package CheckoutChief
 */

namespace CheckoutChief\Tools;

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

	public function input_schema(): array {
		$schema                             = parent::input_schema();
		$schema['properties']               = (array) $schema['properties'];
		$schema['properties']['confirm']    = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Leave false first to get a preview. Set to true only after the user has seen the preview and agreed.',
		);
		return $schema;
	}

	protected function validate( array $args ) {
		$confirm = $args['confirm'] ?? false;
		unset( $args['confirm'] );
		$out = parent::validate( $args );
		if ( ! is_wp_error( $out ) ) {
			$out['confirm'] = filter_var( $confirm, FILTER_VALIDATE_BOOLEAN );
		}
		return $out;
	}

	protected function execute( array $args, array $ctx ) {
		$plan = $this->plan( $args );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( empty( $plan['changes'] ) ) {
			return new \WP_Error( 'checkoutchief_no_changes', 'Nothing would change: the new values are the same as the current ones.' );
		}

		$log = array(
			'tool'        => $this->name(),
			'args'        => $args,
			'user_id'     => $ctx['user_id'],
			'client_id'   => $ctx['client_id'],
			'object_type' => $plan['object_type'],
			'object_id'   => $plan['object_id'],
		);

		if ( empty( $args['confirm'] ) ) {
			Audit_Log::record( $log + array( 'status' => Audit_Log::STATUS_PREVIEW, 'summary' => 'Preview: ' . $plan['label'] ) );
			return array(
				'status'  => 'preview',
				'message' => 'Nothing has been changed yet. Show these changes to the user. If they agree, call this tool again with the same arguments and confirm=true.',
				'target'  => $plan['label'],
				'changes' => $plan['changes'],
				'notes'   => $plan['notes'] ?? array(),
			);
		}

		$applied = $this->apply( $plan, $args, $ctx );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$log_id = Audit_Log::record(
			$log + array(
				'status'    => Audit_Log::STATUS_OK,
				'summary'   => $applied['summary'],
				'undo_data' => $applied['undo_data'] ?? null,
			)
		);

		return array(
			'status'      => 'done',
			'message'     => $applied['summary'],
			'changes'     => $plan['changes'],
			'can_undo'    => ! empty( $applied['undo_data'] ),
			'activity_id' => $log_id,
			'result'      => $applied['result'],
		);
	}
}
