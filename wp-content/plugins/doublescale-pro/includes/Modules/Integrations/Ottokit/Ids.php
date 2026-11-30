<?php
/**
 * Reads a list of ids the way OttoKit sends them.
 *
 * A multi-select arrives as an array, a mapped field as "3,7" or "3".
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

defined( 'ABSPATH' ) || exit;

/**
 * Id list parsing.
 */
final class Ids {

	/**
	 * Most ids one request may name.
	 */
	public const MAX = 100;

	/**
	 * Unique positive integers, in the order given.
	 *
	 * @param mixed $value Array, JSON array text, comma separated string, or one id.
	 * @return int[]
	 */
	public static function parse( $value ): array {
		if ( is_string( $value ) && 0 === strpos( ltrim( $value ), '[' ) ) {
			// A multi-select mapped into a JSON body can arrive as '["4","7"]'.
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_string( $value ) ) {
			$value = explode( ',', $value );
		} elseif ( is_int( $value ) ) {
			$value = array( $value );
		} elseif ( ! is_array( $value ) ) {
			return array();
		}

		$ids = array();
		foreach ( $value as $item ) {
			if ( is_array( $item ) && isset( $item['value'] ) ) {
				$item = $item['value'];
			}
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$item = trim( (string) $item );
			if ( '' === $item || ! ctype_digit( $item ) ) {
				continue;
			}
			$id = (int) $item;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= self::MAX ) {
				break;
			}
		}

		return $ids;
	}
}
