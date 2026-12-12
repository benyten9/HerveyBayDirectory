<?php
/** Durable, site-local inbox for asynchronous event preparation. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Storage;

use Directorist\Modules\Webhook\Data\Event;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Event_Repository {
    public function enqueue( Event $event, ?int $generation = null ): int {
        global $wpdb;
        $snapshot = wp_json_encode( $event->to_snapshot() );
        if ( false === $snapshot || strlen( $snapshot ) > 262144 ) {
            throw new \LengthException( 'Webhook event snapshot exceeds 256 KiB or contains invalid JSON.' );
        }
        $table = Schema::table( 'webhook_events' );
        $query = $wpdb->prepare(
            "INSERT INTO $table (event_id,snapshot,queue_generation,status,next_attempt_at,created_at,updated_at) VALUES (%s,%s,%d,'pending',UTC_TIMESTAMP(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            $event->id, $snapshot, $generation ?? Settings::active_generation() ?? 0
        );
        $result = $wpdb->query( $query );
        if ( false === $result ) {
            throw new \RuntimeException( 'Unable to persist webhook event.' );
        }
        return (int) $wpdb->insert_id;
    }

    public function claim(): ?array {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        $id = (int) $wpdb->get_var( "SELECT id FROM $table WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP() ORDER BY next_attempt_at,id LIMIT 1" );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Unable to read webhook event queue.' );
        }
        if ( ! $id ) {
            return null;
        }
        $token = wp_generate_uuid4();
        $query = $wpdb->prepare(
            "UPDATE $table SET status='processing',lease_token=%s,lease_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 120 SECOND),updated_at=UTC_TIMESTAMP(6) WHERE id=%d AND status='pending' AND next_attempt_at<=UTC_TIMESTAMP()",
            $token, $id
        );
        $claimed = $wpdb->query( $query );
        if ( false === $claimed ) {
            throw new \RuntimeException( 'Unable to claim webhook event.' );
        }
        if ( 1 !== $claimed ) {
            return null;
        }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d AND lease_token=%s", $id, $token ), ARRAY_A );
        if ( ! $row ) {
            throw new \RuntimeException( 'Unable to read claimed webhook event.' );
        }
        return $row;
    }

    /** Compare-and-swap prevents expired or cancelled workers from changing a job. */
    public function save( array $job, array $values ): bool {
        global $wpdb;
        $allowed = ['snapshot', 'resolved', 'feed_cursor', 'status', 'lease_token', 'lease_expires_at', 'next_attempt_at', 'failure_count'];
        $set = ['updated_at=UTC_TIMESTAMP(6)'];
        $arguments = [];
        foreach ( $values as $field => $value ) {
            if ( ! in_array( $field, $allowed, true ) ) {
                throw new \InvalidArgumentException( 'Invalid event checkpoint field.' );
            }
            if ( null === $value ) {
                $set[] = "`$field`=NULL";
            } else {
                $set[] = "`$field`=" . ( is_int( $value ) ? '%d' : '%s' );
                $arguments[] = $value;
            }
        }
        $table = Schema::table( 'webhook_events' );
        $assignments = implode( ',', $set );
        $arguments[] = (int) $job['id'];
        $arguments[] = $job['lease_token'];
        $query = $wpdb->prepare(
            "UPDATE $table SET $assignments WHERE id=%d AND status='processing' AND lease_token=%s AND lease_expires_at>=UTC_TIMESTAMP()",
            $arguments
        );
        $updated = $wpdb->query( $query );
        if ( false === $updated ) {
            throw new \RuntimeException( 'Unable to checkpoint webhook event.' );
        }
        return 1 === $updated;
    }

    public function renew( array $job ): bool {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        $query = $wpdb->prepare(
            "UPDATE $table SET lease_expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 120 SECOND),updated_at=UTC_TIMESTAMP(6) WHERE id=%d AND status='processing' AND lease_token=%s AND lease_expires_at>=UTC_TIMESTAMP()",
            (int) $job['id'], $job['lease_token']
        );
        $updated = $wpdb->query( $query );
        if ( false === $updated ) {
            throw new \RuntimeException( 'Unable to renew webhook event lease.' );
        }
        return 1 === $updated;
    }

    public function release( array $job, string $status = 'pending', int $delay = 0, ?int $failures = null ): void {
        $values = [
            'status' => $status, 'lease_token' => '', 'lease_expires_at' => null,
            'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
        ];
        if ( null !== $failures ) {
            $values['failure_count'] = $failures;
        }
        $this->save( $job, $values );
    }

    public function recover(): void {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        // Fan-out is idempotent. Four interrupted preparations become a visible failure.
        if ( false === $wpdb->query(
            "UPDATE $table SET status=IF(failure_count>=3,'failed','pending'),failure_count=failure_count+1,lease_token='',lease_expires_at=NULL,next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND),updated_at=UTC_TIMESTAMP(6) WHERE status='processing' AND lease_expires_at<UTC_TIMESTAMP()"
        ) ) {
            throw new \RuntimeException( 'Unable to recover webhook events.' );
        }
    }

    public function cancel( ?int $before_generation = null ): void {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        $where = "status IN ('pending','processing')";
        if ( null !== $before_generation ) {
            $where .= $wpdb->prepare( ' AND queue_generation<%d', $before_generation );
        }
        if ( false === $wpdb->query( "UPDATE $table SET status='cancelled',updated_at=UTC_TIMESTAMP(6) WHERE $where" ) ) {
            throw new \RuntimeException( 'Unable to cancel webhook events.' );
        }
    }

    public function overdue(): bool {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        return (bool) $wpdb->get_var( "SELECT id FROM $table WHERE status='failed' OR (status='pending' AND next_attempt_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)) LIMIT 1" );
    }

    public function prune( bool $immediate = false ): int {
        global $wpdb;
        $table = Schema::table( 'webhook_events' );
        $age = $immediate ? '' : ' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)';
        $deleted = $wpdb->query( "DELETE FROM $table WHERE status IN ('completed','failed','cancelled') $age LIMIT 500" );
        if ( false === $deleted ) {
            throw new \RuntimeException( 'Unable to remove completed webhook events.' );
        }
        return (int) $deleted;
    }
}
