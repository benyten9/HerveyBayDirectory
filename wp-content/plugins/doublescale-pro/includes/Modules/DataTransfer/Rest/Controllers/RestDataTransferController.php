<?php
/**
 * REST API of Export / Import (Pro). Administrators only.
 *
 *   POST   /data-transfer/exports                 start an export
 *   POST   /data-transfer/exports/{id}/step       continue it
 *   GET    /data-transfer/exports/{id}/download   the zip
 *   DELETE /data-transfer/exports/{id}            remove it
 *   POST   /data-transfer/imports                 start an import (then send the file)
 *   POST   /data-transfer/imports/{id}/chunk      a piece of the file (raw body, ?offset=)
 *   POST   /data-transfer/imports/{id}/inspect    open it, report what will happen
 *   POST   /data-transfer/imports/{id}/run        confirm and start replacing
 *   POST   /data-transfer/imports/{id}/step       continue it
 *   DELETE /data-transfer/imports/{id}            cancel before it runs
 *   GET    /data-transfer/last-import             report of the last import
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Rest\Controllers
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Rest\Controllers;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abstracts\RestController;
use DoubleScale\Pro\Modules\DataTransfer\Exporter;
use DoubleScale\Pro\Modules\DataTransfer\Importer;
use DoubleScale\Pro\Modules\DataTransfer\Support\JobStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class RestDataTransferController extends RestController {

	protected $rest_base = 'data-transfer';

	/** Seconds of work per request. */
	private const STEP_SECONDS = 8.0;

	/** Upload piece size the browser should use. */
	public const CHUNK_BYTES = 1048576;

	public function register_routes() {
		$id   = '(?P<id>(ex|im)-[a-f0-9]{32})';
		$base = '/' . $this->rest_base;
		$perm = array( $this, 'permissions_check' );

		register_rest_route(
			$this->namespace,
			$base . '/exports',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start_export' ),
				'permission_callback' => $perm,
				'args'                => array(
					'keep_secrets' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/exports/' . $id . '/step',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'step_export' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/exports/' . $id . '/download',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download_export' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/exports/' . $id,
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_job' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start_import' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports/' . $id . '/chunk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'receive_chunk' ),
				'permission_callback' => $perm,
				'args'                => array(
					'offset' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 0,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports/' . $id . '/inspect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'inspect_import' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports/' . $id . '/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run_import' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports/' . $id . '/step',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'step_import' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/imports/' . $id,
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_job' ),
				'permission_callback' => $perm,
			)
		);
		register_rest_route(
			$this->namespace,
			$base . '/last-import',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'last_import' ),
				'permission_callback' => $perm,
			)
		);
	}

	/**
	 * Site administrators only: an export holds every contact and setting.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'Only site administrators can export or import DoubleScale data.', 'doublescale' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_export( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				$id = Exporter::start( (bool) $request->get_param( 'keep_secrets' ) );
				return ( new Exporter( $id ) )->progress();
			}
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function step_export( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				$passphrase = (string) $request->get_param( 'passphrase' );
				return ( new Exporter( (string) $request['id'] ) )->step( self::STEP_SECONDS, $passphrase );
			}
		);
	}

	/**
	 * Stream the zip. Ends the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|void
	 */
	public function download_export( WP_REST_Request $request ) {
		try {
			$exporter = new Exporter( (string) $request['id'] );
			$path     = $exporter->zip_path();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'doublescale_export_missing', $e->getMessage(), array( 'status' => 404 ) );
		}
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'doublescale_export_missing', __( 'The export file is gone. Export again.', 'doublescale' ), array( 'status' => 404 ) );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $exporter->file_name() ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( $handle && ! feof( $handle ) ) {
			echo fread( $handle, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread
			flush();
		}
		if ( $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		exit;
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_job( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				$id = (string) $request['id'];
				if ( 0 === strpos( $id, 'im-' ) ) {
					$state = JobStore::state( $id );
					if ( ! in_array( $state['phase'] ?? '', array( 'upload', 'inspected', 'done' ), true ) ) {
						throw new \RuntimeException( esc_html__( 'A running import cannot be cancelled: let it finish.', 'doublescale' ) );
					}
				}
				JobStore::delete( $id );
				return array( 'deleted' => true );
			}
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_import() {
		return $this->guard(
			static function () {
				return array(
					'id'         => Importer::create(),
					'chunk_size' => self::CHUNK_BYTES,
				);
			}
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function receive_chunk( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				$body = $request->get_body();
				if ( '' === $body || strlen( $body ) > 2 * self::CHUNK_BYTES ) {
					throw new \RuntimeException( esc_html__( 'Upload piece missing or too large.', 'doublescale' ) );
				}
				$received = ( new Importer( (string) $request['id'] ) )->receive( $body, (int) $request->get_param( 'offset' ) );
				return array( 'received' => $received );
			}
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function inspect_import( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				return ( new Importer( (string) $request['id'] ) )->inspect();
			}
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_import( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				return ( new Importer( (string) $request['id'] ) )->run(
					(string) $request->get_param( 'confirm' ),
					(string) $request->get_param( 'passphrase' ),
					get_current_user_id()
				);
			}
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function step_import( WP_REST_Request $request ) {
		return $this->guard(
			static function () use ( $request ) {
				return ( new Importer( (string) $request['id'] ) )->step( self::STEP_SECONDS );
			}
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public function last_import() {
		$report = get_option( 'doublescale_data_transfer_last_import', null );
		return rest_ensure_response( array( 'report' => is_array( $report ) ? $report : null ) );
	}

	/**
	 * Run a handler; turn failures into a readable error.
	 *
	 * @param callable $fn Handler returning data.
	 * @return WP_REST_Response|WP_Error
	 */
	private function guard( callable $fn ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		try {
			return rest_ensure_response( $fn() );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'doublescale_get_logger' ) ) {
				doublescale_get_logger()->error(
					'Export / import failed',
					array(
						'source' => 'data-transfer',
						'error'  => $e->getMessage(),
						'file'   => $e->getFile(),
						'line'   => $e->getLine(),
					)
				);
			}
			return new WP_Error( 'doublescale_data_transfer_failed', $e->getMessage(), array( 'status' => 400 ) );
		}
	}
}
