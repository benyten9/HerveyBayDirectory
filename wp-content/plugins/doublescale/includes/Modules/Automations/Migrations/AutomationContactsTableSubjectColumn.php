<?php
/**
 * Add `subject` to automation contacts: what a run is about, such as
 * `project:12`.
 *
 * A contact enters an automation once unless "multiple runs" is on. Runs
 * started for a project (or another record) carry a subject, and the
 * "already enrolled" check then matches the contact and the subject, so a
 * client with two websites gets one run per website while the same website
 * still runs only once.
 *
 * Existing project runs are backfilled from `data.project_id`, so a project
 * that already ran does not run again after the update.
 *
 * @package DoubleScale\Modules\Automations\Migrations
 */

namespace DoubleScale\Modules\Automations\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * AutomationContactsTableSubjectColumn migration.
 */
class AutomationContactsTableSubjectColumn {

	/**
	 * Set once the column is on disk, so enrollment can rely on it without
	 * probing the schema on every run.
	 */
	const READY_OPTION = 'doublescale_automation_subject_ready';

	/** Rows read per backfill query. */
	const BATCH = 500;

	/**
	 * Whether the `subject` column exists (cached in an option).
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return 'yes' === get_option( self::READY_OPTION );
	}

	/**
	 * @return void
	 */
	public function run() {
		global $wpdb;

		$table = $wpdb->prefix . 'doublescale_automation_contacts';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name (prefix + fixed name); WordPress 5.8 has no identifier placeholder.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$t = '`' . $table . '`';

		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $t . ' LIKE %s', 'subject' ) ) ) {
			$wpdb->query( 'ALTER TABLE ' . $t . ' ADD `subject` VARCHAR(64) NULL DEFAULT NULL' );
		}
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $t . ' LIKE %s', 'subject' ) ) ) {
			return;
		}

		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM ' . $t . ' WHERE Key_name = %s', 'automation_contact_subject' ) ) ) {
			$wpdb->query( 'ALTER TABLE ' . $t . ' ADD KEY `automation_contact_subject` (`automation_id`, `contact_id`, `subject`)' );
		}

		update_option( self::READY_OPTION, 'yes', true );

		self::backfill( $t );
		// phpcs:enable
	}

	/**
	 * Give runs started for a project their subject.
	 *
	 * @param string $t Quoted table name.
	 * @return void
	 */
	private static function backfill( string $t ): void {
		global $wpdb;

		$after = 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Our own table name.
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, data FROM ' . $t . ' WHERE id > %d AND subject IS NULL AND data LIKE %s ORDER BY id ASC LIMIT %d',
					$after,
					'%' . $wpdb->esc_like( '"project_id"' ) . '%',
					self::BATCH
				)
			);

			foreach ( (array) $rows as $row ) {
				$after = (int) $row->id;
				$data  = json_decode( (string) $row->data, true );
				$id    = is_array( $data ) && isset( $data['project_id'] ) ? (int) $data['project_id'] : 0;
				if ( $id > 0 ) {
					$wpdb->update( substr( $t, 1, -1 ), array( 'subject' => 'project:' . $id ), array( 'id' => $after ), array( '%s' ), array( '%d' ) );
				}
			}
		} while ( is_array( $rows ) && count( $rows ) === self::BATCH );
		// phpcs:enable
	}
}
