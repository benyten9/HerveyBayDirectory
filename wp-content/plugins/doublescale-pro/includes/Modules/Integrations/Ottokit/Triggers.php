<?php
/**
 * OttoKit trigger catalog.
 *
 * One row per event OttoKit can start a workflow from. The keys are the
 * ones the Zapier app uses, so a user who knows one knows the other.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

defined( 'ABSPATH' ) || exit;

/**
 * Trigger catalog.
 */
final class Triggers {

	/**
	 * Filters each trigger family understands.
	 */
	private const CONTACT_TAG_FILTERS  = array( 'tag_ids' );
	private const CONTACT_LIST_FILTERS = array( 'list_ids' );
	private const DEAL_FILTERS         = array( 'pipeline_id', 'stage_id', 'owner_id' );
	private const FORM_FILTERS         = array( 'form_id' );
	private const HOURS_FILTERS        = array( 'hours_before' );
	private const DAYS_FILTERS         = array( 'days' );

	/** Hours before the due date a "due soon" event is sent when none is chosen. */
	public const DEFAULT_HOURS_BEFORE = 24;

	/**
	 * The catalog, keyed by trigger key.
	 *
	 * Each row: label, group, hook (WordPress action), args (accepted
	 * argument count), module (slug that must be active), filters
	 * (subscription filter keys the trigger honours).
	 *
	 * @return array<string, array{label: string, group: string, hook: string, args: int, module: string, filters: string[]}>
	 */
	public static function all(): array {
		return array(
			// Contacts.
			'contact_subscribed'            => self::row( __( 'Contact subscribed', 'doublescale' ), 'contacts', 'doublescale_contact_subscribe', 1, 'contacts' ),
			'contact_unsubscribed'          => self::row( __( 'Contact unsubscribed', 'doublescale' ), 'contacts', 'doublescale_contact_unsubscribe', 1, 'contacts' ),
			'contact_updated'               => self::row( __( 'Contact updated', 'doublescale' ), 'contacts', 'doublescale_contact_update', 1, 'contacts' ),
			'contact_tags_applied'          => self::row( __( 'Tag added to contact', 'doublescale' ), 'contacts', 'doublescale_contact_tag_apply', 2, 'contacts', self::CONTACT_TAG_FILTERS ),
			'contact_tags_removed'          => self::row( __( 'Tag removed from contact', 'doublescale' ), 'contacts', 'doublescale_contact_tag_remove', 2, 'contacts', self::CONTACT_TAG_FILTERS ),
			'contact_lists_applied'         => self::row( __( 'Contact added to list', 'doublescale' ), 'contacts', 'doublescale_contact_list_apply', 2, 'contacts', self::CONTACT_LIST_FILTERS ),
			'contact_lists_removed'         => self::row( __( 'Contact removed from list', 'doublescale' ), 'contacts', 'doublescale_contact_list_remove', 2, 'contacts', self::CONTACT_LIST_FILTERS ),

			// Deals.
			'deal_created'                  => self::row( __( 'Deal created', 'doublescale' ), 'deals', 'doublescale_deal_created', 1, 'deals', self::DEAL_FILTERS ),
			'deal_value_changed'            => self::row( __( 'Deal value changed', 'doublescale' ), 'deals', 'doublescale_automation_deal_value_changed', 4, 'deals', self::DEAL_FILTERS ),
			'deal_stage_changed'            => self::row( __( 'Deal moved to another stage', 'doublescale' ), 'deals', 'doublescale_automation_deal_stage_changed', 4, 'deals', self::DEAL_FILTERS ),
			'deal_owner_changed'            => self::row( __( 'Deal owner changed', 'doublescale' ), 'deals', 'doublescale_automation_deal_owner_changed', 4, 'deals', self::DEAL_FILTERS ),

			// Tasks.
			'task_created'                  => self::row( __( 'Task created', 'doublescale' ), 'tasks', 'doublescale_task_created', 1, 'tasks' ),
			'task_updated'                  => self::row( __( 'Task updated', 'doublescale' ), 'tasks', 'doublescale_task_updated', 2, 'tasks' ),
			'task_completed'                => self::row( __( 'Task completed', 'doublescale' ), 'tasks', 'doublescale_task_completed', 1, 'tasks' ),
			'task_reassigned'               => self::row( __( 'Task reassigned', 'doublescale' ), 'tasks', 'doublescale_task_reassigned', 3, 'tasks' ),
			'subtask_created'               => self::row( __( 'Subtask created', 'doublescale' ), 'tasks', 'doublescale_subtask_created', 1, 'tasks' ),
			'subtask_updated'               => self::row( __( 'Subtask updated', 'doublescale' ), 'tasks', 'doublescale_subtask_updated', 2, 'tasks' ),
			'subtask_deleted'               => self::row( __( 'Subtask deleted', 'doublescale' ), 'tasks', 'doublescale_subtask_deleted', 1, 'tasks' ),
			'task_label_added'              => self::row( __( 'Label added to task', 'doublescale' ), 'tasks', 'doublescale_task_label_added', 2, 'tasks' ),
			'task_label_removed'            => self::row( __( 'Label removed from task', 'doublescale' ), 'tasks', 'doublescale_task_label_removed', 2, 'tasks' ),

			// Sales documents.
			'contract_sent'                 => self::row( __( 'Contract sent', 'doublescale' ), 'sales', 'doublescale_sales_contract_sent', 2, 'contracts' ),
			'contract_signed'               => self::row( __( 'Contract signed', 'doublescale' ), 'sales', 'doublescale_sales_contract_signed', 1, 'contracts' ),
			'contract_updated'              => self::row( __( 'Contract updated', 'doublescale' ), 'sales', 'doublescale_sales_contract_updated', 1, 'contracts' ),
			'contract_deleted'              => self::row( __( 'Contract deleted', 'doublescale' ), 'sales', 'doublescale_sales_contract_deleted', 1, 'contracts' ),
			'credit_note_sent'              => self::row( __( 'Credit note sent', 'doublescale' ), 'sales', 'doublescale_sales_credit_note_sent', 2, 'credit_notes' ),
			'credit_note_updated'           => self::row( __( 'Credit note updated', 'doublescale' ), 'sales', 'doublescale_sales_credit_note_updated', 1, 'credit_notes' ),
			'credit_note_deleted'           => self::row( __( 'Credit note deleted', 'doublescale' ), 'sales', 'doublescale_sales_credit_note_deleted', 1, 'credit_notes' ),
			'approval_requested'            => self::row( __( 'Approval requested', 'doublescale' ), 'sales', 'doublescale_sales_approval_requested', 3, 'sales' ),
			'approval_approved'             => self::row( __( 'Approval approved', 'doublescale' ), 'sales', 'doublescale_sales_approval_approved', 3, 'sales' ),
			'approval_rejected'             => self::row( __( 'Approval rejected', 'doublescale' ), 'sales', 'doublescale_sales_approval_rejected', 3, 'sales' ),
			'approval_withdrawn'            => self::row( __( 'Approval request withdrawn', 'doublescale' ), 'sales', 'doublescale_sales_approval_withdrawn', 3, 'sales' ),

			// Support.
			'ticket_created'                => self::row( __( 'Ticket created', 'doublescale' ), 'support', 'doublescale_support_ticket_created', 1, 'support' ),
			'ticket_updated'                => self::row( __( 'Ticket updated', 'doublescale' ), 'support', 'doublescale_support_ticket_updated', 3, 'support' ),
			'ticket_deleted'                => self::row( __( 'Ticket deleted', 'doublescale' ), 'support', 'doublescale_support_ticket_deleted', 1, 'support' ),
			'ticket_reply'                  => self::row( __( 'Ticket reply added', 'doublescale' ), 'support', 'doublescale_support_reply_created', 2, 'support' ),
			'ticket_note'                   => self::row( __( 'Ticket note added', 'doublescale' ), 'support', 'doublescale_support_note_created', 2, 'support' ),

			// Bookings.
			'booking_created'               => self::row( __( 'Booking created', 'doublescale' ), 'bookings', 'doublescale_booking_created', 2, 'booking' ),
			'booking_confirmed'             => self::row( __( 'Booking confirmed', 'doublescale' ), 'bookings', 'doublescale_booking_confirmed', 2, 'booking' ),
			'booking_cancelled'             => self::row( __( 'Booking cancelled', 'doublescale' ), 'bookings', 'doublescale_booking_cancelled', 2, 'booking' ),
			'booking_completed'             => self::row( __( 'Booking completed', 'doublescale' ), 'bookings', 'doublescale_booking_completed', 2, 'booking' ),
			'booking_rescheduled'           => self::row( __( 'Booking rescheduled', 'doublescale' ), 'bookings', 'doublescale_booking_rescheduled', 2, 'booking' ),
			'booking_no_show'               => self::row( __( 'Booking marked as no-show', 'doublescale' ), 'bookings', 'doublescale_booking_no_show', 2, 'booking' ),

			// Emails, messages and link clicks.
			'email_opened'                  => self::row( __( 'Email opened', 'doublescale' ), 'messages', 'doublescale_mail_open', 3, 'emails' ),
			'email_not_opened'              => self::row( __( 'Email not opened', 'doublescale' ), 'messages', 'doublescale_automation_email_not_opened', 4, 'emails', self::DAYS_FILTERS ),
			'email_received'                => self::row( __( 'Email received from a contact', 'doublescale' ), 'messages', 'doublescale_email_received', 4, 'inbox' ),
			'sms_received'                  => self::row( __( 'SMS received from a contact', 'doublescale' ), 'messages', 'doublescale_sms_received', 4, 'inbox' ),
			'whatsapp_received'             => self::row( __( 'WhatsApp message received from a contact', 'doublescale' ), 'messages', 'doublescale_whatsapp_received', 4, 'inbox' ),
			'link_clicked'                  => self::row( __( 'Link clicked', 'doublescale' ), 'messages', 'doublescale_link_trigger_clicked', 2, 'link-triggers' ),

			// Forms.
			'form_submitted'        => self::row( __( 'Form submitted', 'doublescale' ), 'forms', 'doublescale_native_form_submitted', 3, 'forms', self::FORM_FILTERS ),
			'form_abandoned'        => self::row( __( 'Form abandoned part way', 'doublescale' ), 'forms', 'doublescale_native_form_abandoned', 3, 'forms', self::FORM_FILTERS ),

			// WordPress users.
			'user_logged_in'                => self::row( __( 'User logged in', 'doublescale' ), 'users', 'wp_login', 2, 'core' ),
			'user_registered'               => self::row( __( 'User registered', 'doublescale' ), 'users', 'user_register', 2, 'core' ),
			'user_role_changed'             => self::row( __( 'User role changed', 'doublescale' ), 'users', 'set_user_role', 3, 'core' ),

			// More deal events.
			'deal_status_changed'           => self::row( __( 'Deal won, lost or reopened', 'doublescale' ), 'deals', 'doublescale_automation_deal_status_changed', 4, 'deals', self::DEAL_FILTERS ),

			// Projects.
			'project_created'               => self::row( __( 'Project created', 'doublescale' ), 'projects', 'doublescale_project_created', 1, 'projects' ),
			'project_completed'             => self::row( __( 'Project completed', 'doublescale' ), 'projects', 'doublescale_project_status_changed', 3, 'projects' ),
			'project_status_changed'        => self::row( __( 'Project status changed', 'doublescale' ), 'projects', 'doublescale_project_status_changed', 3, 'projects' ),
			'project_owner_changed'         => self::row( __( 'Project owner changed', 'doublescale' ), 'projects', 'doublescale_project_owner_changed', 3, 'projects' ),
			'project_due_soon'              => self::row( __( 'Project due soon', 'doublescale' ), 'projects', 'doublescale_automation_project_due_soon', 2, 'projects', self::HOURS_FILTERS ),
			'project_overdue'               => self::row( __( 'Project overdue', 'doublescale' ), 'projects', 'doublescale_automation_project_overdue', 1, 'projects' ),
			'project_comment_posted'        => self::row( __( 'Project comment posted', 'doublescale' ), 'projects', 'doublescale_project_comment_posted', 3, 'projects' ),
			'project_converted_from_deal'   => self::row( __( 'Project created from a deal', 'doublescale' ), 'projects', 'doublescale_project_converted_from_deal', 2, 'projects' ),

			// More sales documents.
			'invoice_sent'                  => self::row( __( 'Invoice sent', 'doublescale' ), 'sales', 'doublescale_sales_invoice_sent', 3, 'sales' ),
			'invoice_paid'                  => self::row( __( 'Invoice paid', 'doublescale' ), 'sales', 'doublescale_sales_invoice_paid', 1, 'sales' ),
			'proposal_sent'                 => self::row( __( 'Proposal sent', 'doublescale' ), 'sales', 'doublescale_sales_proposal_sent', 3, 'sales' ),
			'proposal_accepted'             => self::row( __( 'Proposal accepted', 'doublescale' ), 'sales', 'doublescale_sales_proposal_accepted', 1, 'sales' ),
			'proposal_declined'             => self::row( __( 'Proposal declined', 'doublescale' ), 'sales', 'doublescale_sales_proposal_declined', 2, 'sales' ),
			'proposal_converted_to_invoice' => self::row( __( 'Proposal converted to an invoice', 'doublescale' ), 'sales', 'doublescale_sales_proposal_converted_to_invoice', 2, 'sales' ),
			'credit_note_applied'           => self::row( __( 'Credit note applied to an invoice', 'doublescale' ), 'sales', 'doublescale_sales_credit_note_applied', 4, 'credit_notes' ),

			// More support events.
			'ticket_agent_assigned'         => self::row( __( 'Ticket assigned to an agent', 'doublescale' ), 'support', 'doublescale_support_ticket_updated', 3, 'support' ),
			'ticket_closed'                 => self::row( __( 'Ticket closed', 'doublescale' ), 'support', 'doublescale_support_ticket_updated', 3, 'support' ),
			'ticket_priority_changed'       => self::row( __( 'Ticket priority changed', 'doublescale' ), 'support', 'doublescale_support_ticket_updated', 3, 'support' ),
			'ticket_status_changed'         => self::row( __( 'Ticket status changed', 'doublescale' ), 'support', 'doublescale_support_ticket_updated', 3, 'support' ),

			// More task events.
			'task_status_changed'           => self::row( __( 'Task status changed', 'doublescale' ), 'tasks', 'doublescale_task_updated', 2, 'tasks' ),
			'task_due_soon'                 => self::row( __( 'Task due soon', 'doublescale' ), 'tasks', 'doublescale_automation_task_due_soon', 2, 'tasks', self::HOURS_FILTERS ),
			'task_overdue'                  => self::row( __( 'Task overdue', 'doublescale' ), 'tasks', 'doublescale_automation_task_overdue', 1, 'tasks' ),
			'subtask_completed'             => self::row( __( 'Subtask completed', 'doublescale' ), 'tasks', 'doublescale_subtask_updated', 2, 'tasks' ),
		);
	}

