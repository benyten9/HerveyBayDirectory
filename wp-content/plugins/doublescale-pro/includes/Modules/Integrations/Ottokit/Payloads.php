<?php
/**
 * The data each OttoKit event carries.
 *
 * Flat objects so every value can be mapped in an OttoKit step. Field names
 * follow the Zapier app, built from today's tables (tasks hang off an entity,
 * labels have a title, bookings have no location column).
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Modules\Booking\Models\BookingModel;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Contacts\Models\ListModel;
use DoubleScale\Modules\Contacts\Models\TagModel;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Modules\Documents\Models\ProposalModel;
use DoubleScale\Modules\Support\Models\TicketModel;
use DoubleScale\Pro\Modules\Deals\Models\DealModel;
use DoubleScale\Pro\Modules\Deals\Models\PipelineStageModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectStatusModel;
use DoubleScale\Pro\Modules\Tasks\Models\TaskModel;
use DoubleScale\Pro\Modules\Tasks\Models\TaskStatusModel;

defined( 'ABSPATH' ) || exit;

/**
 * Payload builders.
 */
final class Payloads {

	/**
	 * Task entity_type values.
	 */
	private const TASK_ENTITY_TYPES = array(
		1 => 'contact',
		2 => 'deal',
		3 => 'project',
		4 => 'company',
		5 => 'record',
	);

	/**
	 * Contact.
	 *
	 * @param mixed $contact Contact model or id.
	 * @return array<string, mixed>
	 */
	public static function contact( $contact ): array {
		$id      = is_object( $contact ) ? (int) ( $contact->id ?? 0 ) : (int) $contact;
		$contact = $id > 0 ? ContactModel::query()->with( array( 'tags', 'lists' ) )->find( $id ) : null;
		if ( ! $contact ) {
			return array( 'id' => $id );
		}

		return array(
			'id'              => (int) $contact->id,
			'hash_id'         => (string) ( $contact->hash_id ?? '' ),
			'email'           => (string) ( $contact->email ?? '' ),
			'first_name'      => (string) ( $contact->first_name ?? '' ),
			'last_name'       => (string) ( $contact->last_name ?? '' ),
			'full_name'       => self::full_name( $contact ),
			'phone'           => (string) ( $contact->phone ?? '' ),
			'whatsapp_phone'  => (string) ( $contact->whatsapp_phone ?? '' ),
			'company_name'    => (string) ( $contact->company_name ?? '' ),
			'address_1'       => (string) ( $contact->address_1 ?? '' ),
			'address_2'       => (string) ( $contact->address_2 ?? '' ),
			'city'            => (string) ( $contact->city ?? '' ),
			'state'           => (string) ( $contact->state ?? '' ),
			'country'         => (string) ( $contact->country ?? '' ),
			'zip'             => (string) ( $contact->zip ?? '' ),
			'source'          => (string) ( $contact->source ?? '' ),
			'email_status'    => (string) ( $contact->email_status ?? '' ),
			'sms_status'      => (string) ( $contact->sms_status ?? '' ),
			'whatsapp_status' => (string) ( $contact->whatsapp_status ?? '' ),
			'owner_id'        => (int) ( $contact->owner_id ?? 0 ),
			'tags'            => self::terms( $contact->tags ),
			'lists'           => self::terms( $contact->lists ),
			'created_at'      => self::date( $contact->created_at ?? '' ),
			'updated_at'      => self::date( $contact->updated_at ?? '' ),
			'contact_url'     => admin_url( 'admin.php?page=doublescale&path=contacts/' . (int) $contact->id ),
		);
	}

