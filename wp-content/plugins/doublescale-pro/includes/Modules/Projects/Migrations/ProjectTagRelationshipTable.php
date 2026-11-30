<?php
/**
 * Project ↔ project tag links.
 *
 * Tags live in `doublescale_terms` with `type = project_tag`
 * (see ProjectTagModel); this table links them to projects.
 *
 * @package DoubleScale\Pro\Modules\Projects\Migrations
 */

namespace DoubleScale\Pro\Modules\Projects\Migrations;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Database\Migration;

/**
 * ProjectTagRelationshipTable migration.
 */
class ProjectTagRelationshipTable extends Migration {

	/**
	 * @var string
	 */
	public $table_name = 'project_tag_relationship';

	/**
	 * @return string
	 */
	public function get_query() {
		return 'id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id BIGINT(20) UNSIGNED NOT NULL,
			tag_id BIGINT(20) UNSIGNED NOT NULL,
			created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY project_tag (project_id, tag_id),
			KEY tag_id (tag_id)';
	}

	/**
	 * Create the table when it is missing (safe on every boot).
	 *
	 * @return void
	 */
	public static function ensure(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'doublescale_project_tag_relationship';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			( new self() )->run();
		}
	}
}
