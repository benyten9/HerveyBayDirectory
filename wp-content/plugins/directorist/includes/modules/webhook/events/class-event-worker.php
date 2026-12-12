<?php
/** Bounded background preparation with resumable, leased event fan-out. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events;

use Directorist\Modules\Webhook\Data\Event;
use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Storage\Event_Repository;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;

defined( 'ABSPATH' ) || exit();

final class Event_Worker {
    private Event_Registry $registry;

    private Event_Repository $events;

    private Feed_Repository $feeds;

    private Event_Router $router;

    private Event_Dispatcher $dispatcher;

    public function __construct( Event_Registry $registry, Event_Repository $events, Feed_Repository $feeds, Event_Router $router, Event_Dispatcher $dispatcher ) {
        $this->registry   = $registry;
        $this->events     = $events;
        $this->feeds      = $feeds;
        $this->router     = $router;
        $this->dispatcher = $dispatcher;
    }

    public function run(): void {
        if ( ! Schema::ready() ) {
            return;
        }
        try {
            $this->events->recover();
            if ( ! Settings::enabled( true ) ) {
                return;
            }
            $start     = microtime( true );
            $processed = 0;
            for ( $count = 0; $count < 10 && $processed < 25 && microtime( true ) - $start < 20; ++$count ) {
                $job = $this->events->claim();
                if ( ! $job ) {
                    break;
                }
                try {
                    $generation = (int) $job['queue_generation'];
                    if ( $generation !== Settings::active_generation( true ) ) {
                        $this->events->release( $job, 'cancelled' );
                        continue;
                    }
                    $snapshot = json_decode( $job['snapshot'], true );
                    if ( ! is_array( $snapshot ) ) {
                        throw new \InvalidArgumentException( 'Invalid stored webhook event.' );
                    }
                    $event = Event::from_array( $snapshot );
                    if ( ! $job['resolved'] ) {
                        $event->data = $this->registry->export_data( $event->name, $event->data );
                        $serialized  = wp_json_encode( $event->to_snapshot() );
                        if ( false === $serialized || strlen( $serialized ) > 262144 ) {
                            throw new \InvalidArgumentException( 'Resolved event exceeds its size limit.' );
                        }
                        if ( ! $this->events->save( $job, [ 'snapshot' => $serialized, 'resolved' => 1 ] ) ) {
                            continue;
                        }
                    }
                    try {
                        // Observers receive captured data and must tolerate job recovery.
                        do_action( 'directorist_webhook_event_prepared', clone $event );
                    } catch ( \Throwable $observer_error ) {
                        $this->dispatcher->report( $observer_error );
                    }
                    $feeds = $this->feeds->for_event( (int) $job['feed_cursor'], $job['created_at'] );
                    foreach ( $feeds as $feed ) {
                        if ( $processed >= 25 || microtime( true ) - $start >= 20 ) {
                            break;
                        }
                        if ( $generation !== Settings::active_generation( true ) ) {
                            $this->events->release( $job, 'cancelled' );
                            continue 2;
                        }
                        if ( ! $this->events->renew( $job ) ) {
                            break;
                        }
                        try {
                            $this->router->route( $event, $feed, $generation );
                        } catch ( \InvalidArgumentException $error ) {
                            // An invalid feed/filter must not prevent other feeds from being prepared.
                            $this->dispatcher->report( $error );
                        }
                        $job['feed_cursor'] = $feed->id;
                        ++$processed;
                        if ( ! $this->events->save( $job, [ 'feed_cursor' => $feed->id ] ) ) {
                            break;
                        }
                    }
                    $remaining = $this->feeds->for_event( (int) $job['feed_cursor'], $job['created_at'] );
                    $this->events->release( $job, $remaining ? 'pending' : 'completed' );
                } catch ( \Throwable $error ) {
                    $this->dispatcher->report( $error );
                    $failures = (int) $job['failure_count'] + 1;
                    $delays   = [ 1 => 60, 2 => 300, 3 => 1800 ];
                    $terminal = $error instanceof \InvalidArgumentException || $failures >= 4;
                    $this->events->release( $job, $terminal ? 'failed' : 'pending', $delays[$failures] ?? 0, $failures );
                }
            }
            if ( $processed >= 25 || $count >= 10 || microtime( true ) - $start >= 20 ) {
                Delivery_Service::schedule();
            }
        } catch ( \Throwable $error ) {
            $this->dispatcher->report( $error );
        }
    }
}
