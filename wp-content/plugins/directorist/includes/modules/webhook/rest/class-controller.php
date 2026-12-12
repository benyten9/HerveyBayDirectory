<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Rest;

use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Storage\Schema;

defined( 'ABSPATH' ) || exit();

abstract class Controller {
    /** @return true|\WP_Error WordPress permission callback contract. */
    public function permission( \WP_REST_Request $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new \WP_Error(
                'webhook_forbidden',
                __( 'You cannot manage webhooks.', 'directorist' ),
                ['status' => rest_authorization_required_code()],
            );
        }
        if ( ! Settings::enabled() ) {
            return new \WP_Error(
                'webhooks_disabled',
                __(
                    'Enable webhooks in Directorist settings first.',
                    'directorist',
                ),
                ['status' => 403],
            );
        }
        if ( ! Schema::install() ) {
            return new \WP_Error(
                'webhook_storage',
                __( 'Webhook storage is unavailable.', 'directorist' ),
                ['status' => 503],
            );
        }
        return true;
    }

    protected function route(
        string $path,
        string $methods,
        callable $callback
    ): void {
        register_rest_route(
            'directorist/v1', $path, [
                'methods'             => $methods,
                'permission_callback' => [$this, 'permission'],
                'callback'            => function ( \WP_REST_Request $request ) use (
                $callback
            ): \WP_REST_Response {
                    try {
                        return new \WP_REST_Response(
                            call_user_func( $callback, $request ),
                            200,
                            ['Cache-Control' => 'no-store, private'],
                        );
                    } catch ( \InvalidArgumentException $error ) {
                        return new \WP_REST_Response(
                            [
                                'code'    => 'webhook_invalid',
                                'message' => $error->getMessage(),
                            ],
                            400,
                        );
                    } catch ( \Throwable $error ) {
                        $status = in_array( $error->getCode(), [404, 409], true )
                        ? $error->getCode()
                        : 500;

                        return new \WP_REST_Response(
                            [
                                'code'    => 'webhook_error',
                                'message' =>
                                $status < 500
                                    ? $error->getMessage()
                                    : __(
                                        'Webhook operation failed. Check storage and extension configuration.',
                                        'directorist',
                                    ),
                            ],
                            $status,
                        );
                    }
                },
            ]
        );
    }
}
