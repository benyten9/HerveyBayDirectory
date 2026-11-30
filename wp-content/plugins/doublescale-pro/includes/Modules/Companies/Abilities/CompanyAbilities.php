<?php
/**
 * Company abilities.
 *
 * @package DoubleScale\Pro\Modules\Companies
 */

namespace DoubleScale\Pro\Modules\Companies\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Pro\Modules\Companies\Models\CompanyModel;
use DoubleScale\Pro\Modules\Companies\Services\CompanyService;

/**
 * Companies: list, read, create and edit. No delete, and no change of owner,
 * logo or members: removing a company detaches every person and record that
 * points at it, and the team decides who owns one.
 *
 * Access matches the company REST routes: anyone who can read contacts may
 * read, and sales reps and agents may write. Companies carry no per-user owner
 * scope there, so none is invented here.
 */
final class CompanyAbilities {

	/**
	 * Text fields an agent may set, with their longest accepted value.
	 *
	 * @var array<string, int>
	 */
	private const TEXT_FIELDS = array(
		'name'                => 190,
		'domain'              => 190,
		'email'               => 190,
		'phone'               => 60,
		'website'             => 255,
		'registration_number' => 100,
		'tax_vat_number'      => 100,
	);

	/**
	 * Most fields accepted in an address.
	 *
	 * @var int
	 */
	private const MAX_ADDRESS_KEYS = 12;

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$read  = array( Permissions::class, 'can_read_contacts' );
		$write = array( \DoubleScale\Pro\Core\UserRoles\PermissionsCompat::class, 'has_agent_access' );

		$fields = array(
			'name'                => array(
				'type'        => 'string',
				'description' => 'Company name.',
			),
			'domain'              => array(
				'type'        => 'string',
				'description' => 'Website domain such as example.com. Contacts with an email on this domain are placed in the company automatically.',
			),
			'email'               => array(
				'type'        => 'string',
				'description' => 'Company contact email.',
			),
			'phone'               => array(
				'type'        => 'string',
				'description' => 'Company phone number.',
			),
			'website'             => array(
				'type'        => 'string',
				'description' => 'Website address, https://…',
			),
			'registration_number' => array(
				'type'        => 'string',
				'description' => 'Company registration number.',
			),
			'tax_vat_number'      => array(
				'type'        => 'string',
				'description' => 'Tax or VAT number.',
			),
			'notes'               => array(
				'type'        => 'string',
				'description' => 'Internal notes.',
			),
			'address'             => array(
				'type'        => 'object',
				'description' => 'Address as text fields, for example street, city, postcode, country.',
			),
		);

		return array(
			'doublescale/list-companies' => array(
				'module_slug'      => 'companies',
				'label'            => __( 'List companies', 'doublescale' ),
				'description'      => __( 'List companies with their domain, contact details and number of people. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $read,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'search' => array(
							'type'        => 'string',
							'description' => 'Match on name, domain or email.',
						),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'offset' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
				'execute_callback' => array( self::class, 'list_companies' ),
			),

			'doublescale/get-company'    => array(
				'module_slug'      => 'companies',
				'label'            => __( 'Get company', 'doublescale' ),
				'description'      => __( 'One company with its details and the people who belong to it. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $read,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Company id.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => array( self::class, 'get_company' ),
			),

			'doublescale/create-company' => array(
				'module_slug'      => 'companies',
				'label'            => __( 'Create a company', 'doublescale' ),
				'description'      => __( 'Create a company. If a company with the same name or domain already exists the call is refused with its id, so use update-company instead. Creating a company emails nobody. It cannot be deleted from here.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $write,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => $fields,
					'required'   => array( 'name' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_company' ),
			),

			'doublescale/update-company' => array(
				'module_slug'      => 'companies',
				'label'            => __( 'Update a company', 'doublescale' ),
				'description'      => __( 'Change a company\'s details. Only the fields you give are changed; an empty text clears an optional field. Renaming a company updates the company name shown on its people. Owner, logo and members are not editable here.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $write,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'id' => array(
								'type'        => 'integer',
								'description' => 'Company id.',
							),
						),
						$fields
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'update_company' ),
			),
		);
	}