	/**
	 * One catalog row.
	 *
	 * @param string   $label   Label.
	 * @param string   $group   Group.
	 * @param string   $hook    WordPress action.
	 * @param int      $args    Accepted argument count.
	 * @param string   $module  Module slug.
	 * @param string[] $filters Filter keys.
	 * @return array{label: string, group: string, hook: string, args: int, module: string, filters: string[]}
	 */
	private static function row( string $label, string $group, string $hook, int $args, string $module, array $filters = array() ): array {
		return array(
			'label'   => $label,
			'group'   => $group,
			'hook'    => $hook,
			'args'    => $args,
			'module'  => $module,
			'filters' => $filters,
		);
	}

	/**
	 * Trigger keys.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array_keys( self::all() );
	}

	/**
	 * Whether a key names a trigger.
	 *
	 * @param string $key Trigger key.
	 */
	public static function exists( string $key ): bool {
		return isset( self::all()[ $key ] );
	}

	/**
	 * One trigger row, or null.
	 *
	 * @param string $key Trigger key.
	 * @return array{label: string, group: string, hook: string, args: int, module: string, filters: string[]}|null
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Whether the module behind a trigger is switched on.
	 *
	 * @param string $key Trigger key.
	 */
	public static function is_available( string $key ): bool {
		$row = self::get( $key );
		if ( null === $row ) {
			return false;
		}

		if ( ! function_exists( 'doublescale_is_module_active' ) ) {
			return true;
		}

		return doublescale_is_module_active( $row['module'] );
	}

