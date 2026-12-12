<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Data;

defined( 'ABSPATH' ) || exit();

final class Feed {
    public int $id;

    public int $revision;

    public bool $enabled;

    public string $name;

    public string $secret;

    public array $config;

    public function __construct( array $row ) {
        $this->id = (int) ( $row['id'] ?? 0 );

        $this->revision = (int) ( $row['revision'] ?? 1 );

        $this->enabled = (bool) ( $row['enabled'] ?? false );

        $this->name = (string) ( $row['name'] ?? '' );

        $this->secret = (string) ( $row['secret'] ?? '' );

        $config = $row['config'] ?? [];

        $this->config = is_array( $config )
            ? $config
            : (array) json_decode( (string) $config, true );
    }
}
