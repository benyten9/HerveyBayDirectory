<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Storage;

use Directorist\Modules\Webhook\Data\Delivery;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Delivery_Repository {
    public function find( int $id ): ?Delivery {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ),
            ARRAY_A,
        );

        return $row ? new Delivery( $row ) : null;
    }

    public function find_by_event( int $feed_id, string $event_id ): ?Delivery {
        global $wpdb;
        $table = Schema::table( 'webhook_deliveries' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE feed_id=%d AND event_id=%s", $feed_id, $event_id ), ARRAY_A );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Unable to look up webhook delivery.' );
        }
        return $row ? new Delivery( $row ) : null;
    }

    public function insert( array $row ): int {
        global $wpdb;

        $now = gmdate( 'Y-m-d H:i:s' );

        $row += [
            'status'          => 'pending',
            'last_error'      => '',
            'queue_generation' => Settings::active_generation() ?? 0,
            'next_attempt_at' => $now,
            'created_at'      => $now,
            'updated_at'      => $now,
        ];

        if ( 'failed' === $row['status'] && ! Settings::history_enabled( true ) ) {
            $row['status'] = 'discarded';
            $row['last_error'] = '';
            $row['request'] = [];
            Retention::schedule_cleanup();
        }
        $row['request'] = wp_json_encode( $row['request'] );

        $allowed = ['delivery_id', 'event_id', 'event', 'feed_id', 'feed_revision', 'queue_generation', 'feed_name', 'entity_id', 'is_test', 'status', 'last_error', 'request', 'next_attempt_at', 'created_at', 'updated_at'];
        if ( array_diff( array_keys( $row ), $allowed ) ) {
            throw new \InvalidArgumentException( 'Invalid delivery columns.' );
        }
        $columns      = array_keys( $row );
        $formats      = array_map( static function ( $value ): string { return is_int( $value ) ? '%d' : '%s'; }, array_values( $row ) );
        $table        = Schema::table( 'webhook_deliveries' );
        $names        = '`' . implode( '`,`', $columns ) . '`';
        $placeholders = implode( ',', $formats );
        // A replay keeps the first request snapshot and its stable delivery identity.
        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO $table ($names) VALUES ($placeholders) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
                array_values( $row )
            )
        );
        if ( false === $result ) {
            throw new \RuntimeException( 'Unable to queue webhook delivery.' );
        }
        return (int) $wpdb->insert_id;
    }

    public function claim(): ?Delivery {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $now = gmdate( 'Y-m-d H:i:s' );

        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM $table WHERE status IN ('pending','retrying') AND next_attempt_at <= %s ORDER BY next_attempt_at,id LIMIT 1",
                $now,
            ),
        );

        if ( ! $id ) {
            return null;
        }
        $token = wp_generate_uuid4();

        $claimed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table SET status='processing', lease_token=%s, lease_expires_at=%s, attempt_count=attempt_count+1, cycle_attempts=cycle_attempts+1, updated_at=%s WHERE id=%d AND status IN ('pending','retrying') AND next_attempt_at <= %s",
                $token,
                gmdate( 'Y-m-d H:i:s', time() + 120 ),
                $now,
                $id,
                $now,
            ),
        );

        return 1 === $claimed ? $this->find( $id ) : null;
    }

    public function finish( Delivery $delivery, array $values ): void {
        global $wpdb;
        if ( ! Settings::history_enabled( true ) ) {
            $values['last_error'] = '';
            $values['response_code'] = 0;
            if ( in_array( $values['status'] ?? '', ['succeeded', 'failed', 'cancelled'], true ) ) {
                $values = $this->discard_result( $values );
            }
        }
        $values += [ 'lease_token' => '', 'lease_expires_at' => null, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
        $where   = [ 'id' => $delivery->id(), 'status' => 'processing', 'lease_token' => $delivery->row['lease_token'] ];
        $updated = $wpdb->update( Schema::table( 'webhook_deliveries' ), $values, $where );
        // Cancellation cannot recall a transmitted request. Preserve a confirmed success.
        if ( 0 === $updated && in_array( $values['status'] ?? '', ['succeeded', 'discarded'], true ) ) {
            $where['status'] = 'cancelled';
            $updated         = $wpdb->update( Schema::table( 'webhook_deliveries' ), $values, $where );
        }
        // A concurrent cancellation with history off must not become retained history.
        if ( 0 === $updated ) {
            $where['status'] = 'discarded';
            $updated = $wpdb->update( Schema::table( 'webhook_deliveries' ), $this->discard_result( $values ), $where );
        }
        if ( false === $updated ) {
            throw new \RuntimeException( 'Unable to finalize webhook delivery.' );
        }
    }

    /** Keep only an idempotency marker until event fan-out has checkpointed. */
    private function discard_result( array $values ): array {
        Retention::schedule_cleanup();
        return array_replace( $values, [ 'status' => 'discarded', 'request' => '[]', 'last_error' => '', 'response_code' => 0 ] );
    }

    public function claim_expired( Delivery $delivery ): ?Delivery {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $token = wp_generate_uuid4();

        $claimed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE $table SET lease_token=%s, lease_expires_at=%s WHERE id=%d AND status='processing' AND lease_token=%s AND lease_expires_at < %s",
                $token,
                gmdate( 'Y-m-d H:i:s', time() + 120 ),
                $delivery->id(),
                $delivery->row['lease_token'],
                gmdate( 'Y-m-d H:i:s' ),
            ),
        );

        return 1 === $claimed ? $this->find( $delivery->id() ) : null;
    }

    public function expired(): array {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table WHERE status='processing' AND lease_expires_at < %s LIMIT 20",
                gmdate( 'Y-m-d H:i:s' ),
            ),
            ARRAY_A,
        );

        return array_map(
            static function ( array $row ): Delivery {
                return new Delivery( $row );
            },
            $rows ?: [],
        );
    }

    public function cancel(
        ?int $feed_id = null,
        ?int $keep_revision = null,
        ?int $before_generation = null
    ): void {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $where = "status IN ('pending','retrying','processing')";

        if ( null !== $feed_id ) {
            $where .= $wpdb->prepare( ' AND feed_id=%d', $feed_id );
        }
        if ( null !== $keep_revision ) {
            // A newer save may already have queued deliveries before this cleanup runs.
            $where .= $wpdb->prepare( ' AND feed_revision<%d', $keep_revision );
        }
        if ( null !== $before_generation ) {
            $where .= $wpdb->prepare( ' AND queue_generation<%d', $before_generation );
        }
        $status = Settings::history_enabled( true ) ? 'cancelled' : 'discarded';
        $details = 'discarded' === $status ? ", request='[]', last_error='', response_code=0" : '';
        $updated = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status=%s $details, updated_at=UTC_TIMESTAMP() WHERE $where", $status ) );
        if ( false === $updated ) {
            throw new \RuntimeException( 'Unable to cancel webhook deliveries.' );
        }
        if ( $updated && 'discarded' === $status ) {
            Retention::schedule_cleanup();
        }
    }

    public function retry( Delivery $delivery ): bool {
        global $wpdb;

        $generation = Settings::active_generation( true );
        if ( null === $generation ) {
            return false;
        }

        return 1 ===
            $wpdb->update(
                Schema::table( 'webhook_deliveries' ),
                [
                    'status'          => 'pending',
                    'queue_generation' => $generation,
                    'cycle_attempts'  => 0,
                    'next_attempt_at' => gmdate( 'Y-m-d H:i:s' ),
                    'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
                ],
                ['id' => $delivery->id(), 'status' => 'failed'],
            );
    }

    public function search( array $filters ): array {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        $where = "status<>'discarded'";

        $filter_formats = [
            'feed_id' => '%d',
            'event'   => '%s',
            'status'  => '%s',
            'is_test' => '%d',
        ];

        foreach ( $filter_formats as $key => $format ) {
            if ( isset( $filters[$key] ) && '' !== $filters[$key] ) {
                $where .= $wpdb->prepare( " AND `$key`=$format", $filters[$key] );
            }
        }
        foreach ( ['after' => '>=', 'before' => '<='] as $key => $operator ) {
            if ( ! empty( $filters[$key] ) ) {
                if ( ! preg_match(
                    '/^\d{4}-\d{2}-\d{2}$/',
                    (string) $filters[$key],
                )
                ) {
                    throw new \InvalidArgumentException(
                        'Dates must use YYYY-MM-DD.',
                    );
                }
                $where .= $wpdb->prepare(
                    " AND created_at $operator %s",
                    $filters[$key] . ( 'before' === $key ? ' 23:59:59' : ' 00:00:00' ),
                );
            }
        }
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $table WHERE $where",
        );

        $offset = ( max( 1, (int) ( $filters['page'] ?? 1 ) ) - 1 ) * 25;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT 25 OFFSET %d",
                $offset,
            ),
            ARRAY_A,
        );

        return [
            'items' => array_map(
                static function ( array $row ): Delivery {
                    return new Delivery( $row );
                },
                $rows ?: [],
            ),
            'total' => $total,
        ];
    }

    public function overdue(): bool {
        global $wpdb;

        $table = Schema::table( 'webhook_deliveries' );

        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM $table WHERE status IN ('pending','retrying') AND next_attempt_at < %s LIMIT 1",
                gmdate( 'Y-m-d H:i:s', time() - 600 ),
            ),
        );
    }
}
