<?php
/**
 * More OttoKit actions: notes, owners, tasks, projects and support tickets.
 *
 * Each one goes through the same service or ability the admin screens and
 * the AI layer use, so the team's permission rules, the events and the
 * activity log behave as if the key's owner did it by hand.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Core\Constants\TaskStatus;
use DoubleScale\Core\Constants\CampaignChannel;
use DoubleScale\Core\Constants\MessageSourceTypes;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Activities\Models\ActivityAssociationModel;
use DoubleScale\Modules\Activities\Services\ActivityManager;
use DoubleScale\Modules\Campaigns\Models\CampaignModel;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Support\Abilities\SupportAbilities;
use DoubleScale\Modules\Support\Models\TicketModel;
use DoubleScale\Modules\Support\Services\ContactResolver;
use DoubleScale\Modules\Support\Services\TicketService;
use DoubleScale\Modules\Tracking\Models\CommunicationTrackingModel;
use DoubleScale\Pro\Modules\Campaigns\Sequences\EmailSequencesManager;
use DoubleScale\Pro\Modules\Deals\Services\DealManager;
use DoubleScale\Pro\Modules\Projects\Capabilities as ProjectCapabilities;
use DoubleScale\Pro\Modules\Projects\Models\ProjectDiscussionModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectStatusModel;
use DoubleScale\Pro\Modules\Projects\Services\ProjectManager;
use DoubleScale\Pro\Modules\Projects\Services\ProjectTeam;
use DoubleScale\Pro\Modules\Tasks\Abilities\TaskAbilities;
use DoubleScale\Pro\Modules\Tasks\Models\TaskModel;
use DoubleScale\Pro\Modules\Tasks\Models\TaskStatusModel;
use DoubleScale\Pro\Modules\Tasks\Services\TaskAccess;
use DoubleScale\Pro\Modules\Tasks\Services\TaskStatusManager;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Notes, owners, tasks, projects and tickets.
 */
final class MoreActions {

