<?php
/** Prepare one immutable event for one eligible feed. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events;

use Directorist\Modules\Webhook\Data\Event;
use Directorist\Modules\Webhook\Data\Feed;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;

defined( 'ABSPATH' ) || exit();

final class Event_Router {
    private Delivery_Service $deliveries;

    private Delivery_Repository $repository;

    public function __construct( Delivery_Service $deliveries, Delivery_Repository $repository ) {
        $this->deliveries = $deliveries;
        $this->repository = $repository;
    }

    public function route( Event $event, Feed $feed, ?int $generation = null ): void {
        // An extension modifying its event argument must not affect another feed.
        $event = clone $event;
        if ( ! in_array( $event->name, $feed->config['events'], true ) ||
            ( $feed->config['directories'] && ! in_array( $event->directory_id, $feed->config['directories'], true ) ) ||
            $this->repository->find_by_event( $feed->id, $event->id )
        ) {
            return;
        }
        try {
            $allowed = apply_filters( 'directorist_webhook_should_deliver', true, $event, $feed );
        } catch ( \Throwable $error ) {
            throw new \InvalidArgumentException( 'An extension rejected webhook preparation.', 0, $error );
        }
        if ( ! is_bool( $allowed ) ) {
            throw new \InvalidArgumentException( 'Webhook delivery filter must return a boolean.' );
        }
        if ( $allowed ) {
            $this->deliveries->enqueue( $feed, $event, $generation );
        }
    }
}
