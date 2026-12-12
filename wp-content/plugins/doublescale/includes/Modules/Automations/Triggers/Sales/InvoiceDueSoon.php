<?php
/**
 * Pro automation trigger (free plugin): definition only. Runtime hooks ship in DoubleScale Pro.
 *
 * @package DoubleScale\Modules\Sales
 */

namespace DoubleScale\Modules\Automations\Triggers\Sales;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Modules\Automations\Abstracts\TriggerPro;
use DoubleScale\Modules\Automations\Services\TriggersManager;

/**
 * InvoiceDueSoon trigger stub.
 */
class InvoiceDueSoon extends TriggerPro {

	public $name = 'Invoice due soon';

	public $slug = 'invoice_due_soon';

	public $description = 'Fires once a set number of days before an unpaid invoice is due. Use it to send a payment reminder.';

	public $attributes = array();

	public $source = 'sales';

	public $group = 'sales';
}

TriggersManager::instance()->register( new InvoiceDueSoon() );
