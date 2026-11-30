<?php
/**
 * Product write abilities.
 *
 * @package DoubleScale\Pro\Modules\ProductCatalog
 */

namespace DoubleScale\Pro\Modules\ProductCatalog\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\DraftThrottle;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Pro\Modules\ProductCatalog\Models\ProductGroupModel;
use DoubleScale\Pro\Modules\ProductCatalog\Models\ProductModel;

/**
 * Create and edit saved products and services.
 *
 * A product is a price list entry that quotes and invoices copy from. It sends
 * nothing and bills nobody, but its rate is money, so:
 *
 * - The gate is the one the product REST routes use for changing the catalog:
 *   sales managers, not every sales rep.
 * - No delete, and no tax. Taxes are looked up against the shop's configured
 *   tax rates and a wrong one changes what customers are charged, so they are
 *   set by a person in the app.
 * - A product with the same name is refused with its id rather than duplicated,
 *   so an agent cannot leave two different prices for one item.
 */
final class ProductWriteAbilities {

	/**
	 * Largest rate accepted. A guard against a typo of many zeros, not a limit
	 * on what anything may cost.
	 *
	 * @var float
	 */
	private const MAX_RATE = 100000000.0;

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'has_sales_manager_access' );

		$fields = array(
			'name'             => array(
				'type'        => 'string',
				'description' => 'Product or service name.',
			),
			'long_description' => array(
				'type'        => 'string',
				'description' => 'Longer description shown on quotes and invoices.',
			),
			'unit'             => array(
				'type'        => 'string',
				'description' => 'Unit of measure, for example hour, item or month.',
			),
			'rate'             => array(
				'type'        => 'number',
				'minimum'     => 0,
				'description' => 'Price per unit, in the site currency. Not negative.',
			),
			'group_id'         => array(
				'type'        => 'integer',
				'description' => 'Product group id. 0 puts the product in no group.',
			),
		);

		$annotations_create = array(
			'readonly'      => false,
			'destructive'   => false,
			'idempotent'    => false,
			'openWorldHint' => false,
		);

		return array(
			'doublescale/create-product' => array(
				'module_slug'      => 'product_catalog',
				'label'            => __( 'Create a product', 'doublescale' ),
				'description'      => __( 'Add a product or service to the catalog with its unit and rate. A product with the same name is refused with its id: use update-product. Taxes are not set here; a person adds them in DoubleScale. Products cannot be deleted from here.', 'doublescale' ),
				'category'         => AbilityCategories::SALES,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => $fields,
					'required'   => array( 'name' ),
				),
				'meta'             => array( 'annotations' => $annotations_create ),
				'execute_callback' => array( self::class, 'create_product' ),
			),

			'doublescale/update-product' => array(
				'module_slug'      => 'product_catalog',
				'label'            => __( 'Update a product', 'doublescale' ),
				'description'      => __( 'Change a product\'s name, description, unit, rate or group. Only the fields you give are changed. Quotes and invoices already made keep the rate they were made with; only new ones use the new rate. Taxes are not editable here.', 'doublescale' ),
				'category'         => AbilityCategories::SALES,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'id' => array(
								'type'        => 'integer',
								'description' => 'Product id.',
							),
						),
						$fields
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array_merge( $annotations_create, array( 'idempotent' => true ) ),
				),
				'execute_callback' => array( self::class, 'update_product' ),
			),
		);
	}

	/**
	 * Create a product.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_product( $input ) {
		$input = (array) $input;

		$missing = AbilityInput::required( $input, array( 'name' ) );
		if ( $missing ) {
			return $missing;
		}

		$data = self::clean( $input, true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$existing = self::same_name( $data['name'], 0 );
		if ( $existing ) {
			return self::exists( $existing );
		}

		// Counted after every check, so a refused call costs nothing. A steered
		// agent could otherwise fill the catalog with products.
		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		$product = ProductModel::create( $data );

		$out            = self::shape( $product->fresh() );
		$out['created'] = true;

		return $out;
	}

	/**
	 * Update a product.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_product( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$product = ProductModel::find( (int) $input['id'] );
		if ( ! $product ) {
			return AbilityResult::not_found( __( 'Product not found.', 'doublescale' ) );
		}

		$data = self::clean( $input, false );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( array() === $data ) {
			return new \WP_Error(
				'doublescale_nothing_to_update',
				__( 'Nothing to change. Provide at least one of name, long_description, unit, rate or group_id.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		if ( isset( $data['name'] ) ) {
			$existing = self::same_name( $data['name'], (int) $product->id );
			if ( $existing ) {
				return self::exists( $existing );
			}
		}

		// What it was, so a wrong change can be put back by hand. There is no
		// history of product edits anywhere else.
		$previous = array_intersect_key( self::shape( $product ), $data );

		$product->fill( $data );
		$product->save();

		$out             = self::shape( $product->fresh() );
		$out['updated']  = true;
		$out['previous'] = $previous;

		return $out;
	}

	/**
	 * Clean the fields that were given.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input    Ability input.
	 * @param bool                 $creating Whether this is a create.
	 * @return array<string, mixed>|\WP_Error Only the given fields.
	 */
	private static function clean( array $input, bool $creating ) {
		$data = array();

		if ( $creating || array_key_exists( 'name', $input ) ) {
			$name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );

			if ( '' === $name || mb_strlen( $name ) > 190 ) {
				return self::bad( 'name', __( 'must be between 1 and 190 characters.', 'doublescale' ) );
			}

			$data['name'] = $name;
		}

		if ( array_key_exists( 'long_description', $input ) ) {
			$data['long_description'] = mb_substr( sanitize_textarea_field( (string) $input['long_description'] ), 0, 5000 );
		}

		if ( array_key_exists( 'unit', $input ) ) {
			$unit = trim( sanitize_text_field( (string) $input['unit'] ) );

			if ( mb_strlen( $unit ) > 50 ) {
				return self::bad( 'unit', __( 'is too long (maximum 50 characters).', 'doublescale' ) );
			}

			$data['unit'] = $unit;
		}

		if ( array_key_exists( 'rate', $input ) ) {
			if ( ! is_numeric( $input['rate'] ) ) {
				return self::bad( 'rate', __( 'must be a number.', 'doublescale' ) );
			}

			$rate = (float) $input['rate'];

			if ( ! is_finite( $rate ) || $rate < 0 || $rate > self::MAX_RATE ) {
				return self::bad( 'rate', __( 'must be between 0 and 100,000,000.', 'doublescale' ) );
			}

			// The column keeps two decimals. A price that would round to zero
			// is refused rather than saved as free with a success reply.
			$rounded = round( $rate, 2 );
			if ( $rate > 0 && 0.0 === $rounded ) {
				return self::bad( 'rate', __( 'is smaller than the smallest price the catalog keeps (0.01).', 'doublescale' ) );
			}

			$data['rate'] = $rounded;
		} elseif ( $creating ) {
			$data['rate'] = 0.0;
		}

		if ( array_key_exists( 'group_id', $input ) ) {
			$group_id = (int) $input['group_id'];

			if ( $group_id < 0 ) {
				return self::bad( 'group_id', __( 'must be a group id, or 0 for no group.', 'doublescale' ) );
			}

			if ( $group_id > 0 && ! ProductGroupModel::find( $group_id ) ) {
				return new \WP_Error(
					'doublescale_product_invalid_group',
					__( 'The selected product group does not exist.', 'doublescale' ),
					array(
						'status' => 400,
						'field'  => 'group_id',
					)
				);
			}

			$data['group_id'] = $group_id > 0 ? $group_id : null;
		}

		return $data;
	}

	/**
	 * Another product with the same name, ignoring case.
	 *
	 * The database ignores accents too, so its matches are narrowed to the same
	 * text apart from case.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name       Name.
	 * @param int    $exclude_id Product to ignore (the one being edited).
	 * @return object|null
	 */
	private static function same_name( string $name, int $exclude_id ) {
		$query = ProductModel::query()->where( 'name', $name );
		if ( $exclude_id > 0 ) {
			$query->where( 'id', '!=', $exclude_id );
		}

		foreach ( $query->get() as $candidate ) {
			if ( mb_strtolower( (string) $candidate->name ) === mb_strtolower( $name ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * The refusal for a name that is taken.
	 *
	 * @since 1.0.0
	 *
	 * @param object $existing The product that has the name.
	 * @return \WP_Error
	 */
	private static function exists( $existing ): \WP_Error {
		return new \WP_Error(
			'doublescale_product_exists',
			sprintf(
				/* translators: %d: product id. */
				__( 'A product with this name already exists (id %d). Use update-product to change it.', 'doublescale' ),
				(int) $existing->id
			),
			array(
				'status'      => 409,
				'existing_id' => (int) $existing->id,
			)
		);
	}

	/**
	 * A product as the caller sees it.
	 *
	 * @since 1.0.0
	 *
	 * @param object $product Product.
	 * @return array<string, mixed>
	 */
	private static function shape( $product ): array {
		return array(
			'id'               => (int) $product->id,
			'name'             => (string) $product->name,
			'long_description' => (string) ( $product->long_description ?? '' ),
			'unit'             => (string) ( $product->unit ?? '' ),
			'group_id'         => null !== $product->group_id ? (int) $product->group_id : null,
			'rate'             => (float) $product->rate,
			'tax'              => is_array( $product->tax ) ? array_values( $product->tax ) : array(),
		);
	}

	/**
	 * A field-level validation error.
	 *
	 * @since 1.0.0
	 *
	 * @param string $field   Field name.
	 * @param string $problem What is wrong.
	 * @return \WP_Error
	 */
	private static function bad( string $field, string $problem ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_field',
			$field . ' ' . $problem,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
