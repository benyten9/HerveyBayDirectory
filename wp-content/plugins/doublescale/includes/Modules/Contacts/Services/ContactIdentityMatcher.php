<?php
/**
 * Safe contact matching for data that arrives from outside: imports, webhooks,
 * automation triggers.
 *
 * Same rules as connected forms (Form::resolve_contact()):
 *
 * - Email decides alone. Phone, then WhatsApp, only match when there is no email:
 *   a known phone sent with a new email is someone else sharing the number (a
 *   household, a company line), not a reason to rewrite that contact.
 * - A matched contact's email, phone and WhatsApp are only filled when empty and
 *   nobody else holds them; they are never replaced.
 * - A new contact never takes a phone or WhatsApp number another contact holds
 *   (both columns are unique); it is created without it, with a note.
 * - Statuses (email/sms/whatsapp) move to "subscribed" only from '', unverified or
 *   pending, never out of unsubscribed, bounced or blocked, and never from
 *   subscribed back to unverified/pending. An explicit opt-out (unsubscribed,
 *   bounced, blocked) is applied: removing consent is always safe.
 *
 * @package DoubleScale
 */

namespace DoubleScale\Modules\Contacts\Services;

use DoubleScale\Modules\Activities\Models\ActivityModel;
use DoubleScale\Modules\Contacts\Models\ContactModel;

defined( 'ABSPATH' ) || exit;

final class ContactIdentityMatcher {

	/** Statuses a contact may be moved to "subscribed" from. */
	const UPGRADABLE_STATUSES = array( '', 'unverified', 'pending' );

	/** Statuses that withdraw consent; always applied when given explicitly. */
	const OPT_OUT_STATUSES = array( 'unsubscribed', 'bounced', 'blocked' );

	/** Status columns the rules apply to. */
	const STATUS_FIELDS = array( 'email_status', 'sms_status', 'whatsapp_status' );

	/** Unique number columns. */
	const NUMBER_FIELDS = array( 'phone', 'whatsapp_phone' );

	/**
	 * The existing contact this data belongs to.
	 *
	 * @param array<string, mixed> $data Contact data (raw or normalized; `country` helps WhatsApp).
	 * @return array{contact: ContactModel, field: string}|null
	 */
	public static function find_match( array $data ) {
		$normalized = ContactModel::normalize_contact_data( $data );

		if ( ! empty( $normalized['email'] ) ) {
			$contact = ContactModel::get_by_email( $normalized['email'] );
			return $contact ? array(
				'contact' => $contact,
				'field'   => 'email',
			) : null;
		}

		foreach ( self::NUMBER_FIELDS as $field ) {
			if ( empty( $normalized[ $field ] ) ) {
				continue;
			}
			$contact = ContactModel::where( $field, $normalized[ $field ] )->first();
			if ( $contact ) {
				return array(
					'contact' => $contact,
					'field'   => $field,
				);
			}
		}

		return null;
	}

	/**
	 * Phone / WhatsApp numbers in $data that another contact already holds.
	 *
	 * @param array<string, mixed> $data       Contact data.
	 * @param int|null             $exclude_id Contact being saved (null when creating).
	 * @return array<string, array{0: string, 1: ContactModel}> field => [number, owner].
	 */
	public static function numbers_held_by_others( array $data, $exclude_id = null ) {
		$normalized = ContactModel::normalize_contact_data( $data );
		$held       = array();

		foreach ( self::NUMBER_FIELDS as $field ) {
			if ( empty( $normalized[ $field ] ) ) {
				continue;
			}
			$query = ContactModel::where( $field, $normalized[ $field ] );
			if ( null !== $exclude_id ) {
				$query->where( 'id', '!=', (int) $exclude_id );
			}
			$owner = $query->first();
			if ( $owner ) {
				$held[ $field ] = array( (string) $normalized[ $field ], $owner );
			}
		}

		return $held;
	}

	/**
	 * Whether a status column may move from $current to $new.
	 *
	 * @param string $current Stored status.
	 * @param string $new     Incoming status.
	 * @return bool
	 */
	public static function status_change_allowed( $current, $new ) {
		$current = (string) $current;
		$new     = (string) $new;

		if ( '' === $new || $new === $current ) {
			return false;
		}

		if ( in_array( $new, self::OPT_OUT_STATUSES, true ) ) {
			return true;
		}

		// "subscribed", "unverified", "pending": only from a status that has no answer yet.
		// Never out of unsubscribed/bounced/blocked, never down from subscribed.
		return in_array( $current, self::UPGRADABLE_STATUSES, true );
	}

