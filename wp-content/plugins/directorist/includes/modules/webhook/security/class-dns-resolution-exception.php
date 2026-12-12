<?php
/** DNS failures can be retried without weakening URL validation. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Security;

defined( 'ABSPATH' ) || exit();

final class Dns_Resolution_Exception extends \InvalidArgumentException {}
