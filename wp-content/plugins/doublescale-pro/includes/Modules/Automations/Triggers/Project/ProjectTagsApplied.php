<?php
/**
 * Trigger: Tag added to project.
 *
 * @package DoubleScale\Pro\Modules\Automations\Triggers\Project
 */

namespace DoubleScale\Pro\Modules\Automations\Triggers\Project;

use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Pro\Modules\Projects\Models\ProjectModel;

defined( 'ABSPATH' ) || exit;

/**
 * ProjectTagsApplied trigger.
 *
 * Starts one run per project (the run's subject is the project), so a client
 * with two tagged websites gets an email for each, and project merge tags
 * such as {{project:project_title}} read that project.
 */
class ProjectTagsApplied extends BaseProjectTrigger {

	public $name = 'Tag added to project';

	public $slug = 'project_tag_applied';

	public $description = 'Fires when selected tags are added to a project, once for each project. Add a tag to many projects at once from the Projects list to email the client of each project. Projects without a client contact cannot enroll.';

	public $attributes = array();

	/**
	 * {@inheritdoc}
	 */
	public function load_hooks(): void {
		add_action( 'doublescale_project_tag_apply', array( $this, 'handle' ), 10, 2 );
	}

	/**
	 * @param mixed  ProjectModel.
	 * @param mixed  Project tag ids added.
	 * @return void
	 */
	public function handle( $project, $tag_ids = array() ): void {
		if ( ! $project instanceof ProjectModel ) {
			return;
		}

		$tag_ids = array_values( array_filter( array_map( 'intval', (array) $tag_ids ) ) );
		if ( empty( $tag_ids ) ) {
			return;
		}

		$this->enroll( $project, array( 'project_tags' => $tag_ids ) );
	}

	/**
	 * Runs when one of the chosen tags is among those added.
	 *
	 * @param AutomationModel $automation Automation.
	 * @param array           $args       Trigger args.
	 * @return bool
	 */
	public function is_processable( AutomationModel $automation, $args ) {
		$changed = array_map( 'intval', (array) ( $args['data']['project_tags'] ?? array() ) );
		$chosen  = array_map( 'intval', (array) $automation->get_setting( 'tags', array() ) );

		return ! empty( array_intersect( $changed, $chosen ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_fields() {
		return array(
			'tags' => array(
				'label'      => $this->t( 'Project tags' ),
				'type'       => 'project_tags',
				'multiple'   => true,
				'helperText' => $this->t( 'Only tags added after this automation is published start it.' ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_attributes_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'tags' => array(
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
					'required' => true,
				),
			),
		);
	}
}
