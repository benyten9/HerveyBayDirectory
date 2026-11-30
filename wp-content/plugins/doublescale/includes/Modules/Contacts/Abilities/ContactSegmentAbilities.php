<?php
/**
 * Abilities that create tags and lists.
 *
 * @package DoubleScale\Modules\Contacts
 */

namespace DoubleScale\Modules\Contacts\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Contacts\Models\ListModel;
use DoubleScale\Modules\Contacts\Models\TagModel;

/**
 * Creating a tag or a list is what lets an agent target a campaign or an
 * automation at a group it has just defined. It stays small on purpose:
 *
 * - Create only. Renaming or deleting a tag or list changes every campaign,
 *   automation and filter that refers to it, so a person does that in the app.
 * - Get or create: asking for a name that already exists returns the existing
 *   one, so a retry cannot leave "VIP" and "VIP-1" behind.
 * - A new list is always private. In the app a list is public by default and
 *   shows on the subscription preferences page that visitors see; an agent
 *   publishing a list to visitors is not something to do as a side effect.
 */
final class ContactSegmentAbilities {

	/**
	 * Longest name accepted.
	 *
	 * @var int
	 */
	private const MAX_NAME = 190;

	/**
	 * Longest list description kept, in characters.
	 *
	 * @var int
	 */
	private const MAX_DESCRIPTION = 1000;

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		// The same gate the tag and list REST routes use for creating.
		$permission = array( Permissions::class, 'has_crm_manager_access' );

		$annotations = array(
			'readonly'      => false,
			'destructive'   => false,
			'idempotent'    => true,
			'openWorldHint' => false,
		);

		return array(
			'doublescale/create-tag'  => array(
				'module_slug'      => 'contacts',
				'label'            => __( 'Create a tag', 'doublescale' ),
				'description'      => __( 'Create a contact tag, or return the existing one if a tag with that name already exists (created is false then). Use the returned id with add-contact-tags or as a campaign audience. Tags cannot be deleted from here; use rename-tag to rename one.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name' => array(
							'type'        => 'string',
							'description' => 'Tag name.',
						),
					),
					'required'   => array( 'name' ),
				),
				'meta'             => array( 'annotations' => $annotations ),
				'execute_callback' => array( self::class, 'create_tag' ),
			),

