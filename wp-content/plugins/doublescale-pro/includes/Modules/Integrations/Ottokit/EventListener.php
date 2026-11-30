<?php
/**
 * Turns CRM events into OttoKit deliveries.
 *
 * Every trigger's WordPress action is listened to, but an event costs one
 * in-memory lookup unless a subscription waits for it. The payload is built
 * at the moment of the event and handed to the background queue, so the
 * person who caused the event never waits on OttoKit.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

defined( 'ABSPATH' ) || exit;

/**
 * Event listener.
 */
final class EventListener {

	/**
	 * Late, so the event's own work (and other listeners) is done first.
	 */
	private const PRIORITY = 99;

	/**
	 * Whether the hooks are attached.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Attach a listener to every trigger's action.
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		// "Email not opened" is found by a daily check that only looks at the
		// day counts it is told about: add the ones OttoKit subscribed to.
		add_filter(
			'doublescale_email_not_opened_day_windows',
			static function ( $windows ) {
				foreach ( Subscriptions::active_for( 'email_not_opened' ) as $row ) {
					$days      = (int) ( $row['filters']['days'] ?? 0 );
					$windows[] = $days > 0 ? $days : \DoubleScale\Pro\Modules\Automations\Sweepers\EmailNotOpenedSweeper::DEFAULT_DAYS;
				}
				return $windows;
			}
		);

		foreach ( Triggers::all() as $key => $row ) {
			add_action(
				$row['hook'],
				static function ( ...$args ) use ( $key ) {
					self::handle( $key, $args );
				},
				self::PRIORITY,
				$row['args']
			);
		}
	}

	/**
	 * One event happened.
	 *
	 * @param string            $trigger Trigger key.
	 * @param array<int, mixed> $args    The action's arguments.
	 */
	public static function handle( string $trigger, array $args ): void {
		if ( array() === Subscriptions::active_for( $trigger ) ) {
			return;
		}

		// A new contact fires "subscribed" while it is being created, before
		// the tags and lists it is being created with are attached. Build
		// that payload when the request ends, so it carries them.
		if ( in_array( $trigger, self::AT_SHUTDOWN, true ) && ! did_action( 'shutdown' ) ) {
			add_action(
				'shutdown',
				static function () use ( $trigger, $args ) {
					self::dispatch( $trigger, $args );
				},
				5
			);
			return;
		}

		self::dispatch( $trigger, $args );
	}

	/**
	 * Triggers whose payload is built when the request ends.
	 */
	private const AT_SHUTDOWN = array( 'contact_subscribed' );

