<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Events;

use Directorist\Modules\Webhook\Contracts\Event_Provider;

defined( 'ABSPATH' ) || exit();

final class Provider_Registry {
    private array $providers = [];

    public function register( Event_Provider $provider ): void {
        $this->providers[] = $provider;
    }

    public function boot(
        Event_Registry $events,
        Event_Dispatcher $dispatcher
    ): void {
        foreach ( $this->providers as $provider ) {
            $provider->register_events( $events );

            $provider->register_hooks( $dispatcher );
        }
    }
}
