<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Delivery;

use Directorist\Modules\Webhook\Contracts\Transport;
use Directorist\Modules\Webhook\Data\Delivery;
use Directorist\Modules\Webhook\Data\Delivery_Result;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Storage\Attempt_Repository;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Worker {
    private Delivery_Repository $deliveries;

    private Attempt_Repository $attempts;

    private Feed_Repository $feeds;

    private Transport $transport;

    private Retry_Policy $retries;

    public function __construct(
        Delivery_Repository $deliveries,
        Attempt_Repository $attempts,
        Feed_Repository $feeds,
        Transport $transport,
        Retry_Policy $retries
    ) {
        $this->deliveries = $deliveries;
        $this->attempts   = $attempts;
        $this->feeds      = $feeds;
        $this->transport  = $transport;
        $this->retries    = $retries;
    }

    public function run(): void {
        if ( ! Schema::ready() ) {
            return;
        }
        try {
            foreach ( $this->deliveries->expired() as $expired ) {
                $delivery = $this->deliveries->claim_expired( $expired );

                if ( ! $delivery ) {
                    continue;
                }
                $attempt_number = (int) $delivery->row['attempt_count'];
                $attempt        = $this->attempts->find( $delivery->id(), $attempt_number );
                $result_time    = time();

                if ( $attempt ) {
                    $result = new Delivery_Result(
                        (int) $attempt['response_code'],
                        $attempt['error'],
                        $attempt['excerpt'],
                        (float) $attempt['duration'],
                        (int) $attempt['retry_after'],
                        (bool) $attempt['retryable'],
                    );
                    $result_time = strtotime( $attempt['created_at'] . ' UTC' ) ?: $result_time;
                } else {
                    $result = new Delivery_Result( 0, 'Worker interrupted; transmission outcome is unknown.' );
                    $this->attempts->record( $delivery->id(), $attempt_number, $result );
                }
                $this->finish_attempt( $delivery, $result, $result_time );
            }
            if ( ! Settings::enabled( true ) ) {
                return;
            }
            $start = microtime( true );

            for ( $count = 0; $count < 5 && microtime( true ) - $start < 40; ++$count ) {
                $delivery = $this->deliveries->claim();

                if ( ! $delivery ) {
                    break;
                }
                $feed = $this->feeds->find( (int) $delivery->row['feed_id'] );

                if ( (int) $delivery->row['queue_generation'] !== Settings::active_generation( true ) ||
                    ! $feed ||
                    $feed->revision !== (int) $delivery->row['feed_revision'] ||
                    ( ! $feed->enabled && ! $delivery->row['is_test'] )
                ) {
                    $this->deliveries->finish(
                        $delivery, [
                            'status' => 'cancelled',
                        ]
                    );
                    continue;
                }
                try {
                    do_action( 'directorist_webhook_before_delivery', $delivery );

                    $result = $this->transport->send( $delivery );
                } catch ( \Throwable $error ) {
                    $result = new Delivery_Result(
                        0,
                        'An extension prevented webhook transmission.',
                        '',
                        0.0,
                        0,
                        false,
                    );
                }
                $this->attempts->record(
                    $delivery->id(),
                    (int) $delivery->row['attempt_count'],
                    $result,
                );

                $this->finish_attempt( $delivery, $result, time() );

                try {
                    do_action(
                        'directorist_webhook_after_delivery',
                        $delivery,
                        $result,
                    );
                } catch ( \Throwable $error ) {
                    /* Delivery already recorded; observer failures must not replay it. */
                }
            }
        } catch ( \Throwable $error ) {
            update_option(
                'directorist_webhook_error',
                [
                    'time'    => time(),
                    'message' => __(
                        'Webhook worker failed to persist its result. Check database availability; interrupted deliveries will be recovered.',
                        'directorist',
                    ),
                ],
                false,
            );
        }
    }

    private function finish_attempt( Delivery $delivery, Delivery_Result $result, int $result_time ): void {
        $delay = $this->retries->delay( $result, (int) $delivery->row['cycle_attempts'] );
        if ( $result->succeeded() ) {
            $status = 'succeeded';
        } elseif ( (int) $delivery->row['queue_generation'] !== Settings::active_generation( true ) ) {
            $status = 'cancelled';
        } else {
            $status = null === $delay ? 'failed' : 'retrying';
        }
        $this->deliveries->finish(
            $delivery, [
                'status'          => $status,
                'response_code'   => $result->code,
                'last_error'      => $result->error,
                'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $result_time + ( $delay ?? 0 ) ),
            ]
        );
    }
}