	/**
	 * Public listing for OttoKit and the settings screen.
	 *
	 * @return array<int, array{key: string, label: string, group: string, available: bool, filters: string[]}>
	 */
	public static function listing(): array {
		$out = array();
		foreach ( self::all() as $key => $row ) {
			$out[] = array(
				'key'       => $key,
				'label'     => $row['label'],
				'group'     => $row['group'],
				'available' => self::is_available( $key ),
				'filters'   => $row['filters'],
			);
		}
		return $out;
	}

	/**
	 * Whether a "due soon" or "email not opened" event is the one a
	 * subscription asked for. The site sends these once per time window
	 * (24, 48, 72 hours...; 7, 30 days...), so without this one task would
	 * reach the same address once for every window it falls in.
	 *
	 * @param string               $trigger Trigger key.
	 * @param array<string, mixed> $filters Subscription filters.
	 * @param array<string, mixed> $payload Event data.
	 * @return bool
	 */
	public static function window_matches( string $trigger, array $filters, array $payload ): bool {
		if ( 'task_due_soon' === $trigger || 'project_due_soon' === $trigger ) {
			$wanted = ! empty( $filters['hours_before'] ) ? (int) $filters['hours_before'] : self::DEFAULT_HOURS_BEFORE;
			return (int) ( $payload['hours_before'] ?? 0 ) === $wanted;
		}

		if ( 'email_not_opened' === $trigger ) {
			$wanted = ! empty( $filters['days'] ) ? (int) $filters['days'] : \DoubleScale\Pro\Modules\Automations\Sweepers\EmailNotOpenedSweeper::DEFAULT_DAYS;
			return (int) ( $payload['days'] ?? 0 ) === $wanted;
		}

		return true;
	}
}
