<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Rest;

use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Events_Controller extends Controller {
    private Event_Registry $registry;

    public function __construct( Event_Registry $registry ) {
        $this->registry = $registry;
    }

    public function register_routes(): void {
        $this->route(
            '/webhooks/events', 'GET', function (): array {
                $terms       = get_terms(
                    [
                        'taxonomy'   => 'atbdp_listing_types',
                        'hide_empty' => false,
                    ]
                );
                $directories = [];

                if ( ! is_wp_error( $terms ) ) {
                    foreach ( $terms as $term ) {
                        $directories[] = [
                            'id'   => (int) $term->term_id,
                            'name' => $term->name,
                        ];
                    }
                }
                return [
                    'events'      => $this->registry->all(),
                    'directories' => $directories,
                    'history_enabled' => Settings::history_enabled(),
                ];
            }
        );
    }
}