	/**
	 * Build the payload and queue it for every matching connection.
	 *
	 * @param string            $trigger Trigger key.
	 * @param array<int, mixed> $args    The action's arguments.
	 */
	private static function dispatch( string $trigger, array $args ): void {
		// Nothing here may break the request that caused the event.
		try {
			$subscriptions = Subscriptions::active_for( $trigger );
			if ( array() === $subscriptions ) {
				return;
			}

			$payload = self::payload( $trigger, $args );
			if ( null === $payload ) {
				return;
			}

			$payload = self::envelope( $trigger, $payload );

			foreach ( $subscriptions as $id => $subscription ) {
				if ( Subscriptions::matches( $subscription, $payload ) ) {
					Delivery::queue( (string) $id, $payload );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( sprintf( 'OttoKit: the %s event was not sent: %s', $trigger, $e->getMessage() ) );
		}
	}

	/**
	 * Fields every event carries.
	 *
	 * @param string               $trigger Trigger key.
	 * @param array<string, mixed> $payload Event data.
	 * @return array<string, mixed>
	 */
	public static function envelope( string $trigger, array $payload ): array {
		$payload['trigger_type'] = $trigger;
		$payload['event_id']     = wp_generate_uuid4();
		$payload['occurred_at']  = gmdate( 'c' );
		$payload['site_url']     = home_url( '/' );
		return $payload;
	}

	/**
	 * Build the data for one event, or null to send nothing.
	 *
	 * @param string            $trigger Trigger key.
	 * @param array<int, mixed> $args    The action's arguments.
	 * @return array<string, mixed>|null
	 */
	public static function payload( string $trigger, array $args ): ?array {
		$a = $args[0] ?? null;
		$b = $args[1] ?? null;
		$c = $args[2] ?? null;
		$d = $args[3] ?? null;

		switch ( $trigger ) {
			case 'contact_subscribed':
			case 'contact_unsubscribed':
				return is_object( $a ) ? Payloads::contact( $a ) : null;

			case 'contact_updated':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::contact( $a );
				$changes         = is_array( $b ) && is_array( $b['changes'] ?? null ) ? $b['changes'] : array();
				$data['changed'] = self::changed_keys( $changes );
				return $data;

			case 'contact_tags_applied':
			case 'contact_tags_removed':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$terms = Payloads::tags( $b );
				if ( array() === $terms ) {
					return null;
				}
				$data                 = Payloads::contact( $a );
				$data['tags_applied'] = 'contact_tags_applied' === $trigger ? $terms : array();
				$data['tags_removed'] = 'contact_tags_removed' === $trigger ? $terms : array();
				$data['tag_names']    = implode( ', ', array_column( $terms, 'name' ) );
				return $data;

			case 'contact_lists_applied':
			case 'contact_lists_removed':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$terms = Payloads::lists( $b );
				if ( array() === $terms ) {
					return null;
				}
				$data                  = Payloads::contact( $a );
				$data['lists_applied'] = 'contact_lists_applied' === $trigger ? $terms : array();
				$data['lists_removed'] = 'contact_lists_removed' === $trigger ? $terms : array();
				$data['list_names']    = implode( ', ', array_column( $terms, 'name' ) );
				return $data;

			case 'deal_created':
				return is_object( $a ) ? Payloads::deal( $a ) : null;

			case 'deal_owner_changed':
				if ( ! is_object( $b ) || (int) $c === (int) $d ) {
					return null;
				}
				$data                   = Payloads::deal( $b );
				$data['old_owner_id']   = (int) $c;
				$data['old_owner_name'] = Payloads::user_name( (int) $c );
				$data['new_owner_id']   = (int) $d;
				$data['new_owner_name'] = Payloads::user_name( (int) $d );
				return $data;

			case 'deal_stage_changed':
				if ( ! is_object( $b ) || (int) $c === (int) $d ) {
					return null;
				}
				$data                   = Payloads::deal( $b );
				$data['old_stage_id']   = (int) $c;
				$data['old_stage_name'] = Payloads::stage_name( (int) $c );
				$data['new_stage_id']   = (int) $d;
				$data['new_stage_name'] = Payloads::stage_name( (int) $d );
				return $data;

			case 'deal_value_changed':
				if ( ! is_object( $b ) || (float) $c === (float) $d ) {
					return null;
				}
				$data              = Payloads::deal( $b );
				$data['old_value'] = (float) $c;
				$data['new_value'] = (float) $d;
				return $data;

			case 'task_created':
			case 'task_completed':
				return is_object( $a ) ? Payloads::task( $a ) : null;

			case 'task_updated':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::task( $a );
				$data['changed'] = is_array( $b ) ? self::changed_keys( $b ) : '';
				return $data;

			case 'task_reassigned':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                      = Payloads::task( $a );
				$data['new_assignee_id']   = (int) $b;
				$data['new_assignee_name'] = Payloads::user_name( (int) $b );
				$data['old_assignee_id']   = (int) $c;
				$data['old_assignee_name'] = Payloads::user_name( (int) $c );
				return $data;

			case 'subtask_created':
			case 'subtask_deleted':
				return is_object( $a ) ? Payloads::subtask( $a ) : null;

			case 'subtask_updated':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::subtask( $a );
				$data['changed'] = is_array( $b ) ? self::changed_keys( $b ) : '';
				return $data;

			case 'task_label_added':
			case 'task_label_removed':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data               = Payloads::task( $a );
				$data['label_id']   = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['label_name'] = is_object( $b ) ? (string) ( $b->title ?? $b->name ?? '' ) : '';
				return $data;

			case 'contract_sent':
			case 'credit_note_sent':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::document( $a, 'contract_sent' === $trigger ? 'contract' : 'credit_note' );
				$data['message'] = is_string( $b ) ? trim( wp_strip_all_tags( $b ) ) : '';
				return $data;

			case 'contract_signed':
			case 'contract_updated':
			case 'contract_deleted':
				return is_object( $a ) ? Payloads::document( $a, 'contract' ) : null;

			case 'credit_note_updated':
			case 'credit_note_deleted':
				return is_object( $a ) ? Payloads::document( $a, 'credit_note' ) : null;

			case 'approval_requested':
			case 'approval_approved':
			case 'approval_rejected':
				return is_object( $b ) ? Payloads::document( $b, is_string( $c ) ? sanitize_key( $c ) : '', $a ) : null;

			case 'approval_withdrawn':
				if ( ! is_object( $b ) ) {
					return null;
				}
				$data                      = Payloads::document( $b, is_string( $a ) ? sanitize_key( $a ) : '' );
				$data['withdrawn_by']      = (int) $c;
				$data['withdrawn_by_name'] = Payloads::user_name( (int) $c );
				return $data;

			case 'ticket_created':
				return is_object( $a ) ? Payloads::ticket( $a ) : null;

			case 'ticket_updated':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::ticket( $a );
				$data['changed'] = is_array( $b ) ? self::changed_keys( $b ) : '';
				return $data;

			case 'ticket_deleted':
				return is_scalar( $a ) && (int) $a > 0 ? array( 'id' => (int) $a ) : null;

			case 'ticket_reply':
			case 'ticket_note':
				if ( ! is_object( $b ) || ! is_object( $a ) ) {
					return null;
				}
				return array_merge( Payloads::ticket( $b ), Payloads::activity( $a ) );

			case 'booking_created':
			case 'booking_confirmed':
			case 'booking_cancelled':
			case 'booking_completed':
			case 'booking_rescheduled':
			case 'booking_no_show':
				return is_object( $a ) ? Payloads::booking( $a, is_array( $b ) ? $b : array() ) : null;
		}

		return self::more_payloads( $trigger, $a, $b, $c, $d );
	}

	/**
	 * Data for the events added after the first forty-two.
	 *
	 * @param string $trigger Trigger key.
	 * @param mixed  $a       First hook argument.
	 * @param mixed  $b       Second hook argument.
	 * @param mixed  $c       Third hook argument.
	 * @param mixed  $d       Fourth hook argument.
	 * @return array<string, mixed>|null
	 */
	private static function more_payloads( string $trigger, $a, $b, $c, $d ): ?array {
		switch ( $trigger ) {
			case 'email_opened':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                = Payloads::contact( $a );
				$data['opened_via']  = is_string( $c ) ? $c : '';
				$data['tracking_id'] = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['source_type'] = is_object( $b ) ? (int) ( $b->source_type ?? 0 ) : 0;
				$data['source_id']   = is_object( $b ) ? (int) ( $b->source_id ?? 0 ) : 0;
				return $data;

			case 'email_not_opened':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                   = Payloads::contact( $a );
				$data['days']           = (int) $b;
				$data['last_sent_at']   = is_string( $c ) ? $c : '';
				$data['last_opened_at'] = is_string( $d ) ? $d : '';
				return $data;

			case 'email_received':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$mail                 = is_array( $d ) ? $d : array();
				$data                 = Payloads::contact( $a );
				$data['channel']      = 'email';
				$data['subject']      = (string) ( $mail['subject'] ?? '' );
				$data['from_email']   = (string) ( $mail['from_email'] ?? '' );
				$data['from_name']    = (string) ( $mail['from_name'] ?? '' );
				$data['message_body'] = trim( wp_strip_all_tags( (string) ( $mail['body'] ?? '' ) ) );
				$data['message_id']   = (string) ( $mail['message_id'] ?? '' );
				$data['activity_id']  = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['tracking_id']  = is_object( $c ) ? (int) ( $c->id ?? 0 ) : 0;
				return $data;

			case 'sms_received':
			case 'whatsapp_received':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$message              = is_array( $d ) ? $d : array();
				$media                = is_array( $message['media_urls'] ?? null ) ? array_values( array_filter( array_map( 'strval', $message['media_urls'] ) ) ) : array();
				$data                 = Payloads::contact( $a );
				$data['channel']      = 'sms_received' === $trigger ? 'sms' : 'whatsapp';
				$data['from_number']  = (string) ( $message['from_number'] ?? '' );
				$data['to_number']    = (string) ( $message['to_number'] ?? '' );
				$data['message_body'] = (string) ( $message['message_body'] ?? '' );
				$data['message_id']   = (string) ( $message['message_id'] ?? '' );
				$data['has_media']    = array() !== $media;
				$data['media_urls']   = implode( ', ', $media );
				$data['activity_id']  = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['tracking_id']  = is_object( $c ) ? (int) ( $c->id ?? 0 ) : 0;
				return $data;

			case 'link_clicked':
				if ( ! is_object( $b ) || ! is_object( $a ) ) {
					return null;
				}
				$data              = Payloads::contact( $b );
				$data['link_id']   = (int) ( $a->id ?? 0 );
				$data['link_name'] = (string) ( $a->name ?? '' );
				return $data;

			case 'form_submitted':
			case 'form_abandoned':
				if ( ! is_object( $a ) || ! is_object( $b ) ) {
					return null;
				}
				return Payloads::form_submission( $a, $b, $c );

			case 'user_logged_in':
				return $b instanceof \WP_User ? Payloads::user( (int) $b->ID ) : null;

			case 'user_registered':
				return is_scalar( $a ) && (int) $a > 0 ? Payloads::user( (int) $a ) : null;

			case 'user_role_changed':
				if ( ! is_scalar( $a ) || (int) $a <= 0 ) {
					return null;
				}
				$old = is_array( $c ) ? array_map( 'strval', $c ) : array();
				if ( array( (string) $b ) === $old ) {
					return null;
				}
				$data              = Payloads::user( (int) $a );
				$data['new_role']  = is_string( $b ) ? $b : '';
				$data['old_roles'] = implode( ', ', $old );
				return $data;

			case 'deal_status_changed':
				if ( ! is_object( $b ) || (string) $c === (string) $d ) {
					return null;
				}
				$data               = Payloads::deal( $b );
				$data['old_status'] = (string) $c;
				$data['new_status'] = (string) $d;
				return $data;

			case 'project_created':
			case 'project_overdue':
				return is_object( $a ) ? Payloads::project( $a ) : null;

			case 'project_status_changed':
			case 'project_completed':
				if ( ! is_object( $a ) || (int) $b === (int) $c ) {
					return null;
				}
				$data = Payloads::project( $a );
				if ( 'project_completed' === $trigger && ! Payloads::project_status_is_completed( (int) $c ) ) {
					return null;
				}
				$data['old_status_id']   = (int) $b;
				$data['old_status_name'] = Payloads::project_status_name( (int) $b );
				$data['new_status_id']   = (int) $c;
				$data['new_status_name'] = Payloads::project_status_name( (int) $c );
				return $data;

			case 'project_owner_changed':
				if ( ! is_object( $a ) || (int) $b === (int) $c ) {
					return null;
				}
				$data                   = Payloads::project( $a );
				$data['old_owner_id']   = (int) $b;
				$data['old_owner_name'] = Payloads::user_name( (int) $b );
				$data['new_owner_id']   = (int) $c;
				$data['new_owner_name'] = Payloads::user_name( (int) $c );
				return $data;

			case 'project_due_soon':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                 = Payloads::project( $a );
				$data['hours_before'] = (int) $b;
				return $data;

			case 'project_comment_posted':
				if ( ! is_object( $a ) || ! is_object( $b ) ) {
					return null;
				}
				$data                    = Payloads::project( $a );
				$data['comment_id']      = (int) ( $b->id ?? 0 );
				$data['comment']         = trim( wp_strip_all_tags( (string) ( $b->body ?? '' ) ) );
				$data['comment_user_id'] = (int) ( $b->user_id ?? 0 );
				$data['comment_by']      = Payloads::user_name( (int) ( $b->user_id ?? 0 ) );
				$data['is_reply']        = is_object( $c );
				return $data;

			case 'project_converted_from_deal':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data               = Payloads::project( $a );
				$data['deal_id']    = is_object( $b ) ? (int) ( $b->id ?? 0 ) : (int) ( $data['deal_id'] ?? 0 );
				$data['deal_title'] = is_object( $b ) ? (string) ( $b->title ?? '' ) : '';
				return $data;

			case 'invoice_sent':
			case 'proposal_sent':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data            = Payloads::document( $a, 'invoice_sent' === $trigger ? 'invoice' : 'proposal' );
				$data['message'] = is_string( $b ) ? trim( wp_strip_all_tags( $b ) ) : '';
				$data['channel'] = is_string( $c ) ? $c : '';
				return $data;

			case 'invoice_paid':
				return is_object( $a ) ? Payloads::document( $a, 'invoice' ) : null;

			case 'proposal_accepted':
				return is_object( $a ) ? Payloads::document( $a, 'proposal' ) : null;

			case 'proposal_declined':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data = Payloads::document( $a, 'proposal' );
				if ( is_string( $b ) && '' !== $b ) {
					$data['decline_reason'] = $b;
				}
				return $data;

			case 'proposal_converted_to_invoice':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                   = Payloads::document( $a, 'proposal' );
				$data['invoice_id']     = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['invoice_number'] = is_object( $b ) ? (string) ( $b->invoice_number ?? '' ) : '';
				return $data;

			case 'credit_note_applied':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                   = Payloads::document( $a, 'credit_note' );
				$data['invoice_id']     = is_object( $b ) ? (int) ( $b->id ?? 0 ) : 0;
				$data['invoice_number'] = is_object( $b ) ? (string) ( $b->invoice_number ?? '' ) : '';
				$data['amount_applied'] = (float) $c;
				$data['application_id'] = (int) $d;
				return $data;

			case 'ticket_agent_assigned':
			case 'ticket_closed':
			case 'ticket_priority_changed':
			case 'ticket_status_changed':
				return self::ticket_change( $trigger, $a, $b, $c );

			case 'task_status_changed':
				if ( ! is_object( $a ) || ! is_array( $b ) || ! array_key_exists( 'status_id', $b ) ) {
					return null;
				}
				$old = method_exists( $a, 'getOriginal' ) ? $a->getOriginal( 'status_id' ) : null;
				if ( (string) $old === (string) $b['status_id'] ) {
					return null;
				}
				$data                    = Payloads::task( $a );
				$data['old_status_id']   = (int) $old;
				$data['old_status_name'] = Payloads::task_status_name( (int) $old );
				$data['new_status_id']   = (int) $b['status_id'];
				$data['new_status_name'] = Payloads::task_status_name( (int) $b['status_id'] );
				return $data;

			case 'task_due_soon':
				if ( ! is_object( $a ) ) {
					return null;
				}
				$data                 = Payloads::task( $a );
				$data['hours_before'] = (int) $b;
				return $data;

			case 'task_overdue':
				return is_object( $a ) ? Payloads::task( $a ) : null;

			case 'subtask_completed':
				if ( ! is_object( $a ) || ! is_array( $b ) || empty( $b['is_completed'] ) ) {
					return null;
				}
				if ( method_exists( $a, 'getOriginal' ) && $a->getOriginal( 'is_completed' ) ) {
					return null;
				}
				return Payloads::subtask( $a );
		}

		return null;
	}

	/**
	 * Ticket events that depend on what changed in an update.
	 *
	 * @param string $trigger   Trigger key.
	 * @param mixed  $ticket    Ticket model.
	 * @param mixed  $effective Values after the update.
	 * @param mixed  $before    Values before the update.
	 * @return array<string, mixed>|null
	 */
	private static function ticket_change( string $trigger, $ticket, $effective, $before ): ?array {
		if ( ! is_object( $ticket ) || ! is_array( $effective ) ) {
			return null;
		}
		$before = is_array( $before ) ? $before : array();

		switch ( $trigger ) {
			case 'ticket_agent_assigned':
				if ( ! array_key_exists( 'agent_user_id', $effective ) || (int) $effective['agent_user_id'] <= 0 ) {
					return null;
				}
				$data                   = Payloads::ticket( $ticket );
				$data['old_agent_id']   = (int) ( $before['agent_user_id'] ?? 0 );
				$data['old_agent_name'] = Payloads::user_name( (int) ( $before['agent_user_id'] ?? 0 ) );
				$data['new_agent_id']   = (int) $effective['agent_user_id'];
				$data['new_agent_name'] = Payloads::user_name( (int) $effective['agent_user_id'] );
				return $data;

			case 'ticket_priority_changed':
				if ( ! array_key_exists( 'priority', $effective ) ) {
					return null;
				}
				$data                 = Payloads::ticket( $ticket );
				$data['old_priority'] = (string) ( $before['priority'] ?? '' );
				$data['new_priority'] = (string) $effective['priority'];
				return $data;

			case 'ticket_closed':
			case 'ticket_status_changed':
				if ( ! array_key_exists( 'status', $effective ) ) {
					return null;
				}
				if ( 'ticket_closed' === $trigger && 'closed' !== (string) $effective['status'] ) {
					return null;
				}
				$data               = Payloads::ticket( $ticket );
				$data['old_status'] = (string) ( $before['status'] ?? '' );
				$data['new_status'] = (string) $effective['status'];
				return $data;
		}

		return null;
	}

	/**
	 * "title, status" out of a changes array keyed by field.
	 *
	 * @param array<mixed, mixed> $changes Changes.
	 */
	private static function changed_keys( array $changes ): string {
		$keys = array();
		foreach ( array_keys( $changes ) as $key ) {
			if ( is_string( $key ) ) {
				$keys[] = sanitize_key( $key );
			}
		}
		return implode( ', ', $keys );
	}

	/**
	 * Write to the PHP error log.
	 *
	 * @param string $message Message.
	 */
	private static function log( string $message ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostics for a failure that must not reach the visitor.
		error_log( $message );
	}
}
