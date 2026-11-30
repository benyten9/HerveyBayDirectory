<?php
/**
 * Read-only booking abilities.
 *
 * @package DoubleScale\Modules\Booking
 */

namespace DoubleScale\Modules\Booking\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityScope;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Booking\Models\BookingModel;
use DoubleScale\Modules\Booking\Models\CalendarModel;
use DoubleScale\Modules\Booking\Models\EventModel;

/**
 * "What is on my calendar" is the question this answers, and answering it
 * moves nothing.
 *
 * The writes live in {@see BookingWriteAbilities}, where telling the person who
 * booked is off unless the caller asks for it.
 *
 * Ownership is unusual here. A booking has no owner column — hosts live in a
 * separate `booking_hosts` table — so scoping is a whereHas on that relation
 * rather than the AbilityScope::apply() used everywhere else.
 */
final class BookingAbilities {

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'has_booking_access' );

		return array(
			'doublescale/list-bookings' => array(
				'module_slug'      => 'booking',
				'label'            => __( 'List bookings', 'doublescale' ),
				'description'      => __( 'List bookings with their time, status, event, and the contact who booked. Unless you can manage all bookings you see only bookings you host — check get-context first. Read-only: this never books, reschedules, or cancels anything.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'status'     => array(
							'type'        => 'string',
							'description' => 'Filter by booking status.',
							'enum'        => array( 'scheduled', 'completed', 'cancelled', 'no-show', 'pending' ),
						),
						'from'       => array(
							'type'        => 'string',
							'description' => 'Only bookings starting on or after this date (YYYY-MM-DD).',
						),
						'to'         => array(
							'type'        => 'string',
							'description' => 'Only bookings starting on or before this date (YYYY-MM-DD).',
						),
						'contact_id' => array(
							'type'        => 'integer',
							'description' => 'Only bookings made by this contact.',
						),
						'limit'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'offset'     => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
				'execute_callback' => array( self::class, 'list_bookings' ),
			),

			'doublescale/get-booking'   => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Get booking', 'doublescale' ),
				'description'      => __( 'One booking with its time, status, event, hosts, and the contact who booked.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Booking id.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => array( self::class, 'get_booking' ),
			),

			'doublescale/list-booking-hosts' => array(
				'module_slug'      => 'booking',
				'label'            => __( 'List booking hosts', 'doublescale' ),
				'description'      => __( 'The people (and teams) who take bookings, with the booking types each one offers: name, kind, length and whether it is switched off. Unless you can manage all bookings you see only your own. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'execute_callback' => array( self::class, 'list_booking_hosts' ),
			),

			'doublescale/get-availability' => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Get availability', 'doublescale' ),
				'description'      => __( 'The free times of one booking type over the next few days, as the booking page would offer them. Read-only: nothing is booked or held. Times are in the timezone you ask for.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array(
							'type'        => 'integer',
							'description' => 'Booking type id, from list-booking-hosts.',
						),
						'date'     => array(
							'type'        => 'string',
							'description' => 'First day, YYYY-MM-DD. Defaults to today.',
						),
						'days'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 31,
							'default'     => 7,
							'description' => 'How many days to show.',
						),
						'timezone' => array(
							'type'        => 'string',
							'description' => 'Timezone name, e.g. Africa/Cairo. Defaults to the site timezone.',
						),
					),
					'required'   => array( 'event_id' ),
				),
				'execute_callback' => array( self::class, 'get_availability' ),
			),

			'doublescale/get-booking-summary' => array(
				'module_slug'      => 'booking',
				'label'            => __( 'Get booking summary', 'doublescale' ),
				'description'      => __( 'Booking counts by status, plus how many are upcoming. Scoped the same way as list-bookings: if your scope is "own", these are the bookings you host only.', 'doublescale' ),
				'category'         => AbilityCategories::BOOKING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'from' => array(
							'type'        => 'string',
							'description' => 'Count bookings starting on or after this date (YYYY-MM-DD).',
						),
						'to'   => array(
							'type'        => 'string',
							'description' => 'Count bookings starting on or before this date (YYYY-MM-DD).',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_booking_summary' ),
			),
		);
	}

	/**
	 * Booking counts by status, plus upcoming.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function get_booking_summary( $input ) {
		$input    = (array) $input;
		$sees_all = self::sees_all();

		$by_status = array();
		foreach ( self::scoped_query( $input, $sees_all )->get() as $booking ) {
			$status               = (string) $booking->status;
			$by_status[ $status ] = ( $by_status[ $status ] ?? 0 ) + 1;
		}

		$upcoming = self::scoped_query( $input, $sees_all )
			->where( 'start_time', '>=', gmdate( 'Y-m-d H:i:s' ) )
			->where( 'status', 'scheduled' )
			->count();

		return array(
			'total'     => (int) self::scoped_query( $input, $sees_all )->count(),
			'upcoming'  => (int) $upcoming,
			'by_status' => $by_status,
			'scope'     => AbilityScope::label( $sees_all ),
		);
	}

	/**
	 * A fresh query with host scoping and date filters applied.
	 *
	 * Fresh each call so the summary can count several variations without one
	 * filter leaking into the next.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input    Ability input.
	 * @param bool                 $sees_all Whether the caller sees every booking.
	 * @return \DoubleScale\Vendor\Illuminate\Database\Eloquent\Builder
	 */
	private static function scoped_query( array $input, bool $sees_all ) {
		$query = BookingModel::query();

		if ( ! $sees_all ) {
			$user_id = get_current_user_id();
			$query->whereHas(
				'hosts',
				static function ( $host_query ) use ( $user_id ) {
					$host_query->where( 'user_id', $user_id );
				}
			);
		}

		if ( ! empty( $input['from'] ) ) {
			$query->where( 'start_time', '>=', sanitize_text_field( (string) $input['from'] ) . ' 00:00:00' );
		}

		if ( ! empty( $input['to'] ) ) {
			$query->where( 'start_time', '<=', sanitize_text_field( (string) $input['to'] ) . ' 23:59:59' );
		}

		return $query;
	}

	/**
	 * Whether the caller sees every booking or only the ones they host.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	private static function sees_all(): bool {
		return Permissions::can_manage_all_bookings() || Permissions::is_crm_manager();
	}

	/**
	 * Calendars (hosts) the caller may see, with their booking types.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_booking_hosts( $input ): array {
		unset( $input );

		$query = CalendarModel::query()->with( array( 'events', 'user' ) )->orderBy( 'name' );
		if ( ! self::sees_all() ) {
			$query->where( 'user_id', get_current_user_id() );
		}

		$hosts = array();
		foreach ( $query->get() as $calendar ) {
			$events = array();
			foreach ( ( $calendar->events ?? array() ) as $event ) {
				$events[] = array(
					'id'       => (int) $event->id,
					'name'     => (string) $event->name,
					'type'     => (string) $event->type,
					'duration' => (int) $event->duration,
					'status'   => (string) $event->status,
					'disabled' => (bool) $event->is_disabled,
				);
			}

			$hosts[] = array(
				'id'     => (int) $calendar->id,
				'name'   => (string) $calendar->name,
				'kind'   => (string) $calendar->type,
				'status' => (string) $calendar->status,
				'person' => (string) ( $calendar->user->display_name ?? '' ),
				'events' => $events,
			);
		}

		return array(
			'hosts' => $hosts,
			'total' => count( $hosts ),
		);
	}

	/**
	 * Free times of one booking type.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_availability( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'event_id' ) ),
				AbilityInput::id( $input['event_id'] ?? null, 'event_id' ),
				AbilityInput::date( $input['date'] ?? null, 'date' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$timezone = isset( $input['timezone'] ) && '' !== (string) $input['timezone'] ? (string) $input['timezone'] : wp_timezone_string();
		if ( ! in_array( $timezone, timezone_identifiers_list(), true ) && ! preg_match( '/^[+-]\d{2}:\d{2}$/', $timezone ) ) {
			return new \WP_Error(
				'doublescale_invalid_value',
				__( 'timezone must be a timezone name such as Africa/Cairo.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$event = EventModel::query()->with( 'calendar' )->where( 'id', (int) $input['event_id'] )->first();
		if ( ! $event ) {
			// Same answer as for a booking type the caller may not see, so the two
			// cannot be told apart.
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		if ( ! self::sees_all() && (int) ( $event->calendar->user_id ?? 0 ) !== get_current_user_id() ) {
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		if ( $event->is_disabled || 'active' !== (string) $event->status ) {
			return new \WP_Error(
				'doublescale_booking_type_off',
				__( 'This booking type is switched off, so it offers no times.', 'doublescale' ),
				array( 'status' => 409 )
			);
		}

		$days  = isset( $input['days'] ) ? max( 1, min( 31, (int) $input['days'] ) ) : 7;
		$start = ! empty( $input['date'] ) ? (string) $input['date'] : gmdate( 'Y-m-d' );

		try {
			$slots = $event->get_available_slots( $start, $timezone, (int) $event->duration );
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'doublescale_booking_no_times',
				__( 'This booking type has no times to offer right now (check its availability settings).', 'doublescale' ),
				array( 'status' => 409 )
			);
		}

		$last = gmdate( 'Y-m-d', strtotime( $start . ' +' . ( $days - 1 ) . ' days' ) );
		$out  = array();
		$slots = is_array( $slots ) ? $slots : array();
		foreach ( $slots as $day => $times ) {
			if ( (string) $day < $start || (string) $day > $last ) {
				continue;
			}
			$list = array();
			foreach ( is_array( $times ) ? $times : array() as $slot ) {
				$list[] = array(
					'start'     => (string) ( $slot['start'] ?? '' ),
					'end'       => (string) ( $slot['end'] ?? '' ),
					'remaining' => (int) ( $slot['remaining'] ?? 0 ),
				);
			}
			if ( array() !== $list ) {
				$out[ (string) $day ] = $list;
			}
		}

		return array(
			'event_id' => (int) $event->id,
			'name'     => (string) $event->name,
			'duration' => (int) $event->duration,
			'timezone' => $timezone,
			'from'     => $start,
			'to'       => $last,
			'days'     => $out,
		);
	}

	/**
	 * List bookings, scoped to the caller's own unless they manage all.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_bookings( $input ) {
		$input  = (array) $input;
		$limit  = AbilityResult::limit( $input );
		$offset = AbilityResult::offset( $input );

		$query = BookingModel::query()->with( array( 'event', 'contact' ) );

		$sees_all = self::sees_all();
		if ( ! $sees_all ) {
			$user_id = get_current_user_id();
			$query->whereHas(
				'hosts',
				static function ( $host_query ) use ( $user_id ) {
					$host_query->where( 'user_id', $user_id );
				}
			);
		}

		if ( ! empty( $input['status'] ) ) {
			$query->where( 'status', sanitize_text_field( (string) $input['status'] ) );
		}

		if ( ! empty( $input['contact_id'] ) ) {
			$query->where( 'contact_id', (int) $input['contact_id'] );
		}

		if ( ! empty( $input['from'] ) ) {
			$query->where( 'start_time', '>=', sanitize_text_field( (string) $input['from'] ) . ' 00:00:00' );
		}

		if ( ! empty( $input['to'] ) ) {
			$query->where( 'start_time', '<=', sanitize_text_field( (string) $input['to'] ) . ' 23:59:59' );
		}

		$total = (int) $query->count();

		$rows = $query->orderBy( 'start_time', 'desc' )
			->limit( $limit )
			->offset( $offset )
			->get();

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::shape( $row );
		}

		return AbilityResult::collection(
			$items,
			$total,
			$limit,
			$offset,
			array( 'scope' => AbilityScope::label( $sees_all ) )
		);
	}

	/**
	 * One booking.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_booking( $input ) {
		$input   = (array) $input;
		$booking = BookingModel::with( array( 'event', 'contact', 'hosts' ) )
			->find( (int) ( $input['id'] ?? 0 ) );

		if ( ! $booking ) {
			return AbilityResult::not_found( __( 'No booking found with that id.', 'doublescale' ) );
		}

		$hosts = array();
		// The relation yields the hosts' user records, whose key is ID.
		foreach ( $booking->hosts as $host ) {
			$hosts[] = (int) $host->ID;
		}

		if ( ! self::sees_all() && ! in_array( get_current_user_id(), $hosts, true ) ) {
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		$out          = self::shape( $booking );
		$out['hosts'] = $hosts;

		return $out;
	}

	/**
	 * Common booking fields.
	 *
	 * @since 1.0.0
	 *
	 * @param object $booking Booking row.
	 * @return array<string, mixed>
	 */
	private static function shape( $booking ): array {
		$event   = $booking->event;
		$contact = $booking->contact;

		return array(
			'id'         => (int) $booking->id,
			'status'     => (string) $booking->status,
			'start_time' => (string) $booking->start_time,
			'end_time'   => (string) $booking->end_time,
			'duration'   => (int) $booking->slot_time,
			'source'     => (string) $booking->source,
			'event'      => $event ? array(
				'id'   => (int) $event->id,
				'name' => (string) $event->name,
			) : null,
			'contact'    => $contact ? array(
				'id'   => (int) $contact->id,
				'name' => $booking->getContactDisplayName(),
			) : null,
			'created_at' => (string) $booking->created_at,
		);
	}
}
