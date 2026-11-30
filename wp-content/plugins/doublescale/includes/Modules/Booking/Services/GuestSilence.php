<?php
/**
 * A booking change made without telling the guest.
 *
 * @package DoubleScale
 */

namespace DoubleScale\Modules\Booking\Services;

use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Modules\Booking\Models\BookingModel;
use DoubleScale\Modules\Booking\Models\EventModel;

defined( 'ABSPATH' ) || exit;

/**
 * While {@see run()} is on the stack, every lifecycle event carries
 * `notify_guest => false`: the guest's email and SMS are skipped and the host's
 * stay as they were. A booking created that way also keeps a mark, read later by
 * the guest reminders and by the calendar sync, which then leaves the guest off
 * the calendar event.
 *
 * Automations, Zapier hooks and the waiting list can reach people too and are the
 * owner's own setup, so {@see blockers()} reports them and the caller refuses
 * the silent change instead of switching them off.
 */
final class GuestSilence {

	/**
	 * Booking meta: this booking was made without inviting the guest.
	 */
	const META = 'guest_not_invited';

	/**
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Run a booking change without guest notifications.
	 *
	 * @param callable $change The change.
	 * @return mixed What the change returned.
	 */
	public static function run( callable $change ) {
		++self::$depth;
		try {
			return $change();
		} finally {
			--self::$depth;
		}
	}

	/**
	 * Context for a lifecycle event about to be dispatched.
	 *
	 * @param string       $event   Lifecycle event.
	 * @param BookingModel $booking Booking.
	 * @param array        $context Context so far.
	 * @return array
	 */
	public static function apply( string $event, BookingModel $booking, array $context ): array {
		if ( 0 === self::$depth ) {
			return $context;
		}

		$context['notify_guest'] = false;
		if ( 'created' === $event ) {
			$booking->update_meta( self::META, 1 );
		}

		return $context;
	}

	/**
	 * Whether this event must not be announced to the guest.
	 *
	 * @param mixed $context Lifecycle context.
	 */
	public static function mutes( $context ): bool {
		return is_array( $context ) && array_key_exists( 'notify_guest', $context ) && false === $context['notify_guest'];
	}

	/**
	 * Whether the booking was made without inviting the guest.
	 *
	 * @param BookingModel $booking Booking.
	 */
	public static function not_invited( BookingModel $booking ): bool {
		return (bool) $booking->get_meta( self::META );
	}

	/**
	 * What would still run, and could reach the guest, on a silent change.
	 *
	 * @param string            $event      created, cancelled or rescheduled.
	 * @param BookingModel|null $booking    The booking being changed.
	 * @return array<int, string> Reasons in plain words; empty when the change can be silent.
	 */
	public static function blockers( string $event, ?BookingModel $booking = null ): array {
		$reasons = array();
		$trigger = 'booking_' . $event;

		// An older Pro would still text the guest and put them on the calendar.
		if ( defined( 'DOUBLESCALE_PRO_VERSION' ) && ! apply_filters( 'doublescale_pro_honours_guest_silence', false ) ) {
			$reasons[] = __( 'this version of DoubleScale Pro cannot hold back its text messages and calendar invitations (update it)', 'doublescale' );
		}

		// A booking made quietly still reaches "completed" after the meeting.
		$triggers = array( $trigger );
		if ( 'created' === $event ) {
			$triggers[] = 'booking_completed';
		}

		if ( class_exists( AutomationModel::class ) && doublescale_module_data_ready( 'automations' ) ) {
			AutomationModel::flush_trigger_cache();
			foreach ( $triggers as $slug ) {
				foreach ( AutomationModel::get_automations_by_trigger( $slug ) as $automation ) {
					/* translators: %s: automation name */
					$reasons[] = sprintf( __( 'the active automation "%s"', 'doublescale' ), (string) $automation->name );
				}
			}
		}

		if ( class_exists( 'DoubleScale_Pro\\Automations\\Integrations\\Webhooks\\Zapier\\Integration' ) ) {
			$zapier = get_option( 'doublescale_zapier_settings', array() );
			$hooks  = is_array( $zapier ) && isset( $zapier['webhooks'] ) && is_array( $zapier['webhooks'] ) ? $zapier['webhooks'] : array();
			foreach ( $hooks as $hook ) {
				if ( is_array( $hook ) && in_array( $hook['trigger_type'] ?? '', $triggers, true ) ) {
					$reasons[] = __( 'a Zapier subscription to this booking event', 'doublescale' );
					break;
				}
			}
		}

		if ( 'cancelled' === $event && $booking && self::has_waiting_list_to_notify( $booking ) ) {
			$reasons[] = __( 'people on the waiting list who are emailed when this time frees up', 'doublescale' );
		}

		return $reasons;
	}

	/**
	 * Whether cancelling would email people waiting for the same time.
	 *
	 * @param BookingModel $booking Booking.
	 */
	private static function has_waiting_list_to_notify( BookingModel $booking ): bool {
		$event = $booking->event_id ? EventModel::find( $booking->event_id ) : null;
		if ( ! $event || empty( $event->waiting_list_settings['auto_notify'] ) ) {
			return false;
		}

		return BookingModel::where( 'status', 'waiting' )
			->where( 'event_id', $booking->event_id )
			->where( 'start_time', $booking->start_time )
			->where( 'end_time', $booking->end_time )
			->exists();
	}
}
