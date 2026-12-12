<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Rest;

use Directorist\Modules\Webhook\Feeds\Feed_Service;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;
use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Data\Event;

defined( 'ABSPATH' ) || exit();

final class Feeds_Controller extends Controller {
    private Feed_Service $service;

    private Feed_Repository $repository;

    private Delivery_Service $deliveries;

    private Event_Registry $events;

    public function __construct(
        Feed_Service $service,
        Feed_Repository $repository,
        Delivery_Service $deliveries,
        Event_Registry $events
    ) {
        $this->service    = $service;
        $this->repository = $repository;
        $this->deliveries = $deliveries;
        $this->events     = $events;
    }

    public function register_routes(): void {
        $this->route(
            '/webhooks', 'GET', function (
            \WP_REST_Request $request
            ): array {
                $items = $this->repository->all(
                    false,
                    (int) ( $request['page'] ?? 1 ),
                );

                return [
                    'items' => array_map(
                        function ( $feed ): array {
                            return $this->service->present( $feed );
                        }, $items
                    ),
                    'total' => $this->repository->count(),
                ];
            }
        );

        $this->route(
            '/webhooks', 'POST', function (
            \WP_REST_Request $request
            ): array {
                return $this->service->present(
                    $this->service->save( (array) $request->get_json_params() ),
                );
            }
        );

        $this->route(
            '/webhooks/(?P<id>\d+)', 'GET', function (
            \WP_REST_Request $request
            ): array {
                return $this->service->present(
                    $this->service->get( (int) $request['id'] ),
                    filter_var(
                        $request['reveal_secret'] ?? false,
                        FILTER_VALIDATE_BOOLEAN,
                    ),
                );
            }
        );

        $this->route(
            '/webhooks/(?P<id>\d+)', 'PATCH', function (
            \WP_REST_Request $request
            ): array {
                return $this->service->present(
                    $this->service->save(
                        (array) $request->get_json_params(),
                        (int) $request['id'],
                    ),
                );
            }
        );

        $this->route(
            '/webhooks/(?P<id>\d+)', 'DELETE', function (
            \WP_REST_Request $request
            ): array {
                $this->service->delete( (int) $request['id'] );
                return ['deleted' => true];
            }
        );

        $this->route(
            '/webhooks/(?P<id>\d+)/rotate-secret', 'POST', function (
            \WP_REST_Request $request
            ): array {
                return $this->service->present(
                    $this->service->rotate( (int) $request['id'] ),
                    true,
                );
            }
        );

        $this->route(
            '/webhooks/(?P<id>\d+)/test', 'POST', function (
            \WP_REST_Request $request
            ): array {
                $feed = $this->service->get( (int) $request['id'] );
                $name = (string) ( $request['event'] ?? $feed->config['events'][0] );

                if ( ! in_array( $name, $feed->config['events'], true ) ) {
                    throw new \InvalidArgumentException(
                        'Select an event enabled on this webhook.',
                    );
                }
                $definition = $this->events->get( $name );
                $data       = $this->events->export_data(
                    $name,
                    $definition['sample'],
                    false,
                );

                $event = new Event(
                    $name,
                    $data,
                    $feed->config['directories'][0] ?? null,
                    true,
                );

                return [
                    'delivery_id' => $this->deliveries->enqueue( $feed, $event ),
                    'queued'      => true,
                ];
            }
        );
    }
}
