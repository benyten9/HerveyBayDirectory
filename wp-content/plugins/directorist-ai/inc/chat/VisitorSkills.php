<?php
/** Small versioned skill packs selected deterministically for the visitor answer writer.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Chat;
// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.VariableComment -- Closed internal selector.

/** Packs add rules and worked examples; they never grant authority. */
final class VisitorSkills {
	private const MAX_PACKS = 2;
	private const MAX_BYTES = 2600;
	private const ORDER     = array( 'missing-fact', 'comparison', 'broad-search' );

	/**
	 * Selects up to two packs for a writer call.
	 *
	 * @param array $facts Frozen evidence facts of the delivery (VisitorReply::facts).
	 */
	public static function select( string $task, array $facts ): array {
		$unknown = array();
		$cards   = 0;
		foreach ( $facts as $fact ) {
			$fact  = (array) $fact; // Stored deliveries decode facts as objects.
			$value = $fact['value'] ?? null;
			$value = is_object( $value ) ? (array) $value : $value;
			if ( is_array( $value ) && 'unknown' === ( $value['state'] ?? null ) && 0 === strpos( (string) ( $fact['subject'] ?? '' ), 'listing:' ) ) {
				$unknown[ (string) ( $fact['field'] ?? '' ) ] = true;
			}
			if ( 'search' === ( $fact['subject'] ?? null ) && 'displayed_listings' === ( $fact['field'] ?? null ) ) {
				$cards = (int) $value;
			}
		}
		$signals = array(
			'unknown_fact' => (bool) $unknown,
			'multi_result' => $cards >= 2,
		);
		$packs   = array();
		foreach ( self::ORDER as $id ) {
			$pack = self::load( $id );
			if ( null === $pack || ! in_array( $task, $pack['applies']['tasks'], true ) ) {
				continue;
			}
			$signal = $pack['applies']['signal'] ?? null;
			if ( null !== $signal && empty( $signals[ $signal ] ) ) {
				continue;
			}
			if ( 'missing-fact' === $id ) {
				$pack['unknown_fields'] = array_slice( array_keys( $unknown ), 0, 12 );
			}
			unset( $pack['applies'] );
			$packs[] = $pack;
			if ( count( $packs ) >= self::MAX_PACKS ) {
				break;
			}
		}
		// Examples are the first thing to give up when the budget is tight.
		while ( $packs && strlen( (string) json_encode( $packs, JSON_UNESCAPED_UNICODE ) ) > self::MAX_BYTES ) {
			$trimmed = false;
			foreach ( array_reverse( array_keys( $packs ) ) as $key ) {
				if ( count( $packs[ $key ]['examples'] ?? array() ) > 1 ) {
					array_pop( $packs[ $key ]['examples'] );
					$trimmed = true;
					break;
				}
			}
			if ( ! $trimmed ) {
				array_pop( $packs );
			}
		}
		return $packs;
	}

	private static function load( string $id ): ?array {
		$path = __DIR__ . '/skills/' . $id . '.json';
		$raw  = is_readable( $path ) ? file_get_contents( $path ) : false;
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $data ) && 1 === ( $data['version'] ?? null ) && isset( $data['applies']['tasks'] ) ? $data : null;
	}
}
