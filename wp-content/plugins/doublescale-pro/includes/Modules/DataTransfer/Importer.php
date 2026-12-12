<?php
/**
 * Restore a DoubleScale export on this site, replacing its DoubleScale data.
 *
 * Flow: receive the zip (upload in pieces, or a path from WP-CLI) →
 * inspect() opens it and reports what will happen and what blocks it →
 * run() starts the import → step() until done.
 *
 * What the import does:
 * - Users: matched by email; missing ones are created (no password, never
 *   as administrator). Every user id in the data is pointed at the matching
 *   user here; ids of users that no longer existed go to the admin running
 *   the import, or are cleared where a stand-in would be wrong.
 * - Settings and tables are replaced; ids are kept. The tables of the
 *   modules switched on in the export are created first.
 * - Links to the old site's address are rewritten to this site's.
 * - Saved passwords are encrypted again with this site's key (with the
 *   passphrase), or left empty.
 * - Nothing is sent by the new site on its own: automations are switched
 *   off, running campaigns go back to draft and queued messages are skipped.
 *   The report lists them so the admin can turn them back on.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer
 */

namespace DoubleScale\Pro\Modules\DataTransfer;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Database\MigrationRunner;
use DoubleScale\Core\ModuleManager;
use DoubleScale\Modules\KnowledgeBase\Models\KbArticleModel;
use DoubleScale\Modules\KnowledgeBase\Services\ArticlePages;
use DoubleScale\Pro\Modules\HelpAssistant\Services\SitePages;
use DoubleScale\Pro\Modules\DataTransfer\Support\Inventory;
use DoubleScale\Pro\Modules\DataTransfer\Support\JobStore;
use DoubleScale\Pro\Modules\DataTransfer\Support\SecretVault;
use DoubleScale\Pro\Modules\DataTransfer\Support\ValueWalker;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.WP.AlternativeFunctions

final class Importer {

	public const LOCK_OPTION = 'doublescale_data_transfer_import_lock';

	/** The word the admin types to confirm. */
	public const CONFIRM_WORD = 'REPLACE';

	private const INSERT_ROWS  = 300;
	private const INSERT_BYTES = 900000;

	/** @var string */
	private $id;

	/** @var string */
	private $dir;

	/** @var array<string, mixed> */
	private $state;

	/** @var array<string, mixed>|null */
	private $manifest;

