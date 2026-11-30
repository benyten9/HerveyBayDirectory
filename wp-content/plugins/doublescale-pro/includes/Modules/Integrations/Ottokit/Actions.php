<?php
/**
 * What OttoKit can do on the site.
 *
 * The same actions as the Zapier app. They go through the same models and
 * services as the admin screens, so the events, the owner rule for deals and
 * the activity log behave as if a team member did it, and they run as the
 * person who made the OttoKit key.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Contacts\Models\ListModel;
use DoubleScale\Modules\Contacts\Models\TagModel;
use DoubleScale\Modules\Contacts\Services\ContactUpdateNotifier;
use DoubleScale\Pro\Modules\Deals\Models\DealModel;
use DoubleScale\Pro\Modules\Deals\Models\PipelineModel;
use DoubleScale\Pro\Modules\Deals\Models\PipelineStageModel;
use DoubleScale\Pro\Modules\Deals\Services\DealManager;
use DoubleScale\Pro\Modules\Deals\Services\DealOwnerRule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * OttoKit actions.
 */
final class Actions {

	/**
	 * Contact columns an action may write.
	 */
	private const CONTACT_FIELDS = array(
		'first_name',
		'last_name',
		'phone',
		'whatsapp_phone',
		'company_name',
		'address_1',
		'address_2',
		'city',
		'state',
		'country',
		'zip',
		'source',
	);

	/**
	 * Allowed subscription statuses per channel (as the contact screen allows).
	 */
	private const STATUSES = array(
		'email_status'    => array( 'subscribed', 'unsubscribed', 'bounced', 'blocked', 'unverified' ),
		'sms_status'      => array( 'subscribed', 'unsubscribed', 'blocked' ),
		'whatsapp_status' => array( 'subscribed', 'unsubscribed', 'blocked' ),
	);

	private const PRIORITIES = array( 'low', 'medium', 'high' );

	/**
	 * Action key => [label, module, method].
	 *
	 * @return array<string, array{label: string, module: string, method: string, class?: string}>
	 */
	public static function all(): array {
		return array(
			'create_contact'    => array( 'label' => __( 'Create or update contact', 'doublescale' ), 'module' => 'contacts', 'method' => 'create_contact' ),
			'update_contact'    => array( 'label' => __( 'Update contact', 'doublescale' ), 'module' => 'contacts', 'method' => 'update_contact' ),
			'delete_contact'    => array( 'label' => __( 'Delete contact', 'doublescale' ), 'module' => 'contacts', 'method' => 'delete_contact' ),
			'add_tags'          => array( 'label' => __( 'Add tags to contact', 'doublescale' ), 'module' => 'contacts', 'method' => 'add_tags' ),
			'remove_tags'       => array( 'label' => __( 'Remove tags from contact', 'doublescale' ), 'module' => 'contacts', 'method' => 'remove_tags' ),
			'add_to_lists'      => array( 'label' => __( 'Add contact to lists', 'doublescale' ), 'module' => 'contacts', 'method' => 'add_to_lists' ),
			'remove_from_lists' => array( 'label' => __( 'Remove contact from lists', 'doublescale' ), 'module' => 'contacts', 'method' => 'remove_from_lists' ),
			'change_status'     => array( 'label' => __( 'Change contact subscription status', 'doublescale' ), 'module' => 'contacts', 'method' => 'change_status' ),
			'add_deal'          => array( 'label' => __( 'Create deal', 'doublescale' ), 'module' => 'deals', 'method' => 'add_deal' ),
			'update_deal'       => array( 'label' => __( 'Update deal', 'doublescale' ), 'module' => 'deals', 'method' => 'update_deal' ),
			'delete_deal'       => array( 'label' => __( 'Delete deal', 'doublescale' ), 'module' => 'deals', 'method' => 'delete_deal' ),
			'update_deal_title' => array( 'label' => __( 'Rename deal', 'doublescale' ), 'module' => 'deals', 'method' => 'update_deal_title' ),
			'update_deal_value' => array( 'label' => __( 'Change deal value', 'doublescale' ), 'module' => 'deals', 'method' => 'update_deal_value' ),
			'update_deal_owner' => array( 'label' => __( 'Change deal owner', 'doublescale' ), 'module' => 'deals', 'method' => 'update_deal_owner' ),
			'update_deal_stage' => array( 'label' => __( 'Move deal to a stage', 'doublescale' ), 'module' => 'deals', 'method' => 'update_deal_stage' ),
		) + MoreActions::all();
	}

