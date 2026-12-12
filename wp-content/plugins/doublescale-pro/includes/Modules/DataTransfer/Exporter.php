<?php
/**
 * Export a whole DoubleScale site to one zip file.
 *
 * Runs in steps (each a few seconds) so a big site never hits a request
 * time limit; the browser or WP-CLI calls step() until it says done.
 *
 * The zip holds:
 *   manifest.json            versions, addresses, tables and row counts
 *   tables/<table>/<n>.ndjson  rows, one JSON object per line
 *   options.json             settings (site-specific ones left out)
 *   users.json               the WordPress users the data points to
 *   kb_pages.json            each help article's page text, as written
 *   secrets.json             saved passwords/keys, sealed with the passphrase
 *   files/<folder>/...       DoubleScale's upload folders
 *
 * @package DoubleScale\Pro\Modules\DataTransfer
 */

namespace DoubleScale\Pro\Modules\DataTransfer;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Pro\Modules\DataTransfer\Support\Inventory;
use DoubleScale\Pro\Modules\DataTransfer\Support\JobStore;
use DoubleScale\Pro\Modules\DataTransfer\Support\SecretVault;
use DoubleScale\Pro\Modules\DataTransfer\Support\ValueWalker;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.WP.AlternativeFunctions

final class Exporter {

	public const FORMAT         = 'doublescale-export';
	public const FORMAT_VERSION = 1;

	private const ROWS_PER_QUERY = 500;
	private const ROWS_PER_FILE  = 5000;

	/** @var string */
	private $id;

	/** @var array<string, mixed> */
	private $state;

	/** @var string */
	private $dir;

	/**
	 * Start an export.
	 *
	 * @param bool $with_secrets Whether a passphrase will be given to keep saved passwords.
	 * @return string Job id.
	 */
	public static function start( bool $with_secrets ): string {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new \RuntimeException( esc_html__( 'This server cannot create zip files (the PHP zip extension is missing). Ask your host to turn it on.', 'doublescale' ) );
		}
		$id = JobStore::create( 'export' );
		wp_mkdir_p( JobStore::dir( $id ) . 'data/tables' );
		JobStore::save_state(
			$id,
			array(
				'kind'         => 'export',
				'phase'        => 'tables',
				'created_at'   => gmdate( 'c' ),
				'user_id'      => get_current_user_id(),
				'with_secrets' => $with_secrets,
				'tables'       => Inventory::tables(),
				'table_index'  => 0,
				'cursor'       => null,
				'file_no'      => 0,
				'file_rows'    => 0,
				'table_meta'   => array(),
				'user_ids'     => array(),
				'secrets'      => array(),
				'done_rows'    => 0,
				'total_rows'   => self::count_rows(),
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
		if ( 'export' !== ( $this->state['kind'] ?? '' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown export job.', 'doublescale' ) );
		}
	}

	/**
	 * Run for up to $seconds.
	 *
	 * @param float  $seconds    Time budget.
	 * @param string $passphrase Passphrase for saved passwords ('' = leave them out).
	 * @return array<string, mixed> Progress.
	 */
	public function step( float $seconds, string $passphrase = '' ): array {
		$until = microtime( true ) + $seconds;
		$vault = new SecretVault( (array) $this->state['secrets'] );

		while ( microtime( true ) < $until && 'done' !== $this->state['phase'] ) {
			switch ( $this->state['phase'] ) {
				case 'tables':
					$this->export_tables( $vault, $until );
					break;
				case 'meta':
					$this->export_options( $vault );
					$this->export_users( $vault );
					$this->export_kb_pages();
					$this->state['phase'] = 'seal';
					break;
				case 'seal':
					$this->seal( $vault, $passphrase );
					$this->state['phase'] = 'zip';
					break;
				case 'zip':
					$this->zip();
					$this->state['phase'] = 'done';
					break;
				default:
					$this->state['phase'] = 'done';
			}
			$this->state['secrets'] = $vault->all();
			JobStore::save_state( $this->id, $this->state );
		}

		return $this->progress();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function progress(): array {
		$total = max( 1, (int) $this->state['total_rows'] );
		$pct   = 'tables' === $this->state['phase'] ? (int) floor( 90 * min( 1, $this->state['done_rows'] / $total ) ) : 95;
		$out   = array(
			'id'       => $this->id,
			'phase'    => $this->state['phase'],
			'percent'  => 'done' === $this->state['phase'] ? 100 : $pct,
			'done'     => 'done' === $this->state['phase'],
			'rows'     => (int) $this->state['done_rows'],
			'secrets'  => count( (array) $this->state['secrets'] ),
		);
		if ( 'done' === $this->state['phase'] ) {
			$out['file_name']      = $this->state['file_name'];
			$out['size']           = (int) $this->state['size'];
			$out['secrets_kept']   = ! empty( $this->state['secrets_sealed'] );
			$out['summary']        = $this->state['summary'] ?? array();
		}
		return $out;
	}

	/**
	 * Path of the finished zip.
	 */
	public function zip_path(): string {
		if ( 'done' !== $this->state['phase'] ) {
			throw new \RuntimeException( esc_html__( 'The export is not finished yet.', 'doublescale' ) );
		}
		return $this->dir . 'export.zip';
	}

	public function file_name(): string {
		return (string) ( $this->state['file_name'] ?? 'doublescale-export.zip' );
	}

	private static function count_rows(): int {
		global $wpdb;
		$total = 0;
		foreach ( Inventory::tables() as $suffix ) {
			$total += (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . esc_sql( $wpdb->prefix . $suffix ) . '`' );
		}
		return $total;
	}

	/**
	 * Write rows of the current table until the time is up.
	 *
	 * @param SecretVault $vault Collected secrets.
	 * @param float       $until Deadline.
	 */
	private function export_tables( SecretVault $vault, float $until ): void {
		global $wpdb;

		$tables = (array) $this->state['tables'];
		while ( microtime( true ) < $until ) {
			$index = (int) $this->state['table_index'];
			if ( $index >= count( $tables ) ) {
				$this->state['phase'] = 'meta';
				return;
			}
			$suffix  = (string) $tables[ $index ];
			$table   = $wpdb->prefix . $suffix;
			$columns = Inventory::columns( $suffix );
			if ( array() === $columns ) {
				$this->next_table();
				continue;
			}
			$pk        = Inventory::int_primary_key( $suffix );
			$user_cols = Inventory::user_columns( $suffix );
			$cursor    = $this->state['cursor'];

			if ( null !== $pk ) {
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM `' . esc_sql( $table ) . '` WHERE `' . esc_sql( $pk ) . '` > %d ORDER BY `' . esc_sql( $pk ) . '` ASC LIMIT %d',
						(int) ( null === $cursor ? PHP_INT_MIN : $cursor ),
						self::ROWS_PER_QUERY
					),
					ARRAY_A
				);
			} else {
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM `' . esc_sql( $table ) . '` LIMIT %d, %d',
						(int) $cursor,
						self::ROWS_PER_QUERY
					),
					ARRAY_A
				);
			}
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( esc_html( sprintf( /* translators: 1: table, 2: error */ __( 'Could not read %1$s: %2$s', 'doublescale' ), $table, $wpdb->last_error ) ) );
			}

