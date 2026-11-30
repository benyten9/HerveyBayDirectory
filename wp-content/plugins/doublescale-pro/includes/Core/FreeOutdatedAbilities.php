<?php
/**
 * Pro's AI assistant tools while DoubleScale (free) is older than Pro needs.
 *
 * Pro keeps running next to an older free (see doublescale_pro_is_free_outdated()),
 * but its tools are built on free's newer ability helpers (AbilityInput::length(),
 * AbilityResult::HIDDEN_RECORD, DraftThrottle, SafeHtml…). Called on an older
 * free they would fail with an internal error. Instead they stay listed and
 * every call answers that free needs an update. Free's own tools are left as
 * they are.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Core;

defined( 'ABSPATH' ) || exit;

/**
 * FreeOutdatedAbilities class.
 */
final class FreeOutdatedAbilities {

	/** Error code every call answers with. */
	public const CODE = 'doublescale_free_outdated';

	/**
	 * Swap Pro's tool callbacks for the update answer when free is too old.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter(
			'doublescale_ability_definitions',
			static function ( $definitions ) {
				if ( ! is_array( $definitions ) || ! function_exists( 'doublescale_pro_is_free_outdated' ) || ! doublescale_pro_is_free_outdated() ) {
					return $definitions;
				}
				return self::answer_update( $definitions );
			},
			// After every other filter, so tools Pro adds through it are covered.
			PHP_INT_MAX
		);
	}

	/**
	 * Pro's tools answer "update free"; every other tool is unchanged.
	 *
	 * @param array<string, array<string, mixed>> $definitions Name => definition.
	 * @return array<string, array<string, mixed>>
	 */
	public static function answer_update( array $definitions ): array {
		foreach ( $definitions as $name => $definition ) {
			$callback = $definition['execute_callback'] ?? null;
			$class    = is_array( $callback ) && isset( $callback[0] ) ? ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) : '';
			if ( 0 !== strpos( ltrim( $class, '\\' ), 'DoubleScale\\Pro\\' ) ) {
				continue;
			}
			$definitions[ $name ]['execute_callback'] = array( self::class, 'update_free' );
		}
		return $definitions;
	}

	/**
	 * Every call: update DoubleScale (free).
	 *
	 * @param mixed $input Ignored.
	 * @return \WP_Error
	 */
	public static function update_free( $input = null ): \WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- ability callback signature.
		return new \WP_Error(
			self::CODE,
			sprintf(
				/* translators: 1: required free version, 2: installed free version. */
				__( 'This tool needs DoubleScale (free) %1$s or newer; this site has %2$s. Ask the site administrator to update DoubleScale (free) under Plugins. Nothing was changed.', 'doublescale' ),
				defined( 'DOUBLESCALE_PRO_MIN_FREE_VERSION' ) ? DOUBLESCALE_PRO_MIN_FREE_VERSION : '',
				function_exists( 'doublescale_pro_get_free_version' ) ? (string) doublescale_pro_get_free_version() : ''
			),
			array( 'status' => 409 )
		);
	}
}
