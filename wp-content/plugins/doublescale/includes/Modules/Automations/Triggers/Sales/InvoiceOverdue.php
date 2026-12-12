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
 * InvoiceOverdue trigger stub.
 */
class InvoiceOverdue extends TriggerPro {

	public $name = 'Invoice overdue';

	public $slug = 'invoice_overdue';

	public $description = 'Fires once a set number of days after an unpaid invoice passed its due date. Use it to chase late payments.';

	public $attributes = array();

	public $source = 'sales';

	public $group = 'sales';
}

TriggersManager::instance()->register( new InvoiceOverdue() );
