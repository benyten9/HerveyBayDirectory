<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Contracts;

use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Events\Event_Dispatcher;

defined( 'ABSPATH' ) || exit();

interface Event_Provider {
    public function register_events( Event_Registry $registry ): void;

    public function register_hooks( Event_Dispatcher $dispatcher ): void;
}
