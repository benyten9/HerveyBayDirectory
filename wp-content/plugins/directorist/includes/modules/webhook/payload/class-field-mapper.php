<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Payload;

defined( 'ABSPATH' ) || exit();

final class Field_Mapper {
    public function map( array $payload, array $mappings ): array {
        $result = [];

        foreach ( $mappings as $mapping ) {
            $value = $mapping['value'];

            if ( 'field' === $mapping['type'] ) {
                $value = $payload;

                foreach ( explode( '.', $mapping['value'] ) as $part ) {
                    $value = is_array( $value ) ? $value[rawurldecode( $part )] ?? null : null;
                }
            }
            $result[$mapping['key']] = $value;
        }
        return $result;
    }
}
