<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Contracts;

use Directorist\Modules\Webhook\Data\Delivery;
use Directorist\Modules\Webhook\Data\Delivery_Result;

defined( 'ABSPATH' ) || exit();

interface Transport {
    public function send( Delivery $delivery ): Delivery_Result;
}