	/**
	 * Run one action.
	 *
	 * @param string               $action Action key.
	 * @param array<string, mixed> $input  Request fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run( string $action, array $input ) {
		$all = self::all();
		if ( ! isset( $all[ $action ] ) ) {
			return new WP_Error( 'doublescale_ottokit_unknown_action', __( 'That action does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}

		$module = $all[ $action ]['module'];
		if ( function_exists( 'doublescale_is_module_active' ) && ! doublescale_is_module_active( $module ) ) {
			return new WP_Error(
				'doublescale_ottokit_module_off',
				__( 'This action belongs to a feature that is switched off on this site.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$method = $all[ $action ]['method'];

		try {
			if ( isset( $all[ $action ]['class'] ) ) {
				return call_user_func( array( $all[ $action ]['class'], $method ), $input );
			}

			return self::$method( $input );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostics for a failed OttoKit action.
			error_log( sprintf( 'OttoKit action %s failed: %s', $action, $e->getMessage() ) );
			return new WP_Error( 'doublescale_ottokit_action_failed', __( 'The action could not be completed.', 'doublescale' ), array( 'status' => 500 ) );
		}
	}

	// ---------------------------------------------------------------------
	// Contacts.
	// ---------------------------------------------------------------------

	/**
	 * Create a contact, or update the one with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function create_contact( array $input ) {
		$email = self::email( $input );
		if ( is_wp_error( $email ) ) {
			return $email;
		}

		$tag_ids = self::existing_ids( TagModel::class, $input['tag_ids'] ?? array(), 'tag' );
		if ( is_wp_error( $tag_ids ) ) {
			return $tag_ids;
		}
		$list_ids = self::existing_ids( ListModel::class, $input['list_ids'] ?? array(), 'list' );
		if ( is_wp_error( $list_ids ) ) {
			return $list_ids;
		}

		$fields   = self::contact_fields( $input );
		$existing = ContactModel::query()->where( 'email', $email )->first();

		$conflict = self::identifier_conflict( $fields, $existing ? (int) $existing->id : null );
		if ( $conflict ) {
			return $conflict;
		}

		if ( $existing ) {
			$changes = array() === $fields ? array() : ContactUpdateNotifier::collect_field_changes( $existing, $fields );
			if ( array() !== $fields ) {
				$existing->update( $fields );
			}
			$contact = $existing;
			$created = false;
		} else {
			$fields['email'] = $email;
			if ( empty( $fields['source'] ) ) {
				$fields['source'] = 'ottokit';
			}
			$contact = ContactModel::create( $fields );
			$changes = array();
			$created = true;
		}

		if ( ! $contact || ! $contact->id ) {
			return new WP_Error( 'doublescale_ottokit_contact_not_saved', __( 'The contact could not be saved.', 'doublescale' ), array( 'status' => 400 ) );
		}

		self::attach_terms( $contact, $tag_ids, $list_ids );
		self::notify_update( $contact, $changes );

		$data            = Payloads::contact( $contact );
		$data['created'] = $created;
		return $data;
	}

	/**
	 * Update the contact with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_contact( array $input ) {
		$contact = self::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$tag_ids = self::existing_ids( TagModel::class, $input['tag_ids'] ?? array(), 'tag' );
		if ( is_wp_error( $tag_ids ) ) {
			return $tag_ids;
		}
		$list_ids = self::existing_ids( ListModel::class, $input['list_ids'] ?? array(), 'list' );
		if ( is_wp_error( $list_ids ) ) {
			return $list_ids;
		}

		$fields = self::contact_fields( $input );

		$new_email = isset( $input['new_email'] ) && is_scalar( $input['new_email'] ) ? trim( (string) $input['new_email'] ) : '';
		if ( '' !== $new_email ) {
			if ( ! is_email( $new_email ) ) {
				return new WP_Error( 'doublescale_ottokit_invalid_email', __( 'The new email address is not valid.', 'doublescale' ), array( 'status' => 400 ) );
			}
			$fields['email'] = $new_email;
		}

		if ( array() === $fields && array() === $tag_ids && array() === $list_ids ) {
			return new WP_Error( 'doublescale_ottokit_nothing_to_update', __( 'Fill in at least one field to change.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$conflict = self::identifier_conflict( $fields, (int) $contact->id );
		if ( $conflict ) {
			return $conflict;
		}

		$changes = array() === $fields ? array() : ContactUpdateNotifier::collect_field_changes( $contact, $fields );
		if ( array() !== $fields ) {
			$contact->update( $fields );
		}

		self::attach_terms( $contact, $tag_ids, $list_ids );
		self::notify_update( $contact, $changes );

		return Payloads::contact( $contact );
	}

	/**
	 * Delete the contact with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function delete_contact( array $input ) {
		$contact = self::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$data = Payloads::contact( $contact );
		$contact->delete();
		$data['deleted'] = true;
		return $data;
	}

	/**
	 * Add tags.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function add_tags( array $input ) {
		return self::change_terms( $input, 'tag', true );
	}

	/**
	 * Remove tags.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function remove_tags( array $input ) {
		return self::change_terms( $input, 'tag', false );
	}

	/**
	 * Add to lists.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function add_to_lists( array $input ) {
		return self::change_terms( $input, 'list', true );
	}

	/**
	 * Remove from lists.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function remove_from_lists( array $input ) {
		return self::change_terms( $input, 'list', false );
	}

	/**
	 * Change one channel's subscription status.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function change_status( array $input ) {
		$contact = self::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$channel = isset( $input['status_type'] ) && is_scalar( $input['status_type'] ) ? sanitize_key( (string) $input['status_type'] ) : '';
		if ( ! isset( self::STATUSES[ $channel ] ) ) {
			return new WP_Error(
				'doublescale_ottokit_invalid_status_type',
				/* translators: %s: allowed values */
				sprintf( __( 'Choose which status to change: %s.', 'doublescale' ), implode( ', ', array_keys( self::STATUSES ) ) ),
				array( 'status' => 400 )
			);
		}

		$status = isset( $input['status'] ) && is_scalar( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '';
		if ( ! in_array( $status, self::STATUSES[ $channel ], true ) ) {
			return new WP_Error(
				'doublescale_ottokit_invalid_status',
				/* translators: %s: allowed values */
				sprintf( __( 'That status is not allowed here. Use one of: %s.', 'doublescale' ), implode( ', ', self::STATUSES[ $channel ] ) ),
				array( 'status' => 400 )
			);
		}

		$changes = ContactUpdateNotifier::collect_field_changes( $contact, array( $channel => $status ) );
		$contact->update( array( $channel => $status ) );
		self::notify_update( $contact, $changes );

		return Payloads::contact( $contact );
	}

	// ---------------------------------------------------------------------
	// Deals.
	// ---------------------------------------------------------------------

	/**
	 * Create a deal for the contact with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function add_deal( array $input ) {
		$title = isset( $input['title'] ) && is_scalar( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'doublescale_ottokit_missing_title', __( 'Give the deal a title.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$contact = self::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$stage = self::resolve_stage( self::int( $input, 'pipeline_id' ), self::int( $input, 'stage_id' ), true );
		if ( is_wp_error( $stage ) ) {
			return $stage;
		}

		$source = isset( $input['source'] ) && is_scalar( $input['source'] ) ? sanitize_text_field( (string) $input['source'] ) : '';
		$data   = array(
			'title'       => $title,
			'contact_id'  => (int) $contact->id,
			'pipeline_id' => (int) $stage->pipeline_id,
			'stage_id'    => (int) $stage->id,
			'source'      => '' !== $source ? $source : 'ottokit',
		);

		$value = self::value( $input, false );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( null !== $value ) {
			$data['value'] = $value;
		}

		$owner = self::int( $input, 'owner_id' );
		if ( $owner > 0 ) {
			$error = DealOwnerRule::error( $owner );
			if ( $error ) {
				return $error;
			}
			$data['owner_id'] = $owner;
		}

		$extra = self::deal_extras( $input );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}

		$deal = DealManager::instance()->create_deal( array_merge( $data, $extra ) );
		if ( ! $deal ) {
			return new WP_Error( 'doublescale_ottokit_deal_not_saved', __( 'The deal could not be created.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return Payloads::deal( $deal );
	}

	/**
	 * Update several fields of a deal at once.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_deal( array $input ) {
		$deal = self::find_deal( $input );
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}

		$data = array();

		if ( isset( $input['title'] ) && is_scalar( $input['title'] ) && '' !== trim( (string) $input['title'] ) ) {
			$data['title'] = sanitize_text_field( (string) $input['title'] );
		}

		$value = self::value( $input, false );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( null !== $value ) {
			$data['value'] = $value;
		}

		$owner = self::int( $input, 'owner_id' );
		if ( $owner > 0 ) {
			$error = DealOwnerRule::error( $owner );
			if ( $error ) {
				return $error;
			}
			$data['owner_id'] = $owner;
		}

		$extra = self::deal_extras( $input );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}
		$data = array_merge( $data, $extra );

		$stage       = null;
		$pipeline_id = self::int( $input, 'pipeline_id' );
		$stage_id    = self::int( $input, 'stage_id' );
		if ( $pipeline_id > 0 || $stage_id > 0 ) {
			$stage = self::resolve_stage( $pipeline_id > 0 ? $pipeline_id : (int) $deal->pipeline_id, $stage_id, false );
			if ( is_wp_error( $stage ) ) {
				return $stage;
			}
		}

		if ( array() === $data && null === $stage ) {
			return new WP_Error( 'doublescale_ottokit_nothing_to_update', __( 'Fill in at least one field to change.', 'doublescale' ), array( 'status' => 400 ) );
		}

		if ( array() !== $data ) {
			$updated = DealManager::instance()->update_deal( (int) $deal->id, $data );
			if ( ! $updated ) {
				return self::deal_not_saved();
			}
		}

		if ( null !== $stage ) {
			$moved = self::move( (int) $deal->id, $stage );
			if ( is_wp_error( $moved ) ) {
				return $moved;
			}
		}

		return Payloads::deal( (int) $deal->id );
	}

	/**
	 * Delete a deal.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function delete_deal( array $input ) {
		$deal = self::find_deal( $input );
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}

		$data = Payloads::deal( $deal );
		if ( ! DealManager::instance()->delete_deal( (int) $deal->id ) ) {
			return new WP_Error( 'doublescale_ottokit_deal_not_deleted', __( 'The deal could not be deleted.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data['deleted'] = true;
		return $data;
	}

	/**
	 * Rename a deal.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_deal_title( array $input ) {
		if ( ! isset( $input['title'] ) || ! is_scalar( $input['title'] ) || '' === trim( (string) $input['title'] ) ) {
			return new WP_Error( 'doublescale_ottokit_missing_title', __( 'Give the deal a title.', 'doublescale' ), array( 'status' => 400 ) );
		}
		return self::update_deal( self::only( $input, array( 'deal_id', 'title' ) ) );
	}

	/**
	 * Change a deal's value.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_deal_value( array $input ) {
		$value = self::value( $input, true );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		return self::update_deal( self::only( $input, array( 'deal_id', 'value' ) ) );
	}

	/**
	 * Change a deal's owner.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_deal_owner( array $input ) {
		if ( self::int( $input, 'owner_id' ) <= 0 ) {
			return new WP_Error( 'doublescale_ottokit_missing_owner', __( 'Choose the new owner.', 'doublescale' ), array( 'status' => 400 ) );
		}
		return self::update_deal( self::only( $input, array( 'deal_id', 'owner_id' ) ) );
	}

	/**
	 * Move a deal to a stage.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function update_deal_stage( array $input ) {
		if ( self::int( $input, 'stage_id' ) <= 0 ) {
			return new WP_Error( 'doublescale_ottokit_missing_stage', __( 'Choose the stage.', 'doublescale' ), array( 'status' => 400 ) );
		}
		return self::update_deal( self::only( $input, array( 'deal_id', 'pipeline_id', 'stage_id' ) ) );
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Add or remove tags or lists on the contact with that email.
	 *
	 * @param array<string, mixed> $input  Fields.
	 * @param string               $kind   'tag' or 'list'.
	 * @param bool                 $attach True to add.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function change_terms( array $input, string $kind, bool $attach ) {
		$contact = self::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$key   = 'tag' === $kind ? 'tag_ids' : 'list_ids';
		$model = 'tag' === $kind ? TagModel::class : ListModel::class;
		$ids   = self::existing_ids( $model, $input[ $key ] ?? array(), $kind );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( array() === $ids ) {
			return new WP_Error(
				'doublescale_ottokit_missing_terms',
				'tag' === $kind ? __( 'Choose at least one tag.', 'doublescale' ) : __( 'Choose at least one list.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		if ( $attach ) {
			self::attach_terms( $contact, 'tag' === $kind ? $ids : array(), 'list' === $kind ? $ids : array() );
			return Payloads::contact( $contact );
		}

		$relation = 'tag' === $kind ? 'tags' : 'lists';
		$contact->load( $relation );
		$current = array();
		foreach ( $contact->{$relation} as $term ) {
			$current[] = (int) $term->id;
		}
		$detach = array_values( array_intersect( $ids, $current ) );

		if ( array() !== $detach ) {
			$contact->{$relation}()->detach( $detach );
			do_action( 'tag' === $kind ? 'doublescale_contact_tag_remove' : 'doublescale_contact_list_remove', $contact, $detach );
		}

		return Payloads::contact( $contact );
	}

	/**
	 * Add tags and lists; the model fires the applied events for new ones only.
	 *
	 * @param ContactModel $contact  Contact.
	 * @param int[]        $tag_ids  Tags.
	 * @param int[]        $list_ids Lists.
	 */
	private static function attach_terms( ContactModel $contact, array $tag_ids, array $list_ids ): void {
		if ( array() !== $tag_ids ) {
			$contact->load( 'tags' );
			$contact->add_tags( $tag_ids );
		}
		if ( array() !== $list_ids ) {
			$contact->load( 'lists' );
			$contact->add_lists( $list_ids );
		}
	}

	/**
	 * Tell listeners the contact's details changed, as the contact screen does.
	 *
	 * @param ContactModel         $contact Contact.
	 * @param array<string, mixed> $changes Field changes.
	 */
	private static function notify_update( ContactModel $contact, array $changes ): void {
		if ( array() === $changes ) {
			return;
		}

		ContactUpdateNotifier::fire(
			$contact,
			array(
				'updated_by' => 'admin',
				'changes'    => $changes,
			)
		);
	}

	/**
	 * The email field, checked and normalised.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return string|WP_Error
	 */
	private static function email( array $input ) {
		$email = isset( $input['email'] ) && is_scalar( $input['email'] ) ? trim( (string) $input['email'] ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_email', __( 'Enter a valid email address.', 'doublescale' ), array( 'status' => 400 ) );
		}
		$normalized = ContactModel::normalize_email( $email );
		return is_string( $normalized ) && '' !== $normalized ? $normalized : $email;
	}

	/**
	 * The contact with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return ContactModel|WP_Error
	 */
	public static function find_contact( array $input ) {
		$email = self::email( $input );
		if ( is_wp_error( $email ) ) {
			return $email;
		}

		$contact = ContactModel::query()->where( 'email', $email )->first();
		if ( ! $contact ) {
			return new WP_Error(
				'doublescale_ottokit_contact_not_found',
				/* translators: %s: email address */
				sprintf( __( 'No contact has the email address %s.', 'doublescale' ), $email ),
				array( 'status' => 404 )
			);
		}

		return $contact;
	}

	/**
	 * Contact columns present in the input, cleaned.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, string>
	 */
	private static function contact_fields( array $input ): array {
		$fields = array();
		foreach ( self::CONTACT_FIELDS as $field ) {
			if ( ! isset( $input[ $field ] ) || ! is_scalar( $input[ $field ] ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $input[ $field ] );
			if ( '' !== $value ) {
				$fields[ $field ] = $value;
			}
		}
		return $fields;
	}

	/**
	 * A clear error when an email, phone or WhatsApp number belongs to another contact.
	 *
	 * @param array<string, string> $fields     Fields to write.
	 * @param int|null              $exclude_id The contact being changed.
	 * @return WP_Error|null
	 */
	private static function identifier_conflict( array $fields, ?int $exclude_id ): ?WP_Error {
		$check = array_intersect_key( $fields, array_flip( array( 'email', 'phone', 'whatsapp_phone' ) ) );
		if ( array() === $check ) {
			return null;
		}

		$conflict = ContactModel::find_identifier_conflict( $check, $exclude_id );
		if ( ! $conflict || empty( $conflict['field'] ) ) {
			return null;
		}

		return new WP_Error(
			'doublescale_ottokit_identifier_taken',
			/* translators: %s: field name (email, phone or whatsapp phone) */
			sprintf( __( 'Another contact already uses this %s.', 'doublescale' ), str_replace( '_', ' ', (string) $conflict['field'] ) ),
			array(
				'status' => 409,
				'field'  => (string) $conflict['field'],
			)
		);
	}

	/**
	 * Ids that exist in a term table, or an error naming the missing ones.
	 *
	 * @param class-string $model Model class.
	 * @param mixed        $raw   Raw ids.
	 * @param string       $kind  'tag' or 'list'.
	 * @return int[]|WP_Error
	 */
	private static function existing_ids( string $model, $raw, string $kind ) {
		$ids = Ids::parse( $raw );
		if ( array() === $ids ) {
			return array();
		}

		$found   = array_map( 'intval', $model::query()->whereIn( 'id', $ids )->pluck( 'id' )->all() );
		$missing = array_values( array_diff( $ids, $found ) );
		if ( array() !== $missing ) {
			return new WP_Error(
				'doublescale_ottokit_unknown_' . $kind,
				'tag' === $kind
					/* translators: %s: comma separated ids */
					? sprintf( __( 'These tags do not exist: %s.', 'doublescale' ), implode( ', ', $missing ) )
					/* translators: %s: comma separated ids */
					: sprintf( __( 'These lists do not exist: %s.', 'doublescale' ), implode( ', ', $missing ) ),
				array( 'status' => 400 )
			);
		}

		return $ids;
	}

	/**
	 * The deal named by deal_id.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return DealModel|WP_Error
	 */
	public static function find_deal( array $input ) {
		$id   = self::int( $input, 'deal_id' );
		$deal = $id > 0 ? DealModel::query()->find( $id ) : null;
		if ( ! $deal ) {
			return new WP_Error( 'doublescale_ottokit_deal_not_found', __( 'That deal does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}
		return $deal;
	}

	/**
	 * The stage to use: the one given (checked against the pipeline), or the
	 * pipeline's first stage when only a pipeline is given.
	 *
	 * @param int  $pipeline_id       Pipeline.
	 * @param int  $stage_id          Stage, or 0.
	 * @param bool $pipeline_required Whether the pipeline must be named by the caller.
	 * @return PipelineStageModel|WP_Error
	 */
	private static function resolve_stage( int $pipeline_id, int $stage_id, bool $pipeline_required ) {
		$pipeline = $pipeline_id > 0 ? PipelineModel::query()->find( $pipeline_id ) : null;
		if ( ! $pipeline ) {
			return new WP_Error(
				'doublescale_ottokit_pipeline_not_found',
				$pipeline_required ? __( 'Choose a pipeline.', 'doublescale' ) : __( 'Choose a pipeline that exists.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$query = PipelineStageModel::query()->where( 'pipeline_id', $pipeline_id );
		$stage = $stage_id > 0
			? $query->where( 'id', $stage_id )->first()
			: $query->orderBy( 'sort_order', 'asc' )->first();

		if ( ! $stage ) {
			return new WP_Error(
				'doublescale_ottokit_stage_not_found',
				$stage_id > 0
					? __( 'That stage is not in the chosen pipeline.', 'doublescale' )
					: __( 'The chosen pipeline has no stages.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		return $stage;
	}

	/**
	 * Move a deal the way the pipeline board does.
	 *
	 * @param int                $deal_id Deal.
	 * @param PipelineStageModel $stage   Target stage.
	 * @return true|WP_Error
	 */
	private static function move( int $deal_id, PipelineStageModel $stage ) {
		$deal = DealModel::query()->find( $deal_id );
		if ( ! $deal ) {
			return self::deal_not_saved();
		}

		if ( (int) $deal->stage_id === (int) $stage->id ) {
			return true;
		}

		$manager = DealManager::instance();
		$moved   = (int) $deal->pipeline_id === (int) $stage->pipeline_id
			? $manager->move_deal_to_stage( $deal_id, (int) $stage->id, get_current_user_id() )
			: $manager->move_deal_to_pipeline( $deal_id, (int) $stage->pipeline_id, (int) $stage->id, get_current_user_id() );

		return $moved ? true : self::deal_not_saved();
	}

	/**
	 * Deal value from the input: null when absent, an error when invalid.
	 *
	 * @param array<string, mixed> $input    Fields.
	 * @param bool                 $required Whether it must be present.
	 * @return float|WP_Error|null
	 */
	private static function value( array $input, bool $required ) {
		if ( ! isset( $input['value'] ) || '' === $input['value'] ) {
			return $required
				? new WP_Error( 'doublescale_ottokit_missing_value', __( 'Enter the deal value.', 'doublescale' ), array( 'status' => 400 ) )
				: null;
		}

		if ( ! is_numeric( $input['value'] ) || (float) $input['value'] < 0 ) {
			return new WP_Error( 'doublescale_ottokit_invalid_value', __( 'The deal value must be a number of 0 or more.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return round( (float) $input['value'], 2 );
	}

	/**
	 * Optional deal fields: priority and expected close date.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, string>|WP_Error
	 */
	private static function deal_extras( array $input ) {
		$out = array();

		if ( isset( $input['priority'] ) && is_scalar( $input['priority'] ) && '' !== $input['priority'] ) {
			$priority = sanitize_key( (string) $input['priority'] );
			if ( ! in_array( $priority, self::PRIORITIES, true ) ) {
				return new WP_Error(
					'doublescale_ottokit_invalid_priority',
					/* translators: %s: allowed values */
					sprintf( __( 'Priority must be one of: %s.', 'doublescale' ), implode( ', ', self::PRIORITIES ) ),
					array( 'status' => 400 )
				);
			}
			$out['priority'] = $priority;
		}

		if ( isset( $input['expected_close_date'] ) && is_scalar( $input['expected_close_date'] ) && '' !== $input['expected_close_date'] ) {
			$time = strtotime( (string) $input['expected_close_date'] );
			if ( false === $time ) {
				return new WP_Error( 'doublescale_ottokit_invalid_date', __( 'The expected close date is not a date.', 'doublescale' ), array( 'status' => 400 ) );
			}
			$out['expected_close_date'] = gmdate( 'Y-m-d', $time );
		}

		return $out;
	}

	/**
	 * A positive integer field, or 0.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @param string               $key   Field.
	 */
	public static function int( array $input, string $key ): int {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? absint( $input[ $key ] ) : 0;
	}

	/**
	 * Only some keys of the input.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @param string[]             $keys  Keys to keep.
	 * @return array<string, mixed>
	 */
	private static function only( array $input, array $keys ): array {
		return array_intersect_key( $input, array_flip( $keys ) );
	}

	/**
	 * The deal could not be saved (usually: the key owner may not change it).
	 */
	private static function deal_not_saved(): WP_Error {
		return new WP_Error( 'doublescale_ottokit_deal_not_saved', __( 'The deal could not be changed.', 'doublescale' ), array( 'status' => 400 ) );
	}
}
