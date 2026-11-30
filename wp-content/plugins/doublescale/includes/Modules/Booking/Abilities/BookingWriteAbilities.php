<?php
/**
 * Booking write abilities: book, cancel and move a meeting.
 *
 * @package DoubleScale\Modules\Booking
 */

namespace DoubleScale\Modules\Booking\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Scope\OwnerScope;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Booking\Capabilities;
use DoubleScale\Modules\Booking\Managers\LocationsManager;
use DoubleScale\Modules\Booking\Models\BookingModel;
use DoubleScale\Modules\Booking\Models\EventModel;
use DoubleScale\Modules\Booking\Services\BookingService;
use DoubleScale\Modules\Booking\Services\BookingValidator;
use DoubleScale\Modules\Booking\Services\GuestSilence;
use DoubleScale\Modules\Contacts\Models\ContactModel;

/**
 * The guest is not told unless the caller asks for it.
 *
 * Silence covers what DoubleScale sends itself ({@see GuestSilence}). When
 * something else of the owner's would still run on the event (an automation, a
 * Zapier hook, the waiting list), the silent change is refused rather than made
 * quietly loud.
 *
 * A booking is never forced outside the booking type's availability.
 */
final class BookingWriteAbilities {

	/**
	 * Booking types with exactly one host to choose, which is all create handles.
	 */
	private const CREATABLE_TYPES = array( 'one-to-one', 'group' );

