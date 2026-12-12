<?php
/**
 * Change the text inside a stored value without breaking its format.
 *
 * A database cell or option can be plain text, a PHP-serialized value or
 * JSON, and those can nest. The walker opens each layer, hands every text
 * leaf to a callback, and only re-encodes a layer when something in it
 * changed — so serialized lengths stay right and untouched values stay
 * byte-for-byte the same.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Support
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Support;

defined( 'ABSPATH' ) || exit;

final class ValueWalker {

	private const MAX_DEPTH = 12;

	/**
	 * @param string   $raw Stored value.
	 * @param callable $fn  function( string $leaf ): string.
	 * @return string
	 */
	public static function map( string $raw, callable $fn ): string {
		return self::map_string( $raw, $fn, 0 );
	}

	/**
	 * @param string   $raw   Value.
	 * @param callable $fn    Callback.
	 * @param int      $depth Nesting depth.
	 */
	private static function map_string( string $raw, callable $fn, int $depth ): string {
		if ( $depth > self::MAX_DEPTH || '' === $raw ) {
			return $raw;
		}

		$first = $raw[0];

		// PHP-serialized arrays and strings.
		if ( ( 'a' === $first || 's' === $first ) && is_serialized( $raw ) ) {
			$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			if ( false !== $value || 'b:0;' === $raw ) {
				$changed = false;
				$next    = self::map_value( $value, $fn, $depth + 1, $changed );
				return $changed ? serialize( $next ) : $raw; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		}

		// JSON objects and arrays.
		if ( '{' === $first || '[' === $first ) {
			$value = json_decode( $raw, true );
			if ( is_array( $value ) && JSON_ERROR_NONE === json_last_error() ) {
				$changed = false;
				$next    = self::map_value( $value, $fn, $depth + 1, $changed );
				if ( ! $changed ) {
					return $raw;
				}
				$flags = 0;
				if ( false === strpos( $raw, '\\/' ) ) {
					$flags |= JSON_UNESCAPED_SLASHES;
				}
				if ( false === strpos( $raw, '\\u' ) ) {
					$flags |= JSON_UNESCAPED_UNICODE;
				}
				// An empty PHP array came from either [] or {}: keep objects objects.
				$encoded = wp_json_encode( self::restore_empty_objects( $next, json_decode( $raw ) ), $flags );
				return false === $encoded ? $raw : $encoded;
			}
		}

		return (string) $fn( $raw );
	}

	/**
	 * @param mixed    $value   Decoded value.
	 * @param callable $fn      Callback.
	 * @param int      $depth   Depth.
	 * @param bool     $changed Set when anything changed.
	 * @return mixed
	 */
	private static function map_value( $value, callable $fn, int $depth, bool &$changed ) {
		if ( is_string( $value ) ) {
			$next = self::map_string( $value, $fn, $depth );
			if ( $next !== $value ) {
				$changed = true;
			}
			return $next;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::map_value( $item, $fn, $depth, $changed );
			}
		}
		return $value;
	}

	/**
	 * json_decode( ..., true ) turns {} into [] — put the objects back from
	 * the object-mode decode of the same text.
	 *
	 * @param mixed $assoc  Associative decode (changed).
	 * @param mixed $object Object decode (original shape).
	 * @return mixed
	 */
	private static function restore_empty_objects( $assoc, $object ) {
		if ( is_array( $assoc ) && $object instanceof \stdClass ) {
			if ( array() === $assoc ) {
				return new \stdClass();
			}
			foreach ( $assoc as $key => $item ) {
				$assoc[ $key ] = self::restore_empty_objects( $item, $object->{$key} ?? null );
			}
			return (object) $assoc;
		}
		if ( is_array( $assoc ) && is_array( $object ) ) {
			foreach ( $assoc as $key => $item ) {
				$assoc[ $key ] = self::restore_empty_objects( $item, $object[ $key ] ?? null );
			}
		}
		return $assoc;
	}

	/**
	 * Replace addresses in a text leaf, including their JSON-escaped form.
	 *
	 * @param string                $leaf  Text.
	 * One pass, longest match first (strtr), so a new address that contains
	 * an old one (example.com → example.com/crm) is never replaced twice.
	 *
	 * @param string                $leaf  Text.
	 * @param array<string, string> $pairs Old => new.
	 */
	public static function replace_addresses( string $leaf, array $pairs ): string {
		$map = self::address_map( $pairs );
		if ( array() === $map ) {
			return $leaf;
		}
		foreach ( $map as $old => $new ) {
			if ( false !== strpos( $leaf, (string) $old ) ) {
				return strtr( $leaf, $map );
			}
		}
		return $leaf;
	}

	/**
	 * @param array<string, string> $pairs Old => new.
	 * @return array<string, string> With JSON-escaped forms added.
	 */
	private static function address_map( array $pairs ): array {
		static $cache = array();
		$key = md5( (string) wp_json_encode( $pairs ) );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$map = array();
		foreach ( $pairs as $old => $new ) {
			$old = (string) $old;
			$new = (string) $new;
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$map[ $old ] = $new;
			$old_escaped = str_replace( '/', '\\/', $old );
			if ( $old_escaped !== $old ) {
				$map[ $old_escaped ] = str_replace( '/', '\\/', $new );
			}
		}
		$cache[ $key ] = $map;
		return $map;
	}
}
