<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Data;

defined( 'ABSPATH' ) || exit();

final class Delivery {
    public array $row;

    public array $request;

    public function __construct( array $row ) {
        $this->row = $row;

        $this->request = is_array( $row['request'] )
            ? $row['request']
            : (array) json_decode( (string) $row['request'], true );
    }

    public function id(): int {
        return (int) $this->row['id'];
    }
}
