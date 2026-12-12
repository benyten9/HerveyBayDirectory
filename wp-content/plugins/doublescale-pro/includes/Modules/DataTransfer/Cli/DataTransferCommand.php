<?php
/**
 * WP-CLI: export and import a whole DoubleScale site. For big sites, where a
 * browser upload or download is slow, and for scripted moves.
 *
 *   wp doublescale export [--file=<path>] [--passphrase=<passphrase>]
 *   wp doublescale import <file> [--passphrase=<passphrase>] [--user=<admin>] [--yes]
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Cli
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Cli;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Pro\Modules\DataTransfer\Exporter;
use DoubleScale\Pro\Modules\DataTransfer\Importer;
use DoubleScale\Pro\Modules\DataTransfer\Support\JobStore;

final class DataTransferCommand {

	/**
	 * Export all DoubleScale data, settings and files to one zip file.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Where to write the zip. Default: the current folder.
	 *
	 * [--passphrase=<passphrase>]
	 * : Keep saved passwords and API keys, sealed with this passphrase (8+ characters). Without it they are left out.
	 *
	 * @param array<int, string>    $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public static function export( array $args, array $assoc ): void {
		$passphrase = (string) ( $assoc['passphrase'] ?? '' );
		if ( '' !== $passphrase && strlen( $passphrase ) < 8 ) {
			\WP_CLI::error( 'The passphrase needs at least 8 characters.' );
		}
		try {
			$id       = Exporter::start( '' !== $passphrase );
			$exporter = new Exporter( $id );
			do {
				$progress = $exporter->step( 60.0, $passphrase );
				\WP_CLI::log( sprintf( '%3d%%  %s  %d rows', $progress['percent'], $progress['phase'], $progress['rows'] ) );
			} while ( empty( $progress['done'] ) );

			$target = (string) ( $assoc['file'] ?? getcwd() . '/' . $exporter->file_name() );
			if ( is_dir( $target ) ) {
				$target = rtrim( $target, '/' ) . '/' . $exporter->file_name();
			}
			if ( ! copy( $exporter->zip_path(), $target ) ) {
				\WP_CLI::error( 'Could not write ' . $target );
			}
			JobStore::delete( $id );
			$summary = (array) $progress['summary'];
			\WP_CLI::success(
				sprintf(
					'Exported %d tables, %d rows, %d users, %d files to %s (%s).%s',
					$summary['tables'],
					$summary['rows'],
					$summary['users'],
					$summary['files'],
					$target,
					size_format( (int) filesize( $target ) ),
					$summary['secrets'] && empty( $progress['secrets_kept'] ) ? ' Saved passwords were left out (no passphrase).' : ''
				)
			);
		} catch ( \Throwable $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Import a DoubleScale export. REPLACES all DoubleScale data on this site.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The export zip.
	 *
	 * [--passphrase=<passphrase>]
	 * : Passphrase the export was made with, to keep saved passwords.
	 *
	 * [--user=<admin>]
	 * : Administrator who gets records of users that no longer exist (id, login or email). Default: the first administrator.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int, string>    $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public static function import( array $args, array $assoc ): void {
		$file = (string) ( $args[0] ?? '' );
		try {
			$admin = self::admin( (string) ( $assoc['user'] ?? '' ) );
			wp_set_current_user( $admin );

			$importer = new Importer( Importer::create() );
			$importer->use_file( $file );
			$report = $importer->inspect();

			\WP_CLI::log( sprintf( 'Export of %s (%s), made %s', $report['site_name'], $report['site_url'], $report['created_at'] ) );
			\WP_CLI::log( sprintf( '%d tables, %d rows, %d contacts, %d users (%d new)', $report['tables'], $report['rows'], $report['contacts'], $report['users'], count( $report['users_new'] ) ) );
			foreach ( (array) $report['warnings'] as $warning ) {
				\WP_CLI::warning( $warning );
			}
			if ( $report['blockers'] ) {
				JobStore::delete( $importer->id() );
				\WP_CLI::error( implode( "\n", (array) $report['blockers'] ) );
			}
			if ( $report['secrets'] && $report['secrets_sealed'] && empty( $assoc['passphrase'] ) ) {
				\WP_CLI::warning( 'No --passphrase: saved passwords and API keys will be empty.' );
			}

			\WP_CLI::confirm( sprintf( 'This REPLACES all DoubleScale data on this site (%d contacts now). Continue?', $report['contacts_here'] ), $assoc );

			$progress = $importer->run( Importer::CONFIRM_WORD, (string) ( $assoc['passphrase'] ?? '' ), $admin );
			while ( empty( $progress['done'] ) ) {
				$progress = $importer->step( 60.0 );
				\WP_CLI::log( sprintf( '%3d%%  %s  %d rows', $progress['percent'], $progress['phase'], $progress['rows'] ) );
			}
			JobStore::delete( $importer->id() );

			$r = (array) $progress['report'];
			\WP_CLI::success( 'Import finished.' );
			\WP_CLI::log( sprintf( 'Users: %d matched, %d created.', $r['users_matched'], count( $r['users_created'] ) ) );
			\WP_CLI::log( sprintf( 'Help article pages made: %d.', (int) ( $r['kb_pages'] ?? 0 ) ) );
			\WP_CLI::log( sprintf( 'Switched off so nothing is sent by surprise: %d automations, %d campaigns (back to draft), %d queued messages skipped.', count( $r['automations_paused'] ), count( $r['campaigns_paused'] ), $r['queue_skipped'] ) );
			if ( $r['admins_downgraded'] ) {
				\WP_CLI::warning( 'Created as non-admins (they were administrators on the old site): ' . implode( ', ', $r['admins_downgraded'] ) );
			}
			if ( $r['secrets_dropped'] ) {
				\WP_CLI::warning( sprintf( '%d saved passwords/API keys are empty: enter them again.', $r['secrets_dropped'] ) );
			}
			if ( $r['tables_missing'] ) {
				\WP_CLI::warning( 'Not imported (table missing here): ' . implode( ', ', array_keys( (array) $r['tables_missing'] ) ) );
			}
		} catch ( \Throwable $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * @param string $who Id, login or email; '' for the first administrator.
	 */
	private static function admin( string $who ): int {
		if ( '' !== $who ) {
			$user = is_numeric( $who ) ? get_user_by( 'id', (int) $who ) : ( get_user_by( 'login', $who ) ?: get_user_by( 'email', $who ) );
			if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
				\WP_CLI::error( '--user must be an administrator.' );
			}
			return (int) $user->ID;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		if ( ! $admins ) {
			\WP_CLI::error( 'No administrator found. Pass --user.' );
		}
		return (int) $admins[0];
	}
}
