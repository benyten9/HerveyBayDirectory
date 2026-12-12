<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Storage;

use Directorist\Modules\Webhook\Data\Delivery_Result;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Attempt_Repository {
    public function record(
        int $delivery_id,
        int $attempt,
        Delivery_Result $result
    ): void {
        if ( ! Settings::history_enabled( true ) ) {
            return;
        }
        global $wpdb;

        $saved = $wpdb->insert(
            Schema::table( 'webhook_attempts' ), [
                'delivery_id'   => $delivery_id,
                'attempt'       => $attempt,
                'response_code' => $result->code,
                'retry_after'   => $result->retry_after,
                'retryable'     => (int) $result->retryable,
                'duration'      => $result->duration,
                'error'         => $result->error,
                'excerpt'       => $result->excerpt,
                'created_at'    => gmdate( 'Y-m-d H:i:s' ),
            ]
        );

        if ( false === $saved ) {
            throw new \RuntimeException( 'Unable to record webhook attempt.' );
        }
    }

    public function find( int $delivery_id, int $attempt ): ?array {
        global $wpdb;

        $table = Schema::table( 'webhook_attempts' );
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM $table WHERE delivery_id = %d AND attempt = %d", $delivery_id, $attempt ),
            ARRAY_A,
        );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Unable to read webhook attempt.' );
        }
        return $row;
    }

    public function for_delivery( int $id ): array {
        global $wpdb;

        $table = Schema::table( 'webhook_attempts' );

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, delivery_id, attempt, response_code, duration, error, excerpt, created_at FROM $table WHERE delivery_id = %d ORDER BY attempt DESC LIMIT 100",
                $id,
            ),
            ARRAY_A,
        ) ?:
            [];
    }
}
