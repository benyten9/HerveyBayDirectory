<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook;

use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Storage\Event_Repository;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Storage\Attempt_Repository;
use Directorist\Modules\Webhook\Storage\Retention;
use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Events\Event_Worker;
use Directorist\Modules\Webhook\Events\Event_Router;
use Directorist\Modules\Webhook\Events\Provider_Registry;
use Directorist\Modules\Webhook\Events\Event_Dispatcher;
use Directorist\Modules\Webhook\Events\Event_Collector;
use Directorist\Modules\Webhook\Events\Providers\Listing_Events;
use Directorist\Modules\Webhook\Events\Providers\Order_Events;
use Directorist\Modules\Webhook\Events\Providers\Review_Events;
use Directorist\Modules\Webhook\Events\Providers\Contact_Events;
use Directorist\Modules\Webhook\Delivery\Delivery_Service;
use Directorist\Modules\Webhook\Delivery\Http_Transport;
use Directorist\Modules\Webhook\Delivery\Request_Signer;
use Directorist\Modules\Webhook\Delivery\Retry_Policy;
use Directorist\Modules\Webhook\Delivery\Worker;
use Directorist\Modules\Webhook\Payload\Payload_Builder;
use Directorist\Modules\Webhook\Payload\Field_Mapper;
use Directorist\Modules\Webhook\Security\Url_Validator;
use Directorist\Modules\Webhook\Feeds\Feed_Service;
use Directorist\Modules\Webhook\Feeds\Feed_Validator;
use Directorist\Modules\Webhook\Rest\Feeds_Controller;
use Directorist\Modules\Webhook\Rest\Events_Controller;
use Directorist\Modules\Webhook\Rest\Deliveries_Controller;
use Directorist\Modules\Webhook\Admin\Admin_Page;

defined( 'ABSPATH' ) || exit();

/** Composition root. Feature classes receive their dependencies explicitly. */
final class Module {
    public function register(): void {
        ( new Settings() )->register();
        ( new Admin_Page() )->register();

        add_action( 'directorist_installed', [Schema::class, 'install'] );

        add_action( 'init', [$this, 'boot'], 20 );

        register_deactivation_hook(
            ATBDP_DIR . 'directorist-base.php', [
                self::class,
                'deactivate',
            ]
        );
    }

    public static function deactivate( bool $network_wide = false ): void {
        if ( ! $network_wide || ! is_multisite() ) {
            Settings::clear_schedules();
            return;
        }
        $offset = 0;
        do {
            $sites = get_sites(
                [
                    'fields' => 'ids',
                    'number' => 100,
                    'offset' => $offset,
                ]
            );
            foreach ( $sites as $site_id ) {
                switch_to_blog( (int) $site_id );
                Settings::clear_schedules();
                restore_current_blog();
            }
            $offset += 100;
        } while ( count( $sites ) === 100 );
    }

    public function boot(): void {
        $events = new Event_Registry();

        $feeds      = new Feed_Repository();
        $deliveries = new Delivery_Repository();
        $attempts   = new Attempt_Repository();

        $urls = new Url_Validator();

        $delivery_service = new Delivery_Service(
            $deliveries,
            new Payload_Builder( new Field_Mapper() ),
        );

        $inbox        = new Event_Repository();
        $dispatcher   = new Event_Dispatcher( $events, $inbox );
        $event_worker = new Event_Worker( $events, $inbox, $feeds, new Event_Router( $delivery_service, $deliveries ), $dispatcher );
        add_action( 'directorist_webhook_process', [$event_worker, 'run'], 5 );
        add_action( 'directorist_webhook_sweep', [$event_worker, 'run'], 5 );

        $collector = new Event_Collector( $dispatcher );
        $providers = new Provider_Registry();

        $listings = new Listing_Events( $collector );
        $providers->register( $listings );

        $providers->register( new Order_Events( $collector, $listings ) );

        $providers->register( new Review_Events( $collector, $listings ) );

        $providers->register( new Contact_Events( $listings ) );

        $providers->boot( $events, $dispatcher );

        $extensions = new Provider_Registry();

        try {
            do_action( 'directorist_webhook_register_events', $events );

            do_action( 'directorist_webhook_register_providers', $extensions );

            $extensions->boot( $events, $dispatcher );

            /** Advertise optional extension hooks without requiring a core version check. */
            do_action(
                'directorist_webhook_ready', $dispatcher, $events, [
                    'directorist_webhook_validated_feed_config',
                    'directorist_webhook_can_send',
                    'directorist_webhook_response_secrets',
                    'directorist_webhook_feed_presentation',
                    'directorist_webhook_delivery_presentation',
                    'directorist_webhook_event_prepared',
                ]
            );
        } catch ( \Throwable $error ) {
            $dispatcher->report( $error );
        }
        add_action( 'shutdown', [$collector, 'flush'], 20 );

        $worker = new Worker(
            $deliveries,
            $attempts,
            $feeds,
            new Http_Transport(
                $urls,
                new Request_Signer(),
                $feeds,
                $deliveries,
            ),
            new Retry_Policy(),
        );

        add_action( 'directorist_webhook_process', [$worker, 'run'] );

        add_action( 'directorist_webhook_sweep', [$worker, 'run'] );

        $retention = new Retention();
        add_action( 'directorist_webhook_process', [$retention, 'discard'], 20 );
        add_action( 'directorist_webhook_sweep', [$retention, 'discard'], 20 );
        add_action( 'directorist_webhook_cleanup', [$retention, 'run'] );
        add_action( 'directorist_webhook_retention', [$retention, 'run'] );

        $enabled = Settings::enabled();
        if ( $enabled || Schema::needs_upgrade() ) {
            if ( Schema::install() ) {
                if ( $enabled ) {
                    ( new Settings() )->schedule();
                }
            } else {
                update_option(
                    'directorist_webhook_error',
                    [
                        'time'    => time(),
                        'message' => __(
                            'Webhook storage could not be installed. Check database permissions.',
                            'directorist',
                        ),
                    ],
                    false,
                );
            }
        }
        $controllers = [
            new Feeds_Controller(
                new Feed_Service(
                    $feeds,
                    $deliveries,
                    new Feed_Validator( $events, $urls ),
                ),
                $feeds,
                $delivery_service,
                $events,
            ),
            new Events_Controller( $events ),
            new Deliveries_Controller( $deliveries, $attempts, $feeds ),
        ];

        add_action(
            'rest_api_init', static function () use (
            $controllers
            ): void {
                foreach ( $controllers as $controller ) {
                    $controller->register_routes();
                }
            }
        );
    }
}