	/**
	 * Tags by id, as {id, name}.
	 *
	 * @param mixed $ids Ids, models, or {id} rows.
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function tags( $ids ): array {
		$ids = Ids::parse( self::id_list( $ids ) );
		return array() === $ids ? array() : self::terms( TagModel::query()->whereIn( 'id', $ids )->get() );
	}

	/**
	 * Lists by id, as {id, name}.
	 *
	 * @param mixed $ids Ids, models, or {id} rows.
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function lists( $ids ): array {
		$ids = Ids::parse( self::id_list( $ids ) );
		return array() === $ids ? array() : self::terms( ListModel::query()->whereIn( 'id', $ids )->get() );
	}

	/**
	 * Deal.
	 *
	 * @param mixed $deal Deal model or id.
	 * @return array<string, mixed>
	 */
	public static function deal( $deal ): array {
		$id   = is_object( $deal ) ? (int) ( $deal->id ?? 0 ) : (int) $deal;
		$deal = $id > 0 ? DealModel::query()->with( array( 'contact', 'pipeline', 'stage' ) )->find( $id ) : null;
		if ( ! $deal ) {
			return array( 'id' => $id );
		}

		return array(
			'id'                  => (int) $deal->id,
			'title'               => (string) ( $deal->title ?? '' ),
			'value'               => (float) ( $deal->value ?? 0 ),
			'currency'            => (string) ( $deal->currency ?? '' ),
			'status'              => (string) ( $deal->status ?? '' ),
			'priority'            => (string) ( $deal->priority ?? '' ),
			'probability'         => (float) ( $deal->probability ?? 0 ),
			'expected_close_date' => (string) ( $deal->expected_close_date ?? '' ),
			'source'              => (string) ( $deal->source ?? '' ),
			'lost_reason'         => (string) ( $deal->lost_reason ?? '' ),
			'contact_id'          => (int) ( $deal->contact_id ?? 0 ),
			'contact_email'       => $deal->contact ? (string) ( $deal->contact->email ?? '' ) : '',
			'contact_name'        => $deal->contact ? self::full_name( $deal->contact ) : '',
			'pipeline_id'         => (int) ( $deal->pipeline_id ?? 0 ),
			'pipeline_name'       => $deal->pipeline ? (string) ( $deal->pipeline->name ?? '' ) : '',
			'stage_id'            => (int) ( $deal->stage_id ?? 0 ),
			'stage_name'          => $deal->stage ? (string) ( $deal->stage->name ?? '' ) : '',
			'owner_id'            => (int) ( $deal->owner_id ?? 0 ),
			'owner_name'          => self::user_name( (int) ( $deal->owner_id ?? 0 ) ),
			'created_at'          => self::date( $deal->created_at ?? '' ),
			'updated_at'          => self::date( $deal->updated_at ?? '' ),
			'deal_url'            => admin_url( 'admin.php?page=doublescale&path=deals/' . (int) $deal->id ),
		);
	}

	/**
	 * Stage name by id.
	 *
	 * @param int $stage_id Stage id.
	 */
	public static function stage_name( int $stage_id ): string {
		if ( $stage_id <= 0 ) {
			return '';
		}
		$stage = PipelineStageModel::query()->find( $stage_id );
		return $stage ? (string) $stage->name : '';
	}

	/**
	 * Task.
	 *
	 * @param mixed $task Task model or id.
	 * @return array<string, mixed>
	 */
	public static function task( $task ): array {
		$id   = is_object( $task ) ? (int) ( $task->id ?? 0 ) : (int) $task;
		$task = $id > 0 ? TaskModel::query()->find( $id ) : null;
		if ( ! $task ) {
			return array( 'id' => $id );
		}

		$type = (int) ( $task->entity_type ?? 0 );

		return array(
			'id'               => (int) $task->id,
			'title'            => (string) ( $task->title ?? '' ),
			'status'           => (string) ( $task->status ?? '' ),
			'priority'         => (string) ( $task->priority ?? '' ),
			'task_type'        => (string) ( $task->task_type ?? '' ),
			'assigned_to'      => (int) ( $task->assigned_to ?? 0 ),
			'assigned_to_name' => self::user_name( (int) ( $task->assigned_to ?? 0 ) ),
			'due_date'         => (string) ( $task->due_date ?? '' ),
			'due_time'         => (string) ( $task->due_time ?? '' ),
			'related_to'       => self::TASK_ENTITY_TYPES[ $type ] ?? '',
			'related_id'       => (int) ( $task->entity_id ?? 0 ),
			'completed_at'     => self::date( $task->completed_at ?? '' ),
			'created_at'       => self::date( $task->created_at ?? '' ),
			'updated_at'       => self::date( $task->updated_at ?? '' ),
			'task_url'         => admin_url( 'admin.php?page=doublescale&path=tasks/' . (int) $task->id ),
		);
	}