	/**
	 * Action key => label, module and method.
	 *
	 * @return array<string, array{label: string, module: string, method: string, class: string}>
	 */
	public static function all(): array {
		$rows = array(
			'add_contact_note'      => array( __( 'Add note to contact', 'doublescale' ), 'contacts' ),
			'assign_contact_owner'  => array( __( 'Assign contact owner', 'doublescale' ), 'contacts' ),
			'add_deal_note'         => array( __( 'Add note to deal', 'doublescale' ), 'deals' ),
			'update_deal_status'    => array( __( 'Mark deal won, lost or open', 'doublescale' ), 'deals' ),
			'create_task'           => array( __( 'Create task', 'doublescale' ), 'tasks' ),
			'assign_task'           => array( __( 'Assign task to a team member', 'doublescale' ), 'tasks' ),
			'complete_task'         => array( __( 'Complete task', 'doublescale' ), 'tasks' ),
			'update_task_status'    => array( __( 'Move task to a status', 'doublescale' ), 'tasks' ),
			'delete_task'           => array( __( 'Delete task', 'doublescale' ), 'tasks' ),
			'create_project'        => array( __( 'Create project', 'doublescale' ), 'projects' ),
			'complete_project'      => array( __( 'Complete project', 'doublescale' ), 'projects' ),
			'update_project_status' => array( __( 'Move project to a status', 'doublescale' ), 'projects' ),
			'update_project_owner'  => array( __( 'Change project owner', 'doublescale' ), 'projects' ),
			'update_project_team'   => array( __( 'Add or remove a project team member', 'doublescale' ), 'projects' ),
			'add_project_comment'   => array( __( 'Add comment to project', 'doublescale' ), 'projects' ),
			'create_ticket'         => array( __( 'Create support ticket', 'doublescale' ), 'support' ),
			'add_ticket_note'       => array( __( 'Add note to ticket', 'doublescale' ), 'support' ),
			'assign_ticket'         => array( __( 'Assign ticket to an agent', 'doublescale' ), 'support' ),
			'close_ticket'          => array( __( 'Close ticket', 'doublescale' ), 'support' ),
			'delete_ticket'         => array( __( 'Delete ticket', 'doublescale' ), 'support' ),
			'send_email'            => array( __( 'Send email to contact', 'doublescale' ), 'contacts' ),
			'send_sms'              => array( __( 'Send SMS to contact', 'doublescale' ), 'contacts' ),
			'send_whatsapp'         => array( __( 'Send WhatsApp message to contact', 'doublescale' ), 'contacts' ),
			'unsubscribe_whatsapp'  => array( __( 'Unsubscribe contact from WhatsApp', 'doublescale' ), 'contacts' ),
			'send_email_sequence'   => array( __( 'Start an email sequence for contact', 'doublescale' ), 'campaigns' ),
		);

		$out = array();
		foreach ( $rows as $key => $row ) {
			$out[ $key ] = array(
				'label'  => $row[0],
				'module' => $row[1],
				'method' => $key,
				'class'  => self::class,
			);
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Notes, owners and deal status.
	// ---------------------------------------------------------------------

	/**
	 * Add a note to the contact with that email.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_contact_note( array $input ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$note = self::note_text( $input );
		if ( is_wp_error( $note ) ) {
			return $note;
		}

		$activity = ActivityManager::instance()->add_note(
			array(
				'contact_id' => (int) $contact->id,
				'title'      => $note['title'],
				'content'    => $note['content'],
			),
			get_current_user_id()
		);
		if ( ! $activity ) {
			return new WP_Error( 'doublescale_ottokit_note_not_saved', __( 'The note could not be saved.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data               = Payloads::contact( $contact );
		$data['note_id']    = (int) $activity->id;
		$data['note_added'] = true;
		return $data;
	}

	/**
	 * Hand a contact to a team member.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function assign_contact_owner( array $input ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$owner = Actions::int( $input, 'owner_id' );
		$user  = $owner > 0 ? get_userdata( $owner ) : false;
		if ( ! $user || ! ProjectTeam::is_eligible( $owner ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_owner', __( 'Choose a team member to own this contact.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$old = (int) ( $contact->owner_id ?? 0 );
		if ( $old !== $owner ) {
			$contact->owner_id = $owner;
			$contact->save();
			do_action( 'doublescale_contact_owner_changed', (int) $contact->id, $old, $owner );
		}

		return Payloads::contact( (int) $contact->id );
	}

	/**
	 * Add a note to a deal.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_deal_note( array $input ) {
		$deal = Actions::find_deal( $input );
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}

		$note = self::note_text( $input );
		if ( is_wp_error( $note ) ) {
			return $note;
		}

		$activity = ActivityManager::instance()->add_note(
			array(
				'entity_id'   => (int) $deal->id,
				'entity_type' => ActivityAssociationModel::ENTITY_TYPE_DEAL,
				'contact_id'  => (int) $deal->contact_id,
				'title'       => $note['title'],
				'content'     => $note['content'],
			),
			get_current_user_id()
		);
		if ( ! $activity ) {
			return new WP_Error( 'doublescale_ottokit_note_not_saved', __( 'The note could not be saved. The key owner may not be allowed to open this deal.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data               = Payloads::deal( $deal );
		$data['note_id']    = (int) $activity->id;
		$data['note_added'] = true;
		return $data;
	}

	/**
	 * Mark a deal won, lost or open again.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_deal_status( array $input ) {
		$deal = Actions::find_deal( $input );
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}

		$status = isset( $input['status'] ) && is_scalar( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '';
		if ( ! in_array( $status, array( 'open', 'won', 'lost' ), true ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_status', __( 'Status must be open, won or lost.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data = array( 'status' => $status );
		if ( 'lost' === $status && isset( $input['lost_reason'] ) && is_scalar( $input['lost_reason'] ) ) {
			$data['lost_reason'] = sanitize_text_field( (string) $input['lost_reason'] );
		}

		if ( ! DealManager::instance()->update_deal( (int) $deal->id, $data ) ) {
			return new WP_Error( 'doublescale_ottokit_deal_not_saved', __( 'The deal could not be changed.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return Payloads::deal( (int) $deal->id );
	}

	// ---------------------------------------------------------------------
	// Tasks.
	// ---------------------------------------------------------------------

	/**
	 * Create a task on a contact, deal, project or company.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_task( array $input ) {
		$type = isset( $input['related_to'] ) && is_scalar( $input['related_to'] ) && '' !== $input['related_to'] ? sanitize_key( (string) $input['related_to'] ) : 'contact';
		$id   = Actions::int( $input, 'related_id' );

		// A contact can be named by email, the way the other actions do.
		if ( 'contact' === $type && $id <= 0 && ! empty( $input['email'] ) ) {
			$contact = Actions::find_contact( $input );
			if ( is_wp_error( $contact ) ) {
				return $contact;
			}
			$id = (int) $contact->id;
		}

		$fields = array(
			'title'       => isset( $input['title'] ) && is_scalar( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '',
			'entity_type' => $type,
			'entity_id'   => $id,
		);
		foreach ( array( 'description', 'priority', 'task_type', 'due_date' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && '' !== $input[ $key ] ) {
				$fields[ $key ] = (string) $input[ $key ];
			}
		}
		$assignee = Actions::int( $input, 'assigned_to' );
		if ( $assignee > 0 ) {
			$fields['assigned_to'] = $assignee;
		}

		$result = TaskAbilities::create_task( $fields );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data            = Payloads::task( (int) ( $result['task_id'] ?? 0 ) );
		$data['created'] = true;
		return $data;
	}

	/**
	 * Hand a task to a team member.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function assign_task( array $input ) {
		$task_id  = Actions::int( $input, 'task_id' );
		$assignee = Actions::int( $input, 'assigned_to' );
		if ( $assignee <= 0 ) {
			return new WP_Error( 'doublescale_ottokit_invalid_assignee', __( 'Choose the team member to give the task to.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return self::task_result(
			TaskAbilities::update_task(
				array(
					'id'          => $task_id,
					'assigned_to' => $assignee,
				)
			),
			$task_id
		);
	}

	/**
	 * Mark a task completed.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function complete_task( array $input ) {
		$task_id = Actions::int( $input, 'task_id' );

		return self::task_result(
			TaskAbilities::update_task(
				array(
					'id'     => $task_id,
					'status' => TaskStatus::COMPLETED,
				)
			),
			$task_id
		);
	}

	/**
	 * Move a task to one of the task statuses (board columns).
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_task_status( array $input ) {
		$task = self::find_task( $input );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		$status_id = Actions::int( $input, 'status_id' );
		$status    = $status_id > 0 ? TaskStatusModel::query()->find( $status_id ) : null;
		if ( ! $status ) {
			return new WP_Error( 'doublescale_ottokit_invalid_task_status', __( 'Choose one of the task statuses.', 'doublescale' ), array( 'status' => 400 ) );
		}

		// The same access rule as changing the task by hand: this call
		// refuses a task the key's owner may not touch, and changes nothing.
		$check = TaskAbilities::update_task(
			array(
				'id'    => (int) $task->id,
				'title' => (string) $task->title,
			)
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		TaskStatusManager::instance()->apply_status_to_task( $task, $status_id );
		$task->save();

		return Payloads::task( (int) $task->id );
	}

	/**
	 * Delete a task, if the key's owner may.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_task( array $input ) {
		$task = self::find_task( $input );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		// The same rule as the task screen (the key owner is the signed-in user here).
		if ( ! TaskAccess::can_delete( $task ) ) {
			return new WP_Error( 'doublescale_ottokit_forbidden', __( 'The key owner may not delete this task.', 'doublescale' ), array( 'status' => 403 ) );
		}

		$data = Payloads::task( $task );
		$task->delete();

		$data['deleted'] = true;
		return $data;
	}

	// ---------------------------------------------------------------------
	// Projects.
	// ---------------------------------------------------------------------

	/**
	 * Create a project owned by the key's owner.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_project( array $input ) {
		$title = isset( $input['title'] ) && is_scalar( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'doublescale_ottokit_missing_title', __( 'Give the project a title.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$status_id = Actions::int( $input, 'status_id' );
		if ( $status_id <= 0 ) {
			$first     = ProjectStatusModel::query()->orderBy( 'position', 'asc' )->orderBy( 'id', 'asc' )->first();
			$status_id = $first ? (int) $first->id : 0;
		}
		if ( $status_id <= 0 || ! ProjectStatusModel::query()->find( $status_id ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_project_status', __( 'Choose one of the project statuses.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data = array(
			'title'     => $title,
			'status_id' => $status_id,
			'owner_id'  => get_current_user_id(),
		);

		if ( isset( $input['description'] ) && is_scalar( $input['description'] ) ) {
			$data['description'] = wp_kses_post( (string) $input['description'] );
		}
		if ( ! empty( $input['email'] ) ) {
			$contact = Actions::find_contact( $input );
			if ( is_wp_error( $contact ) ) {
				return $contact;
			}
			$data['contact_id'] = (int) $contact->id;
		}
		if ( isset( $input['budget'] ) && is_numeric( $input['budget'] ) ) {
			$data['budget'] = (float) $input['budget'];
		}
		foreach ( array( 'start_date', 'due_date' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && '' !== $input[ $key ] ) {
				$time = strtotime( (string) $input[ $key ] );
				if ( false === $time ) {
					return new WP_Error( 'doublescale_ottokit_invalid_date', __( 'A date is not a date.', 'doublescale' ), array( 'status' => 400 ) );
				}
				$data[ $key ] = gmdate( 'Y-m-d', $time );
			}
		}

		$project = ProjectManager::instance()->create_project( $data );
		if ( ! $project ) {
			return new WP_Error( 'doublescale_ottokit_project_not_saved', __( 'The project could not be created.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$out            = Payloads::project( (int) $project->id );
		$out['created'] = true;
		return $out;
	}

	/**
	 * Move a project to the status that means "done".
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function complete_project( array $input ) {
		$done = ProjectStatusModel::query()->where( 'is_completed', 1 )->orderBy( 'position', 'asc' )->orderBy( 'id', 'asc' )->first();
		if ( ! $done ) {
			return new WP_Error( 'doublescale_ottokit_no_completed_status', __( 'No project status is marked as completed.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$input['status_id'] = (int) $done->id;
		return self::update_project_status( $input );
	}

	/**
	 * Move a project to a status.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_project_status( array $input ) {
		$project = self::find_project( $input, true );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$status_id = Actions::int( $input, 'status_id' );
		if ( $status_id <= 0 || ! ProjectStatusModel::query()->find( $status_id ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_project_status', __( 'Choose one of the project statuses.', 'doublescale' ), array( 'status' => 400 ) );
		}

		// The model's own move: it logs the change and fires the status event.
		if ( ! $project->moveToStatus( $status_id, get_current_user_id() ) ) {
			return self::project_not_saved();
		}

		return Payloads::project( (int) $project->id );
	}

	/**
	 * Hand a project to a team member.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_project_owner( array $input ) {
		$project = self::find_project( $input, true );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$owner = Actions::int( $input, 'owner_id' );
		if ( $owner <= 0 || ! ProjectTeam::is_eligible( $owner ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_owner', __( 'Choose a team member who can own projects.', 'doublescale' ), array( 'status' => 400 ) );
		}

		// The manager drops an owner change the key's owner may not make, so
		// look at the project afterwards instead of trusting the answer.
		ProjectManager::instance()->update_project( (int) $project->id, array( 'owner_id' => $owner ) );
		$fresh = ProjectModel::query()->find( (int) $project->id );
		if ( ! $fresh || (int) $fresh->owner_id !== $owner ) {
			return new WP_Error( 'doublescale_ottokit_forbidden', __( 'The key owner may not hand this project to someone else.', 'doublescale' ), array( 'status' => 403 ) );
		}

		return Payloads::project( (int) $project->id );
	}

	/**
	 * Add a member to a project team, or remove one.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_project_team( array $input ) {
		$project = self::find_project( $input, true );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$member = Actions::int( $input, 'member_id' );
		if ( $member <= 0 ) {
			return new WP_Error( 'doublescale_ottokit_invalid_member', __( 'Choose a team member.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$operation = isset( $input['operation'] ) && is_scalar( $input['operation'] ) ? sanitize_key( (string) $input['operation'] ) : 'add';
		if ( 'remove' === $operation ) {
			if ( (int) $project->owner_id === $member ) {
				return new WP_Error( 'doublescale_ottokit_owner_stays', __( 'The project owner cannot be removed from the team.', 'doublescale' ), array( 'status' => 400 ) );
			}
			ProjectTeam::remove( (int) $project->id, $member );
		} else {
			$error = ProjectTeam::candidate_error( $project, $member );
			if ( $error instanceof WP_Error ) {
				return $error;
			}
			ProjectTeam::add( (int) $project->id, $member, ProjectTeam::REASON_MANUAL, get_current_user_id() );
		}

		$data                    = Payloads::project( (int) $project->id );
		$data['member_id']       = $member;
		$data['operation']       = 'remove' === $operation ? 'remove' : 'add';
		$data['team_member_ids'] = implode( ', ', ProjectTeam::member_ids( (int) $project->id ) );
		return $data;
	}

	/**
	 * Post a comment on a project.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_project_comment( array $input ) {
		$project = self::find_project( $input );
		if ( is_wp_error( $project ) ) {
			return $project;
		}

		$body = isset( $input['comment'] ) && is_scalar( $input['comment'] ) ? trim( wp_kses_post( (string) $input['comment'] ) ) : '';
		if ( '' === $body ) {
			return new WP_Error( 'doublescale_ottokit_missing_comment', __( 'Write the comment.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$discussion = ProjectDiscussionModel::create(
			array(
				'project_id' => (int) $project->id,
				'parent_id'  => null,
				'user_id'    => get_current_user_id(),
				'body'       => $body,
			)
		);
		if ( ! $discussion ) {
			return new WP_Error( 'doublescale_ottokit_comment_not_saved', __( 'The comment could not be saved.', 'doublescale' ), array( 'status' => 400 ) );
		}

		// The same event the project screen fires after a comment.
		do_action( 'doublescale_project_comment_posted', $project, $discussion, null );

		$data               = Payloads::project( (int) $project->id );
		$data['comment_id'] = (int) $discussion->id;
		return $data;
	}

	// ---------------------------------------------------------------------
	// Support tickets.
	// ---------------------------------------------------------------------

	/**
	 * Open a ticket for a contact.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create_ticket( array $input ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$fields = array(
			'contact_id' => (int) $contact->id,
			'title'      => isset( $input['title'] ) && is_scalar( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '',
			'content'    => isset( $input['message'] ) && is_scalar( $input['message'] ) ? (string) $input['message'] : '',
		);
		if ( isset( $input['priority'] ) && is_scalar( $input['priority'] ) && '' !== $input['priority'] ) {
			$fields['priority'] = sanitize_key( (string) $input['priority'] );
		}

		$result = SupportAbilities::create_ticket( $fields );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data            = Payloads::ticket( (int) ( $result['id'] ?? 0 ) );
		$data['created'] = true;
		return $data;
	}

	/**
	 * Add a private note to a ticket.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function add_ticket_note( array $input ) {
		$ticket_id = Actions::int( $input, 'ticket_id' );

		$result = SupportAbilities::add_ticket_note(
			array(
				'ticket_id' => $ticket_id,
				'content'   => isset( $input['note'] ) && is_scalar( $input['note'] ) ? (string) $input['note'] : '',
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data               = Payloads::ticket( $ticket_id );
		$data['note_id']    = (int) ( $result['activity_id'] ?? 0 );
		$data['note_added'] = true;
		return $data;
	}

	/**
	 * Give a ticket to an agent.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function assign_ticket( array $input ) {
		$ticket_id = Actions::int( $input, 'ticket_id' );
		$agent     = Actions::int( $input, 'agent_id' );
		if ( $agent <= 0 ) {
			return new WP_Error( 'doublescale_ottokit_invalid_agent', __( 'Choose the agent.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return self::ticket_result(
			SupportAbilities::update_ticket(
				array(
					'ticket_id'     => $ticket_id,
					'agent_user_id' => $agent,
				)
			),
			$ticket_id
		);
	}

	/**
	 * Close a ticket.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function close_ticket( array $input ) {
		$ticket_id = Actions::int( $input, 'ticket_id' );

		return self::ticket_result(
			SupportAbilities::update_ticket(
				array(
					'ticket_id' => $ticket_id,
					'status'    => 'closed',
				)
			),
			$ticket_id
		);
	}

	/**
	 * Delete a ticket, if the key's owner manages all tickets.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function delete_ticket( array $input ) {
		$ticket = TicketModel::query()->find( Actions::int( $input, 'ticket_id' ) );
		if ( ! $ticket ) {
			return new WP_Error( 'doublescale_ottokit_ticket_not_found', __( 'That ticket does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}

		if ( ! Permissions::can_manage_all_tickets() ) {
			return new WP_Error( 'doublescale_ottokit_forbidden', __( 'The key owner may not delete tickets.', 'doublescale' ), array( 'status' => 403 ) );
		}

		$data   = Payloads::ticket( $ticket );
		$result = ( new TicketService( new ContactResolver() ) )->delete_ticket( $ticket );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( false === $result ) {
			return new WP_Error( 'doublescale_ottokit_ticket_not_deleted', __( 'The ticket could not be deleted.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data['deleted'] = true;
		return $data;
	}

	// ---------------------------------------------------------------------
	// Messages.
	// ---------------------------------------------------------------------

	/**
	 * Send one email to a subscribed contact, as the key's owner would from the inbox.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function send_email( array $input ) {
		$subject = isset( $input['subject'] ) && is_scalar( $input['subject'] ) ? trim( (string) $input['subject'] ) : '';
		$body    = isset( $input['body'] ) && is_scalar( $input['body'] ) ? trim( (string) $input['body'] ) : '';
		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'doublescale_ottokit_missing_message', __( 'An email needs a subject and a body.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return self::send_message( $input, 'email', array( 'subject' => $subject, 'body' => wp_kses_post( $body ) ) );
	}

	/**
	 * Send one SMS to a subscribed contact.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function send_sms( array $input ) {
		$message = isset( $input['message'] ) && is_scalar( $input['message'] ) ? trim( (string) $input['message'] ) : '';
		if ( '' === $message ) {
			return new WP_Error( 'doublescale_ottokit_missing_message', __( 'Write the message.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return self::send_message( $input, 'sms', array( 'body' => $message ) );
	}

	/**
	 * Send one WhatsApp message: free text inside the 24 hour window, or a template.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function send_whatsapp( array $input ) {
		$template_id = Actions::int( $input, 'template_id' );
		$message     = isset( $input['message'] ) && is_scalar( $input['message'] ) ? trim( (string) $input['message'] ) : '';
		if ( $template_id <= 0 && '' === $message ) {
			return new WP_Error( 'doublescale_ottokit_missing_message', __( 'Write the message, or choose a template.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$extra = array();
		if ( $template_id > 0 ) {
			$extra['template_id'] = $template_id;
			$variables            = $input['template_variables'] ?? array();
			if ( is_string( $variables ) && '' !== trim( $variables ) ) {
				$decoded   = json_decode( $variables, true );
				$variables = is_array( $decoded ) ? $decoded : array();
			}
			if ( is_array( $variables ) && array() !== $variables ) {
				$extra['template_variables'] = $variables;
			}
		} else {
			$extra['message'] = $message;
		}

		return self::send_message( $input, 'whatsapp', $extra );
	}

	/**
	 * Stop WhatsApp messages to a contact.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function unsubscribe_whatsapp( array $input ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		if ( $contact->is_subscribed_to_channel( 'whatsapp' ) ) {
			$contact->unsubscribe_from_mode( CommunicationTrackingModel::MODE_WHATSAPP, 'ottokit', MessageSourceTypes::INDIVIDUAL, get_current_user_id() );
		}

		return Payloads::contact( (int) $contact->id );
	}

	/**
	 * Start an email sequence for a subscribed contact.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function send_email_sequence( array $input ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		$sequence_id = Actions::int( $input, 'sequence_id' );
		$sequence    = $sequence_id > 0 ? CampaignModel::query()->find( $sequence_id ) : null;
		if ( ! $sequence || CampaignChannel::CHANNEL_EMAIL_SEQUENCE !== (int) $sequence->get_type() ) {
			return new WP_Error( 'doublescale_ottokit_sequence_not_found', __( 'Choose one of the email sequences.', 'doublescale' ), array( 'status' => 404 ) );
		}

		$unsendable = self::cannot_email( $contact );
		if ( null !== $unsendable ) {
			return $unsendable;
		}

		$result = EmailSequencesManager::instance()->start_sequence_for_contact( $sequence_id, (int) $contact->id );
		if ( true !== $result ) {
			$message = is_array( $result ) && ! empty( $result['message'] ) ? (string) $result['message'] : __( 'The contact could not be added to the email sequence.', 'doublescale' );
			return new WP_Error( 'doublescale_ottokit_sequence_not_started', $message, array( 'status' => 400 ) );
		}

		$data                = Payloads::contact( (int) $contact->id );
		$data['sequence_id'] = $sequence_id;
		$data['started']     = true;
		return $data;
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	/**
	 * Send through the inbox's own route, so the key owner's messaging
	 * permission and every provider check apply, and only to a contact who
	 * still wants this channel.
	 *
	 * @param array<string, mixed> $input   Fields.
	 * @param string               $channel email, sms or whatsapp.
	 * @param array<string, mixed> $params  Fields of the message.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function send_message( array $input, string $channel, array $params ) {
		$contact = Actions::find_contact( $input );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}

		if ( 'email' === $channel ) {
			$unsendable = self::cannot_email( $contact );
			$to         = (string) $contact->email;
		} else {
			$field      = 'sms' === $channel ? 'phone' : 'whatsapp_phone';
			$to         = trim( (string) ( $contact->{$field} ?? '' ) );
			$to         = '' === $to && 'whatsapp' === $channel ? trim( (string) ( $contact->phone ?? '' ) ) : $to;
			$unsendable = '' === $to
				? new WP_Error( 'doublescale_ottokit_no_phone', __( 'This contact has no phone number for this channel.', 'doublescale' ), array( 'status' => 400 ) )
				: ( $contact->is_subscribed_to_channel( $channel ) ? null : new WP_Error( 'doublescale_ottokit_not_subscribed', __( 'This contact is not subscribed to this channel.', 'doublescale' ), array( 'status' => 400 ) ) );
		}
		if ( null !== $unsendable ) {
			return $unsendable;
		}

		// The same checks and sender the inbox route uses. The route is not
		// called through REST: a REST call from inside a REST call (this
		// action runs from the Zapier entry point) breaks the mail code.
		$access = Permissions::validate_send_contact_message_access( (int) $contact->id, null, null );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$request = new WP_REST_Request( 'POST', '/doublescale/v1/contacts/' . (int) $contact->id . '/send-message' );
		$request->set_body_params(
			array_merge(
				array(
					'id'      => (int) $contact->id,
					'channel' => $channel,
					'to'      => $to,
				),
				$params
			)
		);

		$sender_class = 'email' === $channel
			? '\\DoubleScale\\Pro\\Modules\\Inbox\\IndividualMessaging\\EmailIndividualSender'
			: ( 'sms' === $channel
				? '\\DoubleScale\\Pro\\Modules\\Inbox\\IndividualMessaging\\SmsIndividualSender'
				: '\\DoubleScale\\Pro\\Modules\\Inbox\\IndividualMessaging\\WhatsappIndividualSender' );
		if ( ! class_exists( $sender_class ) ) {
			return new WP_Error( 'doublescale_ottokit_sender_missing', __( 'Sending on this channel needs DoubleScale Pro.', 'doublescale' ), array( 'status' => 501 ) );
		}

		$response = ( new $sender_class() )->send( $request );
		if ( $response instanceof WP_Error ) {
			return $response;
		}
		if ( is_object( $response ) && method_exists( $response, 'is_error' ) && $response->is_error() ) {
			$error = $response->as_error();
			return $error instanceof WP_Error ? $error : new WP_Error( 'doublescale_ottokit_not_sent', __( 'The message could not be sent.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$data            = Payloads::contact( (int) $contact->id );
		$data['sent']    = true;
		$data['channel'] = $channel;
		$data['to']      = $to;
		return $data;
	}

	/**
	 * Why a contact cannot be emailed, or null when they can.
	 *
	 * @param ContactModel $contact Contact.
	 */
	private static function cannot_email( ContactModel $contact ): ?WP_Error {
		if ( empty( $contact->email ) || ! is_email( (string) $contact->email ) ) {
			return new WP_Error( 'doublescale_ottokit_no_email', __( 'This contact has no valid email address.', 'doublescale' ), array( 'status' => 400 ) );
		}
		if ( ! $contact->is_subscribed_to_channel( 'email' ) ) {
			return new WP_Error( 'doublescale_ottokit_not_subscribed', __( 'This contact is not subscribed to email.', 'doublescale' ), array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Title and body of a note, cleaned.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array{title: string, content: string}|WP_Error
	 */
	private static function note_text( array $input ) {
		$title = isset( $input['title'] ) && is_scalar( $input['title'] ) ? trim( wp_strip_all_tags( (string) $input['title'] ) ) : '';
		$note  = isset( $input['note'] ) && is_scalar( $input['note'] ) ? trim( wp_strip_all_tags( (string) $input['note'] ) ) : '';
		if ( '' === $title && '' === $note ) {
			return new WP_Error( 'doublescale_ottokit_missing_note', __( 'Write the note.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return array(
			'title'   => $title,
			'content' => nl2br( esc_html( $note ) ),
		);
	}

	/**
	 * The task named by task_id.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return TaskModel|WP_Error
	 */
	private static function find_task( array $input ) {
		$id   = Actions::int( $input, 'task_id' );
		$task = $id > 0 ? TaskModel::query()->find( $id ) : null;
		return $task ? $task : new WP_Error( 'doublescale_ottokit_task_not_found', __( 'That task does not exist.', 'doublescale' ), array( 'status' => 404 ) );
	}

	/**
	 * The project named by project_id, if the key's owner may work on it.
	 *
	 * @param array<string, mixed> $input  Fields.
	 * @param bool                 $manage Whether managing (not just contributing) is needed.
	 * @return ProjectModel|WP_Error
	 */
	private static function find_project( array $input, bool $manage = false ) {
		$id      = Actions::int( $input, 'project_id' );
		$project = $id > 0 ? ProjectModel::query()->find( $id ) : null;
		if ( ! $project ) {
			return new WP_Error( 'doublescale_ottokit_project_not_found', __( 'That project does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}
		$allowed = $manage ? ProjectCapabilities::can_manage_project( (int) $project->id ) : ProjectCapabilities::can_contribute_project( (int) $project->id );
		if ( ! $allowed ) {
			return new WP_Error( 'doublescale_ottokit_forbidden', __( 'The key owner may not change this project.', 'doublescale' ), array( 'status' => 403 ) );
		}
		return $project;
	}

	/**
	 * The task after a task ability ran, or its error.
	 *
	 * @param mixed $result  Ability result.
	 * @param int   $task_id Task.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function task_result( $result, int $task_id ) {
		return is_wp_error( $result ) ? $result : Payloads::task( $task_id );
	}

	/**
	 * The ticket after a support ability ran, or its error.
	 *
	 * @param mixed $result    Ability result.
	 * @param int   $ticket_id Ticket.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function ticket_result( $result, int $ticket_id ) {
		return is_wp_error( $result ) ? $result : Payloads::ticket( $ticket_id );
	}

	/**
	 * A project change that was refused.
	 */
	private static function project_not_saved(): WP_Error {
		return new WP_Error( 'doublescale_ottokit_project_not_saved', __( 'The project could not be changed.', 'doublescale' ), array( 'status' => 400 ) );
	}
}
