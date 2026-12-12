<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Data;

defined( 'ABSPATH' ) || exit();

final class Event {
    public string $id;

    public string $name;

    public string $occurred_at;

    public ?int $directory_id;

    public array $data;

    public bool $is_test;

    public string $site_url;

    public function __construct(
        string $name,
        array $data,
        ?int $directory_id = null,
        bool $is_test = false
    ) {
        $this->id = wp_generate_uuid4();

        $this->name = $name;

        $this->data = $data;

        $this->directory_id = $directory_id;

        $this->is_test = $is_test;

        $this->occurred_at = gmdate( 'Y-m-d\TH:i:s\Z' );

        $this->site_url = home_url();
    }

    /** Restore event identity and occurrence time without loading the originating entity. */
    public static function from_array( array $snapshot ): self {
        foreach ( ['event_id', 'event', 'occurred_at', 'site_url'] as $field ) {
            if ( ! is_string( $snapshot[$field] ?? null ) || '' === $snapshot[$field] ) {
                throw new \InvalidArgumentException( 'Invalid stored event envelope.' );
            }
        }
        if ( ! is_array( $snapshot['data'] ?? null ) ||
            ( null !== ( $snapshot['directory_id'] ?? null ) && ! is_int( $snapshot['directory_id'] ) )
        ) {
            throw new \InvalidArgumentException( 'Invalid stored event data.' );
        }
        $event              = new self( $snapshot['event'], $snapshot['data'], $snapshot['directory_id'] ?? null, (bool) ( $snapshot['is_test'] ?? false ) );
        $event->id          = $snapshot['event_id'];
        $event->occurred_at = $snapshot['occurred_at'];
        $event->site_url    = $snapshot['site_url'];
        return $event;
    }

    /** Include routing context only in the durable inbox, outside the outbound body. */
    public function to_snapshot(): array {
        return $this->to_array() + [ 'directory_id' => $this->directory_id ];
    }

    public function to_array(): array {
        return [
            'event_id'       => $this->id,
            'event'          => $this->name,
            'occurred_at'    => $this->occurred_at,
            'site_url'       => $this->site_url,
            'is_test'        => $this->is_test,
            'data'           => $this->data,
        ];
    }
}
