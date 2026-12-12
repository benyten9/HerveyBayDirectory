<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Events;

use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

/** Keeps the first pre-change snapshot and exports the final persisted state. */
final class Event_Collector {
    private array $changes = [];

    private Event_Dispatcher $dispatcher;

    public function __construct( Event_Dispatcher $dispatcher ) {
        $this->dispatcher = $dispatcher;
    }

    public function capture_generation(): ?int {
        if ( ! $this->dispatcher->enabled() ) {
            return null;
        }
        try {
            return Settings::active_generation( true );
        } catch ( \Throwable $error ) {
            $this->dispatcher->report( $error );
            return null;
        }
    }

    public function is_watching( string $domain, string $key, ?int $generation = null ): bool {
        $generation = $generation ?? $this->capture_generation();
        $change     = $this->changes[$domain . ':' . get_current_blog_id() . ':' . $key] ?? null;
        return null !== $generation && ( $change['generation'] ?? null ) === $generation;
    }

    /** @param callable|null $directory_resolver Receives the final snapshot and returns its directory ID or null. */
    public function watch(
        string $domain,
        string $key,
        callable $loader,
        ?array $before,
        bool $deleted = false,
        ?callable $directory_resolver = null,
        ?int $generation = null
    ): void {
        $generation = $generation ?? $this->capture_generation();
        if ( null === $generation ) {
            return;
        }
        $blog_id = get_current_blog_id();
        $key     = $domain . ':' . $blog_id . ':' . $key;
        $watched = $this->changes[$key]['generation'] ?? null;

        if ( null !== $watched && $watched > $generation ) {
            return;
        }
        // A fresh change to the same entity starts from its state after re-enabling.
        if ( $watched !== $generation ) {
            $this->changes[$key] = [
                'blog_id' => $blog_id,
                'generation' => $generation,
                'domain'  => $domain,
                'loader'  => $loader,
                'before'  => $before,
                'deleted' => $deleted,
                'directory_resolver' => $directory_resolver,
            ];
        } elseif ( null === $before && ! $deleted ) {
            $this->changes[$key]['before'] = null;
        } elseif ( $deleted ) {
            $this->changes[$key]['deleted'] = true;
        }
    }

    public function flush(): void {
        $changes = $this->changes;

        $this->changes = [];

        foreach ( $changes as $change ) {
            $switched = (int) $change['blog_id'] !== get_current_blog_id();

            if ( $switched ) {
                switch_to_blog( (int) $change['blog_id'] );
            }
            try {
                $before = $change['before'];

                $after = call_user_func( $change['loader'] );
                $snapshot = $after ?? $before;
                $directory = $snapshot
                    ? ( $change['directory_resolver']
                        ? call_user_func( $change['directory_resolver'], $snapshot )
                        : ( $snapshot['listing']['directory_id'] ?? null ) )
                    : null;

                if ( $change['deleted'] && null === $after && $before ) {
                    $this->dispatcher->dispatch(
                        $change['domain'] . '.deleted',
                        $before,
                        $directory,
                        $change['generation'],
                    );

                    continue;
                }
                if ( ! $after ) {
                    continue;
                }
                if ( null === $before ) {
                    $this->dispatcher->dispatch(
                        $change['domain'] . '.created',
                        $after,
                        $directory,
                        $change['generation'],
                    );

                    continue;
                }
                $domain = $change['domain'];
                $before_entity = $before[$domain];
                $after_entity = $after[$domain];
                if ( ( $before_entity['status'] ?? null ) !== ( $after_entity['status'] ?? null ) ||
                    ( $before_entity['listing_status'] ?? null ) !== ( $after_entity['listing_status'] ?? null ) ) {
                    $status = $after;
                    $status[$domain]['previous_status'] = $before_entity['status'] ?? null;
                    if ( 'listing' === $domain ) {
                        $status[$domain]['previous_listing_status'] = $before_entity['listing_status'] ?? null;
                    }
                    $this->dispatcher->dispatch( $domain . '.status_changed', $status, $directory, $change['generation'] );
                }
                foreach ( ['status', 'listing_status', 'updated_at'] as $field ) {
                    unset( $before_entity[$field], $after_entity[$field] );
                }
                if ( $before_entity !== $after_entity ) {
                    $this->dispatcher->dispatch( $domain . '.updated', $after, $directory, $change['generation'] );
                }
            } catch ( \Throwable $error ) {
                $this->dispatcher->report( $error );
            } finally {
                if ( $switched ) {
                    restore_current_blog();
                }
            }
        }
    }
}
