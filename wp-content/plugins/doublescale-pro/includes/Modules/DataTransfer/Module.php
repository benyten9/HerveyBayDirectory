<?php
/**
 * Data transfer module: export a whole DoubleScale site to one file and
 * restore it on another WordPress site (Pro).
 *
 * The export holds every DoubleScale table, setting, file and the WordPress
 * users the records point to. An import REPLACES the DoubleScale data of the
 * site it runs on. See Exporter and Importer.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer
 */

namespace DoubleScale\Pro\Modules\DataTransfer;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\AbstractModule;
use DoubleScale\Core\Container;
use DoubleScale\Pro\Modules\DataTransfer\Support\JobStore;

final class Module extends AbstractModule {

	public function slug(): string {
		return 'data-transfer';
	}

	public function label(): string {
		return __( 'Export / Import', 'doublescale' );
	}

	public function description(): string {
		return __( 'Move a whole DoubleScale site to another WordPress site.', 'doublescale' );
	}

	public function is_toggleable(): bool {
		return false;
	}

	public function dependencies(): array {
		return array( 'core' );
	}

	public function migrations(): array {
		return array();
	}

	public function restControllers(): array {
		return array(
			Rest\Controllers\RestDataTransferController::class,
		);
	}

	public function boot( Container $container ): void {
		parent::boot( $container );

		// Export files hold personal data: never keep them longer than a day.
		add_action( 'doublescale_daily', array( JobStore::class, 'cleanup' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'doublescale export', array( Cli\DataTransferCommand::class, 'export' ) );
			\WP_CLI::add_command( 'doublescale import', array( Cli\DataTransferCommand::class, 'import' ) );
		}
	}
}
