<?php
/** Durable delivery creation. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Delivery;

use Directorist\Modules\Webhook\Data\Event;
use Directorist\Modules\Webhook\Data\Feed;
use Directorist\Modules\Webhook\Payload\Payload_Builder;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Security\Url_Validator;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Delivery_Service {
    private Delivery_Repository $repository;

    private Payload_Builder $payloads;

    public function __construct(
        Delivery_Repository $repository,
        Payload_Builder $payloads
    ) {
        $this->repository = $repository;
        $this->payloads   = $payloads;
    }

    public function enqueue( Feed $feed, Event $event, ?int $generation = null ): int {
        $existing = $this->repository->find_by_event( $feed->id, $event->id );
        if ( $existing ) {
            return $existing->id();
        }
        $generation = $generation ?? Settings::active_generation( true );
        if ( null === $generation ) {
            throw new \RuntimeException( 'Webhooks are disabled.', 403 );
        }
        $request = [
            'url'         => $feed->config['url'],
            'method'      => $feed->config['method'],
            'format'      => $feed->config['format'],
            'occurred_at' => $event->occurred_at,
            'headers'     => $feed->config['headers'],
            'body'        => '',
            'payload'     => [],
            'prepared'    => false,
        ];
        $status  = 'pending';
        $error   = '';
        try {
            $request['payload'] = $this->payloads->build( $feed, $event );
            if ( 'GET' === $request['method'] ) {
                $query           = http_build_query(
                    $request['payload'],
                    '',
                    '&',
                    PHP_QUERY_RFC3986,
                );
                $request['url'] .=
                    ( false === strpos( $request['url'], '?' ) ? '?' : '&' ) . $query;
                if ( strlen( $request['url'] ) > 8192 ) {
                    throw new \LengthException( 'GET URL exceeds 8 KiB.' );
                }
            } else {
                $request['body'] =
                    'json' === $request['format']
                        ? wp_json_encode( $request['payload'] )
                        : http_build_query(
                            $request['payload'],
                            '',
                            '&',
                            PHP_QUERY_RFC3986,
                        );
            }
            if ( strlen( $request['body'] ) > 262144 ) {
                throw new \LengthException(
                    'Serialized payload exceeds 256 KiB.',
                );
            }
            $request['url'] = Url_Validator::normalize( $request['url'] );
            if ( strlen( $request['url'] ) > 8192 ) {
                throw new \LengthException( 'URL exceeds 8 KiB.' ); }
            $request['prepared'] = true;
        } catch ( \Throwable $failure ) {
            $status = 'failed';
            // Invalid extension output must leave a visible failed delivery, without logging secrets.
            $error              =
                'Payload could not be prepared. Check payload mappings, extension filter return types, and the 256 KiB body / 8 KiB GET URL limits.';
            $request['body']    = '';
            $request['payload'] = [];
            $request['url']     = $feed->config['url'];
        }
        $domain = explode( '.', $event->name )[0];
        $entity_id = $event->data[$domain]['id'] ?? null;
        $id = $this->repository->insert(
            [
                'delivery_id'   => wp_generate_uuid4(),
                'event_id'      => $event->id,
                'event'         => $event->name,
                'feed_id'       => $feed->id,
                'feed_revision' => $feed->revision,
                'queue_generation' => $generation,
                'feed_name'     => $feed->name,
                'entity_id'     =>
                null === $entity_id ? '' : $domain . ':' . (string) $entity_id,
                'is_test'       => (int) $event->is_test,
                'status'        => $status,
                'last_error'    => $error,
                'request'       => $request,
            ]
        );
        if ( 'failed' === $status ) {
            throw new \InvalidArgumentException( $error );
        }
        if ( 'pending' === $status ) {
            self::schedule();
        }
        return $id;
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( 'directorist_webhook_process' ) ) {
            wp_schedule_single_event( time(), 'directorist_webhook_process' );
        }
    }
}