			if ( ! isset( $this->state['table_meta'][ $suffix ] ) ) {
				$this->state['table_meta'][ $suffix ] = array(
					'rows'    => 0,
					'files'   => 0,
					'columns' => array_keys( $columns ),
					'create'  => self::create_statement( $suffix ),
				);
			}

			if ( array() === $rows ) {
				$this->next_table();
				continue;
			}

			$lines = '';
			foreach ( $rows as $row ) {
				foreach ( $row as $col => $value ) {
					if ( null === $value ) {
						continue;
					}
					if ( isset( $user_cols[ $col ] ) && (int) $value > 0 ) {
						$this->state['user_ids'][ (int) $value ] = true;
					}
					if ( ! empty( $columns[ $col ]['text'] ) ) {
						$row[ $col ] = ValueWalker::map( (string) $value, array( $vault, 'capture' ) );
					}
				}
				$lines .= self::encode_row( $row ) . "\n";
			}
			$this->append_rows( $suffix, $lines, count( $rows ) );

			$last                  = end( $rows );
			$this->state['cursor'] = null !== $pk ? (int) $last[ $pk ] : (int) $cursor + count( $rows );
			$this->state['done_rows'] += count( $rows );

			if ( count( $rows ) < self::ROWS_PER_QUERY ) {
				$this->next_table();
			}
		}
	}

	/**
	 * CREATE TABLE of a table, with the prefix as {prefix}, so the import can
	 * create a table (or column) the other site does not have yet — tables
	 * some modules create only when first used.
	 *
	 * @param string $suffix Table.
	 */
	private static function create_statement( string $suffix ): string {
		global $wpdb;
		$row = $wpdb->get_row( 'SHOW CREATE TABLE `' . esc_sql( $wpdb->prefix . $suffix ) . '`', ARRAY_N );
		if ( ! is_array( $row ) || empty( $row[1] ) ) {
			return '';
		}
		$sql = preg_replace( '/^CREATE TABLE `' . preg_quote( $wpdb->prefix, '/' ) . '/', 'CREATE TABLE `{prefix}', (string) $row[1] );
		return (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', (string) $sql );
	}

	private function next_table(): void {
		++$this->state['table_index'];
		$this->state['cursor']    = null;
		$this->state['file_no']   = 0;
		$this->state['file_rows'] = 0;
	}

	/**
	 * @param string $suffix Table.
	 * @param string $lines  NDJSON.
	 * @param int    $count  Rows.
	 */
	private function append_rows( string $suffix, string $lines, int $count ): void {
		if ( (int) $this->state['file_rows'] >= self::ROWS_PER_FILE ) {
			++$this->state['file_no'];
			$this->state['file_rows'] = 0;
		}
		$dir = $this->dir . 'data/tables/' . $suffix;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$file = $dir . '/' . (int) $this->state['file_no'] . '.ndjson';
		if ( false === file_put_contents( $file, $lines, FILE_APPEND ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write the export file. Is the disk full?', 'doublescale' ) );
		}
		$this->state['file_rows']                          += $count;
		$this->state['table_meta'][ $suffix ]['rows']      += $count;
		$this->state['table_meta'][ $suffix ]['files']      = (int) $this->state['file_no'] + 1;
	}

	/**
	 * One row as a JSON line. Text that is not valid UTF-8 (binary) is kept
	 * as {"b64": "..."}.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	public static function encode_row( array $row ): string {
		foreach ( $row as $col => $value ) {
			if ( null !== $value && ! wp_check_invalid_utf8( (string) $value ) && '' !== (string) $value ) {
				$row[ $col ] = array( 'b64' => base64_encode( (string) $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			}
		}
		return (string) wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @param SecretVault $vault Secrets.
	 */
	private function export_options( SecretVault $vault ): void {
		$options = Inventory::options();
		foreach ( $options as $i => $option ) {
			$options[ $i ]['value'] = ValueWalker::map( $option['value'], array( $vault, 'capture' ) );
		}
		$this->write_json( 'options.json', $options );
		$this->state['option_count'] = count( $options );
	}

	/**
	 * The users the data points to, plus everyone with DoubleScale settings
	 * or a DoubleScale role.
	 *
	 * @param SecretVault $vault Secrets.
	 */
	private function export_users( SecretVault $vault ): void {
		global $wpdb;

		$ids = array_map( 'intval', array_keys( (array) $this->state['user_ids'] ) );
		$ids = array_merge(
			$ids,
			array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR ( meta_key = %s AND meta_value LIKE %s )",
						$wpdb->esc_like( 'doublescale' ) . '%',
						$wpdb->esc_like( '_doublescale' ) . '%',
						$wpdb->prefix . 'capabilities',
						'%' . $wpdb->esc_like( 'doublescale' ) . '%'
					)
				)
			)
		);
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		sort( $ids );

		$users = array();
		foreach ( $ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}
			$meta = array();
			foreach ( (array) get_user_meta( $user_id ) as $key => $values ) {
				if ( ! Inventory::is_data_user_meta( (string) $key ) ) {
					continue;
				}
				$meta[ $key ] = array();
				foreach ( (array) $values as $value ) {
					$meta[ $key ][] = ValueWalker::map( (string) $value, array( $vault, 'capture' ) );
				}
			}
			$users[] = array(
				'id'           => $user_id,
				'login'        => $user->user_login,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
				'first_name'   => (string) get_user_meta( $user_id, 'first_name', true ),
				'last_name'    => (string) get_user_meta( $user_id, 'last_name', true ),
				'url'          => $user->user_url,
				'registered'   => $user->user_registered,
				'roles'        => array_values( (array) $user->roles ),
				'meta'         => $meta,
			);
		}
		$this->write_json( 'users.json', $users );
		$this->state['user_count'] = count( $users );
	}

	/**
	 * Help articles live in a row (what search and the assistant read) and in
	 * a WordPress page of their own, which keeps the text as written (an
	 * embed the row's cleaned copy drops). Pages are not DoubleScale tables,
	 * so their text travels here, by article id, and the import makes the
	 * pages again.
	 */
	private function export_kb_pages(): void {
		global $wpdb;
		$pages    = array();
		$articles = $wpdb->prefix . 'doublescale_kb_articles';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $articles ) ) ) {
			$sql  = 'SELECT a.id, p.post_content FROM `' . esc_sql( $articles ) . '` a INNER JOIN ' . $wpdb->posts . ' p ON p.ID = a.post_id AND p.post_type = %s';
			$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, 'ds_kb_article' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name escaped.
			foreach ( $rows as $row ) {
				$pages[ (string) $row['id'] ] = (string) $row['post_content'];
			}
		}
		$this->write_json( 'kb_pages.json', (object) $pages );
	}

	/**
	 * @param SecretVault $vault      Secrets.
	 * @param string      $passphrase Passphrase.
	 */
	private function seal( SecretVault $vault, string $passphrase ): void {
		$this->state['secrets_sealed'] = false;
		if ( '' !== $passphrase && $vault->count() > 0 ) {
			$this->write_json( 'secrets.json', $vault->seal( $passphrase ) );
			$this->state['secrets_sealed'] = true;
		}
	}

	private function zip(): void {
		$tables = array();
		foreach ( (array) $this->state['table_meta'] as $suffix => $meta ) {
			$tables[ $suffix ] = $meta;
		}
		$enabled = get_option( 'doublescale_enabled_modules', array() );
		$upload  = Inventory::upload_dirs();

		$manifest = array(
			'format'          => self::FORMAT,
			'format_version'  => self::FORMAT_VERSION,
			'created_at'      => gmdate( 'c' ),
			'site_name'       => get_bloginfo( 'name' ),
			'versions'        => Inventory::versions(),
			'addresses'       => Inventory::addresses(),
			'table_prefix'    => $GLOBALS['wpdb']->prefix,
			'enabled_modules' => is_array( $enabled ) ? $enabled : array(),
			'tables'          => $tables,
			'options'         => (int) ( $this->state['option_count'] ?? 0 ),
			'users'           => (int) ( $this->state['user_count'] ?? 0 ),
			'secrets'         => count( (array) $this->state['secrets'] ),
			'secrets_sealed'  => ! empty( $this->state['secrets_sealed'] ),
			'upload_dirs'     => array_keys( $upload ),
		);
		$this->write_json( 'manifest.json', $manifest );

		$zip_path = $this->dir . 'export.zip';
		$zip      = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			throw new \RuntimeException( esc_html__( 'Could not create the zip file.', 'doublescale' ) );
		}

		$data = $this->dir . 'data/';
		$this->zip_folder( $zip, $data, '', true );
		$file_count = 0;
		$file_bytes = 0;
		foreach ( $upload as $name => $path ) {
			list( $count, $bytes ) = $this->zip_folder( $zip, trailingslashit( $path ), 'files/' . $name . '/', false );
			$file_count           += $count;
			$file_bytes           += $bytes;
		}
		if ( ! $zip->close() ) {
			throw new \RuntimeException( esc_html__( 'Could not write the zip file. Is the disk full?', 'doublescale' ) );
		}

		JobStore::rrmdir( $data );

		$host                     = wp_parse_url( home_url(), PHP_URL_HOST );
		$this->state['file_name'] = sanitize_file_name( 'doublescale-export-' . ( $host ? $host : 'site' ) . '-' . gmdate( 'Y-m-d-His' ) . '.zip' );
		$this->state['size']      = (int) filesize( $zip_path );
		$this->state['summary']   = array(
			'tables'  => count( $tables ),
			'rows'    => (int) $this->state['done_rows'],
			'options' => (int) ( $this->state['option_count'] ?? 0 ),
			'users'   => (int) ( $this->state['user_count'] ?? 0 ),
			'files'   => $file_count,
			'bytes'   => $file_bytes,
			'secrets' => count( (array) $this->state['secrets'] ),
		);
		// Nothing secret stays in the job once the file is written.
		$this->state['secrets']  = array();
		$this->state['user_ids'] = array();
	}

	/**
	 * Add a folder to the zip.
	 *
	 * @param \ZipArchive $zip      Zip.
	 * @param string      $dir      Folder with trailing slash.
	 * @param string      $prefix   Path inside the zip.
	 * @param bool        $compress Deflate (data) or store (files, mostly compressed already).
	 * @return array{0: int, 1: int} Files and bytes added.
	 */
	private function zip_folder( \ZipArchive $zip, string $dir, string $prefix, bool $compress ): array {
		$count = 0;
		$bytes = 0;
		if ( ! is_dir( $dir ) ) {
			return array( 0, 0 );
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			if ( ! $item->isFile() || $item->isLink() ) {
				continue;
			}
			$path     = $item->getPathname();
			$relative = $prefix . ltrim( str_replace( '\\', '/', substr( $path, strlen( $dir ) ) ), '/' );
			$zip->addFile( $path, $relative );
			if ( ! $compress && method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $relative, \ZipArchive::CM_STORE );
			}
			++$count;
			$bytes += (int) $item->getSize();
		}
		return array( $count, $bytes );
	}

	/**
	 * @param string $name  File in data/.
	 * @param mixed  $value Value.
	 */
	private function write_json( string $name, $value ): void {
		$data = $this->dir . 'data/';
		if ( ! is_dir( $data ) ) {
			wp_mkdir_p( $data );
		}
		if ( false === file_put_contents( $data . $name, (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write the export file. Is the disk full?', 'doublescale' ) );
		}
	}
}
