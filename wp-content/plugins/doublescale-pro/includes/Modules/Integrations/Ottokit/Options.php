<?php
/**
 * Choices for OttoKit's drop-down fields.
 *
 * Every list is {value, label} rows, the shape a dynamic drop-down reads.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Core\Constants\CampaignChannel;
use DoubleScale\Modules\Campaigns\Models\CampaignModel;
use DoubleScale\Modules\Campaigns\Models\TemplateModel;
use DoubleScale\Modules\Contacts\Models\ListModel;
use DoubleScale\Modules\Forms\Models\FormModel;
use DoubleScale\Modules\Contacts\Models\TagModel;
use DoubleScale\Modules\Support\Models\TicketModel;
use DoubleScale\Pro\Modules\Deals\Models\DealModel;
use DoubleScale\Pro\Modules\Deals\Models\PipelineModel;
use DoubleScale\Pro\Modules\Deals\Models\PipelineStageModel;
use DoubleScale\Pro\Modules\Deals\Services\DealOwnerRule;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectStatusModel;
use DoubleScale\Pro\Modules\Projects\Services\ProjectTeam;
use DoubleScale\Pro\Modules\Tasks\Models\TaskModel;
use DoubleScale\Pro\Modules\Tasks\Models\TaskStatusModel;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Drop-down choices.
 */
final class Options {

	private const LIMIT = 500;

	private const DEAL_LIMIT = 100;

	/**
	 * Type => module the list belongs to ('' = always available).
	 */
	private const TYPES = array(
		'triggers'         => '',
		'actions'          => '',
		'tags'             => 'contacts',
		'lists'            => 'contacts',
		'pipelines'        => 'deals',
		'stages'           => 'deals',
		'owners'           => 'deals',
		'deals'            => 'deals',
		'team'             => '',
		'task_statuses'    => 'tasks',
		'tasks'            => 'tasks',
		'project_statuses' => 'projects',
		'projects'         => 'projects',
		'tickets'          => 'support',
		'email_sequences'  => 'campaigns',
		'forms'            => 'forms',
		'whatsapp_templates' => 'contacts',
	);

	/**
	 * Known list types.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_keys( self::TYPES );
	}

	/**
	 * One list of choices.
	 *
	 * @param string               $type   List type.
	 * @param array<string, mixed> $params Request parameters (search, pipeline_id).
	 * @return array<int, array{value: int|string, label: string}>|WP_Error
	 */
	public static function get( string $type, array $params ) {
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new WP_Error( 'doublescale_ottokit_unknown_list', __( 'That list does not exist.', 'doublescale' ), array( 'status' => 404 ) );
		}

		$module = self::TYPES[ $type ];
		if ( '' !== $module && function_exists( 'doublescale_is_module_active' ) && ! doublescale_is_module_active( $module ) ) {
			return array();
		}

		$search = isset( $params['search'] ) && is_scalar( $params['search'] ) ? sanitize_text_field( (string) $params['search'] ) : '';