	/**
	 * Subtask, with its parent task's title.
	 *
	 * @param object $subtask Subtask model.
	 * @return array<string, mixed>
	 */
	public static function subtask( $subtask ): array {
		$task_id = (int) ( $subtask->task_id ?? 0 );
		$task    = $task_id > 0 ? TaskModel::query()->find( $task_id ) : null;

		return array(
			'id'               => (int) ( $subtask->id ?? 0 ),
			'task_id'          => $task_id,
			'task_title'       => $task ? (string) $task->title : '',
			'title'            => (string) ( $subtask->title ?? '' ),
			'is_completed'     => ! empty( $subtask->is_completed ),
			'assigned_to'      => (int) ( $subtask->assigned_to ?? 0 ),
			'assigned_to_name' => self::user_name( (int) ( $subtask->assigned_to ?? 0 ) ),
			'due_date'         => (string) ( $subtask->due_date ?? '' ),
			'created_at'       => self::date( $subtask->created_at ?? '' ),
			'updated_at'       => self::date( $subtask->updated_at ?? '' ),
		);
	}

	/**
	 * Contract, credit note, or the document an approval is about.
	 *
	 * @param object      $document Document model.
	 * @param string      $type     Document type.
	 * @param object|null $approval Approval row.
	 * @return array<string, mixed>
	 */
	public static function document( $document, string $type, $approval = null ): array {
		$contact_id = (int) ( $document->contact_id ?? 0 );
		$contact    = $contact_id > 0 ? ContactModel::query()->find( $contact_id ) : null;
		$id         = (int) ( $document->id ?? 0 );

		$data = array(
			'id'            => $id,
			'document_type' => $type,
			'status'        => (string) ( $document->status ?? '' ),
			'contact_id'    => $contact_id,
			'contact_email' => $contact ? (string) ( $contact->email ?? '' ) : '',
			'contact_name'  => $contact ? self::full_name( $contact ) : '',
			'created_at'    => self::date( $document->created_at ?? '' ),
			'updated_at'    => self::date( $document->updated_at ?? '' ),
		);

		if ( 'contract' === $type ) {
			$data['number']       = (string) ( $document->contract_number ?? '' );
			$data['subject']      = (string) ( $document->subject ?? '' );
			$data['value']        = (float) ( $document->contract_value ?? 0 );
			$data['currency']     = (string) ( $document->currency ?? '' );
			$data['start_date']   = (string) ( $document->start_date ?? '' );
			$data['end_date']     = (string) ( $document->end_date ?? '' );
			$data['signed_at']    = self::date( $document->signed_at ?? '' );
			$data['signed_name']  = (string) ( $document->signed_name ?? '' );
			$data['document_url'] = admin_url( 'admin.php?page=doublescale&path=sales/contracts/' . $id );
		} elseif ( 'credit_note' === $type ) {
			$data['number']           = (string) ( $document->credit_note_number ?? '' );
			$data['reason']           = (string) ( $document->reason ?? '' );
			$data['total']            = (float) ( $document->total ?? 0 );
			$data['currency']         = (string) ( $document->currency ?? '' );
			$data['credit_note_date'] = (string) ( $document->credit_note_date ?? '' );
			$data['document_url']     = admin_url( 'admin.php?page=doublescale&path=sales/credit-notes/' . $id );
		} elseif ( 'invoice' === $type ) {
			$data['number']       = (string) ( $document->invoice_number ?? '' );
			$data['invoice_date'] = (string) ( $document->invoice_date ?? '' );
			$data['due_date']     = (string) ( $document->due_date ?? '' );
			$data['currency']     = (string) ( $document->currency ?? '' );
			$data['subtotal']     = (float) ( $document->subtotal ?? 0 );
			$data['total_tax']    = (float) ( $document->total_tax ?? 0 );
			$data['total']        = (float) ( $document->total ?? 0 );
			$data['amount_paid']  = (float) ( $document->amount_paid ?? 0 );
			$data['amount_due']   = round( max( 0, (float) ( $document->total ?? 0 ) - (float) ( $document->amount_paid ?? 0 ) ), 2 );
			$data['sent_at']      = self::date( $document->sent_at ?? '' );
			$data['viewed_at']    = self::date( $document->viewed_at ?? '' );
			$data['proposal_id']  = (int) ( $document->proposal_id ?? 0 );
			$data['document_url'] = admin_url( 'admin.php?page=doublescale&path=sales/invoices/' . $id );
		} elseif ( 'proposal' === $type ) {
			$data['number']         = (string) ( $document->proposal_number ?? '' );
			$data['subject']        = (string) ( $document->subject ?? '' );
			$data['proposal_date']  = (string) ( $document->date ?? '' );
			$data['open_till']      = (string) ( $document->open_till ?? '' );
			$data['currency']       = (string) ( $document->currency ?? '' );
			$data['total']          = (float) ( $document->total ?? 0 );
			$data['sent_at']        = self::date( $document->sent_at ?? '' );
			$data['viewed_at']      = self::date( $document->viewed_at ?? '' );
			$data['accepted_at']    = self::date( $document->accepted_at ?? '' );
			$data['declined_at']    = self::date( $document->declined_at ?? '' );
			$data['decline_reason'] = (string) ( $document->decline_reason ?? '' );
			$data['signed_name']    = (string) ( $document->signed_name ?? '' );
			$data['document_url']   = admin_url( 'admin.php?page=doublescale&path=sales/proposals/' . $id );
		} else {
			foreach ( array( 'invoice_number', 'proposal_number', 'number' ) as $field ) {
				if ( ! empty( $document->{$field} ) ) {
					$data['number'] = (string) $document->{$field};
					break;
				}
			}
			if ( isset( $document->total ) ) {
				$data['total'] = (float) $document->total;
			}
			if ( isset( $document->currency ) ) {
				$data['currency'] = (string) $document->currency;
			}
		}

		if ( is_object( $approval ) ) {
			$data['approval_id']          = (int) ( $approval->id ?? 0 );
			$data['approval_status']      = (string) ( $approval->status ?? '' );
			$data['requested_by_user_id'] = (int) ( $approval->requested_by_user_id ?? 0 );
			$data['requested_by_name']    = self::user_name( (int) ( $approval->requested_by_user_id ?? 0 ) );
			$data['reviewed_by_user_id']  = (int) ( $approval->reviewed_by_user_id ?? 0 );
			$data['reviewed_by_name']     = self::user_name( (int) ( $approval->reviewed_by_user_id ?? 0 ) );
			$data['rejection_reason']     = (string) ( $approval->rejection_reason ?? '' );
			$data['requested_at']         = self::date( $approval->requested_at ?? '' );
			$data['reviewed_at']          = self::date( $approval->reviewed_at ?? '' );
		}

		return $data;
	}

