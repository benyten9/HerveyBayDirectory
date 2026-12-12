<?php
/**
 * What a DoubleScale site is made of, for export and import.
 *
 * - Tables: every `{prefix}doublescale_*` table (found on disk; there is no
 *   registry), except the migrations ledger, which describes the schema of
 *   the site it lives on.
 * - Options: every `doublescale*` / `_doublescale*` option, except the ones
 *   that belong to the site rather than to the data (licence, page ids,
 *   schema and version stamps, caches, locks, cron state, keys).
 * - User meta: `doublescale*` / `_doublescale*` keys of the users exported,
 *   without login tokens, device tokens and cached counters.
 * - Files: every `doublescale*` folder in uploads, except the export folder.
 * - User columns: which columns hold a WordPress user id, so the import can
 *   point them at the matching user on the new site.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Support
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Support;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

final class Inventory {

	/** Tables never exported, imported or emptied (suffix after the WP prefix). */
	private const SKIP_TABLES = array(
		'doublescale_migrations',
	);

	/**
	 * Options that belong to the site, not to its data: never exported, and
	 * kept as they are on the site importing.
	 */
	private const SITE_OPTION_PATTERNS = array(
		'/licen[cs]e/',                         // Licence keys and their state.
		'/_version$/',                          // Plugin, schema and capability stamps.
		'/^_?doublescale_ro_version$/',
		'/schema/',                             // Schema bookkeeping.
		'/_ready(_v\d+)?$/',                    // Tables / columns created on this site.
		'/^doublescale_ready_tables$/',
		'/_sync_rev$/',
		'/^doublescale_schema_/',
		'/_page_id$/',                          // WordPress pages DoubleScale created here.
		'/_page_url$/',
		'/provisioned/',
		'/_caps_/',                             // Roles and capabilities of this site.
		'/caps_migrated$/',
		'/role_migrated$/',
		'/^doublescale_first_version$/',
		'/_lock(_|$)/',                         // Runtime state.
		'/_last_contact_offset_/',
		'/cron/',
		'/^doublescale_next_runs$/',
		'/^doublescale_boot_options$/',         // Caches rebuilt on demand.
		'/^doublescale_rest_route_map$/',
		'/^doublescale_trigger_recipes$/',
		'/update_cache/',
		'/^doublescale_older_pro_tables$/',
		'/^doublescale_installing$/',
		'/security_key/',                       // Secrets that belong to this site.
		'/^doublescale_mcp_api_keys$/',
		'/firebase_config$/',
		'/^doublescale_migrator_/',             // QuillCRM migrator progress.
		'/_count(_\d+)?$/',                     // Daily sending counters.
		'/active_basename$/',                   // Plugin folder on this site.
		'/webhook_status$/',                    // Webhooks registered to this site's address.
		'/_product_id$/',                       // WooCommerce products of this site.
		'/role_combinations|_access_assigned$/', // Roles given to this site's users.
		'/icense/',                             // Old misspelt licence copies.
		'/^doublescale_data_transfer/',         // This tool.
	);

	/** User meta never carried over. */
	private const SKIP_USER_META_PATTERNS = array(
		'/temp_token/',
		'/fcm_tokens/',
		'/unread_notifications/',
		'/^doublescale_portal_welcomed$/',
	);

	/** Upload folders never exported. */
	private const SKIP_UPLOAD_DIRS = array( JobStore::DIR );

	/**
	 * Columns holding a WordPress user id, by table suffix. `admin` points a
	 * user that is not in the export at the admin running the import; `none`
	 * clears it (0 or NULL) — for links where a stand-in user would be wrong,
	 * such as a contact's portal login.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const USER_COLUMNS = array(
		'doublescale_abandoned_carts'                 => array( 'user_id' => 'none' ),
		'doublescale_activities'                      => array( 'user_id' => 'admin' ),
		'doublescale_activity_comments'               => array( 'user_id' => 'admin' ),
		'doublescale_ai_conversations'                => array( 'user_id' => 'none' ),
		'doublescale_attachments'                     => array( 'user_id' => 'admin' ),
		'doublescale_automation_versions'             => array( 'created_by' => 'admin' ),
		'doublescale_automations'                     => array( 'created_by' => 'admin' ),
		'doublescale_booking_availability'            => array( 'user_id' => 'admin' ),
		'doublescale_booking_calendars'               => array( 'user_id' => 'admin' ),
		'doublescale_booking_events'                  => array( 'user_id' => 'admin' ),
		'doublescale_booking_hosts'                   => array( 'user_id' => 'admin' ),
		'doublescale_campaigns'                       => array( 'created_by' => 'admin' ),
		'doublescale_communication_tracking'          => array( 'author_id' => 'admin' ),
		'doublescale_companies'                       => array( 'owner_user_id' => 'admin' ),
		'doublescale_contact_collaborators'           => array(
			'added_by' => 'admin',
			'user_id'  => 'none',
		),
		'doublescale_contacts'                        => array(
			'member_user_id' => 'none',
			'owner_id'       => 'admin',
		),
		'doublescale_deals'                           => array( 'owner_id' => 'admin' ),
		'doublescale_help_conversations'              => array(
			'team_typing_by' => 'none',
			'user_id'        => 'none',
		),
		'doublescale_help_messages'                   => array( 'author_id' => 'none' ),
		'doublescale_kb_articles'                     => array( 'author_id' => 'admin' ),
		'doublescale_kb_feedback'                     => array( 'user_id' => 'none' ),
		'doublescale_membership_payments'             => array(
			'created_by'     => 'admin',
			'member_user_id' => 'none',
		),
		'doublescale_membership_subscriptions'        => array( 'member_user_id' => 'none' ),
		'doublescale_memberships'                     => array( 'member_user_id' => 'none' ),
		'doublescale_notifications'                   => array( 'user_id' => 'none' ),
		'doublescale_object_activity'                 => array( 'user_id' => 'admin' ),
		'doublescale_object_links'                    => array( 'created_by' => 'admin' ),
		'doublescale_object_members'                  => array( 'user_id' => 'none' ),
		'doublescale_object_records'                  => array(
			'created_by' => 'admin',
			'owner_id'   => 'admin',
		),
		'doublescale_object_types'                    => array( 'created_by' => 'admin' ),
		'doublescale_project_discussions'             => array( 'user_id' => 'admin' ),
		'doublescale_project_members'                 => array(
			'added_by' => 'admin',
			'user_id'  => 'none',
		),
		'doublescale_projects'                        => array( 'owner_id' => 'admin' ),
		'doublescale_sales_approvals'                 => array(
			'requested_by_user_id' => 'admin',
			'reviewed_by_user_id'  => 'admin',
		),
		'doublescale_sales_contracts'                 => array( 'assigned_user_id' => 'admin' ),
		'doublescale_sales_credit_note_applications'  => array( 'applied_by_user_id' => 'admin' ),
		'doublescale_sales_credit_notes'              => array( 'sale_agent_user_id' => 'admin' ),
		'doublescale_sales_einvoice_archive'          => array( 'created_by' => 'admin' ),
		'doublescale_sales_invoice_payments'          => array( 'recorded_by_user_id' => 'admin' ),
		'doublescale_sales_invoices'                  => array( 'sale_agent_user_id' => 'admin' ),
		'doublescale_sales_proposals'                 => array( 'assigned_user_id' => 'admin' ),
		'doublescale_sales_subscriptions'             => array( 'sale_agent_user_id' => 'admin' ),
		'doublescale_saved_blocks'                    => array( 'created_by' => 'admin' ),
		'doublescale_support_saved_replies'           => array( 'user_id' => 'admin' ),
		'doublescale_support_tickets'                 => array( 'agent_user_id' => 'admin' ),
		'doublescale_task_subtasks'                   => array( 'assigned_to' => 'admin' ),
		'doublescale_tasks'                           => array( 'assigned_to' => 'admin' ),
		'doublescale_templates'                       => array( 'created_by' => 'admin' ),
		'doublescale_time_entries'                    => array(
			'created_by'      => 'admin',
			'running_user_id' => 'none',
			'user_id'         => 'admin',
		),
	);

	/**
	 * Column names that look like a user id. A column matching this that is
	 * missing from the map above is reported by the tests (see
	 * DataTransferInventoryTest), so a new table cannot slip through.
	 */
	public const USER_COLUMN_PATTERN = '/(^|_)(user_id|owner_id|owner_user_id|created_by|added_by|assigned_to|author_id|agent_user_id|typing_by|by_user_id)$/';

	/**
	 * DoubleScale tables on this site, as suffixes after the WP prefix.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		global $wpdb;
		$like  = $wpdb->esc_like( $wpdb->prefix . 'doublescale_' ) . '%';
		$found = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		$out   = array();
		$plen  = strlen( $wpdb->prefix );
		foreach ( $found as $table ) {
			$suffix = substr( (string) $table, $plen );
			if ( in_array( $suffix, self::SKIP_TABLES, true ) ) {
				continue;
			}
			$out[] = $suffix;
		}
		sort( $out );
		return $out;
	}

	/**
	 * Columns of a table: name => [ nullable, is_text ].
	 *
	 * @param string $suffix Table suffix.
	 * @return array<string, array{nullable: bool, text: bool, type: string}>
	 */
	public static function columns( string $suffix ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SHOW COLUMNS FROM `' . esc_sql( $wpdb->prefix . $suffix ) . '`', ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$type                  = strtolower( (string) $row['Type'] );
			$out[ $row['Field'] ] = array(
				'nullable' => 'YES' === $row['Null'],
				'text'     => (bool) preg_match( '/char|text|json|blob|enum|set/', $type ),
				'type'     => $type,
			);
		}
		return $out;
	}

	/**
	 * Single integer primary key of a table, if it has one.
	 *
	 * @param string $suffix Table suffix.
	 */
	public static function int_primary_key( string $suffix ): ?string {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SHOW KEYS FROM `' . esc_sql( $wpdb->prefix . $suffix ) . "` WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( 1 !== count( $rows ) ) {
			return null;
		}
		$col  = (string) $rows[0]['Column_name'];
		$cols = self::columns( $suffix );
		return isset( $cols[ $col ] ) && preg_match( '/int/', $cols[ $col ]['type'] ) ? $col : null;
	}

	/**
	 * User-id columns of a table.
	 *
	 * @param string $suffix Table suffix.
	 * @return array<string, string> column => 'admin'|'none'
	 */
	public static function user_columns( string $suffix ): array {
		/**
		 * Columns holding WordPress user ids, by table suffix. Add-ons with
		 * their own tables add theirs here.
		 *
		 * @param array<string, array<string, string>> $map Table suffix => column => 'admin'|'none'.
		 */
		$map = (array) apply_filters( 'doublescale_data_transfer_user_columns', self::USER_COLUMNS );
		return isset( $map[ $suffix ] ) && is_array( $map[ $suffix ] ) ? $map[ $suffix ] : array();
	}

	/**
	 * The full map, for the tests.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function user_column_map(): array {
		return (array) apply_filters( 'doublescale_data_transfer_user_columns', self::USER_COLUMNS );
	}

	/**
	 * Whether an option belongs to the data (exported, replaced on import).
	 *
	 * @param string $name Option name.
	 */
	public static function is_data_option( string $name ): bool {
		if ( 0 !== strpos( $name, 'doublescale' ) && 0 !== strpos( $name, '_doublescale' ) ) {
			return false;
		}
		foreach ( self::SITE_OPTION_PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $name ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'doublescale_data_transfer_is_data_option', true, $name );
	}

	/**
	 * Data options of this site.
	 *
	 * @return array<int, array{name: string, value: string, autoload: string}>
	 */
	public static function options(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( 'doublescale' ) . '%',
				$wpdb->esc_like( '_doublescale' ) . '%'
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! self::is_data_option( (string) $row['option_name'] ) ) {
				continue;
			}
			$out[] = array(
				'name'     => (string) $row['option_name'],
				'value'    => (string) $row['option_value'],
				'autoload' => (string) $row['autoload'],
			);
		}
		return $out;
	}

	/**
	 * Whether a user meta key is carried over.
	 *
	 * @param string $key Meta key.
	 */
	public static function is_data_user_meta( string $key ): bool {
		if ( 0 !== strpos( $key, 'doublescale' ) && 0 !== strpos( $key, '_doublescale' ) ) {
			return false;
		}
		foreach ( self::SKIP_USER_META_PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $key ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Upload folders of DoubleScale on this site.
	 *
	 * @return array<string, string> folder name => absolute path
	 */
	public static function upload_dirs(): array {
		$upload = wp_upload_dir( null, false );
		if ( empty( $upload['basedir'] ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) glob( trailingslashit( $upload['basedir'] ) . 'doublescale*', GLOB_ONLYDIR ) as $dir ) {
			$name = basename( (string) $dir );
			if ( in_array( $name, self::SKIP_UPLOAD_DIRS, true ) || is_link( (string) $dir ) ) {
				continue;
			}
			$out[ $name ] = (string) $dir;
		}
		return $out;
	}

	/**
	 * Versions of DoubleScale and its active add-ons on this site.
	 *
	 * @return array{free: string, pro: string, addons: array<string, array{name: string, version: string}>}
	 */
	public static function versions(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$addons = array();
		foreach ( get_plugins() as $file => $data ) {
			$folder = dirname( (string) $file );
			if ( '.' === $folder || ! is_plugin_active( $file ) ) {
				continue;
			}
			$lower = strtolower( $folder );
			if ( in_array( $lower, array( 'doublescale', 'doublescale-pro' ), true ) || 0 !== strpos( $lower, 'doublescale-' ) ) {
				continue;
			}
			if ( in_array( $lower, array( 'doublescale-migrator', 'doublescale-demo-receiver' ), true ) ) {
				continue;
			}
			$addons[ $lower ] = array(
				'name'    => (string) $data['Name'],
				'version' => (string) $data['Version'],
			);
		}
		ksort( $addons );
		return array(
			'free'   => defined( 'DOUBLESCALE_VERSION' ) ? (string) DOUBLESCALE_VERSION : '',
			'pro'    => defined( 'DOUBLESCALE_PRO_VERSION' ) ? (string) DOUBLESCALE_PRO_VERSION : '',
			'addons' => $addons,
		);
	}

	/**
	 * Address pairs of this site, for rewriting links on import.
	 *
	 * @return array{home: string, siteurl: string, upload_url: string, upload_dir: string}
	 */
	public static function addresses(): array {
		$upload = wp_upload_dir( null, false );
		return array(
			'home'       => untrailingslashit( (string) get_option( 'home' ) ),
			'siteurl'    => untrailingslashit( (string) get_option( 'siteurl' ) ),
			'upload_url' => untrailingslashit( (string) ( $upload['baseurl'] ?? '' ) ),
			'upload_dir' => untrailingslashit( wp_normalize_path( (string) ( $upload['basedir'] ?? '' ) ) ),
		);
	}
}
