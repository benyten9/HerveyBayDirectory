<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook;

defined( 'ABSPATH' ) || exit();

// Keep dependency order explicit. This is the starting point for the module.
foreach ( [
    'data/class-feed',
    'data/class-event',
    'data/class-delivery',
    'data/class-delivery-result',
    'contracts/interface-event-provider',
    'contracts/interface-transport',
    'storage/class-schema',
    'storage/class-feed-repository',
    'storage/class-event-repository',
    'storage/class-delivery-repository',
    'storage/class-attempt-repository',
    'storage/class-retention',
    'settings/class-settings-read-exception',
    'settings/class-settings',
    'security/class-dns-resolution-exception',
    'security/class-url-validator',
    'events/class-event-registry',
    'events/class-provider-registry',
    'events/class-event-dispatcher',
    'events/class-event-router',
    'events/class-event-worker',
    'events/class-event-collector',
    'events/exports/class-author-export',
    'events/exports/class-directory-fields',
    'events/exports/class-listing-export',
    'events/exports/class-order-export',
    'events/providers/class-listing-events',
    'events/providers/class-order-events',
    'events/providers/class-review-events',
    'events/providers/class-contact-events',
    'payload/class-field-mapper',
    'payload/class-payload-builder',
    'feeds/class-feed-validator',
    'feeds/class-feed-service',
    'delivery/class-delivery-service',
    'delivery/class-retry-policy',
    'delivery/class-request-signer',
    'delivery/class-http-transport',
    'delivery/class-worker',
    'rest/class-controller',
    'rest/class-feeds-controller',
    'rest/class-events-controller',
    'rest/class-deliveries-controller',
    'admin/class-admin-page',
    'class-module',
]
 as $file
 ) {
    require_once __DIR__ . '/' . $file . '.php';
}

( new Module() )->register();
