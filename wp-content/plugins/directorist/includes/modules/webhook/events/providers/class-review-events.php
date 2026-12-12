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

defined( 'ABSPATH' ) || exit();

final class Review_Events implements Event_Provider {
    private Event_Collector $collector;

    private Listing_Events $listings;

    private Event_Dispatcher $dispatcher;

    public function __construct(
        Event_Collector $collector,
        Listing_Events $listings
    ) {
        $this->collector = $collector;
        $this->listings  = $listings;
    }

    public function register_events( Event_Registry $registry ): void {
        $fields = [
            'id'           => 'integer',
            'listing_id'   => 'integer',
            'author_id'    => 'integer',
            'author_name'  => 'string',
            'author_url' => 'string',
            'parent_id' => 'integer',
            'type' => 'string',
            'created_at_local' => 'string',
            'content'      => 'string',
            'rating'       => 'number',
            'status'       => 'string',
            'created_at'   => 'string',
        ];

        foreach ( ['created', 'updated', 'status_changed', 'deleted'] as $kind ) {
            $registry->register(
                'review.' . $kind,
                sprintf(
                    __( 'Review %s', 'directorist' ),
                    str_replace( '_', ' ', $kind ),
                ),
                [],
            );
            $this->listings->register_context( $registry, 'review.' . $kind );
            $registry->register_group(
                'review.' . $kind, 'review', __( 'Reviews', 'directorist' ), static function () use ( $fields ): array {
                    return Event_Registry::describe( $fields );
                }, [
                    'id'          => 123,
                    'listing_id'  => 456,
                    'author_name' => 'Example reviewer',
                    'content'     => 'Example review.',
                    'rating'      => 5.0,
                    'status'      => '1',
                ]
            );
        }
    }

    public function register_hooks( Event_Dispatcher $dispatcher ): void {
        $this->dispatcher = $dispatcher;

        add_action(
            'wp_insert_comment',
            function ( int $id ): void {
                $this->watch( $id, true );
            },
            99,
        );

        add_filter(
            'wp_update_comment_data',
            function ( array $data, array $old ): array {
                $this->watch( (int) $old['comment_ID'] );
                return $data;
            },
            1,
            2,
        );

        add_action(
            'transition_comment_status',
            function ( string $new, string $old, \WP_Comment $comment ): void {
                if ( ! $this->dispatcher->enabled() ) {
                    return; }
                $before = $this->snapshot( (int) $comment->comment_ID );

                if ( $before ) {
                    $before['review']['status'] = ['approved' => '1', 'unapproved' => '0'][$old] ?? $old;
                    $this->collect( (int) $comment->comment_ID, $before );
                }
            },
            1,
            3,
        );

        $metadata_hooks = [
            'update_comment_metadata',
            'add_comment_metadata',
            'delete_comment_metadata',
        ];

        foreach ( $metadata_hooks as $hook ) {
            add_filter(
                $hook,
                function ( $check, int $id ) {
                    $this->watch( $id );
                    return $check;
                },
                1,
                2,
            );
        }
        add_action(
            'delete_comment',
            function ( int $id ): void {
                $this->watch( $id, false, true );
            },
            1,
        );
    }

    private function collect(
        int $id,
        ?array $before,
        bool $deleted = false
    ): void {
        $this->collector->watch(
            'review',
            (string) $id,
            function () use ( $id ): ?array {
                return $this->snapshot( $id );
            },
            $before,
            $deleted,
        );
    }

    private function watch(
        int $id,
        bool $created = false,
        bool $deleted = false
    ): void {
        if ( ! $this->dispatcher->enabled() ) {
            return;
        }
        $snapshot = $this->snapshot( $id );

        if ( $snapshot ) {
            $this->collect( $id, $created ? null : $snapshot, $deleted );
        }
    }

    public function snapshot( int $id ): ?array {
        $comment = get_comment( $id );

        if ( ! $comment ||
            (int) $comment->comment_parent ||
            'at_biz_dir' !== get_post_type( (int) $comment->comment_post_ID ) ||
            ! in_array( $comment->comment_type, ['', 'comment', 'review'], true )
        ) {
            return null;
        }
        $listing = $this->listings->snapshot( (int) $comment->comment_post_ID );

        $data = [
            'id'           => $id,
            'listing_id'   => (int) $comment->comment_post_ID,
            'author_id'    => (int) $comment->user_id,
            'author_name'  => (string) $comment->comment_author,
            'author_url' => (string) $comment->comment_author_url,
            'parent_id' => (int) $comment->comment_parent,
            'type' => (string) $comment->comment_type,
            'created_at_local' => (string) $comment->comment_date,
            'content'      => (string) $comment->comment_content,
            'rating'       => (float) get_comment_meta( $id, 'rating', true ),
            'status'       => (string) $comment->comment_approved,
            'created_at'   => (string) $comment->comment_date_gmt,
        ];
        return [ 'review' => $data ] + $this->listings->context( $listing );
    }
}
