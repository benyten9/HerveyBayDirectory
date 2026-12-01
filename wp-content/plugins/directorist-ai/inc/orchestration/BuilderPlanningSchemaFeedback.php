<?php
/**
 * Bounded insert-schema feedback for a rejected builder proposal.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Orchestration;

use DirectoristAIPro\Builder\BuilderPlanningPolicyRegistry;
use DirectoristAIPro\Validation\ContractException;
use DirectoristAIPro\Validation\JsonDecoder;

/**
 * Failure-only advisory projection. It re-runs the same frozen insert-attribute
 * validation on a proposal the server already rejected and names, per rejected
 * node, the registered component and the declared schema facts that failed.
 * It never returns submitted values, never changes validation, and withholds
 * schema details for components that have private controls.
 */
final class BuilderPlanningSchemaFeedback {
	private const MAX_ENTRIES = 4;
	private const MAX_CHANGES = 16;
	private const MAX_NODES   = 400;

	/**
	 * Explain rejected inserted node attributes against installed policies.
	 *
	 * @param string                        $input_json Original rejected builder.draft_propose input.
	 * @param BuilderPlanningPolicyRegistry $policies Frozen installed planning policies.
	 * @return array At most four entries: node path, component and declared-schema feedback.
	 */
	public static function explain( string $input_json, BuilderPlanningPolicyRegistry $policies ): array {
		try {
			$input = ( new JsonDecoder( 1048576, 48 ) )->decode( $input_json );
		} catch ( \Throwable $error ) {
			return array();
		}
		if ( ! $input instanceof \stdClass || ! is_array( $input->changes ?? null ) || ! array_is_list( $input->changes ) ) {
			return array();
		}
		$result = array();
		foreach ( array_slice( $input->changes, 0, self::MAX_CHANGES ) as $change_index => $change ) {
			$nodes = $change instanceof \stdClass && 'insert' === ( $change->op ?? null ) && ( $change->subtree ?? null ) instanceof \stdClass ? ( $change->subtree->nodes ?? null ) : null;
			if ( ! is_array( $nodes ) || ! array_is_list( $nodes ) ) {
				continue;
			}
			foreach ( array_slice( $nodes, 0, self::MAX_NODES ) as $node_index => $node ) {
				$entry = self::node( $node, $policies );
				if ( null === $entry ) {
					continue;
				}
				$result[] = array_merge( array( 'path' => '/changes/' . $change_index . '/subtree/nodes/' . $node_index . '/attributes' ), $entry );
				if ( count( $result ) >= self::MAX_ENTRIES ) {
					return $result;
				}
			}
		}
		return $result;
	}

	/**
	 * Explain one node only when its own registered insert validation fails.
	 *
	 * @param mixed                         $node Untrusted proposal node.
	 * @param BuilderPlanningPolicyRegistry $policies Frozen installed planning policies.
	 * @return array|null Fixed-key feedback, or null when the node is valid or unknown.
	 */
	private static function node( $node, BuilderPlanningPolicyRegistry $policies ): ?array {
		if ( ! $node instanceof \stdClass || ! is_string( $node->provider_id ?? null ) || ! is_string( $node->native_id ?? null ) || ! ( $node->attributes ?? null ) instanceof \stdClass ) {
			return null;
		}
		try {
			$policy = $policies->component( $node->provider_id, $node->native_id );
		} catch ( \Throwable $error ) {
			return null;
		}
		if ( null === $policy ) {
			return null;
		}
		try {
			$policies->validate_insert( $policy, $node->attributes );
			return null;
		} catch ( ContractException $error ) {
			if ( 'invalid_input' !== $error->error_code() ) {
				return null;
			}
		}
		// Identity comes from the registered policy, never from the submitted node.
		$entry  = array(
			'provider_id' => $policy->provider_id,
			'native_id'   => $policy->native_id,
		);
		$schema = $policy->insert_attributes_schema;
		if ( ! isset( $schema->type ) && isset( $schema->not ) ) {
			$entry['insertable'] = false;
			return $entry;
		}
		foreach ( $policy->controls as $control ) {
			if ( true === ( $control->private ?? null ) ) {
				// The inspection withholds this insert schema; so does its feedback.
				return $entry;
			}
		}
		$entry['schema_feedback'] = BuilderFactorySchemaFeedback::explain( $node->attributes, $schema );
		return $entry;
	}
}
