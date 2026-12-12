<?php
/** Settings registration and lifecycle. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Settings;

use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Storage\Event_Repository;
use Directorist\Modules\Webhook\Storage\Retention;

defined( 'ABSPATH' ) || exit;

final class Settings {
    public const KEY = 'directorist_enable_webhooks';

    public const HISTORY_KEY = 'directorist_webhook_delivery_history';

    private const OPTION = 'atbdp_option';

    private const GENERATION_KEY = 'directorist_webhook_queue_generation';

    private static $option_snapshots = [];

    public static function enabled( bool $fresh = false ): bool {
        return null !== self::active_generation( $fresh );
    }

    public static function history_enabled( bool $fresh = false ): bool {
        $options = self::options( $fresh );
        return filter_var( $options[ self::HISTORY_KEY ] ?? true, FILTER_VALIDATE_BOOLEAN );
    }

    public static function active_generation( bool $fresh = false ): ?int {
        $options = self::options( $fresh );
        return self::enabled_in( $options ) ? (int) ( $options[ self::GENERATION_KEY ] ?? 0 ) : null;
    }

    private static function options( bool $fresh ): array {
        if ( ! $fresh ) {
            return (array) get_option( self::OPTION, [] );
        }
        // A worker must see changes made by another request, rather than its option cache.
        global $wpdb;
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::OPTION ) );
        if ( $wpdb->last_error ) {
            throw new Settings_Read_Exception( 'Unable to read webhook settings.' );
        }
        return (array) maybe_unserialize( $value );
    }

    private static function enabled_in( array $options ): bool {
        return filter_var( $options[ self::KEY ] ?? false, FILTER_VALIDATE_BOOLEAN );
    }

    public function register(): void {
        add_filter( 'atbdp_listing_type_settings_field_list', [ $this, 'fields' ] );
        // Append to Other Features after the MCP menu is registered at priority 100.
        add_filter( 'atbdp_listing_type_settings_layout', [ $this, 'layout' ], 110 );
        add_filter( 'directorist_validate_settings', [ $this, 'validate_save' ], 20, 2 );
        add_filter( 'sanitize_option_atbdp_option', [ $this, 'capture_option_snapshot' ] );
        add_filter( 'pre_update_option_atbdp_option', [ $this, 'validate' ], 10, 2 );
        add_action( 'update_option', [ $this, 'guard_option_write' ], PHP_INT_MAX, 3 );
        add_action( 'update_option_atbdp_option', [ $this, 'changed' ], 10, 2 );
        add_action( 'add_option_atbdp_option', [ $this, 'added' ] );
        add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
    }

    public function added(): void {
        $this->changed( [], get_option( self::OPTION, [] ) );
    }

    /** WordPress reads the old option immediately after sanitizing an update. */
    public function capture_option_snapshot( $value ) {
        if ( ! has_filter( 'option_atbdp_option' ) ) {
            return $value;
        }

        $stored = null;
        $capture = static function ( $options ) use ( &$stored ) {
            $stored = $options;
            return $options;
        };
        $remember = static function ( $options ) use ( &$stored, $capture, &$remember ) {
            remove_filter( 'option_atbdp_option', $capture, PHP_INT_MIN );
            remove_filter( 'option_atbdp_option', $remember, PHP_INT_MAX );
            if ( is_array( $stored ) ) {
                self::$option_snapshots[ maybe_serialize( $options ) ] = $stored;
            }
            return $options;
        };
        add_filter( 'option_atbdp_option', $capture, PHP_INT_MIN );
        add_filter( 'option_atbdp_option', $remember, PHP_INT_MAX );
        return $value;
    }

    private static function option_snapshot( array $options ): array {
        return self::$option_snapshots[ maybe_serialize( $options ) ] ?? $options;
    }

    /**
     * A stale option snapshot must never overwrite a newer queue generation.
     * Guard the WordPress write itself so option filters, caching, and post-save hooks still run normally.
     */
    public function guard_option_write( string $option, $old, $new ): void {
        if ( self::OPTION !== $option || ! is_array( $old ) ) {
            return;
        }

        global $wpdb;
        $snapshot   = maybe_serialize( self::option_snapshot( $old ) );
        $alloptions = wp_cache_get( 'alloptions', 'options' );
        $stored     = $alloptions[ self::OPTION ] ?? wp_cache_get( self::OPTION, 'options' );
        // An older PHP version may have serialized the same values differently.
        if ( is_string( $stored ) && maybe_serialize( maybe_unserialize( $stored ) ) === $snapshot ) {
            $snapshot = $stored;
        }
        $prefix = $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s", maybe_serialize( $new ) );
        $where  = $wpdb->prepare( ' WHERE `option_name` = %s', $option );
        $match  = $wpdb->prepare( ' AND BINARY `option_value` = %s', $snapshot );
        // Run before wpdb removes placeholder escapes, and match only this option update.
        $guard = static function ( $query ) use ( $prefix, $where, $match, &$guard ) {
            if ( 0 !== strpos( $query, $prefix ) || substr( $query, -strlen( $where ) ) !== $where ) {
                return $query;
            }
            remove_filter( 'query', $guard, -1 );
            return $query . $match;
        };
        add_filter( 'query', $guard, -1 );
    }

    /** @return true|\WP_Error */
    public static function save_options( callable $prepare ) {
        global $wpdb;
        for ( $attempt = 0; $attempt < 3; ++$attempt ) {
            $current = self::options( false );
            $new     = $prepare( $current );
            if ( is_wp_error( $new ) ) {
                return $new;
            }
            // A shared object cache can change between preparing the batch and WordPress reading the option.
            $snapshot    = maybe_serialize( $current );
            $needs_write = false;
            $check_snapshot = static function ( $value, $option, $old ) use ( $snapshot, &$needs_write, &$check_snapshot ) {
                if ( self::OPTION !== $option ) {
                    return $value;
                }
                remove_filter( 'pre_update_option', $check_snapshot, PHP_INT_MAX );
                // WordPress passes false for a missing option; the settings reader defaults to an empty array.
                $previous      = false === $old ? [] : (array) $old;
                $same_snapshot = maybe_serialize( $previous ) === $snapshot;
                $needs_write   = ! $same_snapshot || maybe_serialize( $value ) !== maybe_serialize( $old );
                return $same_snapshot ? $value : $old;
            };
            add_filter( 'pre_update_option', $check_snapshot, PHP_INT_MAX, 3 );
            try {
                $updated = update_option( self::OPTION, $new );
            } finally {
                remove_filter( 'pre_update_option', $check_snapshot, PHP_INT_MAX );
            }
            if ( $updated ) {
                return true;
            }
            if ( $wpdb->last_error ) {
                break;
            }
            try {
                if ( ! $needs_write && maybe_serialize( self::options( true ) ) === maybe_serialize( self::option_snapshot( $current ) ) ) {
                    return true; // WordPress also returns false when there is nothing to write.
                }
            } catch ( Settings_Read_Exception $error ) {
                break;
            }

            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( self::OPTION, 'options' );
        }

        return new \WP_Error(
            'directorist_settings_save_failed',
            __( 'Settings could not be saved. Please try again.', 'directorist' )
        );
    }

    public function cron_schedules( array $schedules ): array {
        $schedules['directorist_webhook_minute'] = [
            'interval' => 60,
            'display'  => __( 'Every minute (Directorist webhooks)', 'directorist' ),
        ];
        return $schedules;
    }

    public function fields( array $fields ): array {
        $fields[ self::KEY ] = [
            'type'        => 'toggle',
            'label'       => __( 'Enable Webhooks', 'directorist' ),
            'value'       => false,
            'description' => __( 'Send listing, order, and review events to external services. Disabling cancels unsent deliveries and retains configuration and history.', 'directorist' ),
        ];
        $fields[ self::HISTORY_KEY ] = [
            'type'        => 'toggle',
            'label'       => __( 'Enable Delivery History', 'directorist' ),
            'value'       => true,
            'description' => __( 'Record webhook results and request details for troubleshooting. Disable to avoid accumulating history. Pending deliveries and retries still use temporary queue storage. Previously recorded history expires after 30 days.', 'directorist' ),
            'show-if'     => [ 'where' => self::KEY, 'conditions' => [ [ 'key' => 'value', 'compare' => '=', 'value' => true ] ] ],
        ];
        return $fields;
    }

    public function layout( array $layout ): array {
        if ( ! isset( $layout['other_features'] ) ) {
            $layout['other_features'] = [
                'label'   => __( 'Other Features', 'directorist' ),
                'icon'    => 'las la-puzzle-piece',
                'submenu' => [],
            ];
        }
        $layout['other_features']['submenu']['webhooks'] = [
            'label'    => __( 'Webhooks', 'directorist' ),
            'sections' => [
                'webhooks' => [ 'title' => __( 'Webhooks', 'directorist' ), 'fields' => [ self::KEY, self::HISTORY_KEY ] ],
            ],
        ];
        return $layout;
    }

    /** @return \WP_Error|null */
    public function validate_save( $validation, array $options ) {
        $enabled = array_key_exists( self::KEY, $options ) ? self::enabled_in( $options ) : self::enabled();
        if ( ! is_wp_error( $validation ) && $enabled && ! Schema::install() ) {
            return new \WP_Error(
                'directorist_webhook_storage',
                __( 'Webhooks could not be enabled because their database tables could not be installed. Check database permissions and save again.', 'directorist' )
            );
        }
        return $validation;
    }

    public function validate( array $new, $old = [] ) {
        $new[ self::KEY ] = self::enabled_in( $new );
        // Direct WordPress option writes also reject the entire change on validation failure.
        if ( is_wp_error( $this->validate_save( null, $new ) ) ) {
            return $old;
        }
        $new[ self::HISTORY_KEY ] = filter_var( $new[ self::HISTORY_KEY ] ?? true, FILTER_VALIDATE_BOOLEAN );

        $old            = (array) $old;
        $old_generation = (int) ( $old[ self::GENERATION_KEY ] ?? 0 );
        // Store the generation in the same option write as the switch.
        $new[ self::GENERATION_KEY ] = $old_generation + (int) ( self::enabled_in( $old ) && ! $new[ self::KEY ] );
        return $new;
    }

    /** @param mixed $old Previous WordPress option value. @param mixed $new New value. */
    public function changed( $old, $new ): void {
        if ( ! filter_var( $new[ self::HISTORY_KEY ] ?? true, FILTER_VALIDATE_BOOLEAN ) ) {
            Retention::schedule_cleanup();
        }
        if ( self::enabled_in( (array) $new ) ) {
            $this->schedule();
            return;
        }
        // Keep the sweep armed across switches. An earlier OFF callback can finish after re-enabling.
        if ( self::enabled_in( (array) $old ) && Schema::ready() ) {
            $generation = (int) ( $new[ self::GENERATION_KEY ] ?? 0 );
            ( new Event_Repository() )->cancel( $generation );
            ( new Delivery_Repository() )->cancel( null, null, $generation );
        }
    }

    public function schedule(): void {
        if ( ! wp_next_scheduled( 'directorist_webhook_sweep' ) ) {
            wp_schedule_event( time() + 60, 'directorist_webhook_minute', 'directorist_webhook_sweep' );
        }
        if ( ! wp_next_scheduled( 'directorist_webhook_retention' ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'directorist_webhook_retention' );
        }
    }

    public static function clear_schedules(): void {
        $hooks = [ 'directorist_webhook_process', 'directorist_webhook_sweep', 'directorist_webhook_retention', 'directorist_webhook_cleanup' ];
        foreach ( $hooks as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }
    }
}
