<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Events;

use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Storage\Event_Repository;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;
use Directorist\Modules\Webhook\Data\Event;

defined( 'ABSPATH' ) || exit();

final class Event_Dispatcher {
    private Event_Registry $registry;

    private Event_Repository $events;

    public function __construct( Event_Registry $registry, Event_Repository $events ) {
        $this->registry = $registry;
        $this->events   = $events;
    }

    public function enabled(): bool {
        return Settings::enabled() && Schema::ready();
    }

    public function dispatch(
        string $name,
        array $data,
        ?int $directory_id = null,
        ?int $captured_generation = null
    ): void {
        if ( ! $this->enabled() ) {
            return;
        }
        try {
            $generation = Settings::active_generation( true );
            // The originating request may finish after Webhooks has been disabled and re-enabled.
            if ( null === $generation || ( null !== $captured_generation && $captured_generation !== $generation ) ) {
                return;
            }
            // Capture allowlisted values only. Extension resolvers and feed fan-out run in cron.
            $event = new Event(
                $name,
                $this->registry->export_data( $name, $data, false ),
                $directory_id,
            );
            $this->events->enqueue( $event, $generation );
            Delivery_Service::schedule();
        } catch ( \Throwable $error ) {
            $this->report( $error );
        }
    }

    public function report( \Throwable $error ): void {
        // No payloads, destination URLs, or exception text from extensions enter the diagnostic.
        update_option(
            'directorist_webhook_error',
            [
                'time'    => time(),
                'message' => __(
                    'A webhook operation failed. Check the webhook configuration, storage, and extension hook return types.',
                    'directorist',
                ),
            ],
            false,
        );

        try {
            do_action( 'directorist_webhook_error', get_class( $error ) );
        } catch ( \Throwable $observer_error ) {
            /* Diagnostics must never break a domain operation. */
        }
    }
}
