<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Payload;

use Directorist\Modules\Webhook\Data\Event;
use Directorist\Modules\Webhook\Data\Feed;

defined( 'ABSPATH' ) || exit();

final class Payload_Builder {
    private Field_Mapper $mapper;

    public function __construct( Field_Mapper $mapper ) {
        $this->mapper = $mapper;
    }

    public function build( Feed $feed, Event $event ): array {
        $payload = $event->to_array();

        if ( 'selected' === $feed->config['payload_mode'] ) {
            $payload = $this->mapper->map( $payload, $feed->config['mappings'] );
        }
        $payload = apply_filters(
            'directorist_webhook_payload',
            $payload,
            $event,
            $feed,
        );

        if ( ! is_array( $payload ) ) {
            throw new \UnexpectedValueException(
                'Webhook payload filter must return an array.',
            );
        }
        if ( $event->is_test ) {
            $payload['is_test'] = true;
        }
        $encoded = wp_json_encode( $payload );

        if ( false === $encoded || strlen( $encoded ) > 262144 ) {
            throw new \InvalidArgumentException(
                'Webhook payload must be valid JSON and no larger than 256 KiB.',
            );
        }
        return $payload;
    }
}
