<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Storage;

use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Retention {
    public static function schedule_cleanup( int $delay = 0 ): void {
        if ( ! wp_next_scheduled( 'directorist_webhook_cleanup' ) ) {
            wp_schedule_single_event( time() + $delay, 'directorist_webhook_cleanup' );
        }
    }

    /** Remove unrecorded work, keeping markers while an event could still replay fan-out. */
    public function discard(): void {
        if ( ! Schema::ready() ) {
            return;
        }
        global $wpdb;
        try {
            $removed = 0;
            if ( ! Settings::history_enabled( true ) ) {
                $removed = ( new Event_Repository() )->prune( true );
            }
            $deliveries = Schema::table( 'webhook_deliveries' );
            $attempts = Schema::table( 'webhook_attempts' );
            $events = Schema::table( 'webhook_events' );
            $eligible = "d.status='discarded' AND (d.lease_expires_at IS NULL OR d.lease_expires_at<UTC_TIMESTAMP()) AND e.id IS NULL";
            $join = "LEFT JOIN $events e ON e.event_id=d.event_id AND e.status IN ('pending','processing')";
            $ids = $wpdb->get_col( "SELECT d.id FROM $deliveries d $join WHERE $eligible LIMIT 500" );
            if ( $wpdb->last_error ) {
                throw new \RuntimeException( 'Unable to read unrecorded webhook work.' );
            }
            if ( $ids ) {
                $list = implode( ',', array_map( 'intval', $ids ) );
                if ( false === $wpdb->query( "DELETE d,a FROM $deliveries d LEFT JOIN $attempts a ON a.delivery_id=d.id $join WHERE d.id IN ($list) AND $eligible" ) ) {
                    throw new \RuntimeException( 'Unable to remove unrecorded webhook work.' );
                }
            }
            if ( 500 === count( $ids ) || 500 === $removed ) {
                self::schedule_cleanup( 1 );
            } elseif ( $wpdb->get_var( "SELECT id FROM $deliveries WHERE status='discarded' LIMIT 1" ) ) {
                self::schedule_cleanup( 120 );
            }
        } catch ( \Throwable $error ) {
            $this->report_failure();
            self::schedule_cleanup( 60 );
        }
    }

    private function report_failure(): void {
        update_option( 'directorist_webhook_error', [ 'time' => time(), 'message' => __( 'Webhook queue or history data could not be cleaned up. Check database availability.', 'directorist' ) ], false );
    }

    public function run(): void {
        global $wpdb;

        if ( ! Schema::ready() ) {
            return;
        }
        $this->discard();
        try {
            $removed = ( new Event_Repository() )->prune();
        } catch ( \Throwable $error ) {
            $this->report_failure();
            self::schedule_cleanup( 60 );
            return;
        }
        if ( 500 === $removed ) {
            self::schedule_cleanup( 1 );
        }

        $deliveries = Schema::table( 'webhook_deliveries' );

        $attempts = Schema::table( 'webhook_attempts' );

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id FROM $deliveries WHERE status IN ('succeeded','failed','cancelled') AND updated_at < %s LIMIT 500",
                gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
            ),
        );

        if ( $wpdb->last_error ) {
            $this->report_failure();
            self::schedule_cleanup( 60 );
            return;
        }
        if ( ! $ids ) {
            return;
        }
        $list = implode( ',', array_map( 'intval', $ids ) );

        // One statement keeps concurrent manual retries from losing their attempt history.
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE d,a FROM $deliveries d LEFT JOIN $attempts a ON a.delivery_id=d.id WHERE d.id IN ($list) AND d.status IN ('succeeded','failed','cancelled') AND d.updated_at < %s",
                gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
            ),
        );
        if ( false === $deleted ) {
            $this->report_failure();
            self::schedule_cleanup( 60 );
        } elseif ( 500 === count( $ids ) ) {
            self::schedule_cleanup( 1 );
        }
    }
}
