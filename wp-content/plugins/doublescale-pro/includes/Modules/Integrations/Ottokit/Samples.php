<?php
/**
 * Sample data for a trigger.
 *
 * OttoKit shows these fields while a workflow is being built. The newest
 * real record is used when there is one, so the user maps real values;
 * otherwise a made-up example with every field.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Modules\Booking\Models\BookingModel;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Forms\Models\FormModel;
use DoubleScale\Modules\Forms\Models\FormSubmissionModel;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Modules\Documents\Models\ProposalModel;
use DoubleScale\Modules\Support\Models\TicketModel;
use DoubleScale\Pro\Modules\Deals\Models\DealModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;
use DoubleScale\Pro\Modules\Tasks\Models\TaskModel;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Trigger samples.
 */
final class Samples {

	/**
	 * Samples for one trigger: a list with one event in it.
	 *
	 * @param string $trigger Trigger key.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function for_trigger( string $trigger ) {
		$row = Triggers::get( $trigger );
		if ( null === $row ) {
			return new WP_Error( 'doublescale_ottokit_unknown_trigger', __( 'That trigger does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}

		$group = self::group_of( $trigger, $row['group'] );
		$data  = null;
		if ( Triggers::is_available( $trigger ) ) {
			try {
				$data = self::real( $group );
			} catch ( \Throwable $e ) {
				$data = null;
			}
		}

		$data = null === $data ? self::example( $group ) : $data;
		$data = array_merge( $data, self::extras( $trigger ) );
		$data = EventListener::envelope( $trigger, $data );

		return array( $data );
	}

	/**
	 * The kind of record a trigger's sample is built from.
	 *
	 * @param string $trigger Trigger key.
	 * @param string $group   The trigger's catalog group.
	 */
	private static function group_of( string $trigger, string $group ): string {
		if ( 0 === strpos( $trigger, 'invoice_' ) ) {
			return 'invoices';
		}
		if ( 0 === strpos( $trigger, 'proposal_' ) ) {
			return 'proposals';
		}
		if ( 'credit_note_applied' === $trigger ) {
			return 'credit_notes';
		}
		if ( 'messages' === $group ) {
			return 'contacts';
		}

		return $group;
	}

	/**
	 * The newest real record of a group, or null.
	 *
	 * @param string $group Trigger group.
	 * @return array<string, mixed>|null
	 */
	private static function real( string $group ): ?array {
		switch ( $group ) {
			case 'contacts':
				$model = ContactModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::contact( $model ) : null;
			case 'deals':
				$model = DealModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::deal( $model ) : null;
			case 'tasks':
				$model = TaskModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::task( $model ) : null;
			case 'support':
				$model = TicketModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::ticket( $model ) : null;
			case 'bookings':
				$model = BookingModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::booking( $model ) : null;
			case 'projects':
				$model = ProjectModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::project( $model ) : null;
			case 'invoices':
				$model = InvoiceModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::document( $model, 'invoice' ) : null;
			case 'proposals':
				$model = ProposalModel::query()->orderBy( 'id', 'desc' )->first();
				return $model ? Payloads::document( $model, 'proposal' ) : null;
			case 'forms':
				$model = FormSubmissionModel::query()->orderBy( 'id', 'desc' )->first();
				if ( ! $model ) {
					return null;
				}
				$form = FormModel::find( (int) $model->form_id );
				return $form ? Payloads::form_submission( $model, $form, $model->contact_id ? ContactModel::find( (int) $model->contact_id ) : null ) : null;
			case 'users':
				$users = get_users(
					array(
						'number'  => 1,
						'orderby' => 'ID',
						'order'   => 'DESC',
						'fields'  => 'ID',
					)
				);
				return array() === $users ? null : Payloads::user( (int) $users[0] );
		}
		return null;
	}