	/**
	 * Support ticket.
	 *
	 * @param mixed $ticket Ticket model or id.
	 * @return array<string, mixed>
	 */
	public static function ticket( $ticket ): array {
		$id     = is_object( $ticket ) ? (int) ( $ticket->id ?? 0 ) : (int) $ticket;
		$ticket = $id > 0 ? TicketModel::query()->with( array( 'contact' ) )->find( $id ) : null;
		if ( ! $ticket ) {
			return array( 'id' => $id );
		}

		return array(
			'id'            => (int) $ticket->id,
			'title'         => (string) ( $ticket->title ?? '' ),
			'status'        => (string) ( $ticket->status ?? '' ),
			'priority'      => (string) ( $ticket->priority ?? '' ),
			'mailbox_id'    => (int) ( $ticket->mailbox_id ?? 0 ),
			'agent_id'      => (int) ( $ticket->agent_user_id ?? 0 ),
			'agent_name'    => self::user_name( (int) ( $ticket->agent_user_id ?? 0 ) ),
			'contact_id'    => (int) ( $ticket->contact_id ?? 0 ),
			'contact_email' => $ticket->contact ? (string) ( $ticket->contact->email ?? '' ) : '',
			'contact_name'  => $ticket->contact ? self::full_name( $ticket->contact ) : '',
			'created_at'    => self::date( $ticket->created_at ?? '' ),
			'updated_at'    => self::date( $ticket->updated_at ?? '' ),
			'ticket_url'    => admin_url( 'admin.php?page=doublescale&path=support/tickets/' . (int) $ticket->id ),
		);
	}

	/**
	 * A reply or note on a ticket.
	 *
	 * @param object $activity Activity model.
	 * @return array<string, mixed>
	 */
	public static function activity( $activity ): array {
		$data = $activity->data ?? array();
		if ( is_string( $data ) ) {
			$decoded = json_decode( $data, true );
			$data    = is_array( $decoded ) ? $decoded : array();
		}
		$data    = is_array( $data ) ? $data : array();
		$content = $data['content'] ?? $data['body'] ?? $data['message'] ?? '';
		$content = is_string( $content ) ? $content : '';

		return array(
			'message_id'      => (int) ( $activity->id ?? 0 ),
			'message_type'    => (string) ( $activity->activity_type ?? '' ),
			'message'         => trim( wp_strip_all_tags( $content ) ),
			'message_html'    => $content,
			'message_user_id' => (int) ( $activity->user_id ?? 0 ),
			'message_at'      => self::date( $activity->created_at ?? '' ),
		);
	}