	/**
	 * Ability definitions.
	 *
	 * @since 1.11.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'has_booking_access' );
		$notify     = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Tell the guest (email, text message, calendar invitation). Off by default. Turn on only when the user asked for the guest to be told. The change is refused while off if an automation, Zapier or the waiting list would still run on it.',
		);
		$when       = array(
			'start'    => array(
				'type'        => 'string',
				'description' => 'Start time as YYYY-MM-DD HH:MM, in timezone. Take it from get-availability.',
			),
			'timezone' => array(
				'type'        => 'string',
				'description' => 'Timezone name, e.g. Africa/Cairo. Defaults to the site timezone.',
			),
		);

		return array(
			'doublescale/create-booking'     => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Book a meeting', 'doublescale' ),
				'description'      => __( 'Book a free time of a one-to-one or group booking type for an existing contact. The time must be one get-availability offers. The guest is NOT told unless notify_guest is true; the host is notified as usual. The booking is confirmed straight away and no payment is collected.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'event_id'   => array(
								'type'        => 'integer',
								'description' => 'Booking type id, from list-booking-hosts.',
							),
							'contact_id' => array(
								'type'        => 'integer',
								'description' => 'The contact who is the guest.',
							),
						),
						$when,
						array(
							'location_type'  => array(
								'type'        => 'string',
								'description' => 'One of the booking type\'s location kinds. Defaults to its first.',
							),
							'location_value' => array(
								'type'        => 'string',
								'description' => 'The guest\'s phone or address, for the attendee_phone and attendee_address kinds.',
							),
							'notify_guest'   => $notify,
						)
					),
					'required'   => array( 'event_id', 'contact_id', 'start' ),
				),
				'meta'             => self::write_meta( false ),
				'execute_callback' => array( self::class, 'create_booking' ),
			),

			'doublescale/cancel-booking'     => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Cancel a booking', 'doublescale' ),
				'description'      => __( 'Cancel one booking and free its time. This cannot be undone. The guest is NOT told unless notify_guest is true. A guest already invited through a connected external calendar may still hear from that calendar.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array(
							'type'        => 'integer',
							'description' => 'Booking id.',
						),
						'reason'       => array(
							'type'        => 'string',
							'maxLength'   => 500,
							'description' => 'Why it is cancelled.',
						),
						'notify_guest' => $notify,
					),
					'required'   => array( 'id' ),
				),
				'meta'             => self::write_meta( true ),
				'execute_callback' => array( self::class, 'cancel_booking' ),
			),

			'doublescale/reschedule-booking' => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Reschedule a booking', 'doublescale' ),
				'description'      => __( 'Move a confirmed booking to another free time, keeping its length. A time that overlaps the booking\'s current one counts as taken. The guest is NOT told unless notify_guest is true. A guest already invited through a connected external calendar may still hear from that calendar.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'id' => array(
								'type'        => 'integer',
								'description' => 'Booking id.',
							),
						),
						$when,
						array( 'notify_guest' => $notify )
					),
					'required'   => array( 'id', 'start' ),
				),
				'meta'             => self::write_meta( false ),
				'execute_callback' => array( self::class, 'reschedule_booking' ),
			),
		);
	}

	/**
	 * Book a free time.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_booking( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'event_id', 'contact_id', 'start' ) ),
				AbilityInput::id( $input['event_id'] ?? null, 'event_id' ),
				AbilityInput::id( $input['contact_id'] ?? null, 'contact_id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$event = EventModel::query()->with( 'calendar' )->where( 'id', (int) $input['event_id'] )->first();
		if ( ! $event || ! Capabilities::can_manage_event( $event->id ) ) {
			// One answer for a missing type and for someone else's.
			return AbilityResult::not_found( __( 'No booking type found with that id.', 'doublescale' ) );
		}

		if ( $event->is_disabled || 'active' !== (string) $event->status ) {
			return self::refuse( 'doublescale_booking_type_off', __( 'This booking type is switched off.', 'doublescale' ) );
		}

		if ( ! in_array( (string) $event->type, self::CREATABLE_TYPES, true ) ) {
			return self::refuse( 'doublescale_booking_type_unsupported', __( 'Round-robin and collective bookings need a host to be chosen: book them from the Bookings screen.', 'doublescale' ) );
		}

		$contact = OwnerScope::current()->apply_contact_visibility( ContactModel::query() )->where( 'id', (int) $input['contact_id'] )->first();
		if ( ! $contact ) {
			return AbilityResult::not_found( __( 'No contact found with that id.', 'doublescale' ) );
		}

		if ( ! is_email( (string) $contact->email ) ) {
			return self::refuse( 'doublescale_contact_without_email', __( 'This contact has no email address, which a booking needs.', 'doublescale' ) );
		}

		$timezone = self::timezone( $input );
		if ( is_wp_error( $timezone ) ) {
			return $timezone;
		}

		$start = self::start( $input, $timezone );
		if ( is_wp_error( $start ) ) {
			return $start;
		}

		$location = self::location( $event, $input );
		if ( is_wp_error( $location ) ) {
			return $location;
		}

		$notify = rest_sanitize_boolean( $input['notify_guest'] ?? false );
		if ( ! $notify ) {
			$blocked = self::silence_refusal( 'created', null );
			if ( $blocked ) {
				return $blocked;
			}
		}

		$duration = (int) $event->duration;
		if ( ! self::is_offered( $event, $start, $duration, $timezone ) ) {
			return self::not_free();
		}

		$name = trim( $contact->first_name . ' ' . $contact->last_name );
		$book = static function () use ( $event, $contact, $name, $start, $duration, $timezone, $location ) {
			$service  = apply_filters( 'doublescale_booking_booking_service_instance', new BookingService() );
			$invitees = $service->validate_invitee(
				$event,
				array(
					array(
						'name'  => '' !== $name ? $name : (string) $contact->email,
						'email' => (string) $contact->email,
					),
				)
			);
			// The stored contact is the truth: booking them must not rename them.
			$invitees[0]['keep_name'] = true;

			return $service->book_event_slot( $event, $event->calendar_id, $start, $duration, $timezone, $invitees, $location, 'scheduled' );
		};

		try {
			$booking = $notify ? $book() : GuestSilence::run( $book );
		} catch ( \Throwable $e ) {
			return self::refuse( 'doublescale_booking_failed', wp_strip_all_tags( $e->getMessage() ) );
		}

		return self::result( 'created', (int) $booking->id, $notify );
	}

	/**
	 * Cancel one booking.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function cancel_booking( $input ) {
		$input   = (array) $input;
		$booking = self::manageable_booking( $input );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		if ( 'cancelled' === (string) $booking->status ) {
			return array(
				'updated'    => false,
				'booking_id' => (int) $booking->id,
				'message'    => __( 'This booking is already cancelled.', 'doublescale' ),
			);
		}

		if ( ! in_array( (string) $booking->status, array( 'scheduled', 'pending', 'waiting' ), true ) ) {
			return self::refuse( 'doublescale_booking_closed', __( 'Only an upcoming booking can be cancelled.', 'doublescale' ) );
		}

		$notify = rest_sanitize_boolean( $input['notify_guest'] ?? false );
		if ( ! $notify ) {
			$blocked = self::silence_refusal( 'cancelled', $booking );
			if ( $blocked ) {
				return $blocked;
			}
		}

		$error = self::change(
			$booking,
			array(
				'status'              => 'cancelled',
				'cancellation_reason' => sanitize_textarea_field( (string) ( $input['reason'] ?? '' ) ),
			),
			$notify
		);

		return $error ? $error : self::result( 'cancelled', (int) $booking->id, $notify );
	}

	/**
	 * Move a booking to another free time.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reschedule_booking( $input ) {
		$input   = (array) $input;
		$missing = AbilityInput::required( $input, array( 'id', 'start' ) );
		if ( $missing ) {
			return $missing;
		}

		$booking = self::manageable_booking( $input );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}

		if ( 'scheduled' !== (string) $booking->status ) {
			return self::refuse( 'doublescale_booking_closed', __( 'Only a confirmed booking can be rescheduled.', 'doublescale' ) );
		}

		$event = $booking->event_id ? EventModel::query()->with( 'calendar' )->where( 'id', (int) $booking->event_id )->first() : null;
		if ( ! $event || ! in_array( (string) $event->type, self::CREATABLE_TYPES, true ) ) {
			return self::refuse( 'doublescale_booking_type_unsupported', __( 'This booking can only be rescheduled from the Bookings screen.', 'doublescale' ) );
		}

		$timezone = self::timezone( $input );
		if ( is_wp_error( $timezone ) ) {
			return $timezone;
		}

		$start = self::start( $input, $timezone );
		if ( is_wp_error( $start ) ) {
			return $start;
		}

		$duration = (int) $booking->slot_time;
		if ( $start->getTimestamp() === strtotime( $booking->start_time . ' UTC' ) ) {
			return array(
				'updated'     => false,
				'booking_id'  => (int) $booking->id,
				'message'     => __( 'The booking already starts at that time.', 'doublescale' ),
			);
		}

		$notify = rest_sanitize_boolean( $input['notify_guest'] ?? false );
		if ( ! $notify ) {
			$blocked = self::silence_refusal( 'rescheduled', $booking );
			if ( $blocked ) {
				return $blocked;
			}
		}

		if ( ! self::is_offered( $event, $start, $duration, $timezone ) ) {
			return self::not_free();
		}

		// The screen's route reads the new time in the booking's own timezone.
		$own_zone = (string) $booking->timezone;
		$local    = clone $start;
		$local->setTimezone( new \DateTimeZone( '' !== $own_zone ? $own_zone : 'UTC' ) );

		$error = self::change( $booking, array( 'start_time' => $local->format( 'Y-m-d H:i:s' ) ), $notify );

		return $error ? $error : self::result( 'rescheduled', (int) $booking->id, $notify );
	}

	/**
	 * The booking named in the input, if the caller may change it.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return BookingModel|\WP_Error
	 */
	private static function manageable_booking( array $input ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'id' ) ),
				AbilityInput::id( $input['id'] ?? null, 'id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$booking = BookingModel::find( (int) $input['id'] );
		if ( ! $booking || ! Capabilities::can_manage_booking( $booking->id ) ) {
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		return $booking;
	}

	/**
	 * Change a booking through the screen's own route, so slots, logs and events
	 * behave exactly as they do there.
	 *
	 * @param BookingModel         $booking Booking.
	 * @param array<string, mixed> $params  Route parameters.
	 * @param bool                 $notify  Whether to tell the guest.
	 * @return \WP_Error|null
	 */
	private static function change( BookingModel $booking, array $params, bool $notify ): ?\WP_Error {
		$send = static function () use ( $booking, $params ) {
			$request = new \WP_REST_Request( 'PUT', '/doublescale/v1/booking/bookings/' . (int) $booking->id );
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}

			return rest_do_request( $request );
		};

		$response = $notify ? $send() : GuestSilence::run( $send );

		if ( $response->is_error() ) {
			$error = $response->as_error();

			return self::refuse( 'doublescale_booking_failed', wp_strip_all_tags( $error->get_error_message() ) );
		}

		if ( $notify ) {
			// Telling the guest again lifts an earlier silent booking's mark, so
			// their reminders come back too.
			$booking->meta()->where( 'meta_key', GuestSilence::META )->delete();
		}

		return null;
	}

	/**
	 * What a successful change returns.
	 *
	 * @param string $done   created, cancelled or rescheduled.
	 * @param int    $id     Booking id.
	 * @param bool   $notify Whether the guest was to be told.
	 * @return array<string, mixed>
	 */
	private static function result( string $done, int $id, bool $notify ): array {
		$booking = BookingModel::find( $id );

		$note = $notify
			? __( 'The guest is told according to this booking type\'s notification settings.', 'doublescale' )
			: __( 'DoubleScale sent the guest nothing. Tell the user the guest has not been told.', 'doublescale' );
		if ( ! $notify && 'created' !== $done && $booking && ! GuestSilence::not_invited( $booking ) ) {
			$note .= ' ' . __( 'The guest was invited earlier: if a Google, Outlook, Apple or Zoom account is connected, it may tell them about this change, and later reminders still go out.', 'doublescale' );
		}

		return array(
			// The audit hook reads `created` / `updated`.
			( 'created' === $done ? 'created' : 'updated' ) => true,
			'action'         => $done,
			'booking_id'     => $id,
			'status'         => (string) ( $booking->status ?? '' ),
			'start_time_utc' => (string) ( $booking->start_time ?? '' ),
			'end_time_utc'   => (string) ( $booking->end_time ?? '' ),
			'guest_told'     => $notify,
			'note'           => $note,
		);
	}

	/**
	 * The refusal for a silent change that would not stay silent.
	 *
	 * @param string            $event   Lifecycle event.
	 * @param BookingModel|null $booking Booking.
	 * @return \WP_Error|null
	 */
	private static function silence_refusal( string $event, ?BookingModel $booking ): ?\WP_Error {
		$reasons = GuestSilence::blockers( $event, $booking );
		if ( array() === $reasons ) {
			return null;
		}

		// Their names are the business of people who may open Automations.
		if ( ! Permissions::can_access_automations() ) {
			$reasons = array( __( 'something this site runs on that booking event (ask an administrator)', 'doublescale' ) );
		}

		return self::refuse(
			'doublescale_booking_cannot_be_silent',
			sprintf(
				/* translators: %s: list of reasons */
				__( 'Nothing was changed. This cannot be done without risking a message to the guest, because of: %s. Tell the user, and set notify_guest to true only if they want the guest told and all of this to run.', 'doublescale' ),
				implode( '; ', $reasons )
			)
		);
	}

	/**
	 * Whether the booking page itself would offer this time.
	 *
	 * @param EventModel $event    Booking type.
	 * @param \DateTime  $start    Start.
	 * @param int        $duration Minutes.
	 * @param string     $timezone Timezone name.
	 */
	private static function is_offered( $event, \DateTime $start, int $duration, string $timezone ): bool {
		try {
			if ( ! $event->get_booking_available_slots( clone $start, $duration, $timezone, null ) ) {
				return false;
			}

			// The check above knows only working hours and clashes. The offered
			// list also applies notice, date range, limits, the time grid and
			// outside calendars. A fresh model: it caches availability.
			$fresh = EventModel::query()->with( 'calendar' )->where( 'id', (int) $event->id )->first();
			$days  = $fresh->get_available_slots( $start->format( 'Y-m-d' ), $timezone, $duration );
		} catch ( \Throwable $e ) {
			return false;
		}

		$wanted = $start->format( 'Y-m-d H:i:s' );
		foreach ( is_array( $days ) ? $days : array() as $times ) {
			foreach ( is_array( $times ) ? $times : array() as $slot ) {
				if ( ( $slot['start'] ?? '' ) === $wanted ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return string|\WP_Error
	 */
	private static function timezone( array $input ) {
		$timezone = isset( $input['timezone'] ) && '' !== (string) $input['timezone'] ? (string) $input['timezone'] : wp_timezone_string();
		if ( ! in_array( $timezone, timezone_identifiers_list(), true ) && ! preg_match( '/^[+-]\d{2}:\d{2}$/', $timezone ) ) {
			return new \WP_Error( 'doublescale_invalid_value', __( 'timezone must be a timezone name such as Africa/Cairo.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return $timezone;
	}

	/**
	 * @param array<string, mixed> $input    Ability input.
	 * @param string               $timezone Timezone name.
	 * @return \DateTime|\WP_Error A future moment.
	 */
	private static function start( array $input, string $timezone ) {
		$raw  = trim( (string) ( $input['start'] ?? '' ) );
		$text = str_replace( 'T', ' ', $raw );
		if ( 16 === strlen( $text ) ) {
			$text .= ':00';
		}

		$parsed = \DateTime::createFromFormat( '!Y-m-d H:i:s', $text, new \DateTimeZone( $timezone ) );
		if ( ! $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $text ) {
			return new \WP_Error( 'doublescale_invalid_value', __( 'start must be a real date and time written YYYY-MM-DD HH:MM.', 'doublescale' ), array( 'status' => 400 ) );
		}

		try {
			return BookingValidator::validate_start_date( $text, $timezone );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'doublescale_invalid_value', __( 'start must be in the future.', 'doublescale' ), array( 'status' => 400 ) );
		}
	}

	/**
	 * The location stored on the booking, shaped as the Add booking dialog does.
	 *
	 * @param EventModel           $event Booking type.
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function location( $event, array $input ) {
		$offered = array();
		foreach ( is_array( $event->location ) ? $event->location : array() as $option ) {
			$offered[ (string) ( $option['type'] ?? '' ) ] = $option;
		}

		$type = (string) ( $input['location_type'] ?? '' );
		if ( '' === $type ) {
			$type = (string) ( array_keys( $offered )[0] ?? '' );
		}

		if ( '' === $type || ! isset( $offered[ $type ] ) ) {
			return self::refuse(
				'doublescale_booking_location',
				/* translators: %s: location kinds */
				sprintf( __( 'location_type must be one of this booking type\'s location kinds: %s.', 'doublescale' ), implode( ', ', array_keys( $offered ) ) )
			);
		}

		if ( LocationsManager::is_pro_conferencing_type( $type ) && ! LocationsManager::is_pro_active() ) {
			return self::refuse( 'doublescale_booking_location', __( 'That location needs DoubleScale Pro.', 'doublescale' ) );
		}

		if ( 'attendee_phone' === $type || 'attendee_address' === $type ) {
			$value = sanitize_text_field( (string) ( $input['location_value'] ?? '' ) );
			if ( '' === $value ) {
				return self::refuse(
					'doublescale_booking_location',
					/* translators: %s: location kind */
					sprintf( __( 'The location kind %s needs location_value (the guest\'s phone or address).', 'doublescale' ), $type )
				);
			}

			return array(
				'type'  => $type,
				'label' => 'attendee_phone' === $type ? 'Attendee Phone' : 'Attendee Address',
				'value' => $value,
			);
		}

		$option = $offered[ $type ];
		$fields = (array) ( $option['fields'] ?? array() );
		if ( ! empty( $option['id'] ) ) {
			return array(
				'type'  => $type,
				'id'    => $option['id'],
				'label' => (string) ( $fields['location'] ?? '' ),
				'value' => (string) ( $fields['description'] ?? '' ),
			);
		}

		$known = array(
			'person_address' => array( 'Person Address', 'location' ),
			'person_phone'   => array( 'Person Phone', 'phone' ),
			'online'         => array( 'Online', 'meeting_url' ),
			'zoom'           => array( 'Zoom', '' ),
			'ms-teams'       => array( 'Microsoft Teams', '' ),
			'google-meet'    => array( 'Google Meet', '' ),
		);
		if ( ! isset( $known[ $type ] ) ) {
			return self::refuse( 'doublescale_booking_location', __( 'This location kind can only be booked from the Bookings screen.', 'doublescale' ) );
		}

		$location = array(
			'type'  => $type,
			'label' => $known[ $type ][0],
		);
		if ( '' !== $known[ $type ][1] ) {
			$location['value'] = (string) ( $fields[ $known[ $type ][1] ] ?? '' );
		}

		return $location;
	}

	private static function not_free(): \WP_Error {
		return self::refuse( 'doublescale_booking_time_taken', __( 'That time is not free for this booking type. Call get-availability for the times that are.', 'doublescale' ) );
	}

	private static function refuse( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => 409 ) );
	}

	/**
	 * @param bool $destructive Whether the change cannot be undone.
	 * @return array<string, mixed>
	 */
	private static function write_meta( bool $destructive ): array {
		return array(
			'annotations' => array(
				'readonly'      => false,
				'destructive'   => $destructive,
				'idempotent'    => false,
				'openWorldHint' => true,
			),
		);
	}
}
