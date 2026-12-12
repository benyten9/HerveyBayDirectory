<?php
/**
 * Working folders of export and import jobs.
 *
 * Every job gets a folder with a random 32-character name under
 * uploads/doublescale-exports, which is closed to the web (.htaccess,
 * web.config, index.php). The job's progress lives in state.json inside it.
 * Folders older than a day are removed by the daily cleanup.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Support
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Support;

defined( 'ABSPATH' ) || exit;

final class JobStore {

	public const DIR = 'doublescale-exports';

	/** Jobs are removed this long after their last step. */
	public const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Base folder, created and closed to the web on first use.
	 *
	 * @return string Absolute path with trailing slash.
	 * @throws \RuntimeException When the uploads folder is not writable.
	 */
	public static function base_dir(): string {
		$upload = wp_upload_dir( null, false );
		if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
			throw new \RuntimeException( esc_html__( 'The uploads folder is not available.', 'doublescale' ) );
		}
		$dir = trailingslashit( $upload['basedir'] ) . self::DIR . '/';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( esc_html__( 'Could not create the export folder in uploads.', 'doublescale' ) );
		}
		self::protect( $dir );
		return $dir;
	}

	/**
	 * Close a folder to direct web access.
	 *
	 * @param string $dir Folder with trailing slash.
	 */
	public static function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "# DoubleScale export files hold personal data.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $body ) {
			if ( ! file_exists( $dir . $name ) ) {
				file_put_contents( $dir . $name, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Create a job folder.
	 *
	 * @param string $kind 'export' or 'import'.
	 * @return string Job id.
	 */
	public static function create( string $kind ): string {
		self::cleanup();
		$id  = ( 'import' === $kind ? 'im-' : 'ex-' ) . bin2hex( random_bytes( 16 ) );
		$dir = self::base_dir() . $id . '/';
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( esc_html__( 'Could not create the job folder.', 'doublescale' ) );
		}
		self::protect( $dir );
		return $id;
	}

	/**
	 * Whether an id has the shape create() gives (no path tricks).
	 *
	 * @param string $id Job id.
	 */
	public static function valid_id( string $id ): bool {
		return (bool) preg_match( '/^(ex|im)-[a-f0-9]{32}$/', $id );
	}

	/**
	 * Folder of a job.
	 *
	 * @param string $id Job id.
	 * @return string Absolute path with trailing slash.
	 * @throws \InvalidArgumentException For an unknown job.
	 */
	public static function dir( string $id ): string {
		if ( ! self::valid_id( $id ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown export or import job.', 'doublescale' ) );
		}
		$dir = self::base_dir() . $id . '/';
		if ( ! is_dir( $dir ) ) {
			throw new \InvalidArgumentException( esc_html__( 'This export or import job has expired. Start again.', 'doublescale' ) );
		}
		return $dir;
	}

	/**
	 * @param string $id Job id.
	 * @return array<string, mixed>
	 */
	public static function state( string $id ): array {
		$file = self::dir( $id ) . 'state.json';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$state = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $state ) ? $state : array();
	}

	/**
	 * @param string               $id    Job id.
	 * @param array<string, mixed> $state State.
	 */
	public static function save_state( string $id, array $state ): void {
		$file = self::dir( $id ) . 'state.json';
		$tmp  = $file . '.tmp';
		file_put_contents( $tmp, wp_json_encode( $state ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		rename( $tmp, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	/**
	 * Remove a job folder.
	 *
	 * @param string $id Job id.
	 */
	public static function delete( string $id ): void {
		if ( ! self::valid_id( $id ) ) {
			return;
		}
		self::rrmdir( self::base_dir() . $id );
	}

	/**
	 * Remove jobs older than MAX_AGE.
	 */
	public static function cleanup(): void {
		try {
			$base = self::base_dir();
		} catch ( \Throwable $e ) {
			return;
		}
		foreach ( (array) glob( $base . '*', GLOB_ONLYDIR ) as $dir ) {
			$id = basename( (string) $dir );
			if ( ! self::valid_id( $id ) ) {
				continue;
			}
			$stamp = file_exists( $dir . '/state.json' ) ? filemtime( $dir . '/state.json' ) : filemtime( $dir );
			if ( $stamp && time() - $stamp > self::MAX_AGE ) {
				self::rrmdir( (string) $dir );
			}
		}
	}

	/**
	 * Delete a folder and everything in it. Only ever called on a path under
	 * base_dir() built from a validated job id.
	 *
	 * @param string $dir Folder.
	 */
	public static function rrmdir( string $dir ): void {
		$dir = rtrim( $dir, '/\\' );
		if ( '' === $dir || ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		if ( 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( self::base_dir() ) ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				unlink( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
