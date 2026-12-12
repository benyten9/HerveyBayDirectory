<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Rest;

use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Storage\Attempt_Repository;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;
use Directorist\Modules\Webhook\Data\Delivery;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Deliveries_Controller extends Controller {
    private Delivery_Repository $repository;

    private Attempt_Repository $attempts;

    private Feed_Repository $feeds;

    /** @return true|\WP_Error WordPress permission callback contract. */
    public function permission( \WP_REST_Request $request ) {
        $permission = parent::permission( $request );
        if ( true !== $permission ) {
            return $permission;
        }
        return Settings::history_enabled() ? true : new \WP_Error(
            'webhook_history_disabled',
            __( 'Enable Delivery History in Directorist settings to view delivery records.', 'directorist' ),
            [ 'status' => 403 ]
        );
    }

    public function __construct(
        Delivery_Repository $repository,
        Attempt_Repository $attempts,
        Feed_Repository $feeds
    ) {
        $this->repository = $repository;
        $this->attempts   = $attempts;
        $this->feeds      = $feeds;
    }

    public function register_routes(): void {
        $this->route(
            '/webhooks/deliveries', 'GET', function (
            \WP_REST_Request $request
            ): array {
                $result = $this->repository->search( $request->get_params() );

                $result['items'] = array_map(
                    function ( Delivery $delivery ): array {
                        return $this->present( $delivery );
                    }, $result['items']
                );
                return $result;
            }
        );

        $this->route(
            '/webhooks/deliveries/(?P<id>\d+)', 'GET', function (
            \WP_REST_Request $request
            ): array {
                $delivery = $this->get( (int) $request['id'] );
                $data     = $this->present( $delivery );

                $data['payload'] = $delivery->request['payload'];

                $data['headers'] = array_fill_keys(
                    array_keys( $delivery->request['headers'] ),
                    '[redacted]',
                );

                $data['attempts'] = $this->attempts->for_delivery( $delivery->id() );
                return apply_filters( 'directorist_webhook_delivery_presentation', $data, $delivery );
            }
        );

        $this->route(
            '/webhooks/deliveries/(?P<id>\d+)/retry',
            'POST',
            function ( \WP_REST_Request $request ): array {
                $delivery = $this->get( (int) $request['id'] );

                if ( ! $this->eligible( $delivery ) ||
                    ! $this->repository->retry( $delivery )
                ) {
                    throw new \RuntimeException(
                        'Only failed deliveries for the current enabled webhook revision can be retried.',
                        409,
                    );
                }
                Delivery_Service::schedule();
                return ['queued' => true];
            },
        );
    }

    private function get( int $id ): Delivery {
        $delivery = $this->repository->find( $id );

        if ( ! $delivery || 'discarded' === $delivery->row['status'] ) {
            throw new \RuntimeException( 'Delivery not found.', 404 );
        }
        return $delivery;
    }

    private function eligible( Delivery $delivery ): bool {
        if ( 'failed' !== $delivery->row['status'] ||
            empty( $delivery->request['prepared'] )
        ) {
            return false;
        }
        $feed = $this->feeds->find( (int) $delivery->row['feed_id'] );

        return $feed &&
            $feed->enabled &&
            $feed->revision === (int) $delivery->row['feed_revision'];
    }

    private function present( Delivery $delivery ): array {
        $data = $delivery->row;
        unset(
            $data['request'],
            $data['lease_token'],
            $data['lease_expires_at'],
            $data['queue_generation'],
        );

        $parts = wp_parse_url( $delivery->request['url'] );

        $data['destination'] =
            ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?[redacted]' : '' );

        $data['occurred_at'] =
            $delivery->request['occurred_at'] ?? $data['created_at'];

        $data['method']    = $delivery->request['method'];
        $data['can_retry'] = $this->eligible( $delivery );
        return $data;
    }
}
