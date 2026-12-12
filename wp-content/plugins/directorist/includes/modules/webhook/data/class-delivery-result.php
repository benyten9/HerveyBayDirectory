<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Data;

defined( 'ABSPATH' ) || exit();

final class Delivery_Result {
    public int $code;

    public string $error;

    public string $excerpt;

    public float $duration;

    public int $retry_after;

    public bool $retryable;

    public function __construct(
        int $code = 0,
        string $error = '',
        string $excerpt = '',
        float $duration = 0.0,
        int $retry_after = 0,
        bool $retryable = true
    ) {
        $this->code = $code;

        $this->error = $error;

        $this->excerpt = $excerpt;

        $this->duration = $duration;

        $this->retry_after = $retry_after;

        $this->retryable = $retryable;
    }

    public function succeeded(): bool {
        return $this->code >= 200 && $this->code < 300 && '' === $this->error;
    }
}
