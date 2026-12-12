<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Feeds;

use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Security\Url_Validator;

defined( 'ABSPATH' ) || exit();

final class Feed_Validator {
    private Event_Registry $registry;

    private Url_Validator $urls;

    public function __construct( Event_Registry $registry, Url_Validator $urls ) {
        $this->registry = $registry;
        $this->urls     = $urls;
    }

    public function validate( array $config ): array {
        $url = (string) ( $config['url'] ?? '' );

        $this->urls->check( $url );
        $url = Url_Validator::normalize( $url );

        $method = strtoupper( (string) ( $config['method'] ?? 'POST' ) );

        $format = (string) ( $config['format'] ?? 'json' );

        $mode = (string) ( $config['payload_mode'] ?? 'all' );

        if ( ! in_array(
            $method,
            ['POST', 'GET', 'PUT', 'PATCH', 'DELETE'],
            true,
        ) ||
            ! in_array( $format, ['json', 'form'], true ) ||
            ! in_array( $mode, ['all', 'selected'], true )
        ) {
            throw new \InvalidArgumentException(
                'Invalid method, format, or payload mode.',
            );
        }
        $events = $config['events'] ?? [];

        $directories = $config['directories'] ?? [];

        $headers = $config['headers'] ?? [];

        $mappings = $config['mappings'] ?? [];

        if ( ! is_array( $events ) ||
            ! $events ||
            ! is_array( $directories ) ||
            ! is_array( $headers ) ||
            ! is_array( $mappings )
        ) {
            throw new \InvalidArgumentException(
                'Select events and provide valid webhook configuration.',
            );
        }
        $events = array_values( array_unique( array_map( 'strval', $events ) ) );

        foreach ( $events as $event ) {
            $this->registry->get( $event );
        }
        $directories = array_values(
            array_unique( array_map( 'absint', $directories ) ),
        );

        foreach ( $directories as $id ) {
            if ( ! $id || ! term_exists( $id, 'atbdp_listing_types' ) ) {
                throw new \InvalidArgumentException(
                    'Select existing directories.',
                );
            }
        }
        self::validate_headers( $headers );

        if ( 'selected' === $mode ) {
            if ( ! $mappings || count( $mappings ) > 100 ) {
                throw new \InvalidArgumentException(
                    'Provide between 1 and 100 payload mappings.',
                );
            }
            $keys = [];

            foreach ( $mappings as $mapping ) {
                if ( ! is_array( $mapping ) ||
                    ! is_string( $mapping['key'] ?? null ) ||
                    ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]*$/', $mapping['key'] ) ||
                    in_array(
                        $mapping['key'],
                        ['__proto__', 'constructor', 'prototype'],
                        true,
                    ) ||
                    in_array( $mapping['key'], $keys, true )
                ) {
                    throw new \InvalidArgumentException(
                        'Payload keys must be unique identifiers.',
                    );
                }
                $keys[] = $mapping['key'];

                if ( 'field' === ( $mapping['type'] ?? '' ) ) {
                    $path = (string) ( $mapping['value'] ?? '' );

                    if ( ! $this->registry->can_map( $path ) ) {
                        throw new \InvalidArgumentException( 'Select a registered webhook field.' );
                    }
                } elseif ( 'literal' !== ( $mapping['type'] ?? '' ) ||
                    ! is_scalar( $mapping['value'] ?? null )
                ) {
                    throw new \InvalidArgumentException(
                        'Mapping values must be event fields or literal scalar values.',
                    );
                }
            }
        }
        /** Extensions may validate and append their own metadata after core validation. */
        return apply_filters(
            'directorist_webhook_validated_feed_config', compact(
                'url',
                'method',
                'format',
                'events',
                'directories',
                'headers',
                'mappings',
            ) + ['payload_mode' => $mode], $config
        );
    }

    public static function validate_headers( array $headers ): void {
        if ( count(
            array_unique(
                array_map(
                    'strtolower',
                    array_map( 'strval', array_keys( $headers ) ),
                ),
            ),
        ) !== count( $headers )
        ) {
            throw new \InvalidArgumentException( 'Header names must be unique.' );
        }
        if ( count( $headers ) > 50 ) {
            throw new \InvalidArgumentException(
                'At most 50 headers are allowed.',
            );
        }
        $header_bytes = 0;
        foreach ( $headers as $name => $value ) {
            if ( ! is_string( $name ) ||
                ! preg_match( "/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $name ) ||
                ! is_string( $value ) ||
                preg_match( '/[\x00-\x1f\x7f]/', $value )
            ) {
                throw new \InvalidArgumentException( 'Invalid HTTP header.' );
            }
            $header_bytes += strlen( $name ) + strlen( $value );
            if ( strlen( $name ) > 128 || strlen( $value ) > 8192 || $header_bytes > 65536 ) {
                throw new \InvalidArgumentException( 'Webhook headers exceed the 8 KiB per value / 64 KiB total limit.' );
            }
            if ( 0 === stripos( $name, 'X-Directorist-' ) ||
                in_array(
                    strtolower( $name ),
                    [
                        'host',
                        'content-type',
                        'content-length',
                        'connection',
                        'transfer-encoding',
                        'proxy-authorization',
                        'proxy-connection',
                        'trailer',
                        'upgrade',
                        'expect',
                    ],
                    true,
                )
            ) {
                throw new \InvalidArgumentException(
                    'This header is reserved by the webhook transport.',
                );
            }
        }
    }
}