		switch ( $type ) {
			case 'triggers':
				$rows = array();
				foreach ( Triggers::listing() as $row ) {
					if ( $row['available'] ) {
						$rows[] = self::row( $row['key'], $row['label'] );
					}
				}
				return $rows;

			case 'actions':
				$rows = array();
				foreach ( Actions::all() as $key => $row ) {
					if ( ! function_exists( 'doublescale_is_module_active' ) || doublescale_is_module_active( $row['module'] ) ) {
						$rows[] = self::row( $key, $row['label'] );
					}
				}
				return $rows;

			case 'tags':
				return self::terms( TagModel::class, $search );

			case 'lists':
				return self::terms( ListModel::class, $search );

			case 'pipelines':
				$rows = array();
				foreach ( PipelineModel::query()->orderBy( 'sort_order', 'asc' )->orderBy( 'id', 'asc' )->limit( self::LIMIT )->get() as $pipeline ) {
					$rows[] = self::row( (int) $pipeline->id, (string) $pipeline->name );
				}
				return $rows;

			case 'stages':
				$pipeline_id = isset( $params['pipeline_id'] ) && is_scalar( $params['pipeline_id'] ) ? absint( $params['pipeline_id'] ) : 0;
				$query       = PipelineStageModel::query()->with( array( 'pipeline' ) )->orderBy( 'pipeline_id', 'asc' )->orderBy( 'sort_order', 'asc' );
				if ( $pipeline_id > 0 ) {
					$query->where( 'pipeline_id', $pipeline_id );
				}
				$rows = array();
				foreach ( $query->limit( self::LIMIT )->get() as $stage ) {
					$label = (string) $stage->name;
					if ( 0 === $pipeline_id && $stage->pipeline ) {
						$label = $stage->pipeline->name . ' → ' . $label;
					}
					$rows[] = self::row( (int) $stage->id, $label );
				}
				return $rows;

			case 'owners':
				$rows = array();
				foreach ( DealOwnerRule::candidates( $search ) as $user ) {
					$rows[] = self::row( (int) $user->ID, (string) $user->display_name );
				}
				return $rows;

			case 'deals':
				$query = DealModel::query()->with( array( 'contact' ) )->orderBy( 'id', 'desc' );
				if ( '' !== $search ) {
					$query->where( 'title', 'like', '%' . self::escape_like( $search ) . '%' );
				}
				$rows = array();
				foreach ( $query->limit( self::DEAL_LIMIT )->get() as $deal ) {
					$label = (string) $deal->title;
					if ( $deal->contact && ! empty( $deal->contact->email ) ) {
						$label .= ' (' . $deal->contact->email . ')';
					}
					$rows[] = self::row( (int) $deal->id, $label );
				}
				return $rows;

			case 'team':
				$rows = array();
				foreach ( get_users(
					array(
						'number'         => self::LIMIT,
						'orderby'        => 'display_name',
						'search'         => '' !== $search ? '*' . $search . '*' : '',
						'search_columns' => array( 'display_name', 'user_login', 'user_email' ),
					)
				) as $user ) {
					if ( ProjectTeam::is_eligible( (int) $user->ID ) ) {
						$rows[] = self::row( (int) $user->ID, (string) $user->display_name );
					}
				}
				return $rows;

			case 'task_statuses':
				$rows = array();
				foreach ( TaskStatusModel::query()->orderBy( 'sort_order', 'asc' )->orderBy( 'id', 'asc' )->limit( self::LIMIT )->get() as $status ) {
					$rows[] = self::row( (int) $status->id, (string) ( $status->name ?? $status->title ?? '' ) );
				}
				return $rows;

			case 'project_statuses':
				$rows = array();
				foreach ( ProjectStatusModel::query()->orderBy( 'position', 'asc' )->orderBy( 'id', 'asc' )->limit( self::LIMIT )->get() as $status ) {
					$rows[] = self::row( (int) $status->id, (string) $status->name );
				}
				return $rows;

			case 'projects':
				$query = ProjectModel::query()->orderBy( 'id', 'desc' );
				if ( '' !== $search ) {
					$query->where( 'title', 'like', '%' . self::escape_like( $search ) . '%' );
				}
				$rows = array();
				foreach ( $query->limit( self::DEAL_LIMIT )->get() as $project ) {
					$rows[] = self::row( (int) $project->id, (string) $project->title );
				}
				return $rows;

			case 'tasks':
				$query = TaskModel::query()->orderBy( 'id', 'desc' );
				if ( '' !== $search ) {
					$query->where( 'title', 'like', '%' . self::escape_like( $search ) . '%' );
				}
				$rows = array();
				foreach ( $query->limit( self::DEAL_LIMIT )->get() as $task ) {
					$rows[] = self::row( (int) $task->id, (string) $task->title );
				}
				return $rows;

			case 'email_sequences':
				$rows = array();
				foreach ( CampaignModel::query()->where( 'type', CampaignChannel::CHANNEL_EMAIL_SEQUENCE )->orderBy( 'name', 'asc' )->limit( self::LIMIT )->get() as $sequence ) {
					$rows[] = self::row( (int) $sequence->id, (string) $sequence->name );
				}
				return $rows;

			case 'whatsapp_templates':
				$rows = array();
				foreach ( TemplateModel::query()->where( 'category', 'whatsapp_business' )->orderBy( 'name', 'asc' )->limit( self::LIMIT )->get() as $template ) {
					if ( $template->is_whatsapp_business_template() ) {
						$rows[] = self::row( (int) $template->id, (string) $template->name );
					}
				}
				return $rows;

			case 'forms':
				$rows = array();
				foreach ( FormModel::query()->orderBy( 'name', 'asc' )->limit( self::LIMIT )->get() as $form ) {
					$rows[] = self::row( (int) $form->id, (string) $form->name );
				}
				return $rows;

			case 'tickets':
				$query = TicketModel::query()->orderBy( 'id', 'desc' );
				if ( '' !== $search ) {
					$query->where( 'title', 'like', '%' . self::escape_like( $search ) . '%' );
				}
				$rows = array();
				foreach ( $query->limit( self::DEAL_LIMIT )->get() as $ticket ) {
					$rows[] = self::row( (int) $ticket->id, '#' . (int) $ticket->id . ' ' . (string) $ticket->title );
				}
				return $rows;
		}

		return array();
	}

	/**
	 * Tags or lists.
	 *
	 * @param class-string $model  Model.
	 * @param string       $search Search text.
	 * @return array<int, array{value: int, label: string}>
	 */
	private static function terms( string $model, string $search ): array {
		$query = $model::query()->orderBy( 'name', 'asc' );
		if ( '' !== $search ) {
			$query->where( 'name', 'like', '%' . self::escape_like( $search ) . '%' );
		}

		$rows = array();
		foreach ( $query->limit( self::LIMIT )->get() as $term ) {
			$rows[] = self::row( (int) $term->id, (string) $term->name );
		}
		return $rows;
	}

	/**
	 * One choice.
	 *
	 * @param int|string $value Value.
	 * @param string     $label Label.
	 * @return array{value: int|string, label: string}
	 */
	private static function row( $value, string $label ): array {
		return array(
			'value' => $value,
			'label' => $label,
		);
	}

	/**
	 * Escape LIKE wildcards in user text.
	 *
	 * @param string $text Text.
	 */
	private static function escape_like( string $text ): string {
		return addcslashes( $text, '\\%_' );
	}
}
