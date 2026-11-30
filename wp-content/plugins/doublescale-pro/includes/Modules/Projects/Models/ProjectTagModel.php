<?php
/**
 * Project tag: a label on projects, kept apart from contact tags.
 *
 * Stored in the shared terms table (`doublescale_terms`) with
 * `type = project_tag`; projects link to it through
 * `doublescale_project_tag_relationship`.
 *
 * @package DoubleScale\Pro\Modules\Projects\Models
 */

namespace DoubleScale\Pro\Modules\Projects\Models;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abstracts\TaxonomyModel;

/**
 * ProjectTagModel class.
 */
class ProjectTagModel extends TaxonomyModel {

	/** Pivot table (without the prefix). */
	const PIVOT = 'doublescale_project_tag_relationship';

	/**
	 * Boot: only project tags, and unlink projects when a tag is deleted.
	 */
	public static function boot() {
		static::addGlobalScope(
			'taxonomy_project_tag',
			function ( $builder ) {
				$builder->where( ( new static() )->getTable() . '.type', 'project_tag' );
			}
		);
		parent::boot();

		static::deleting(
			function ( $tag ) {
				global $wpdb;
				$wpdb->delete( $wpdb->prefix . self::PIVOT, array( 'tag_id' => (int) $tag->id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);
	}

	/**
	 * @var string
	 */
	protected $table = 'doublescale_terms';

	/**
	 * @var string
	 */
	protected $model_name = 'Project tag';

	/**
	 * @var string
	 */
	protected $model_slug = 'project_tag';

	/**
	 * @var array<string, string>
	 */
	protected $messages = array(
		'name.required' => 'Tag name is required',
	);

	/**
	 * Projects with this tag.
	 *
	 * @return \DoubleScale\Vendor\Illuminate\Database\Eloquent\Relations\BelongsToMany
	 */
	public function projects() {
		return $this->belongsToMany( ProjectModel::class, self::PIVOT, 'tag_id', 'project_id' );
	}

	/**
	 * Number of projects per tag id, in one query.
	 *
	 * @param int[] $tag_ids Tag ids.
	 * @return array<int, int>
	 */
	public static function project_counts( array $tag_ids ): array {
		global $wpdb;

		$tag_ids = array_values( array_filter( array_map( 'intval', $tag_ids ) ) );
		if ( empty( $tag_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $tag_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Our own table name; ids are bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT tag_id, COUNT(*) AS total FROM `' . $wpdb->prefix . self::PIVOT . '` WHERE tag_id IN (' . $placeholders . ') GROUP BY tag_id',
				$tag_ids
			)
		);
		// phpcs:enable

		$counts = array_fill_keys( $tag_ids, 0 );
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->tag_id ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Tags per project id, filled for a page of projects at once.
	 *
	 * @var array<int, array<int, array{id: int, name: string}>>
	 */
	private static $by_project = array();

	/**
	 * Load the tags of many projects in one query (list pages).
	 *
	 * @param int[] $project_ids Project ids.
	 * @return void
	 */
	public static function prime_for_projects( array $project_ids ): void {
		global $wpdb;

		$project_ids = array_values( array_unique( array_filter( array_map( 'intval', $project_ids ) ) ) );
		if ( empty( $project_ids ) || ! ProjectModel::tags_ready() ) {
			return;
		}

		foreach ( $project_ids as $id ) {
			self::$by_project[ $id ] = array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $project_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Our own table names; ids are bound.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.project_id, t.id, t.name FROM `' . $wpdb->prefix . self::PIVOT . '` r
				INNER JOIN `' . $wpdb->prefix . 'doublescale_terms` t ON t.id = r.tag_id AND t.type = %s
				WHERE r.project_id IN (' . $placeholders . ')
				ORDER BY t.name ASC',
				array_merge( array( 'project_tag' ), $project_ids )
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			self::$by_project[ (int) $row->project_id ][] = array(
				'id'   => (int) $row->id,
				'name' => (string) $row->name,
			);
		}
	}

	/**
	 * A project's tags as `[ { id, name } ]`, from the primed list or one query.
	 *
	 * @param int $project_id Project id.
	 * @return array<int, array{id: int, name: string}>
	 */
	public static function for_project( int $project_id ): array {
		if ( ! array_key_exists( $project_id, self::$by_project ) ) {
			self::prime_for_projects( array( $project_id ) );
		}

		return self::$by_project[ $project_id ] ?? array();
	}

	/**
	 * Forget primed tags (after tags change, and in tests).
	 *
	 * @param int|null $project_id One project, or all when null.
	 * @return void
	 */
	public static function forget( ?int $project_id = null ): void {
		if ( null === $project_id ) {
			self::$by_project = array();
			return;
		}
		unset( self::$by_project[ $project_id ] );
	}
}
