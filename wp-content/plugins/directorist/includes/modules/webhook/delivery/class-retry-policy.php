<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Delivery;

use Directorist\Modules\Webhook\Data\Delivery_Result;

defined( 'ABSPATH' ) || exit();

final class Retry_Policy {
    public function delay( Delivery_Result $result, int $attempt ): ?int {
        if ( $result->succeeded() ||
            ! $result->retryable ||
            $attempt >= 4 ||
            ( 0 !== $result->code &&
                ! in_array( $result->code, [408, 425, 429], true ) &&
                ( $result->code < 500 || $result->code > 599 ) )
        ) {
            return null;
        }
        $delays = [60, 300, 1800];

        return max(
            $delays[max( 0, $attempt - 1 )],
            min( 86400, $result->retry_after ),
        );
    }
}