	/**
	 * New import job, waiting for its file.
	 *
	 * @return string Job id.
	 */
	public static function create(): string {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new \RuntimeException( esc_html__( 'This server cannot open zip files (the PHP zip extension is missing). Ask your host to turn it on.', 'doublescale' ) );
		}
		$id = JobStore::create( 'import' );
		JobStore::save_state(
			$id,
			array(
				'kind'       => 'import',
				'phase'      => 'upload',
				'created_at' => gmdate( 'c' ),
				'received'   => 0,
			)
		);
		return $id;
	}

	/**
	 * @param string $id Job id.
	 */
	public function __construct( string $id ) {
		$this->id    = $id;
		$this->dir   = JobStore::dir( $id );
		$this->state = JobStore::state( $id );
		if ( 'import' !== ( $this->state['kind'] ?? '' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown import job.', 'doublescale' ) );
		}
	}

	public function id(): string {
		return $this->id;
	}

	/**
	 * Append a piece of the uploaded file.
	 *
	 * @param string $bytes  Piece.
	 * @param int    $offset Where it starts (must equal what was received so far).
	 * @return int Bytes received so far.
	 */
	public function receive( string $bytes, int $offset ): int {
		if ( 'upload' !== $this->state['phase'] ) {
			throw new \RuntimeException( esc_html__( 'This import already has its file.', 'doublescale' ) );
		}
		$file = $this->dir . 'package.zip';
		$size = file_exists( $file ) ? (int) filesize( $file ) : 0;
		if ( $offset !== $size ) {
			throw new \RuntimeException( esc_html__( 'Upload out of order. Start the upload again.', 'doublescale' ) );
		}
		if ( false === file_put_contents( $file, $bytes, FILE_APPEND ) ) {
			throw new \RuntimeException( esc_html__( 'Could not save the upload. Is the disk full?', 'doublescale' ) );
		}
		clearstatcache( true, $file );
		$this->state['received'] = (int) filesize( $file );
		$this->save();
		return (int) $this->state['received'];
	}

	/**
	 * Use a file already on the server (WP-CLI).
	 *
	 * @param string $path Zip path.
	 */
	public function use_file( string $path ): void {
		if ( ! is_readable( $path ) ) {
			throw new \RuntimeException( esc_html__( 'The export file cannot be read.', 'doublescale' ) );
		}
		if ( ! copy( $path, $this->dir . 'package.zip' ) ) {
			throw new \RuntimeException( esc_html__( 'Could not copy the export file. Is the disk full?', 'doublescale' ) );
		}
	}

	/**
	 * Open the file and report what the import will do.
	 *
	 * @return array<string, mixed>
	 */
	public function inspect(): array {
		if ( in_array( $this->state['phase'], array( 'upload', 'inspected' ), true ) ) {
			$this->extract();
			$this->state['phase'] = 'inspected';
			$this->save();
		}
		return $this->report_preflight();
	}

	/**
	 * Start the import.
	 *
	 * @param string $confirm    Must be CONFIRM_WORD.
	 * @param string $passphrase Passphrase of the saved passwords ('' to leave them empty).
	 * @param int    $admin_id   Admin running the import.
	 * @return array<string, mixed> Progress.
	 */
	public function run( string $confirm, string $passphrase, int $admin_id ): array {
		if ( 'inspected' !== $this->state['phase'] ) {
			throw new \RuntimeException( esc_html__( 'Open the export file first.', 'doublescale' ) );
		}
		if ( self::CONFIRM_WORD !== trim( $confirm ) ) {
			throw new \RuntimeException( esc_html( sprintf( /* translators: %s: REPLACE */ __( 'Type %s to confirm that the DoubleScale data on this site will be replaced.', 'doublescale' ), self::CONFIRM_WORD ) ) );
		}
		$preflight = $this->report_preflight();
		if ( ! empty( $preflight['blockers'] ) ) {
			throw new \RuntimeException( esc_html( implode( ' ', (array) $preflight['blockers'] ) ) );
		}
		$lock = get_option( self::LOCK_OPTION );
		if ( is_array( $lock ) && ( $lock['id'] ?? '' ) !== $this->id && time() - (int) ( $lock['at'] ?? 0 ) < HOUR_IN_SECONDS ) {
			throw new \RuntimeException( esc_html__( 'Another import is running on this site.', 'doublescale' ) );
		}

		$manifest = $this->manifest();
		$secrets  = array();
		if ( '' !== $passphrase && ! empty( $manifest['secrets_sealed'] ) ) {
			$vault   = $this->read_json( 'secrets.json' );
			$secrets = SecretVault::open_for_this_site( is_array( $vault ) ? $vault : array(), $passphrase );
		}

		update_option( self::LOCK_OPTION, array( 'id' => $this->id, 'at' => time() ), false );

		$this->state = array_merge(
			$this->state,
			array(
				'phase'         => 'users',
				'admin_id'      => $admin_id,
				'secrets'       => $secrets,
				'user_map'      => array(),
				'addresses'     => $this->address_pairs(),
				'table_queue'   => array_keys( (array) $manifest['tables'] ),
				'table_index'   => 0,
				'file_no'       => 0,
				'offset'        => 0,
				'done_rows'     => 0,
				'total_rows'    => array_sum( array_map( static function ( $t ) { return (int) ( $t['rows'] ?? 0 ); }, (array) $manifest['tables'] ) ),
				'report'        => array(
					'users_created'      => array(),
					'users_matched'      => 0,
					'admins_downgraded'  => array(),
					'tables_missing'     => array(),
					'tables_created'     => array(),
					'columns_added'      => array(),
					'columns_dropped'    => array(),
					'automations_paused' => array(),
					'campaigns_paused'   => array(),
					'queue_skipped'      => 0,
					'secrets_dropped'    => 0,
					'files'              => 0,
					'kb_pages'           => 0,
				),
				'started_at'    => gmdate( 'c' ),
			)
		);
		$this->save();
		return $this->progress();
	}

	/**
	 * Run for up to $seconds.
	 *
	 * @param float $seconds Time budget.
	 * @return array<string, mixed> Progress.
	 */
	public function step( float $seconds ): array {
		$until = microtime( true ) + $seconds;
		if ( in_array( $this->state['phase'], array( 'upload', 'inspected' ), true ) ) {
			throw new \RuntimeException( esc_html__( 'The import has not been started.', 'doublescale' ) );
		}
		update_option( self::LOCK_OPTION, array( 'id' => $this->id, 'at' => time() ), false );

		while ( microtime( true ) < $until && 'done' !== $this->state['phase'] ) {
			switch ( $this->state['phase'] ) {
				case 'users':
					$this->import_users();
					$this->state['phase'] = 'options';
					break;
				case 'options':
					$this->import_options();
					$this->ensure_tables();
					$this->match_schema();
					$this->state['phase'] = 'empty';
					break;
				case 'empty':
					$this->remove_kb_pages();
					$this->empty_tables();
					$this->state['phase'] = 'tables';
					break;
				case 'tables':
					$this->import_tables( $until );
					break;
				case 'usermeta':
					$this->import_user_meta();
					$this->state['phase'] = 'kb_pages';
					break;
				case 'kb_pages':
					if ( $this->import_kb_pages( $until ) ) {
						$this->state['phase'] = 'files';
					}
					break;
				case 'files':
					$this->import_files();
					$this->state['phase'] = 'finish';
					break;
				case 'finish':
					$this->finish();
					$this->state['phase'] = 'done';
					break;
				default:
					$this->state['phase'] = 'done';
			}
			$this->save();
		}
		return $this->progress();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function progress(): array {
		$phase = (string) $this->state['phase'];
		$total = max( 1, (int) ( $this->state['total_rows'] ?? 0 ) );
		$order = array(
			'users'    => 2,
			'options'  => 4,
			'empty'    => 6,
			'tables'   => 8,
			'usermeta' => 92,
			'kb_pages' => 93,
			'files'    => 94,
			'finish'   => 98,
			'done'     => 100,
		);
		$pct = $order[ $phase ] ?? 0;
		if ( 'tables' === $phase ) {
			$pct = 8 + (int) floor( 84 * min( 1, (int) $this->state['done_rows'] / $total ) );
		}
		$out = array(
			'id'      => $this->id,
			'phase'   => $phase,
			'percent' => $pct,
			'done'    => 'done' === $phase,
			'rows'    => (int) ( $this->state['done_rows'] ?? 0 ),
		);
		if ( 'done' === $phase ) {
			$out['report'] = $this->state['report'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Preflight                                                          */
	/* ------------------------------------------------------------------ */

	private function extract(): void {
		$file = $this->dir . 'package.zip';
		if ( ! file_exists( $file ) ) {
			throw new \RuntimeException( esc_html__( 'The export file has not been uploaded.', 'doublescale' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			throw new \RuntimeException( esc_html__( 'This is not a DoubleScale export file (it is not a zip file).', 'doublescale' ) );
		}
		$manifest = $zip->getFromName( 'manifest.json' );
		$decoded  = is_string( $manifest ) ? json_decode( $manifest, true ) : null;
		if ( ! is_array( $decoded ) || Exporter::FORMAT !== ( $decoded['format'] ?? '' ) ) {
			$zip->close();
			throw new \RuntimeException( esc_html__( 'This is not a DoubleScale export file.', 'doublescale' ) );
		}
		if ( (int) ( $decoded['format_version'] ?? 0 ) > Exporter::FORMAT_VERSION ) {
			$zip->close();
			throw new \RuntimeException( esc_html__( 'This export was made by a newer DoubleScale Pro. Update DoubleScale Pro on this site first.', 'doublescale' ) );
		}
		// Only known paths, never anything that climbs out of the folder.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( false !== strpos( $name, '..' ) || 0 === strpos( $name, '/' ) || false !== strpos( $name, '\\' ) || ! preg_match( '#^(manifest\.json|options\.json|users\.json|secrets\.json|kb_pages\.json|tables/[a-z0-9_]+/\d+\.ndjson|files/doublescale[a-z0-9_-]*/.+)$#i', $name ) ) {
				$zip->close();
				throw new \RuntimeException( esc_html( sprintf( /* translators: %s: file name */ __( 'The export file contains an unexpected file (%s) and was not opened.', 'doublescale' ), $name ) ) );
			}
		}
		$target = $this->dir . 'pkg/';
		JobStore::rrmdir( $target );
		wp_mkdir_p( $target );
		if ( ! $zip->extractTo( $target ) ) {
			$zip->close();
			throw new \RuntimeException( esc_html__( 'Could not unpack the export file. Is the disk full?', 'doublescale' ) );
		}
		$zip->close();
		JobStore::protect( $target );
		unlink( $file );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function manifest(): array {
		if ( null === $this->manifest ) {
			$manifest       = $this->read_json( 'manifest.json' );
			$this->manifest = is_array( $manifest ) ? $manifest : array();
		}
		return $this->manifest;
	}

	/**
	 * What will happen, and what stops it.
	 *
	 * @return array<string, mixed>
	 */
	private function report_preflight(): array {
		global $wpdb;

		$manifest = $this->manifest();
		$from     = (array) ( $manifest['versions'] ?? array() );
		$here     = Inventory::versions();
		$blockers = array();
		$warnings = array();

		foreach ( array( 'free' => 'DoubleScale', 'pro' => 'DoubleScale Pro' ) as $key => $name ) {
			$a = (string) ( $from[ $key ] ?? '' );
			$b = (string) ( $here[ $key ] ?? '' );
			if ( $a !== $b ) {
				$blockers[] = sprintf(
					/* translators: 1: plugin, 2: version in the file, 3: version here */
					__( '%1$s must be the same version on both sites (export: %2$s, this site: %3$s). Update both sites to the latest version, then export again.', 'doublescale' ),
					$name,
					'' === $a ? '—' : $a,
					'' === $b ? '—' : $b
				);
			}
		}
		foreach ( (array) ( $from['addons'] ?? array() ) as $slug => $addon ) {
			$mine = $here['addons'][ $slug ] ?? null;
			if ( ! $mine ) {
				$blockers[] = sprintf( /* translators: %s: add-on name */ __( '%s was active on the exported site. Install and activate it here first.', 'doublescale' ), (string) $addon['name'] );
			} elseif ( (string) $mine['version'] !== (string) $addon['version'] ) {
				$blockers[] = sprintf(
					/* translators: 1: add-on, 2: version in the file, 3: version here */
					__( '%1$s must be the same version on both sites (export: %2$s, this site: %3$s).', 'doublescale' ),
					(string) $addon['name'],
					(string) $addon['version'],
					(string) $mine['version']
				);
			}
		}
		foreach ( $here['addons'] as $slug => $addon ) {
			if ( ! isset( $from['addons'][ $slug ] ) ) {
				$warnings[] = sprintf( /* translators: %s: add-on name */ __( '%s is not in the export: its data on this site will be emptied.', 'doublescale' ), (string) $addon['name'] );
			}
		}

		$users     = (array) $this->read_json( 'users.json' );
		$matched   = 0;
		$new_users = array();
		foreach ( $users as $user ) {
			if ( get_user_by( 'email', (string) ( $user['email'] ?? '' ) ) ) {
				++$matched;
			} else {
				$new_users[] = (string) ( $user['email'] ?? '' );
			}
		}

		$contacts_here = 0;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'doublescale_contacts' ) ) ) {
			$count_sql     = 'SELECT COUNT(*) FROM `' . esc_sql( $wpdb->prefix . 'doublescale_contacts' ) . '`';
			$contacts_here = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table name.
		}

		$rows = 0;
		foreach ( (array) ( $manifest['tables'] ?? array() ) as $table ) {
			$rows += (int) ( $table['rows'] ?? 0 );
		}

		$addresses = (array) ( $manifest['addresses'] ?? array() );

		return array(
			'id'               => $this->id,
			'site_name'        => (string) ( $manifest['site_name'] ?? '' ),
			'site_url'         => (string) ( $addresses['home'] ?? '' ),
			'created_at'       => (string) ( $manifest['created_at'] ?? '' ),
			'versions'         => $from,
			'tables'           => count( (array) ( $manifest['tables'] ?? array() ) ),
			'rows'             => $rows,
			'contacts'         => (int) ( $manifest['tables']['doublescale_contacts']['rows'] ?? 0 ),
			'contacts_here'    => $contacts_here,
			'users'            => count( $users ),
			'users_matched'    => $matched,
			'users_new'        => $new_users,
			'secrets'          => (int) ( $manifest['secrets'] ?? 0 ),
			'secrets_sealed'   => ! empty( $manifest['secrets_sealed'] ),
			'address_changes'  => ( $addresses['home'] ?? '' ) !== untrailingslashit( (string) get_option( 'home' ) ),
			'blockers'         => $blockers,
			'warnings'         => $warnings,
			'confirm_word'     => self::CONFIRM_WORD,
		);
	}

	/**
	 * Old address => new address, for rewriting links.
	 *
	 * @return array<string, string>
	 */
	private function address_pairs(): array {
		$old   = (array) ( $this->manifest()['addresses'] ?? array() );
		$new   = Inventory::addresses();
		$pairs = array();
		foreach ( array( 'upload_url', 'upload_dir', 'siteurl', 'home' ) as $key ) {
			$from = (string) ( $old[ $key ] ?? '' );
			$to   = (string) ( $new[ $key ] ?? '' );
			if ( '' !== $from && '' !== $to && $from !== $to ) {
				$pairs[ $from ] = $to;
			}
		}
		return $pairs;
	}

	/* ------------------------------------------------------------------ */
	/* Steps                                                              */
	/* ------------------------------------------------------------------ */

	private function import_users(): void {
		$admin_id = (int) $this->state['admin_id'];
		$map      = array();
		foreach ( (array) $this->read_json( 'users.json' ) as $user ) {
			$old_id = (int) ( $user['id'] ?? 0 );
			$email  = sanitize_email( (string) ( $user['email'] ?? '' ) );
			if ( $old_id <= 0 || '' === $email ) {
				continue;
			}
			$existing = get_user_by( 'email', $email );
			if ( $existing ) {
				$map[ $old_id ] = (int) $existing->ID;
				++$this->state['report']['users_matched'];
				// Give back DoubleScale team roles; never take a role away.
				foreach ( $this->roles_here( (array) ( $user['roles'] ?? array() ) ) as $role ) {
					if ( 0 === strpos( $role, 'doublescale' ) && ! in_array( $role, (array) $existing->roles, true ) ) {
						$existing->add_role( $role );
					}
				}
				continue;
			}

			$roles      = (array) ( $user['roles'] ?? array() );
			$was_admin  = in_array( 'administrator', $roles, true );
			$roles_here = array_values( array_diff( $this->roles_here( $roles ), array( 'administrator' ) ) );
			$primary    = $roles_here ? array_shift( $roles_here ) : 'subscriber';

			$new_id = $this->create_user( $user, $email, array_merge( array( $primary ), $roles_here ) );
			if ( $new_id <= 0 ) {
				// Their records go to the admin running the import.
				$map[ $old_id ] = $admin_id;
				continue;
			}
			$map[ $old_id ]                            = (int) $new_id;
			$this->state['report']['users_created'][] = array(
				'email' => $email,
				'role'  => $primary,
			);
			if ( $was_admin ) {
				$this->state['report']['admins_downgraded'][] = $email;
			}
		}
		$this->state['user_map'] = $map;
	}

	/**
	 * Add a user without WordPress's user_register hooks, so no plugin sends a
	 * welcome email or creates records mid-import. The password is empty,
	 * which never matches: they sign in after "Lost your password?" (or a
	 * DoubleScale portal invite).
	 *
	 * @param array<string, mixed> $user  User from the export.
	 * @param string               $email Email.
	 * @param string[]             $roles Roles (exist here).
	 * @return int New user id, 0 on failure.
	 */
	private function create_user( array $user, string $email, array $roles ): int {
		global $wpdb;
		$login   = $this->free_login( (string) ( $user['login'] ?? '' ), $email );
		$display = (string) ( $user['display_name'] ?? '' );
		$ok      = $wpdb->insert(
			$wpdb->users,
			array(
				'user_login'      => $login,
				'user_pass'       => '',
				'user_nicename'   => mb_substr( sanitize_title( $login ), 0, 50 ),
				'user_email'      => $email,
				'user_url'        => esc_url_raw( (string) ( $user['url'] ?? '' ) ),
				'user_registered' => preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ( $user['registered'] ?? '' ) ) ? (string) $user['registered'] : current_time( 'mysql', true ),
				'display_name'    => '' !== $display ? $display : $login,
			)
		);
		if ( ! $ok ) {
			return 0;
		}
		$id   = (int) $wpdb->insert_id;
		$caps = array();
		foreach ( array_unique( $roles ) as $role ) {
			$caps[ $role ] = true;
		}
		update_user_meta( $id, $wpdb->prefix . 'capabilities', $caps );
		update_user_meta( $id, $wpdb->prefix . 'user_level', 0 );
		update_user_meta( $id, 'nickname', $login );
		update_user_meta( $id, 'first_name', (string) ( $user['first_name'] ?? '' ) );
		update_user_meta( $id, 'last_name', (string) ( $user['last_name'] ?? '' ) );
		clean_user_cache( $id );
		return $id;
	}

	/**
	 * @param string[] $roles Roles from the export.
	 * @return string[] Those that exist here.
	 */
	private function roles_here( array $roles ): array {
		$out = array();
		foreach ( $roles as $role ) {
			if ( wp_roles()->is_role( (string) $role ) ) {
				$out[] = (string) $role;
			}
		}
		return $out;
	}

	/**
	 * @param string $login Login from the export.
	 * @param string $email Email.
	 */
	private function free_login( string $login, string $email ): string {
		$login = sanitize_user( $login, true );
		if ( '' === $login ) {
			$login = sanitize_user( (string) strstr( $email, '@', true ), true );
		}
		if ( '' === $login ) {
			$login = 'user';
		}
		$try = $login;
		$n   = 2;
		while ( username_exists( $try ) ) {
			$try = $login . $n;
			++$n;
		}
		return $try;
	}

	private function import_options(): void {
		global $wpdb;

		$before                        = get_option( 'doublescale_enabled_modules', array() );
		$this->state['modules_before'] = is_array( $before ) ? $before : array();

		// Remove this site's data settings; site settings (licence, pages…) stay.
		$names = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'doublescale' ) . '%',
				$wpdb->esc_like( '_doublescale' ) . '%'
			)
		);
		foreach ( $names as $name ) {
			if ( Inventory::is_data_option( (string) $name ) && self::LOCK_OPTION !== $name ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
			}
		}

		foreach ( (array) $this->read_json( 'options.json' ) as $option ) {
			$name = (string) ( $option['name'] ?? '' );
			if ( '' === $name || ! Inventory::is_data_option( $name ) ) {
				continue;
			}
			$value = $this->transform_text( (string) ( $option['value'] ?? '' ) );
			$wpdb->replace(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $value,
					'autoload'     => self::autoload_value( (string) ( $option['autoload'] ?? 'yes' ) ),
				)
			);
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_flush();
	}

	/**
	 * Autoload value in the form this WordPress uses (on/off since 6.6).
	 *
	 * @param string $from Value in the export.
	 */
	private static function autoload_value( string $from ): string {
		$on = ! in_array( $from, array( 'no', 'off', 'auto-off' ), true );
		if ( function_exists( 'wp_autoload_values_to_autoload' ) ) {
			return $on ? 'on' : 'off';
		}
		return $on ? 'yes' : 'no';
	}

	/**
	 * Switch modules on and off as in the export (the same lifecycle the
	 * Modules screen runs), and create the tables of every module that is on.
	 */
	private function ensure_tables(): void {
		if ( ! class_exists( ModuleManager::class ) || ! class_exists( MigrationRunner::class ) ) {
			return;
		}
		ModuleManager::flushCache();
		delete_option( 'doublescale_ready_tables' );
		$before = (array) ( $this->state['modules_before'] ?? array() );
		$after  = get_option( 'doublescale_enabled_modules', array() );
		try {
			ModuleManager::sync_lifecycle_from_option_delta( $before, is_array( $after ) ? $after : array() );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'doublescale_get_logger' ) ) {
				doublescale_get_logger()->error( 'Import: module switch failed', array( 'source' => 'data-transfer', 'error' => $e->getMessage() ) );
			}
		}
		ModuleManager::flushCache();
		foreach ( ModuleManager::all() as $module ) {
			try {
				if ( $module->is_enabled() ) {
					MigrationRunner::run_for_module( $module, true );
				}
			} catch ( \Throwable $e ) {
				if ( function_exists( 'doublescale_get_logger' ) ) {
					doublescale_get_logger()->error(
						'Import: could not create module tables',
						array(
							'source' => 'data-transfer',
							'module' => $module->slug(),
							'error'  => $e->getMessage(),
						)
					);
				}
			}
		}
		ModuleManager::flushCache();
	}

	/**
	 * Create tables and columns that are in the export but not here yet
	 * (tables a module creates on first use, columns added on demand), from
	 * the export's own CREATE TABLE. Only plain CREATE TABLE / ADD COLUMN of
	 * DoubleScale tables is ever run.
	 */
	private function match_schema(): void {
		global $wpdb;
		$here = array_flip( Inventory::tables() );
		foreach ( (array) $this->manifest()['tables'] as $suffix => $meta ) {
			$suffix = (string) $suffix;
			$create = (string) ( $meta['create'] ?? '' );
			if ( ! preg_match( '/^doublescale_[a-z0-9_]+$/', $suffix ) || '' === $create || false !== strpos( $create, ';' ) ) {
				continue;
			}
			if ( 0 !== strpos( $create, 'CREATE TABLE `{prefix}' . $suffix . '` (' ) ) {
				continue;
			}
			if ( ! isset( $here[ $suffix ] ) ) {
				$sql = 'CREATE TABLE IF NOT EXISTS `' . $wpdb->prefix . substr( $create, strlen( 'CREATE TABLE `{prefix}' ) );
				if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$this->state['report']['tables_created'][] = $suffix;
				}
				continue;
			}
			$columns = Inventory::columns( $suffix );
			foreach ( explode( "\n", $create ) as $line ) {
				if ( ! preg_match( '/^\s*`([A-Za-z0-9_]+)` (.+?),?$/', $line, $m ) || isset( $columns[ $m[1] ] ) ) {
					continue;
				}
				$sql = 'ALTER TABLE `' . esc_sql( $wpdb->prefix . $suffix ) . '` ADD COLUMN `' . $m[1] . '` ' . $m[2];
				if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$this->state['report']['columns_added'][] = $suffix . '.' . $m[1];
				}
			}
		}
	}

	private function empty_tables(): void {
		global $wpdb;
		/**
		 * Empty tables with TRUNCATE (fast) or DELETE (inside a transaction,
		 * as in the tests).
		 *
		 * @param bool $truncate Use TRUNCATE.
		 */
		$truncate = (bool) apply_filters( 'doublescale_data_transfer_truncate', true );
		foreach ( Inventory::tables() as $suffix ) {
			// Table names cannot be placeholders before WP 6.2; $suffix comes from SHOW TABLES.
			$table = '`' . esc_sql( $wpdb->prefix . $suffix ) . '`';
			if ( ! $truncate || false === $wpdb->query( 'TRUNCATE TABLE ' . $table ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( 'DELETE FROM ' . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
	}

	/**
	 * This site's help article pages belong to the articles being replaced.
	 * Removed directly (no delete hooks: they would reach for the articles).
	 */
	private function remove_kb_pages(): void {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'ds_kb_article' ) ) );
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$marks     = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql       = 'SELECT ID FROM ' . $wpdb->posts . " WHERE post_type = 'revision' AND post_parent IN (" . $marks . ')';
			$revisions = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core table, placeholders.
			$all       = array_merge( $chunk, $revisions );
			$marks     = implode( ',', array_fill( 0, count( $all ), '%d' ) );
			foreach ( array( $wpdb->postmeta => 'post_id', $wpdb->term_relationships => 'object_id', $wpdb->posts => 'ID' ) as $table => $column ) {
				$sql = 'DELETE FROM ' . $table . ' WHERE ' . $column . ' IN (' . $marks . ')';
				$wpdb->query( $wpdb->prepare( $sql, $all ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- core tables, placeholders.
			}
			foreach ( $chunk as $id ) {
				clean_post_cache( $id );
			}
		}
	}

	/**
	 * Make each imported help article's page again, with its text as written
	 * on the old site. The article rows still carry the old site's page ids
	 * and the assistant's passages of the old site's own pages: both point at
	 * posts that are not theirs here.
	 *
	 * @param float $until Deadline.
	 * @return bool Done.
	 */
	private function import_kb_pages( float $until ): bool {
		global $wpdb;
		$articles = $wpdb->prefix . 'doublescale_kb_articles';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $articles ) ) ) {
			return true;
		}
		if ( empty( $this->state['kb_unlinked'] ) ) {
			$wpdb->query( 'UPDATE `' . esc_sql( $articles ) . '` SET post_id = NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name escaped.
			$chunks = $wpdb->prefix . 'doublescale_kb_chunks';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $chunks ) ) && $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM `' . esc_sql( $chunks ) . '` LIKE %s', 'source' ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name escaped.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . esc_sql( $chunks ) . '` WHERE source = %s', 'page' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name escaped.
			}
			$this->state['kb_unlinked'] = true;
			$this->state['kb_last_id']  = 0;
		}
		// Help center off here: its pages are made when an article is next saved.
		if ( ! class_exists( ArticlePages::class ) || ! class_exists( KbArticleModel::class ) || ! post_type_exists( ArticlePages::POST_TYPE ) ) {
			return true;
		}

		$texts = (array) $this->read_json( 'kb_pages.json' );
		while ( microtime( true ) < $until ) {
			$batch = KbArticleModel::query()->where( 'id', '>', (int) $this->state['kb_last_id'] )->orderBy( 'id', 'asc' )->limit( 25 )->get();
			if ( 0 === count( $batch ) ) {
				return true;
			}
			foreach ( $batch as $article ) {
				$this->state['kb_last_id'] = (int) $article->id;
				$text                      = $texts[ (string) $article->id ] ?? null;
				$body                      = is_string( $text ) ? array( 'content' => $this->transform_text( $text ) ) : array();
				$made                      = ArticlePages::with_text_as_written(
					$body,
					static function () use ( $article ): int {
						return ArticlePages::ensure_page( $article );
					}
				);
				if ( $made > 0 ) {
					++$this->state['report']['kb_pages'];
				}
			}
		}
		return false;
	}

	/**
	 * @param float $until Deadline.
	 */
	private function import_tables( float $until ): void {
		global $wpdb;

		$queue  = (array) $this->state['table_queue'];
		$tables = (array) $this->manifest()['tables'];
		$here   = array_flip( Inventory::tables() );

		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

		while ( microtime( true ) < $until ) {
			$index = (int) $this->state['table_index'];
			if ( $index >= count( $queue ) ) {
				$this->state['phase'] = 'usermeta';
				return;
			}
			$suffix = (string) $queue[ $index ];
			$meta   = (array) ( $tables[ $suffix ] ?? array() );
			if ( ! preg_match( '/^doublescale_[a-z0-9_]+$/', $suffix ) ) {
				$this->next_table();
				continue;
			}
			if ( ! isset( $here[ $suffix ] ) ) {
				if ( (int) ( $meta['rows'] ?? 0 ) > 0 ) {
					$this->state['report']['tables_missing'][ $suffix ] = (int) $meta['rows'];
				}
				$this->state['done_rows'] += (int) ( $meta['rows'] ?? 0 );
				$this->next_table();
				continue;
			}

			$file_no = (int) $this->state['file_no'];
			if ( $file_no >= (int) ( $meta['files'] ?? 0 ) ) {
				$this->next_table();
				continue;
			}
			$path = $this->dir . 'pkg/tables/' . $suffix . '/' . $file_no . '.ndjson';
			if ( ! is_readable( $path ) ) {
				$this->state['file_no'] = $file_no + 1;
				$this->state['offset']  = 0;
				continue;
			}

			$columns   = Inventory::columns( $suffix );
			$user_cols = Inventory::user_columns( $suffix );
			$handle    = fopen( $path, 'rb' );
			fseek( $handle, (int) $this->state['offset'] );

			$batch       = array();
			$batch_bytes = 0;
			$eof         = false;
			while ( true ) {
				$line = fgets( $handle );
				if ( false === $line ) {
					$eof = true;
					break;
				}
				$row = json_decode( $line, true );
				if ( is_array( $row ) ) {
					$row = $this->transform_row( $suffix, $row, $columns, $user_cols );
					if ( array() !== $row ) {
						$batch[]      = $row;
						$batch_bytes += strlen( $line );
					}
				}
				if ( count( $batch ) >= self::INSERT_ROWS || $batch_bytes >= self::INSERT_BYTES ) {
					$this->insert( $suffix, $batch );
					$this->state['done_rows'] += count( $batch );
					$batch       = array();
					$batch_bytes = 0;
					$this->state['offset'] = ftell( $handle );
					if ( microtime( true ) >= $until ) {
						break;
					}
				}
			}
			if ( $batch ) {
				$this->insert( $suffix, $batch );
				$this->state['done_rows'] += count( $batch );
			}
			$this->state['offset'] = ftell( $handle );
			fclose( $handle );

			if ( $eof ) {
				$this->state['file_no'] = $file_no + 1;
				$this->state['offset']  = 0;
			}
			$this->save();
		}
	}

	private function next_table(): void {
		++$this->state['table_index'];
		$this->state['file_no'] = 0;
		$this->state['offset']  = 0;
	}

	/**
	 * Fit a row to this site.
	 *
	 * @param string                                                         $suffix    Table.
	 * @param array<string, mixed>                                           $row       Row from the file.
	 * @param array<string, array{nullable: bool, text: bool, type: string}> $columns   Columns here.
	 * @param array<string, string>                                          $user_cols User-id columns.
	 * @return array<string, string|null>
	 */
	private function transform_row( string $suffix, array $row, array $columns, array $user_cols ): array {
		$out = array();
		foreach ( $row as $col => $value ) {
			if ( ! isset( $columns[ $col ] ) ) {
				$this->state['report']['columns_dropped'][ $suffix . '.' . $col ] = true;
				continue;
			}
			if ( is_array( $value ) && isset( $value['b64'] ) ) {
				$value = base64_decode( (string) $value['b64'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			} elseif ( null !== $value && ! is_scalar( $value ) ) {
				$value = null;
			}

			if ( null !== $value && isset( $user_cols[ $col ] ) ) {
				$value = $this->map_user( (int) $value, $user_cols[ $col ], $columns[ $col ]['nullable'] );
			} elseif ( null !== $value && $columns[ $col ]['text'] ) {
				$value = $this->transform_text( (string) $value );
			}
			$out[ $col ] = null === $value ? null : (string) $value;
		}

		return $this->hold_sending( $suffix, $out );
	}

	/**
	 * Keep the new site from sending anything on its own.
	 *
	 * @param string                     $suffix Table.
	 * @param array<string, string|null> $row    Row.
	 * @return array<string, string|null>
	 */
	private function hold_sending( string $suffix, array $row ): array {
		switch ( $suffix ) {
			case 'doublescale_automations':
				if ( 'active' === ( $row['status'] ?? '' ) ) {
					$row['status']                                   = 'inactive';
					$this->state['report']['automations_paused'][] = array(
						'id'   => (int) ( $row['id'] ?? 0 ),
						'name' => (string) ( $row['name'] ?? '' ),
					);
				}
				break;
			case 'doublescale_campaigns':
				if ( 'active' === ( $row['status'] ?? '' ) ) {
					$row['status']                                 = 'draft';
					$this->state['report']['campaigns_paused'][] = array(
						'id'   => (int) ( $row['id'] ?? 0 ),
						'name' => (string) ( $row['name'] ?? '' ),
					);
				}
				break;
			case 'doublescale_send_queue':
				if ( in_array( (string) ( $row['status'] ?? '' ), array( 'pending', 'leased', 'processing', 'retry' ), true ) ) {
					$row['status'] = 'skipped';
					if ( array_key_exists( 'last_error', $row ) ) {
						$row['last_error'] = 'Not sent: moved to this site by an import.';
					}
					++$this->state['report']['queue_skipped'];
				}
				break;
		}
		return $row;
	}

	/**
	 * @param int    $old_id   User id in the export.
	 * @param string $fallback 'admin' | 'none'.
	 * @param bool   $nullable Column takes NULL.
	 * @return int|null
	 */
	private function map_user( int $old_id, string $fallback, bool $nullable ) {
		if ( $old_id <= 0 ) {
			return $old_id;
		}
		$map = (array) $this->state['user_map'];
		if ( isset( $map[ $old_id ] ) ) {
			return (int) $map[ $old_id ];
		}
		if ( 'admin' === $fallback ) {
			return (int) $this->state['admin_id'];
		}
		return $nullable ? null : 0;
	}

	/**
	 * Rewrite addresses and put saved passwords back in a stored value.
	 *
	 * @param string $value Value.
	 */
	private function transform_text( string $value ): string {
		$pairs   = (array) $this->state['addresses'];
		$secrets = (array) $this->state['secrets'];
		$has_url = false;
		foreach ( $pairs as $old => $new ) {
			if ( false !== strpos( $value, (string) $old ) || false !== strpos( $value, str_replace( '/', '\\/', (string) $old ) ) ) {
				$has_url = true;
				break;
			}
		}
		$has_secret = false !== strpos( $value, SecretVault::PLACEHOLDER );
		if ( ! $has_url && ! $has_secret ) {
			return $value;
		}
		$dropped = 0;
		$out     = ValueWalker::map(
			$value,
			static function ( string $leaf ) use ( $pairs, $secrets, $has_secret, &$dropped ): string {
				if ( $has_secret ) {
					$leaf = SecretVault::restore( $leaf, $secrets, $dropped );
				}
				return ValueWalker::replace_addresses( $leaf, $pairs );
			}
		);
		$this->state['report']['secrets_dropped'] += $dropped;
		return $out;
	}

	/**
	 * @param string                            $suffix Table.
	 * @param array<int, array<string, ?string>> $rows   Rows.
	 */
	private function insert( string $suffix, array $rows ): void {
		global $wpdb;
		if ( array() === $rows ) {
			return;
		}
		// Rows of one table can carry different column sets (older rows):
		// insert each shape on its own.
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ implode( ',', array_keys( $row ) ) ][] = $row;
		}
		$table = esc_sql( $wpdb->prefix . $suffix );
		foreach ( $groups as $cols => $group ) {
			$names  = array_keys( $group[0] );
			$values = array();
			foreach ( $group as $row ) {
				$parts = array();
				foreach ( $names as $name ) {
					$parts[] = null === $row[ $name ] ? 'NULL' : $wpdb->prepare( '%s', $row[ $name ] );
				}
				$values[] = '(' . implode( ',', $parts ) . ')';
			}
			$sql = "INSERT INTO `{$table}` (`" . implode( '`,`', array_map( 'esc_sql', $names ) ) . '`) VALUES ' . implode( ',', $values );
			if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				throw new \RuntimeException( esc_html( sprintf( /* translators: 1: table, 2: error */ __( 'Could not import %1$s: %2$s', 'doublescale' ), $wpdb->prefix . $suffix, $wpdb->last_error ) ) );
			}
		}
	}

	private function import_user_meta(): void {
		global $wpdb;

		// DoubleScale settings of users here pointed at the old records: clear them.
		$keys = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
				$wpdb->esc_like( 'doublescale' ) . '%',
				$wpdb->esc_like( '_doublescale' ) . '%'
			)
		);
		foreach ( $keys as $key ) {
			if ( Inventory::is_data_user_meta( (string) $key ) ) {
				delete_metadata( 'user', 0, (string) $key, '', true );
			}
		}

		$map = (array) $this->state['user_map'];
		foreach ( (array) $this->read_json( 'users.json' ) as $user ) {
			$old_id = (int) ( $user['id'] ?? 0 );
			if ( ! isset( $map[ $old_id ] ) ) {
				continue;
			}
			$user_id = (int) $map[ $old_id ];
			foreach ( (array) ( $user['meta'] ?? array() ) as $key => $values ) {
				$key = (string) $key;
				if ( ! Inventory::is_data_user_meta( $key ) ) {
					continue;
				}
				foreach ( (array) $values as $value ) {
					// Stored as the raw (serialized) value: add it without serializing again.
					add_user_meta( $user_id, $key, maybe_unserialize( $this->transform_text( (string) $value ) ) );
				}
			}
		}
	}

	private function import_files(): void {
		$source = $this->dir . 'pkg/files/';
		if ( ! is_dir( $source ) ) {
			return;
		}
		$upload = wp_upload_dir( null, false );
		$base   = trailingslashit( (string) $upload['basedir'] );
		$count  = 0;
		$items  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			if ( ! $item->isFile() || $item->isLink() ) {
				continue;
			}
			$relative = ltrim( str_replace( '\\', '/', substr( $item->getPathname(), strlen( $source ) ) ), '/' );
			if ( ! preg_match( '#^doublescale[a-z0-9_-]*/#i', $relative ) || false !== strpos( $relative, '..' ) ) {
				continue;
			}
			$target = $base . $relative;
			wp_mkdir_p( dirname( $target ) );
			if ( ! @rename( $item->getPathname(), $target ) && ! copy( $item->getPathname(), $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				throw new \RuntimeException( esc_html( sprintf( /* translators: %s: file */ __( 'Could not copy %s. Is the disk full?', 'doublescale' ), $relative ) ) );
			}
			++$count;
		}
		$this->state['report']['files'] = $count;
		if ( class_exists( \DoubleScale\Core\Services\AttachmentService::class ) ) {
			\DoubleScale\Core\Services\AttachmentService::protect_default_storage();
		}
	}

	private function finish(): void {
		global $wpdb;
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

		// Caches built from the old data.
		foreach ( array( 'doublescale_ready_tables', 'doublescale_boot_options', 'doublescale_rest_route_map', 'doublescale_next_runs' ) as $name ) {
			delete_option( $name );
		}
		if ( class_exists( ModuleManager::class ) ) {
			ModuleManager::flushCache();
		}
		wp_cache_flush();
		flush_rewrite_rules( false );
		// The assistant learns this site's pages again (the old site's were dropped).
		if ( class_exists( SitePages::class ) ) {
			SitePages::queue_backfill();
		}

		$report                    = (array) $this->state['report'];
		$report['columns_dropped'] = array_keys( (array) $report['columns_dropped'] );
		// A table created from the export is no longer missing.
		foreach ( (array) $report['tables_created'] as $created ) {
			unset( $report['tables_missing'][ $created ] );
		}
		$report['finished_at']     = gmdate( 'c' );
		$report['from_site']       = (string) ( $this->manifest()['addresses']['home'] ?? '' );
		$this->state['report']     = $report;
		$this->state['secrets']    = array();
		$this->state['user_map']   = array();

		update_option( 'doublescale_data_transfer_last_import', $report, false );
		delete_option( self::LOCK_OPTION );
		JobStore::rrmdir( $this->dir . 'pkg' );

		/**
		 * After a DoubleScale import replaced this site's data.
		 *
		 * @param array<string, mixed> $report Import report.
		 */
		do_action( 'doublescale_data_transfer_imported', $report );
	}

	/* ------------------------------------------------------------------ */

	/**
	 * @param string $name File in pkg/.
	 * @return mixed
	 */
	private function read_json( string $name ) {
		$file = $this->dir . 'pkg/' . $name;
		if ( ! is_readable( $file ) ) {
			return null;
		}
		return json_decode( (string) file_get_contents( $file ), true );
	}

	private function save(): void {
		JobStore::save_state( $this->id, $this->state );
	}
}
