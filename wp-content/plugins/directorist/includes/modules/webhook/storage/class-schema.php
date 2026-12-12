<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Storage;

defined( 'ABSPATH' ) || exit();

final class Schema {
    private const INSTALL_OPTION = 'directorist_webhook_installed';

    private const VERSION = 3;

    public static function table( string $name ): string {
        global $wpdb;

        if ( ! in_array(
            $name,
            ['webhooks', 'webhook_deliveries', 'webhook_attempts', 'webhook_events'],
            true,
        )
        ) {
            throw new \InvalidArgumentException( 'Unknown webhook table.' );
        }
        return $wpdb->prefix . 'directorist_' . $name;
    }

    public static function ready(): bool {
        return self::VERSION <= (int) get_option( self::INSTALL_OPTION, 0 );
    }

    public static function needs_upgrade(): bool {
        $version = (int) get_option( self::INSTALL_OPTION, 0 );
        return $version > 0 && $version < self::VERSION;
    }

    public static function install(): bool {
        if ( self::ready() ) {
            return true;
        }
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();

        $feeds = self::table( 'webhooks' );

        $events = self::table( 'webhook_events' );

        $deliveries = self::table( 'webhook_deliveries' );

        $attempts = self::table( 'webhook_attempts' );

        dbDelta(
            "CREATE TABLE $feeds (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            enabled tinyint(1) NOT NULL DEFAULT 0,
            revision bigint(20) unsigned NOT NULL DEFAULT 1,
            secret varchar(128) NOT NULL,
            config longtext NOT NULL,
            created_at datetime(6) NOT NULL,
            updated_at datetime(6) NOT NULL,
            PRIMARY KEY  (id),
            KEY enabled (enabled)
        ) $charset;",
        );

        dbDelta(
            "CREATE TABLE $deliveries (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            delivery_id varchar(36) NOT NULL,
            event_id varchar(36) NOT NULL,
            event varchar(190) NOT NULL,
            feed_id bigint(20) unsigned NOT NULL,
            feed_revision bigint(20) unsigned NOT NULL,
            queue_generation bigint(20) unsigned NOT NULL DEFAULT 0,
            feed_name varchar(190) NOT NULL,
            entity_id varchar(100) NOT NULL DEFAULT '',
            is_test tinyint(1) NOT NULL DEFAULT 0,
            request longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempt_count int unsigned NOT NULL DEFAULT 0,
            cycle_attempts int unsigned NOT NULL DEFAULT 0,
            next_attempt_at datetime NOT NULL,
            lease_token varchar(36) NOT NULL DEFAULT '',
            lease_expires_at datetime DEFAULT NULL,
            response_code int NOT NULL DEFAULT 0,
            last_error text NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY delivery_id (delivery_id),
            UNIQUE KEY feed_event (feed_id,event_id),
            KEY due_work (status,next_attempt_at),
            KEY feed_history (feed_id,created_at),
            KEY history (created_at,status)
        ) $charset;",
        );

        dbDelta(
            "CREATE TABLE $attempts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            delivery_id bigint(20) unsigned NOT NULL,
            attempt int unsigned NOT NULL,
            response_code int NOT NULL DEFAULT 0,
            retry_after int unsigned NOT NULL DEFAULT 0,
            retryable tinyint(1) NOT NULL DEFAULT 1,
            duration decimal(10,3) NOT NULL DEFAULT 0,
            error text NOT NULL,
            excerpt text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY delivery_attempt (delivery_id,attempt)
        ) $charset;",
        );

        dbDelta(
            "CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id varchar(36) NOT NULL,
            snapshot longtext NOT NULL,
            queue_generation bigint(20) unsigned NOT NULL DEFAULT 0,
            resolved tinyint(1) NOT NULL DEFAULT 0,
            feed_cursor bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            failure_count int unsigned NOT NULL DEFAULT 0,
            next_attempt_at datetime NOT NULL,
            lease_token varchar(36) NOT NULL DEFAULT '',
            lease_expires_at datetime DEFAULT NULL,
            created_at datetime(6) NOT NULL,
            updated_at datetime(6) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_id (event_id),
            KEY due_events (status,next_attempt_at)
        ) $charset;",
        );

        $required = [
            $events     => ['id', 'event_id', 'snapshot', 'queue_generation', 'resolved', 'feed_cursor', 'status', 'failure_count', 'next_attempt_at', 'lease_token', 'lease_expires_at', 'created_at', 'updated_at'],
            $feeds      => [ 'id', 'name', 'enabled', 'revision', 'secret', 'config', 'created_at', 'updated_at' ],
            $deliveries => [ 'id', 'delivery_id', 'event_id', 'event', 'feed_id', 'feed_revision', 'queue_generation', 'feed_name', 'entity_id', 'is_test', 'request', 'status', 'attempt_count', 'cycle_attempts', 'next_attempt_at', 'lease_token', 'lease_expires_at', 'response_code', 'last_error', 'created_at', 'updated_at' ],
            $attempts   => [ 'id', 'delivery_id', 'attempt', 'response_code', 'retry_after', 'retryable', 'duration', 'error', 'excerpt', 'created_at' ],
        ];

        foreach ( $required as $table => $columns ) {
            $found = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );

            if ( array_diff( $columns, $found ?: [] ) ) {
                return false;
            }
            $indexes = $wpdb->get_results( "SHOW INDEX FROM `$table`", ARRAY_A );

            $names = array_column( $indexes ?: [], 'Key_name' );

            $expected = $table === $events ? ['event_id', 'due_events'] : ( $table === $deliveries
                    ? ['feed_event', 'due_work', 'delivery_id']
                    : ( $table === $attempts
                        ? ['delivery_attempt']
                        : ['enabled'] ) );

            if ( array_diff( $expected, $names ) ) {
                return false;
            }
        }
        foreach ( [$feeds, $events] as $precise_table ) {
            $types = array_column( $wpdb->get_results( "SHOW COLUMNS FROM `$precise_table`", ARRAY_A ) ?: [], 'Type', 'Field' );
            if ( 'datetime(6)' !== ( $types['created_at'] ?? '' ) || 'datetime(6)' !== ( $types['updated_at'] ?? '' ) ) {
                return false;
            }
        }
        update_option(
            self::INSTALL_OPTION,
            self::VERSION,
            false,
        );

        return true;
    }

    public static function uninstall(): void {
        global $wpdb;

        $tables = ['webhook_attempts', 'webhook_deliveries', 'webhook_events', 'webhooks'];

        foreach ( $tables as $name ) {
            $table = self::table( $name );

            $wpdb->query( "DROP TABLE IF EXISTS `$table`" );
        }
        delete_option( self::INSTALL_OPTION );

        delete_option( 'directorist_webhook_error' );
    }
}