	/**
	 * Booking.
	 *
	 * @param mixed                $booking Booking model or id.
	 * @param array<string, mixed> $context Event context.
	 * @return array<string, mixed>
	 */
	public static function booking( $booking, array $context = array() ): array {
		$id      = is_object( $booking ) ? (int) ( $booking->id ?? 0 ) : (int) $booking;
		$booking = $id > 0 ? BookingModel::query()->with( array( 'contact', 'event', 'hosts' ) )->find( $id ) : null;
		if ( ! $booking ) {
			return array( 'id' => $id );
		}

		$hosts = array();
		foreach ( $booking->hosts ?? array() as $host ) {
			$hosts[] = (string) ( $host->display_name ?? '' );
		}

		$data = array(
			'id'             => (int) $booking->id,
			'hash_id'        => (string) ( $booking->hash_id ?? '' ),
			'event_id'       => (int) ( $booking->event_id ?? 0 ),
			'event_name'     => $booking->event ? (string) ( $booking->event->name ?? '' ) : '',
			'status'         => (string) ( $booking->status ?? '' ),
			'start_time'     => (string) ( $booking->start_time ?? '' ),
			'end_time'       => (string) ( $booking->end_time ?? '' ),
			'source'         => (string) ( $booking->source ?? '' ),
			'contact_id'     => (int) ( $booking->contact_id ?? 0 ),
			'attendee_email' => $booking->contact ? (string) ( $booking->contact->email ?? '' ) : '',
			'attendee_name'  => $booking->getContactDisplayName(),
			'host_names'     => implode( ', ', array_filter( $hosts ) ),
			'created_at'     => self::date( $booking->created_at ?? '' ),
			'updated_at'     => self::date( $booking->updated_at ?? '' ),
		);

		foreach ( $context as $key => $value ) {
			if ( is_string( $key ) && is_scalar( $value ) ) {
				$data[ 'context_' . sanitize_key( $key ) ] = $value;
			}
		}

		return $data;
	}

	/**
	 * A form submission (or an abandoned part-filled one), flat.
	 *
	 * Answers are sent as one text ("Label: answer" per line) so OttoKit can
	 * map them as plain fields; the labels are the ones the form had when the
	 * answer was given.
	 *
	 * @param mixed $submission Submission model.
	 * @param mixed $form       Form model.
	 * @param mixed $contact    Contact model, or null.
	 * @return array<string, mixed>
	 */
	public static function form_submission( $submission, $form, $contact = null ): array {
		$answers = is_array( $submission->answers ?? null ) ? $submission->answers : array();
		$meta    = is_array( $submission->meta ?? null ) ? $submission->meta : array();
		$labels  = is_array( $meta['fields'] ?? null ) ? $meta['fields'] : array();

		$lines = array();
		foreach ( $answers as $key => $value ) {
			$label   = (string) ( $labels[ $key ]['label'] ?? $key );
			$text    = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			$lines[] = $label . ': ' . trim( wp_strip_all_tags( $text ) );
		}

		$data = array(
			'id'            => (int) ( $submission->id ?? 0 ),
			'submission_id' => (int) ( $submission->id ?? 0 ),
			'form_id'       => (int) ( $form->id ?? 0 ),
			'form_name'     => (string) ( $form->name ?? '' ),
			'status'        => (string) ( $submission->status ?? '' ),
			'answers_text'  => implode( "\n", $lines ),
			'submitted_at'  => self::date( $submission->created_at ?? '' ),
		);

		if ( is_object( $contact ) ) {
			$full = self::contact( (int) ( $contact->id ?? 0 ) );
			foreach ( array( 'id', 'email', 'first_name', 'last_name', 'phone', 'company_name', 'contact_url' ) as $key ) {
				$data[ 'contact_' . $key ] = $full[ $key ] ?? '';
			}
		}

		return $data;
	}

