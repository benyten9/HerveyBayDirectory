<?php
/**
 * Price range choices configured for a directory's native pricing field.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Directory;

// phpcs:disable Squiz.Commenting.FunctionComment -- Closed native adapter contract.
/** Directorist 8.12.1+ lets each directory define its own ranges; older cores have four fixed values. */
final class PriceRangeChoices {

	public const LEGACY_VALUES = array( 'skimming', 'moderate', 'economy', 'bellow_economy' );

	/** Detect the capability, never a version string. */
	public static function native(): bool {
		return class_exists( '\Directorist\Price_Ranges' );
	}

	/** Fixed labels of the four values every earlier core stored. */
	public static function legacy_labels(): array {
		return array(
			'skimming'       => __( 'Ultra High', 'directorist-ai' ),
			'moderate'       => __( 'Moderate', 'directorist-ai' ),
			'economy'        => __( 'Economy', 'directorist-ai' ),
			'bellow_economy' => __( 'Cheap', 'directorist-ai' ),
		);
	}

	/**
	 * Current choices for the pricing field props, in the field's own order.
	 *
	 * @param array $props Native pricing field settings.
	 * @return array Rows of value, label and deprecated (values core still maps to this one).
	 */
	public static function options( array $props ): array {
		$rows = array();
		if ( self::native() ) {
			foreach ( \Directorist\Price_Ranges::options( $props ) as $option ) {
				$deprecated = (string) ( $option['deprecated_values'] ?? '' );
				$rows[]     = array(
					'value'      => (string) $option['option_value'],
					'label'      => (string) $option['option_label'],
					'deprecated' => '' === $deprecated ? array() : explode( ', ', $deprecated ),
				);
			}
			return $rows;
		}
		foreach ( self::legacy_labels() as $value => $label ) {
			$rows[] = array(
				'value'      => $value,
				'label'      => $label,
				'deprecated' => array(),
			);
		}
		return $rows;
	}

	/** Values a native range can hold; the legacy four when nothing was captured from an older core. */
	public static function values( array $choices ): array {
		$values = array_column( $choices, 'value' );
		return $values || self::native() ? $values : self::LEGACY_VALUES;
	}

	/**
	 * Browser display labels for one directory, only when its pricing field is publicly eligible.
	 *
	 * @param int $directory_id Native directory.
	 * @return array Label by stored value; empty for administrator-only or otherwise non-public pricing.
	 */
	public static function directory_labels( int $directory_id ): array {
		if ( ! self::native() || ! function_exists( 'directorist_submission_form_fields' ) ) {
			return array();
		}
		$form  = directorist_submission_form_fields( $directory_id );
		$field = $form['fields']['pricing'] ?? null;
		return is_array( $field ) && \DirectoristAIPro\Readiness\DisclosurePolicy::public_definition( $field ) ? self::labels( $field ) : array();
	}

	/**
	 * Display labels for a value and each deprecated value core maps to it.
	 *
	 * @param array $props Native pricing field settings.
	 * @return array Label by stored value, bounded for browser snapshots.
	 */
	public static function labels( array $props ): array {
		$labels = array();
		foreach ( array_slice( self::options( $props ), 0, 20 ) as $row ) {
			foreach ( array_merge( array( $row['value'] ), $row['deprecated'] ) as $value ) {
				if ( strlen( $value ) <= 64 && count( $labels ) < 40 ) {
					$labels[ $value ] = mb_substr( wp_strip_all_tags( $row['label'] ), 0, 64 );
				}
			}
		}
		return $labels;
	}
}
