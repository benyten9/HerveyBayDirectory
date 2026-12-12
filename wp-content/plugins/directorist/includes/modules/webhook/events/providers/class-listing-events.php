<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Events\Providers;

use Directorist\Modules\Webhook\Contracts\Event_Provider;
use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Events\Event_Dispatcher;
use Directorist\Modules\Webhook\Events\Event_Collector;
use Directorist\Modules\Webhook\Events\Exports\Listing_Export;
use Directorist\Modules\Webhook\Events\Exports\Author_Export;

defined( 'ABSPATH' ) || exit();

final class Listing_Events implements Event_Provider {
    private Event_Collector $collector;

    private Listing_Export $export;

    private Event_Dispatcher $dispatcher;

    public function __construct( Event_Collector $collector ) {
        $this->collector = $collector;
        $this->export = new Listing_Export();
    }

    public function register_events( Event_Registry $registry ): void {
        foreach ( ['created', 'updated', 'status_changed', 'deleted'] as $kind ) {
            $name = 'listing.' . $kind;
            $registry->register( $name, sprintf( __( 'Listing %s', 'directorist' ), str_replace( '_', ' ', $kind ) ), [] );
            $this->register_context( $registry, $name );
        }
    }

    public function register_context( Event_Registry $registry, string $name ): void {
        $registry->register_group(
            $name, 'listing', __( 'Listings', 'directorist' ), function (): array {
                return $this->export->catalogue();
            }, Listing_Export::sample()
        );
        $this->register_author( $registry, $name );
    }

    public function register_author( Event_Registry $registry, string $name ): void {
        $registry->register_group(
            $name, 'author', __( 'Author', 'directorist' ), static function (): array {
                return Event_Registry::describe( Author_Export::fields() );
            }, [ 'id' => 1, 'display_name' => 'Example author', 'email' => 'author@example.com' ]
        );
    }

    public function context( ?array $listing ): array {
        return $listing ?? [ 'listing' => null, 'author' => null ];
    }

    public function register_hooks( Event_Dispatcher $dispatcher ): void {
        $this->dispatcher = $dispatcher;

        add_action(
            'pre_post_update',
            function ( int $id ): void {
                $this->watch( $id );
            },
            1,
        );

        add_action(
            'save_post_at_biz_dir',
            function ( int $id, \WP_Post $post, bool $update ): void {
                if ( ! $update || 'auto-draft' === $post->post_status ) {
                    $this->watch( $id, true );
                }
            },
            99,
            3,
        );

        $metadata_hooks = [
            'update_post_metadata',
            'add_post_metadata',
            'delete_post_metadata',
        ];

        foreach ( $metadata_hooks as $hook ) {
            add_filter(
                $hook,
                function ( $check, int $id, string $key ) {
                    if ( ! in_array( $key, ['_atbdp_post_views_count', '_edit_lock', '_edit_last'], true ) ) {
                        $this->watch( $id );
                    }
                    return $check;
                },
                1,
                3,
            );
        }
        add_action(
            'add_term_relationship',
            function ( int $id ): void {
                $this->watch( $id );
            },
            1,
        );

        add_action(
            'delete_term_relationships',
            function ( int $id ): void {
                $this->watch( $id );
            },
            1,
        );

        add_action(
            'before_delete_post',
            function ( int $id ): void {
                $this->watch( $id, false, true );
            },
            1,
        );
    }

    private function watch(
        int $id,
        bool $created = false,
        bool $deleted = false
    ): void {
        if ( ! $this->dispatcher->enabled() || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
            return;
        }
        $post = get_post( $id );

        if ( ! $post || 'at_biz_dir' !== $post->post_type ) {
            return;
        }
        $generation = $this->collector->capture_generation();
        if ( null === $generation ) {
            return;
        }
        // An auto-draft becoming a real listing counts as creation.
        $created = $created || 'auto-draft' === $post->post_status;
        $watched = $this->collector->is_watching( 'listing', (string) $id, $generation );
        if ( $watched && ! $created && ! $deleted ) {
            return;
        }
        $before =
            $created || $watched
                ? null
                : $this->snapshot( $id );

        $this->collector->watch(
            'listing',
            (string) $id,
            function () use ( $id ): ?array {
                return $this->snapshot( $id );
            },
            $before,
            $deleted,
            null,
            $generation,
        );
    }

    public function snapshot( int $id ): ?array {
        $post = get_post( $id );

        if ( ! $post ||
            'at_biz_dir' !== $post->post_type ||
            in_array( $post->post_status, ['auto-draft', 'inherit'], true )
        ) {
            return null;
        }
        return [
            'listing' => $this->export->snapshot( $post, $this->directory_id( $id ) ?? 0 ),
            'author' => Author_Export::snapshot( (int) $post->post_author ),
        ];
    }

    /** Resolve directory scope without capturing listing or builder fields. */
    public function directory_id( int $id ): ?int {
        if ( $id < 1 ) {
            return null;
        }
        $post = get_post( $id );
        if ( ! $post || 'at_biz_dir' !== $post->post_type || in_array( $post->post_status, ['auto-draft', 'inherit'], true ) ) {
            return null;
        }
        $directory = (int) get_post_meta( $id, '_directory_type', true );

        if ( ! $directory ) {
            $terms = wp_get_object_terms(
                $id, 'atbdp_listing_types', [
                    'fields' => 'ids',
                ]
            );

            $directory = is_wp_error( $terms ) ? 0 : (int) ( $terms[0] ?? 0 );
        }
        return $directory ?: null;
    }
}
