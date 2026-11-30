<?php
/**
 * Project tags REST controller: /doublescale/v1/project-tags.
 *
 * The same list/create/update/delete routes as contact tags, on the project
 * tag list. Counts are projects, not contacts, and access follows the
 * Projects capabilities.
 *
 * @package DoubleScale\Pro\Modules\Projects\Rest\Controllers
 */

namespace DoubleScale\Pro\Modules\Projects\Rest\Controllers;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abstracts\RestTaxonomyController;
use DoubleScale\Pro\Core\UserRoles\PermissionsCompat;
use DoubleScale\Pro\Modules\Projects\Models\ProjectTagModel;

/**
 * RestProjectTagController class.
 */
class RestProjectTagController extends RestTaxonomyController {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->rest_base     = 'project-tags';
		$this->model_class   = ProjectTagModel::class;
		$this->singular_name = 'Project tag';
		$this->plural_name   = 'Project tags';
	}

	/**
	 * Project tags have no contacts; report how many projects use each.
	 *
	 * @param object      $item          Tag.
	 * @param string|null $campaign_type Unused.
	 * @return void
	 */
	protected function attach_contacts_counts( $item, $campaign_type = null ) {
		unset( $campaign_type );
		$counts               = ProjectTagModel::project_counts( array( (int) $item->id ) );
		$item->projects_count = $counts[ (int) $item->id ] ?? 0;
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function get_items_permissions_check( $request ) {
		return PermissionsCompat::has_project_access();
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function get_item_permissions_check( $request ) {
		return PermissionsCompat::has_project_access();
	}

	/**
	 * Anyone who manages projects may add a tag while tagging a project.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function create_item_permissions_check( $request ) {
		return self::can_manage_projects();
	}

	/**
	 * Renaming or deleting a tag changes every project: managers of all projects.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function update_item_permissions_check( $request ) {
		return PermissionsCompat::can_manage_all_projects();
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function delete_item_permissions_check( $request ) {
		return PermissionsCompat::can_manage_all_projects();
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function delete_items_permissions_check( $request ) {
		return PermissionsCompat::can_manage_all_projects();
	}

	/**
	 * Whether the current user manages their own or all projects.
	 *
	 * @return bool
	 */
	public static function can_manage_projects(): bool {
		$user_id = get_current_user_id();
		return user_can( $user_id, 'doublescale_project_manage_own_projects' )
			|| user_can( $user_id, 'doublescale_project_manage_all_projects' );
	}
}
