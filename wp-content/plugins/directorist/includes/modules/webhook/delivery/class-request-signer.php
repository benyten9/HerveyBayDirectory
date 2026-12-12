<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Delivery;

defined( 'ABSPATH' ) || exit();

final class Request_Signer {
    public function sign(
        string $url,
        string $method,
        string $body,
        string $secret,
        int $timestamp
    ): string {
        $parts = wp_parse_url( $url );

        $target = $parts['path'] ?? '/';

        if ( '' === $target ) {
            $target = '/';
        }
        if ( isset( $parts['query'] ) ) {
            $target .= '?' . $parts['query'];
        }
        return 'v1=' . hash_hmac(
            'sha256',
            $timestamp . "\n" . strtoupper( $method ) . "\n" . $target . "\n" . $body,
            $secret,
        );
    }
}
