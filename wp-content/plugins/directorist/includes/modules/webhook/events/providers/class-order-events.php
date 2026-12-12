<?php
/** Current order repository events. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events\Providers;

use Directorist\Modules\Webhook\Contracts\Event_Provider;
use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Events\Event_Dispatcher;
use Directorist\Modules\Webhook\Events\Event_Collector;
use Directorist\Modules\Webhook\Events\Exports\Order_Export;
use Directorist\Modules\Webhook\Events\Exports\Author_Export;

defined( 'ABSPATH' ) || exit();

final class Order_Events implements Event_Provider {
    private Event_Collector $collector;

    private Listing_Events $listings;

    private Event_Dispatcher $dispatcher;

    public function __construct( Event_Collector $collector, Listing_Events $listings ) {
        $this->collector = $collector;
        $this->listings = $listings;
    }

    public function register_events( Event_Registry $registry ): void {
        foreach ( ['created', 'updated', 'status_changed'] as $kind ) {
            $name = 'order.' . $kind;
            $registry->register( $name, sprintf( __( 'Order %s', 'directorist' ), str_replace( '_', ' ', $kind ) ), [] );
            $this->listings->register_author( $registry, $name );
            $registry->register_group(
                $name, 'order', __( 'Orders', 'directorist' ), static function (): array {
                    return Order_Export::catalogue();
                }, ['id' => 123, 'user_id' => 1, 'listing_id' => 123, 'status' => 'pending', 'amount' => '25.00', 'currency' => 'USD']
            );
        }
    }

    public function register_hooks( Event_Dispatcher $dispatcher ): void {
        $this->dispatcher = $dispatcher;
        add_action(
            'directorist_before_order_update', function ( \Directorist\Utils\DTO $dto ): void {
                $this->watch( (int) $dto->get_id() );
            }, 1
        );
        add_action(
            'directorist_after_order_create', function ( \Directorist\Utils\DTO $dto ): void {
                $this->watch( (int) $dto->get_id(), true );
            }, 99
        );
        add_action(
            'directorist_order_before_silent_update', function ( \Directorist\Utils\DTO $dto ): void {
                $this->watch( (int) $dto->get_id() );
            }, 1
        );
    }

    private function watch( int $id, bool $created = false ): void {
        if ( ! $this->dispatcher->enabled() ) {
            return;
        }
        $this->collector->watch(
            'order', (string) $id, function () use ( $id ): ?array {
                return $this->snapshot( $id );
            }, $created ? null : $this->snapshot( $id ), false, function ( array $snapshot ): ?int {
                return $this->listings->directory_id( (int) ( $snapshot['order']['listing_id'] ?? 0 ) );
            }
        );
    }

    public function snapshot( int $id ): ?array {
        global $wpdb;
        $table = $wpdb->prefix . 'directorist_orders';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $id ), ARRAY_A );
        if ( ! $row ) {
            return null;
        }
        $listing = ! empty( $row['listing_id'] ) ? get_post( (int) $row['listing_id'] ) : null;
        $author = $listing && 'at_biz_dir' === $listing->post_type ? Author_Export::snapshot( (int) $listing->post_author ) : null;
        return [ 'order' => Order_Export::snapshot( $row ), 'author' => $author ];
    }
}