			'doublescale/create-list' => array(
				'module_slug'      => 'contacts',
				'label'            => __( 'Create a list', 'doublescale' ),
				'description'      => __( 'Create a contact list, or return the existing one if a list with that name already exists (created is false then). A new list is private: it does not appear on the public subscription preferences page until a person makes it public in DoubleScale. Lists cannot be deleted from here; use rename-list to rename one.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name'        => array(
							'type'        => 'string',
							'description' => 'List name.',
						),
						'description' => array(
							'type'        => 'string',
							'description' => 'What the list is for. Shown to the team.',
						),
					),
					'required'   => array( 'name' ),
				),
				'meta'             => array( 'annotations' => $annotations ),
				'execute_callback' => array( self::class, 'create_list' ),
			),

			'doublescale/rename-tag'  => array(
				'module_slug'      => 'contacts',
				'label'            => __( 'Rename a tag', 'doublescale' ),
				'description'      => __( 'Change the name of an existing tag. Contacts keep the tag and campaigns and automations that use it keep working, because they refer to its id. Refused when another tag already has that name. Only the name changes: nothing is deleted or merged.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array(
							'type'        => 'integer',
							'description' => 'Tag id, from list-contact-segments.',
						),
						'name' => array(
							'type'        => 'string',
							'description' => 'The new name.',
						),
					),
					'required'   => array( 'id', 'name' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'rename_tag' ),
			),

			'doublescale/rename-list' => array(
				'module_slug'      => 'contacts',
				'label'            => __( 'Rename a list', 'doublescale' ),
				'description'      => __( 'Change the name of an existing private list. Contacts stay on it and campaigns that use it keep working, because they refer to its id. Refused when another list already has that name. A public list (one shown to subscribers) is refused: its name is what visitors read, so rename it in DoubleScale.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array(
							'type'        => 'integer',
							'description' => 'List id, from list-contact-segments.',
						),
						'name' => array(
							'type'        => 'string',
							'description' => 'The new name.',
						),
					),
					'required'   => array( 'id', 'name' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'rename_list' ),
			),
		);
	}

	/**
	 * Rename a tag.
	 *
	 * @since 1.11.2
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function rename_tag( $input ) {
		return self::rename( (array) $input, TagModel::class, 'tag' );
	}

	/**
	 * Rename a list.
	 *
	 * @since 1.11.2
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function rename_list( $input ) {
		return self::rename( (array) $input, ListModel::class, 'list' );
	}

	/**
	 * Rename a tag or a list.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param string               $model Model class.
	 * @param string               $kind  'tag' or 'list'.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function rename( array $input, string $model, string $kind ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'id' ) ),
				AbilityInput::id( $input['id'] ?? null, 'id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$name = self::clean_name( $input );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$term = $model::query()->where( 'id', (int) $input['id'] )->first();
		if ( ! $term ) {
			return AbilityResult::not_found(
				sprintf(
					/* translators: %s: tag or list. */
					__( 'No %s found with that id.', 'doublescale' ),
					$kind
				)
			);
		}

		// A public list is read by visitors on subscription forms.
		if ( 'list' === $kind && ! empty( $term->is_public ) ) {
			return new \WP_Error(
				'doublescale_public_list',
				__( 'This list is shown to subscribers, so its name is public. Rename it in DoubleScale.', 'doublescale' ),
				array( 'status' => 409 )
			);
		}

		$previous = (string) $term->name;
		if ( $previous === $name ) {
			$out            = self::shape( $term, false );
			$out['renamed'] = false;
			$out['message'] = __( 'It already has that name.', 'doublescale' );

			return $out;
		}

		$taken = self::same_name( $model::query()->where( 'name', $name )->where( 'id', '!=', (int) $term->id )->get(), $name );
		if ( $taken ) {
			return new \WP_Error(
				'doublescale_name_taken',
				sprintf(
					/* translators: 1: tag or list, 2: id of the one that has the name. */
					__( 'Another %1$s (id %2$d) already has that name.', 'doublescale' ),
					$kind,
					(int) $taken->id
				),
				array(
					'status'      => 409,
					'existing_id' => (int) $taken->id,
				)
			);
		}

		$term->name = $name;
		try {
			$term->save();
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'doublescale_term_not_saved',
				sprintf(
					/* translators: %s: tag or list. */
					__( 'The %s could not be renamed.', 'doublescale' ),
					$kind
				),
				array( 'status' => 400 )
			);
		}

		$out             = self::shape( $term, false );
		$out['renamed']  = true;
		$out['previous'] = $previous;

		return $out;
	}

	/**
	 * Create a tag.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_tag( $input ) {
		$input = (array) $input;

		$name = self::clean_name( $input );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$existing = self::same_name( TagModel::query()->where( 'name', $name )->get(), $name );
		if ( $existing ) {
			return self::shape( $existing, false );
		}

		$tag = TagModel::create(
			array(
				'name'   => $name,
				'status' => 'active',
			)
		);

		return self::created_or_failed( $tag, 'tag' );
	}

	/**
	 * Create a list.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_list( $input ) {
		$input = (array) $input;

		$name = self::clean_name( $input );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$existing = self::same_name( ListModel::query()->where( 'name', $name )->get(), $name );
		if ( $existing ) {
			return self::shape( $existing, false );
		}

		$list = ListModel::create(
			array(
				'name'        => $name,
				'description' => isset( $input['description'] ) ? mb_substr( sanitize_textarea_field( (string) $input['description'] ), 0, self::MAX_DESCRIPTION ) : '',
				'status'      => 'active',
				// Private until a person publishes it. See the class comment.
				'is_public'   => false,
			)
		);

		return self::created_or_failed( $list, 'list' );
	}

	/**
	 * The match that has the same name, ignoring case.
	 *
	 * The database compares names without regard to case or accents, so
	 * "Café" and "Cafe" both come back for either. Those are different names;
	 * only a match that is the same text apart from case counts as existing.
	 *
	 * @since 1.0.0
	 *
	 * @param iterable<object> $matches Rows the database matched.
	 * @param string           $name    Name asked for.
	 * @return object|null
	 */
	private static function same_name( $matches, string $name ) {
		foreach ( $matches as $candidate ) {
			if ( mb_strtolower( (string) $candidate->name ) === mb_strtolower( $name ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Clean and check the name.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return string|\WP_Error
	 */
	private static function clean_name( array $input ) {
		$missing = AbilityInput::required( $input, array( 'name' ) );
		if ( $missing ) {
			return $missing;
		}

		$name = trim( sanitize_text_field( (string) $input['name'] ) );

		if ( '' === $name ) {
			return new \WP_Error( 'doublescale_invalid_field', __( 'name must not be empty.', 'doublescale' ), array( 'status' => 400 ) );
		}

		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return new \WP_Error( 'doublescale_invalid_field', __( 'name is too long (maximum 190 characters).', 'doublescale' ), array( 'status' => 400 ) );
		}

		return $name;
	}

	/**
	 * The result of a create, or an error when nothing was stored.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $term Created model.
	 * @param string $kind 'tag' or 'list'.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function created_or_failed( $term, string $kind ) {
		if ( ! $term || (int) ( $term->id ?? 0 ) < 1 ) {
			return new \WP_Error(
				'doublescale_term_not_saved',
				sprintf(
					/* translators: %s: tag or list. */
					__( 'The %s could not be saved.', 'doublescale' ),
					$kind
				),
				array( 'status' => 500 )
			);
		}

		return self::shape( $term, true );
	}

	/**
	 * Shape a tag or list for the caller.
	 *
	 * @since 1.0.0
	 *
	 * @param object $term    Tag or list.
	 * @param bool   $created Whether this call created it.
	 * @return array<string, mixed>
	 */
	private static function shape( $term, bool $created ): array {
		return array(
			'created' => $created,
			'id'      => (int) $term->id,
			'name'    => (string) $term->name,
			'slug'    => (string) $term->slug,
			'type'    => (string) $term->type,
			'status'  => (string) $term->status,
		);
	}
}
