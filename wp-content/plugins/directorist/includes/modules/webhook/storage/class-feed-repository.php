<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Storage;

use Directorist\Modules\Webhook\Data\Feed;

defined( 'ABSPATH' ) || exit();

final class Feed_Repository {
    public function find( int $id ): ?Feed {
        global $wpdb;

        $table = Schema::table( 'webhooks' );

        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ),
            ARRAY_A,
        );

        return $row ? new Feed( $row ) : null;
    }

    public function all( bool $enabled_only = false, int $page = 1 ): array {
        global $wpdb;

        $table = Schema::table( 'webhooks' );

        $where = $enabled_only ? 'WHERE enabled = 1' : '';

        // Internal dispatch scans all enabled feeds in bounded pages too.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table $where ORDER BY id DESC LIMIT 50 OFFSET %d",
                ( max( 1, $page ) - 1 ) * 50,
            ),
            ARRAY_A,
        );

        return array_map(
            static function ( array $row ): Feed {
                return new Feed( $row );
            },
            $rows ?: [],
        );
    }

    /** Only unchanged feed configurations that existed at event capture are eligible. */
    public function for_event( int $cursor, string $captured_at ): array {
        global $wpdb;
        $table = Schema::table( 'webhooks' );
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM $table WHERE enabled=1 AND id>%d AND updated_at<=%s ORDER BY id LIMIT 25",
                $cursor, $captured_at
            ), ARRAY_A
        );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Unable to load event feeds.' );
        }
        return array_map( static function ( array $row ): Feed { return new Feed( $row ); }, $rows ?: [] );
    }

    public function count(): int {
        global $wpdb;

        $table = Schema::table( 'webhooks' );

        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
    }

    public function save( Feed $feed ): Feed {
        global $wpdb;

        $table  = Schema::table( 'webhooks' );
        $config = wp_json_encode( $feed->config );
        if ( false === $config ) {
            throw new \InvalidArgumentException( 'Invalid webhook configuration JSON.' );
        }
        if ( $feed->id ) {
            $result = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE $table SET name=%s,enabled=%d,revision=%d,secret=%s,config=%s,updated_at=UTC_TIMESTAMP(6) WHERE id=%d AND revision=%d",
                    $feed->name, (int) $feed->enabled, $feed->revision, $feed->secret, $config, $feed->id, $feed->revision - 1
                )
            );
            if ( 0 === $result ) {
                throw new \RuntimeException( 'Webhook configuration changed. Reload before saving.', 409 );
            }
        } else {
            $result   = $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO $table (name,enabled,revision,secret,config,created_at,updated_at) VALUES (%s,%d,%d,%s,%s,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
                    $feed->name, (int) $feed->enabled, $feed->revision, $feed->secret, $config
                )
            );
            $feed->id = (int) $wpdb->insert_id;
        }
        if ( false === $result || ! $feed->id ) {
            throw new \RuntimeException( 'Unable to save webhook.' );
        }
        return $feed;
    }

    public function delete( int $id ): void {
        global $wpdb;

        if ( false === $wpdb->delete( Schema::table( 'webhooks' ), ['id' => $id] ) ) {
            throw new \RuntimeException( 'Unable to delete webhook.' );
        }
    }
}