	/**
	 * A made-up record with every field of a group.
	 *
	 * @param string $group Trigger group.
	 * @return array<string, mixed>
	 */
	private static function example( string $group ): array {
		$now = gmdate( 'Y-m-d H:i:s' );

		switch ( $group ) {
			case 'forms':
				return array(
					'id'                 => 1,
					'submission_id'      => 1,
					'form_id'            => 1,
					'form_name'          => 'Contact us',
					'status'             => 'complete',
					'answers_text'       => "Name: Jane Doe\nWhat do you need?: A website",
					'submitted_at'       => $now,
					'contact_id'         => 1,
					'contact_email'      => 'jane@example.com',
					'contact_first_name' => 'Jane',
					'contact_last_name'  => 'Doe',
					'contact_phone'      => '+15555550100',
					'contact_company_name' => 'Example Inc.',
					'contact_contact_url' => admin_url( 'admin.php?page=doublescale&path=contacts/1' ),
				);

			case 'contacts':
				return array(
					'id'              => 1,
					'hash_id'         => 'a1b2c3d4e5f6',
					'email'           => 'jane@example.com',
					'first_name'      => 'Jane',
					'last_name'       => 'Doe',
					'full_name'       => 'Jane Doe',
					'phone'           => '+15555550100',
					'whatsapp_phone'  => '+15555550100',
					'company_name'    => 'Example Inc.',
					'address_1'       => '1 Main Street',
					'address_2'       => '',
					'city'            => 'Springfield',
					'state'           => 'IL',
					'country'         => 'US',
					'zip'             => '62701',
					'source'          => 'form',
					'email_status'    => 'subscribed',
					'sms_status'      => 'subscribed',
					'whatsapp_status' => 'subscribed',
					'owner_id'        => 1,
					'tags'            => array(
						array(
							'id'   => 1,
							'name' => 'Customer',
						),
					),
					'lists'           => array(
						array(
							'id'   => 1,
							'name' => 'Newsletter',
						),
					),
					'created_at'      => $now,
					'updated_at'      => $now,
					'contact_url'     => admin_url( 'admin.php?page=doublescale&path=contacts/1' ),
				);

			case 'deals':
				return array(
					'id'                  => 1,
					'title'               => 'Website redesign',
					'value'               => 2500.0,
					'currency'            => 'USD',
					'status'              => 'open',
					'priority'            => 'medium',
					'probability'         => 50.0,
					'expected_close_date' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
					'source'              => 'website',
					'lost_reason'         => '',
					'contact_id'          => 1,
					'contact_email'       => 'jane@example.com',
					'contact_name'        => 'Jane Doe',
					'pipeline_id'         => 1,
					'pipeline_name'       => 'Sales',
					'stage_id'            => 2,
					'stage_name'          => 'Proposal',
					'owner_id'            => 1,
					'owner_name'          => 'Sam Seller',
					'created_at'          => $now,
					'updated_at'          => $now,
					'deal_url'            => admin_url( 'admin.php?page=doublescale&path=deals/1' ),
				);

			case 'tasks':
				return array(
					'id'               => 1,
					'title'            => 'Call Jane about the proposal',
					'status'           => 'todo',
					'priority'         => 'medium',
					'task_type'        => 'call',
					'assigned_to'      => 1,
					'assigned_to_name' => 'Sam Seller',
					'due_date'         => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
					'due_time'         => '10:00:00',
					'related_to'       => 'contact',
					'related_id'       => 1,
					'completed_at'     => '',
					'created_at'       => $now,
					'updated_at'       => $now,
					'task_url'         => admin_url( 'admin.php?page=doublescale&path=tasks/1' ),
				);

			case 'sales':
				return array(
					'id'            => 1,
					'document_type' => 'contract',
					'status'        => 'sent',
					'contact_id'    => 1,
					'contact_email' => 'jane@example.com',
					'contact_name'  => 'Jane Doe',
					'number'        => 'CON-0001',
					'subject'       => 'Website redesign agreement',
					'value'         => 2500.0,
					'currency'      => 'USD',
					'created_at'    => $now,
					'updated_at'    => $now,
					'document_url'  => admin_url( 'admin.php?page=doublescale&path=sales/contracts/1' ),
				);

			case 'support':
				return array(
					'id'            => 1,
					'title'         => 'I cannot log in',
					'status'        => 'open',
					'priority'      => 'normal',
					'mailbox_id'    => 1,
					'agent_id'      => 1,
					'agent_name'    => 'Sam Support',
					'contact_id'    => 1,
					'contact_email' => 'jane@example.com',
					'contact_name'  => 'Jane Doe',
					'created_at'    => $now,
					'updated_at'    => $now,
					'ticket_url'    => admin_url( 'admin.php?page=doublescale&path=support/tickets/1' ),
				);

			case 'bookings':
				return array(
					'id'             => 1,
					'hash_id'        => 'b1c2d3e4f5',
					'event_id'       => 1,
					'event_name'     => '30 minute call',
					'status'         => 'confirmed',
					'start_time'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
					'end_time'       => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS + 30 * MINUTE_IN_SECONDS ),
					'source'         => 'booking_page',
					'contact_id'     => 1,
					'attendee_email' => 'jane@example.com',
					'attendee_name'  => 'Jane Doe',
					'host_names'     => 'Sam Seller',
					'created_at'     => $now,
					'updated_at'     => $now,
				);

			case 'projects':
				return array(
					'id'            => 1,
					'title'         => 'Website redesign project',
					'description'   => 'Redesign and relaunch the company website.',
					'status_id'     => 2,
					'status_name'   => 'In progress',
					'is_completed'  => false,
					'contact_id'    => 1,
					'contact_email' => 'jane@example.com',
					'contact_name'  => 'Jane Doe',
					'deal_id'       => 1,
					'budget'        => 2500.0,
					'start_date'    => gmdate( 'Y-m-d' ),
					'due_date'      => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
					'progress'      => 40,
					'owner_id'      => 1,
					'owner_name'    => 'Sam Seller',
					'created_at'    => $now,
					'updated_at'    => $now,
					'project_url'   => admin_url( 'admin.php?page=doublescale&path=projects/1' ),
				);

			case 'invoices':
				return array(
					'id'            => 1,
					'document_type' => 'invoice',
					'status'        => 'sent',
					'contact_id'    => 1,
					'contact_email' => 'jane@example.com',
					'contact_name'  => 'Jane Doe',
					'number'        => 'INV-0001',
					'invoice_date'  => gmdate( 'Y-m-d' ),
					'due_date'      => gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ),
					'currency'      => 'USD',
					'subtotal'      => 2500.0,
					'total_tax'     => 0.0,
					'total'         => 2500.0,
					'amount_paid'   => 0.0,
					'amount_due'    => 2500.0,
					'sent_at'       => $now,
					'viewed_at'     => '',
					'proposal_id'   => 0,
					'created_at'    => $now,
					'updated_at'    => $now,
					'document_url'  => admin_url( 'admin.php?page=doublescale&path=sales/invoices/1' ),
				);