	/**
	 * The part of $data that may be written onto an existing contact.
	 *
	 * Identifiers fill blanks only (and only when nobody else holds them); status
	 * columns follow {@see status_change_allowed()}; other fields pass through.
	 *
	 * @param ContactModel         $contact Existing contact.
	 * @param array<string, mixed> $data    Incoming data.
	 * @return array<string, mixed>
	 */
	public static function safe_update_attributes( ContactModel $contact, array $data ) {
		$data  = ContactModel::normalize_contact_data( $data );
		$apply = array();

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, self::STATUS_FIELDS, true ) ) {
				if ( is_scalar( $value ) && self::status_change_allowed( (string) $contact->getAttribute( $key ), (string) $value ) ) {
					$apply[ $key ] = (string) $value;
				}
				continue;
			}

			if ( 'email' === $key || in_array( $key, self::NUMBER_FIELDS, true ) ) {
				if ( null === $value || '' === $value || '' !== (string) $contact->getAttribute( $key ) ) {
					continue;
				}
				if ( ContactModel::find_identifier_conflict( array( $key => $value ), (int) $contact->id ) ) {
					continue;
				}
			}

			$apply[ $key ] = $value;
		}

		return $apply;
	}

	/**
	 * Find the contact by the rules above, then update it safely or create it.
	 *
	 * @param array<string, mixed> $data       Contact columns.
	 * @param string               $note_title Title of the system note left when data is held back.
	 * @param callable|null        $create     Optional creator, receives the attributes (e.g. owner routing).
	 * @return array{contact: ContactModel, existing: bool}
	 */
	public static function upsert( array $data, $note_title, $create = null ) {
		$normalized = ContactModel::normalize_contact_data( $data );
		$match      = self::find_match( $normalized );

		if ( $match ) {
			$contact = $match['contact'];
			$apply   = self::safe_update_attributes( $contact, $normalized );
			if ( ! empty( $apply ) ) {
				$contact->fill( $apply );
				$contact->save();
			}
			return array(
				'contact'  => $contact,
				'existing' => true,
			);
		}

		$held = self::numbers_held_by_others( $normalized );
		foreach ( array_keys( $held ) as $field ) {
			unset( $normalized[ $field ] );
		}

		$contact = is_callable( $create )
			? call_user_func( $create, $normalized )
			: ContactModel::create( $normalized );

		if ( $contact instanceof ContactModel ) {
			self::note_held_numbers( $contact, $held, $note_title );
		}

		return array(
			'contact'  => $contact,
			'existing' => false,
		);
	}

	/**
	 * Note on a new contact which numbers were not saved because someone else holds them.
	 *
	 * @param ContactModel                                     $contact Contact.
	 * @param array<string, array{0: string, 1: ContactModel}> $held    From numbers_held_by_others().
	 * @param string                                           $title   Note title.
	 * @return void
	 */
	public static function note_held_numbers( ContactModel $contact, array $held, $title ) {
		foreach ( $held as $field => $pair ) {
			list( $number, $owner ) = $pair;
			self::add_note(
				$contact,
				$title,
				sprintf(
					/* translators: 1: "phone" or "WhatsApp number", 2: the number, 3: the other contact's name or email */
					__( 'This contact came in with the %1$s %2$s, which belongs to %3$s, so it was not saved on this contact.', 'doublescale' ),
					'phone' === $field ? __( 'phone', 'doublescale' ) : __( 'WhatsApp number', 'doublescale' ),
					$number,
					self::contact_label( $owner )
				)
			);
		}
	}

	/**
	 * Add a system note to a contact. Never throws.
	 *
	 * @param ContactModel $contact Contact.
	 * @param string       $title   Note title.
	 * @param string       $text    Note text.
	 * @return void
	 */
	public static function add_note( ContactModel $contact, $title, $text ) {
		if ( ! class_exists( ActivityModel::class ) || ! function_exists( 'doublescale_table_exists' ) || ! doublescale_table_exists( 'activities' ) ) {
			return;
		}
		try {
			ActivityModel::create(
				array(
					'contact_id'    => $contact->id,
					'activity_type' => 'note',
					'data'          => array(
						'title' => (string) $title,
						'type'  => 'system',
						'note'  => (string) $text,
					),
					'user_id'       => null,
				)
			);
		} catch ( \Throwable $e ) {
			if ( function_exists( 'doublescale_get_logger' ) ) {
				doublescale_get_logger()->warning(
					'Could not add a contact matching note',
					array(
						'code'       => 'contact_matching_note_failed',
						'contact_id' => $contact->id,
						'error'      => $e->getMessage(),
					)
				);
			}
		}
	}

	/**
	 * A short name for a contact in a note: full name, else email, else #id.
	 *
	 * @param ContactModel $contact Contact.
	 * @return string
	 */
	public static function contact_label( ContactModel $contact ) {
		$name = trim( (string) $contact->first_name . ' ' . (string) $contact->last_name );
		if ( '' !== $name ) {
			return $name;
		}
		if ( '' !== (string) $contact->email ) {
			return (string) $contact->email;
		}
		return '#' . $contact->id;
	}
}