	/**
	 * Project.
	 *
	 * @param mixed $project Project model or id.
	 * @return array<string, mixed>
	 */
	public static function project( $project ): array {
		$id      = is_object( $project ) ? (int) ( $project->id ?? 0 ) : (int) $project;
		$project = $id > 0 ? ProjectModel::query()->find( $id ) : null;
		if ( ! $project ) {
			return array( 'id' => $id );
		}

		$contact_id = (int) ( $project->contact_id ?? 0 );
		$contact    = $contact_id > 0 ? ContactModel::query()->find( $contact_id ) : null;
		$status_id  = (int) ( $project->status_id ?? 0 );
		$status     = $status_id > 0 ? ProjectStatusModel::query()->find( $status_id ) : null;

		return array(
			'id'            => (int) $project->id,
			'title'         => (string) ( $project->title ?? '' ),
			'description'   => trim( wp_strip_all_tags( (string) ( $project->description ?? '' ) ) ),
			'status_id'     => $status_id,
			'status_name'   => $status ? (string) $status->name : '',
			'is_completed'  => $status ? ! empty( $status->is_completed ) : false,
			'contact_id'    => $contact_id,
			'contact_email' => $contact ? (string) ( $contact->email ?? '' ) : '',
			'contact_name'  => $contact ? self::full_name( $contact ) : '',
			'deal_id'       => (int) ( $project->deal_id ?? 0 ),
			'budget'        => (float) ( $project->budget ?? 0 ),
			'start_date'    => (string) ( $project->start_date ?? '' ),
			'due_date'      => (string) ( $project->due_date ?? '' ),
			'progress'      => (int) ( $project->progress ?? 0 ),
			'owner_id'      => (int) ( $project->owner_id ?? 0 ),
			'owner_name'    => self::user_name( (int) ( $project->owner_id ?? 0 ) ),
			'created_at'    => self::date( $project->created_at ?? '' ),
			'updated_at'    => self::date( $project->updated_at ?? '' ),
			'project_url'   => admin_url( 'admin.php?page=doublescale&path=projects/' . (int) $project->id ),
		);
	}

	/**
	 * Project status name by id.
	 *
	 * @param int $status_id Status id.
	 */
	public static function project_status_name( int $status_id ): string {
		$status = $status_id > 0 ? ProjectStatusModel::query()->find( $status_id ) : null;
		return $status ? (string) $status->name : '';
	}

	/**
	 * Whether a project status means "done".
	 *
	 * @param int $status_id Status id.
	 */
	public static function project_status_is_completed( int $status_id ): bool {
		$status = $status_id > 0 ? ProjectStatusModel::query()->find( $status_id ) : null;
		return $status && ! empty( $status->is_completed );
	}

	/**
	 * Task status name by id.
	 *
	 * @param int $status_id Status id.
	 */
	public static function task_status_name( int $status_id ): string {
		$status = $status_id > 0 ? TaskStatusModel::query()->find( $status_id ) : null;
		return $status ? (string) ( $status->name ?? '' ) : '';
	}

	/**
	 * A WordPress user.
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	public static function user( int $user_id ): array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return array( 'id' => $user_id );
		}

		return array(
			'id'            => (int) $user->ID,
			'user_login'    => (string) $user->user_login,
			'user_email'    => (string) $user->user_email,
			'display_name'  => (string) $user->display_name,
			'first_name'    => (string) $user->first_name,
			'last_name'     => (string) $user->last_name,
			'roles'         => implode( ', ', array_map( 'strval', (array) $user->roles ) ),
			'registered_at' => (string) $user->user_registered,
		);
	}

	/**
	 * Display name of a user, or ''.
	 *
	 * @param int $user_id User id.
	 */
	public static function user_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? (string) $user->display_name : '';
	}

	/**
	 * First and last name, or ''.
	 *
	 * @param object $person Contact.
	 */
	private static function full_name( $person ): string {
		return trim( (string) ( $person->first_name ?? '' ) . ' ' . (string) ( $person->last_name ?? '' ) );
	}

	/**
	 * Terms as {id, name}.
	 *
	 * @param iterable<object>|null $terms Terms.
	 * @return array<int, array{id: int, name: string}>
	 */
	private static function terms( $terms ): array {
		$out = array();
		foreach ( $terms ?? array() as $term ) {
			$out[] = array(
				'id'   => (int) $term->id,
				'name' => (string) ( $term->name ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Hook arguments sometimes carry models, sometimes ids.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function id_list( $value ) {
		if ( is_object( $value ) && method_exists( $value, 'all' ) ) {
			$value = $value->all();
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$ids = array();
		foreach ( $value as $item ) {
			if ( is_object( $item ) && isset( $item->id ) ) {
				$ids[] = (int) $item->id;
			} elseif ( is_array( $item ) && isset( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			} else {
				$ids[] = $item;
			}
		}
		return $ids;
	}

	/**
	 * A date as stored, or '' (never "0000-00-00").
	 *
	 * @param mixed $value Date.
	 */
	private static function date( $value ): string {
		if ( is_object( $value ) && method_exists( $value, 'format' ) ) {
			return (string) $value->format( 'Y-m-d H:i:s' );
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		return 0 === strpos( $value, '0000-00-00' ) ? '' : $value;
	}
}