			case 'proposals':
				return array(
					'id'             => 1,
					'document_type'  => 'proposal',
					'status'         => 'sent',
					'contact_id'     => 1,
					'contact_email'  => 'jane@example.com',
					'contact_name'   => 'Jane Doe',
					'number'         => 'PRO-0001',
					'subject'        => 'Website redesign proposal',
					'proposal_date'  => gmdate( 'Y-m-d' ),
					'open_till'      => gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ),
					'currency'       => 'USD',
					'total'          => 2500.0,
					'sent_at'        => $now,
					'viewed_at'      => '',
					'accepted_at'    => '',
					'declined_at'    => '',
					'decline_reason' => '',
					'signed_name'    => '',
					'created_at'     => $now,
					'updated_at'     => $now,
					'document_url'   => admin_url( 'admin.php?page=doublescale&path=sales/proposals/1' ),
				);

			case 'credit_notes':
				return array(
					'id'               => 1,
					'document_type'    => 'credit_note',
					'status'           => 'sent',
					'contact_id'       => 1,
					'contact_email'    => 'jane@example.com',
					'contact_name'     => 'Jane Doe',
					'number'           => 'CN-0001',
					'reason'           => 'Returned item',
					'total'            => 100.0,
					'currency'         => 'USD',
					'credit_note_date' => gmdate( 'Y-m-d' ),
					'created_at'       => $now,
					'updated_at'       => $now,
					'document_url'     => admin_url( 'admin.php?page=doublescale&path=sales/credit-notes/1' ),
				);

			case 'users':
				return array(
					'id'            => 1,
					'user_login'    => 'jane',
					'user_email'    => 'jane@example.com',
					'display_name'  => 'Jane Doe',
					'first_name'    => 'Jane',
					'last_name'     => 'Doe',
					'roles'         => 'subscriber',
					'registered_at' => $now,
				);
		}

		return array( 'id' => 1 );
	}

	/**
	 * Fields only some triggers add.
	 *
	 * @param string $trigger Trigger key.
	 * @return array<string, mixed>
	 */
	private static function extras( string $trigger ): array {
		$tag  = array(
			array(
				'id'   => 1,
				'name' => 'Customer',
			),
		);
		$list = array(
			array(
				'id'   => 1,
				'name' => 'Newsletter',
			),
		);

		switch ( $trigger ) {
			case 'contact_updated':
			case 'task_updated':
			case 'subtask_updated':
			case 'ticket_updated':
				return array( 'changed' => 'status' );
			case 'contact_tags_applied':
				return array(
					'tags_applied' => $tag,
					'tags_removed' => array(),
					'tag_names'    => 'Customer',
				);
			case 'contact_tags_removed':
				return array(
					'tags_applied' => array(),
					'tags_removed' => $tag,
					'tag_names'    => 'Customer',
				);
			case 'contact_lists_applied':
				return array(
					'lists_applied' => $list,
					'lists_removed' => array(),
					'list_names'    => 'Newsletter',
				);
			case 'contact_lists_removed':
				return array(
					'lists_applied' => array(),
					'lists_removed' => $list,
					'list_names'    => 'Newsletter',
				);
			case 'deal_owner_changed':
				return array(
					'old_owner_id'   => 1,
					'old_owner_name' => 'Sam Seller',
					'new_owner_id'   => 2,
					'new_owner_name' => 'Alex Closer',
				);
			case 'deal_stage_changed':
				return array(
					'old_stage_id'   => 1,
					'old_stage_name' => 'Lead',
					'new_stage_id'   => 2,
					'new_stage_name' => 'Proposal',
				);
			case 'deal_value_changed':
				return array(
					'old_value' => 2000.0,
					'new_value' => 2500.0,
				);
			case 'task_reassigned':
				return array(
					'old_assignee_id'   => 1,
					'old_assignee_name' => 'Sam Seller',
					'new_assignee_id'   => 2,
					'new_assignee_name' => 'Alex Closer',
				);
			case 'subtask_created':
			case 'subtask_updated':
			case 'subtask_deleted':
				return array(
					'task_id'      => 1,
					'task_title'   => 'Call Jane about the proposal',
					'is_completed' => false,
				);
			case 'task_label_added':
			case 'task_label_removed':
				return array(
					'label_id'   => 1,
					'label_name' => 'Urgent',
				);
			case 'contract_sent':
			case 'credit_note_sent':
				return array( 'message' => 'Please review the attached document.' );
			case 'approval_requested':
			case 'approval_approved':
			case 'approval_rejected':
				return array(
					'approval_id'          => 1,
					'approval_status'      => str_replace( 'approval_', '', $trigger ),
					'requested_by_user_id' => 1,
					'requested_by_name'    => 'Sam Seller',
					'reviewed_by_user_id'  => 2,
					'reviewed_by_name'     => 'Alex Manager',
					'rejection_reason'     => '',
				);
			case 'approval_withdrawn':
				return array(
					'withdrawn_by'      => 1,
					'withdrawn_by_name' => 'Sam Seller',
				);
			case 'email_opened':
				return array(
					'opened_via'  => 'pixel',
					'tracking_id' => 1,
					'source_type' => 1,
					'source_id'   => 1,
				);
			case 'email_not_opened':
				return array(
					'days'           => 30,
					'last_sent_at'   => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
					'last_opened_at' => '',
				);
			case 'email_received':
				return array(
					'channel'      => 'email',
					'subject'      => 'Question about my order',
					'from_email'   => 'jane@example.com',
					'from_name'    => 'Jane Doe',
					'message_body' => 'Hi, when will my order arrive?',
					'message_id'   => '<abc123@example.com>',
					'activity_id'  => 1,
					'tracking_id'  => 1,
				);
			case 'sms_received':
			case 'whatsapp_received':
				return array(
					'channel'      => 'sms_received' === $trigger ? 'sms' : 'whatsapp',
					'from_number'  => '+15555550100',
					'to_number'    => '+15555550199',
					'message_body' => 'Yes, please call me tomorrow.',
					'message_id'   => 'msg_123',
					'has_media'    => false,
					'media_urls'   => '',
					'activity_id'  => 1,
					'tracking_id'  => 1,
				);
			case 'link_clicked':
				return array(
					'link_id'   => 1,
					'link_name' => 'Pricing page link',
				);
			case 'user_role_changed':
				return array(
					'new_role'  => 'editor',
					'old_roles' => 'subscriber',
				);
			case 'deal_status_changed':
				return array(
					'old_status' => 'open',
					'new_status' => 'won',
				);
			case 'project_status_changed':
			case 'project_completed':
				return array(
					'old_status_id'   => 1,
					'old_status_name' => 'Not started',
					'new_status_id'   => 2,
					'new_status_name' => 'project_completed' === $trigger ? 'Completed' : 'In progress',
				);
			case 'project_owner_changed':
				return array(
					'old_owner_id'   => 1,
					'old_owner_name' => 'Sam Seller',
					'new_owner_id'   => 2,
					'new_owner_name' => 'Alex Closer',
				);
			case 'project_due_soon':
			case 'task_due_soon':
				return array( 'hours_before' => 24 );
			case 'project_comment_posted':
				return array(
					'comment_id'      => 1,
					'comment'         => 'Draft is ready for review.',
					'comment_user_id' => 1,
					'comment_by'      => 'Sam Seller',
					'is_reply'        => false,
				);
			case 'project_converted_from_deal':
				return array(
					'deal_id'    => 1,
					'deal_title' => 'Website redesign',
				);
			case 'invoice_sent':
			case 'proposal_sent':
				return array(
					'message' => 'Please find the document attached.',
					'channel' => 'email',
				);
			case 'invoice_paid':
				return array(
					'status'      => 'paid',
					'amount_paid' => 2500.0,
					'amount_due'  => 0.0,
				);
			case 'proposal_accepted':
				return array(
					'status'      => 'accepted',
					'accepted_at' => gmdate( 'Y-m-d H:i:s' ),
					'signed_name' => 'Jane Doe',
				);
			case 'proposal_declined':
				return array(
					'status'         => 'declined',
					'declined_at'    => gmdate( 'Y-m-d H:i:s' ),
					'decline_reason' => 'Over budget',
				);
			case 'proposal_converted_to_invoice':
				return array(
					'invoice_id'     => 1,
					'invoice_number' => 'INV-0001',
				);
			case 'credit_note_applied':
				return array(
					'invoice_id'     => 1,
					'invoice_number' => 'INV-0001',
					'amount_applied' => 100.0,
					'application_id' => 1,
				);
			case 'ticket_agent_assigned':
				return array(
					'old_agent_id'   => 0,
					'old_agent_name' => '',
					'new_agent_id'   => 1,
					'new_agent_name' => 'Sam Support',
				);
			case 'ticket_priority_changed':
				return array(
					'old_priority' => 'normal',
					'new_priority' => 'high',
				);
			case 'ticket_closed':
				return array(
					'status'     => 'closed',
					'old_status' => 'open',
					'new_status' => 'closed',
				);
			case 'ticket_status_changed':
				return array(
					'old_status' => 'open',
					'new_status' => 'pending',
				);
			case 'task_status_changed':
				return array(
					'old_status_id'   => 1,
					'old_status_name' => 'To do',
					'new_status_id'   => 2,
					'new_status_name' => 'In progress',
				);
			case 'subtask_completed':
				return array( 'is_completed' => true );
			case 'ticket_reply':
			case 'ticket_note':
				return array(
					'message_id'      => 1,
					'message_type'    => 'ticket_reply' === $trigger ? 'ticket_reply' : 'ticket_note',
					'message'         => 'Thanks, that fixed it.',
					'message_html'    => '<p>Thanks, that fixed it.</p>',
					'message_user_id' => 0,
					'message_at'      => gmdate( 'Y-m-d H:i:s' ),
				);
		}

		return array();
	}
}
