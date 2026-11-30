<?php
/**
 * Project custom field merge tags: {{project:field:<slug>}}.
 *
 * One tag per project custom field, in the Project group, so they are only
 * offered for project triggers and read the project the run is about.
 *
 * @package DoubleScale\Pro\Modules\Projects\MergeTags\Project
 */

namespace DoubleScale\Pro\Modules\Projects\MergeTags\Project;

use DoubleScale\Core\MergeTags\MergeTagsManager;
use DoubleScale\Pro\Modules\CustomFields\Models\CustomFieldModel;

defined( 'ABSPATH' ) || exit;

/**
 * ProjectCustomField merge tag.
 */
class ProjectCustomField extends AbstractProjectMergeTag {

	/**
	 * Values are shown as text.
	 *
	 * @var bool
	 */
	public $plain_text = true;

	/**
	 * The field this tag reads (by id: slugs are only unique within a scope).
	 *
	 * @var int
	 */
	private $field_id;

	/**
	 * Field type (select, multiselect, date, boolean…).
	 *
	 * @var string
	 */
	private $field_type;

	/**
	 * @param CustomFieldModel|null $custom_field Project custom field (null: a placeholder that renders '').
	 */
	public function __construct( ?CustomFieldModel $custom_field = null ) {
		if ( null === $custom_field ) {
			$this->field_id    = 0;
			$this->field_type  = '';
			$this->name        = __( 'Project field', 'doublescale' );
			$this->slug        = 'field:';
			$this->description = $this->name;
			return;
		}

		$this->field_id    = (int) $custom_field->id;
		$this->field_type  = (string) $custom_field->type;
		$this->name        = (string) $custom_field->name;
		$this->slug        = 'field:' . $custom_field->slug;
		$this->description = sprintf(
			/* translators: %s: project custom field name. */
			__( 'Project field: %s', 'doublescale' ),
			$custom_field->name
		);
	}

	/**
	 * @param mixed  $contact   Automation contact.
	 * @param string $merge_tag Tag slug.
	 * @return string
	 */
	public function get_value( $contact, $merge_tag = '' ) {
		$project = $this->resolve_project( $contact );
		if ( ! $project || $this->field_id <= 0 ) {
			return '';
		}

		$value = $project->get_custom_field( $this->field_id );

		return self::format( (string) ( $value ?? '' ), $this->field_type );
	}

	/**
	 * A stored value as people read it.
	 *
	 * Several options ("a,b") become "a, b", yes/no fields read Yes/No and
	 * dates follow the site's date format; anything else is shown as stored.
	 *
	 * @param string $value Stored value.
	 * @param string $type  Field type.
	 * @return string
	 */
	public static function format( string $value, string $type ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		switch ( $type ) {
			case 'multiselect':
			case 'checkbox':
				return implode( ', ', array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
			case 'boolean':
				return in_array( strtolower( $value ), array( 'true', '1', 'yes' ), true ) ? __( 'Yes', 'doublescale' ) : __( 'No', 'doublescale' );
			case 'date':
				$time = strtotime( $value );
				if ( false === $time ) {
					return $value;
				}
				$format = (string) get_option( 'date_format', 'Y-m-d' );
				return function_exists( 'wp_date' ) ? (string) wp_date( $format, $time ) : gmdate( $format, $time );
			default:
				return $value;
		}
	}
}

if ( class_exists( CustomFieldModel::class ) ) {
	( static function () {
		try {
			$fields = method_exists( CustomFieldModel::class, 'cached_for_scope' )
				? CustomFieldModel::cached_for_scope( 'project' )
				: CustomFieldModel::where( 'scope', 'project' )->get();
			foreach ( $fields as $custom_field ) {
				MergeTagsManager::instance()->register( new ProjectCustomField( $custom_field ) );
			}
		} catch ( \Throwable $e ) {
			// Custom field tables may not exist yet before migrations run.
			unset( $e );
		}
	} )();
}