	/**
	 * List companies.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_companies( $input ) {
		$input  = (array) $input;
		$limit  = AbilityResult::limit( $input );
		$offset = AbilityResult::offset( $input );
		$query  = CompanyModel::query();

		$search = isset( $input['search'] ) ? trim( sanitize_text_field( (string) $input['search'] ) ) : '';
		if ( '' !== $search ) {
			$like = '%' . $GLOBALS['wpdb']->esc_like( $search ) . '%';
			$query->where(
				static function ( $q ) use ( $like ) {
					$q->where( 'name', 'like', $like )->orWhere( 'domain', 'like', $like )->orWhere( 'email', 'like', $like );
				}
			);
		}

		$total = (int) ( clone $query )->count();
		$rows  = $query->orderBy( 'name', 'asc' )->skip( $offset )->take( $limit )->get();

		$counts = self::member_counts( $rows );
		$items  = array();
		foreach ( $rows as $row ) {
			$item                  = self::shape( $row );
			$item['members_count'] = $counts[ (int) $row->id ] ?? 0;
			$items[]               = $item;
		}

		return AbilityResult::collection( $items, $total, $limit, $offset );
	}

	/**
	 * One company with its people.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_company( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$company = CompanyModel::find( (int) $input['id'] );
		if ( ! $company ) {
			return AbilityResult::not_found( __( 'Company not found.', 'doublescale' ) );
		}

		$out            = self::shape( $company );
		$out['members'] = array();

		foreach ( CompanyService::members( (int) $company->id ) as $member ) {
			$out['members'][] = array(
				'contact_id' => (int) ( $member['contact_id'] ?? 0 ),
				'name'       => trim( ( $member['first_name'] ?? '' ) . ' ' . ( $member['last_name'] ?? '' ) ),
				'email'      => (string) ( $member['email'] ?? '' ),
				'role'       => (string) ( $member['role'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Create a company.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_company( $input ) {
		$input = (array) $input;

		$missing = AbilityInput::required( $input, array( 'name' ) );
		if ( $missing ) {
			return $missing;
		}

		$data = self::clean( $input );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( empty( $data['name'] ) ) {
			return self::bad( 'name', __( 'must not be empty.', 'doublescale' ) );
		}

		$existing = self::find_duplicate( $data, 0 );
		if ( $existing ) {
			return new \WP_Error(
				'doublescale_company_exists',
				sprintf(
					/* translators: %d: company id. */
					__( 'A company with this name or domain already exists (id %d). Use update-company to change it.', 'doublescale' ),
					(int) $existing->id
				),
				array(
					'status'      => 409,
					'existing_id' => (int) $existing->id,
				)
			);
		}

		$data['owner_user_id'] = get_current_user_id() > 0 ? get_current_user_id() : null;

		$company = CompanyModel::create( $data );

		// The company controller announces a new company the same way.
		do_action( 'doublescale_company_created', (int) $company->id );

		$out            = self::shape( $company->fresh() );
		$out['created'] = true;

		return $out;
	}

	/**
	 * Update a company.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_company( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$company = CompanyModel::find( (int) $input['id'] );
		if ( ! $company ) {
			return AbilityResult::not_found( __( 'Company not found.', 'doublescale' ) );
		}

		$data = self::clean( $input, $company->address );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( array() === $data ) {
			return new \WP_Error(
				'doublescale_nothing_to_update',
				__( 'Nothing to change. Provide at least one company field.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		if ( array_key_exists( 'name', $data ) && empty( $data['name'] ) ) {
			return self::bad( 'name', __( 'must not be empty.', 'doublescale' ) );
		}

		$existing = self::find_duplicate( $data, (int) $company->id );
		if ( $existing ) {
			return new \WP_Error(
				'doublescale_company_exists',
				sprintf(
					/* translators: %d: company id. */
					__( 'Another company already has this name or domain (id %d).', 'doublescale' ),
					(int) $existing->id
				),
				array(
					'status'      => 409,
					'existing_id' => (int) $existing->id,
				)
			);
		}

		$renamed = isset( $data['name'] ) && $data['name'] !== $company->name;
		$company->fill( $data )->save();
		CompanyService::flush();

		// The company name shown on a person follows their MAIN company, which
		// is not always this one. Each member is re-synced rather than all being
		// given this name, or a person whose main company is another one would
		// be relabelled with this company's name.
		if ( $renamed ) {
			foreach ( array_column( CompanyService::members( (int) $company->id ), 'contact_id' ) as $contact_id ) {
				CompanyService::sync_company_name( (int) $contact_id );
			}
		}

		$out            = self::shape( $company->fresh() );
		$out['updated'] = true;

		return $out;
	}

	/**
	 * Clean the fields that were given.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input            Ability input.
	 * @param mixed                $existing_address The stored address, when editing, so a partial address is merged into it.
	 * @return array<string, mixed>|\WP_Error Only the given fields.
	 */
	private static function clean( array $input, $existing_address = null ) {
		$data = array();

		foreach ( self::TEXT_FIELDS as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}

			$value = trim( sanitize_text_field( (string) $input[ $field ] ) );

			if ( mb_strlen( $value ) > $max ) {
				return self::bad(
					$field,
					sprintf(
						/* translators: %d: maximum characters. */
						__( 'is too long (maximum %d characters).', 'doublescale' ),
						$max
					)
				);
			}

			// Markup alone is removed, which would clear the field by accident.
			if ( '' === $value && 'name' !== $field && '' !== trim( (string) $input[ $field ] ) ) {
				return self::bad( $field, __( 'is only markup, which is removed; give plain text.', 'doublescale' ) );
			}

			// Empty text clears an optional field; the name cannot be cleared.
			$data[ $field ] = ( '' === $value && 'name' !== $field ) ? null : $value;
		}

		// A company's number is free text (short codes and extensions are
		// fine), but text with no digit in it is not a number at all.
		if ( ! empty( $data['phone'] ) && ! preg_match( '/\p{Nd}/u', (string) $data['phone'] ) ) {
			return self::bad( 'phone', __( 'must contain a number.', 'doublescale' ) );
		}

		if ( ! empty( $data['email'] ) && ! is_email( $data['email'] ) ) {
			return self::bad( 'email', __( 'is not a valid email address.', 'doublescale' ) );
		}

		if ( ! empty( $data['website'] ) ) {
			$url = esc_url_raw( $data['website'], array( 'http', 'https' ) );
			if ( '' === $url ) {
				return self::bad( 'website', __( 'is not a valid web address.', 'doublescale' ) );
			}
			// Sized after cleaning: it adds a scheme and encodes spaces, so a
			// value that fit before can be longer than the column afterwards.
			if ( mb_strlen( $url ) > self::TEXT_FIELDS['website'] ) {
				return self::bad( 'website', __( 'is too long.', 'doublescale' ) );
			}
			$data['website'] = $url;
		}

		if ( ! empty( $data['domain'] ) ) {
			$domain = CompanyService::normalize_domain( (string) $data['domain'] );
			// The normaliser only strips a scheme, "www." and a path; it does not
			// check what is left. Letters, digits and hyphens in dot-separated
			// labels, at least two of them, is what a domain is.
			if ( 1 !== preg_match( '/^[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?(\.[\p{L}\p{N}]([\p{L}\p{N}-]*[\p{L}\p{N}])?)+$/u', $domain ) ) {
				return self::bad( 'domain', __( 'is not a valid domain.', 'doublescale' ) );
			}
			$data['domain'] = $domain;
		}

		if ( array_key_exists( 'notes', $input ) ) {
			$data['notes'] = sanitize_textarea_field( (string) $input['notes'] );
		}

		if ( array_key_exists( 'address', $input ) ) {
			if ( ! is_array( $input['address'] ) ) {
				return self::bad( 'address', __( 'must be an object of text fields.', 'doublescale' ) );
			}

			if ( count( $input['address'] ) > self::MAX_ADDRESS_KEYS ) {
				return self::bad(
					'address',
					sprintf(
						/* translators: %d: maximum fields. */
						__( 'accepts at most %d fields.', 'doublescale' ),
						self::MAX_ADDRESS_KEYS
					)
				);
			}

			// Merged into the stored address, not swapped for it: sending only
			// the city must not erase the street and postcode.
			$address = is_array( $existing_address ) ? $existing_address : array();
			foreach ( $input['address'] as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$address[ sanitize_key( (string) $key ) ] = mb_substr( sanitize_text_field( (string) $value ), 0, 190 );
				}
			}
			$data['address'] = $address;
		}

		return $data;
	}

	/**
	 * Another company with the same name or domain.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data       Cleaned fields.
	 * @param int                  $exclude_id Company to ignore (the one being edited).
	 * @return object|null
	 */
	private static function find_duplicate( array $data, int $exclude_id ) {
		foreach ( array( 'name', 'domain' ) as $field ) {
			if ( empty( $data[ $field ] ) ) {
				continue;
			}

			$query = CompanyModel::query()->where( $field, $data[ $field ] );
			if ( $exclude_id > 0 ) {
				$query->where( 'id', '!=', $exclude_id );
			}

			// The database compares text without regard to case or accents, so
			// "Café" and "Cafe" both match. Only the same name, ignoring case,
			// is the same company; the matches are narrowed here.
			foreach ( $query->get() as $found ) {
				if ( 'name' !== $field || mb_strtolower( (string) $found->name ) === mb_strtolower( (string) $data['name'] ) ) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * People per company, for one page of companies.
	 *
	 * @since 1.0.0
	 *
	 * @param iterable<object> $companies Companies.
	 * @return array<int, int>
	 */
	private static function member_counts( $companies ): array {
		$ids = array();
		foreach ( $companies as $company ) {
			$ids[] = (int) $company->id;
		}

		if ( array() === $ids ) {
			return array();
		}

		$counts = array();
		foreach ( CompanyModel::query()->whereIn( 'id', $ids )->withCount( 'contacts' )->get() as $company ) {
			$counts[ (int) $company->id ] = (int) $company->contacts_count;
		}

		return $counts;
	}

	/**
	 * A company as the caller sees it.
	 *
	 * @since 1.0.0
	 *
	 * @param object $company Company.
	 * @return array<string, mixed>
	 */
	private static function shape( $company ): array {
		return array(
			'id'                  => (int) $company->id,
			'name'                => (string) $company->name,
			'domain'              => $company->domain,
			'email'               => $company->email,
			'phone'               => $company->phone,
			'website'             => $company->website,
			'address'             => $company->address,
			'registration_number' => $company->registration_number,
			'tax_vat_number'      => $company->tax_vat_number,
			'owner_user_id'       => $company->owner_user_id ? (int) $company->owner_user_id : null,
			'notes'               => $company->notes,
			'created_at'          => $company->created_at ? (string) $company->created_at : null,
			'updated_at'          => $company->updated_at ? (string) $company->updated_at : null,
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
