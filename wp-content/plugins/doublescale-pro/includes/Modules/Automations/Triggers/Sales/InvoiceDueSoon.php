<?php
/**
 * Automation trigger: invoice due soon.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Modules\Automations\Triggers\Sales;

use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Pro\Modules\Automations\Sweepers\InvoiceReminderSweeper;

defined( 'ABSPATH' ) || exit;

/**
 * Fires once, N days before an unpaid invoice is due.
 */
final class InvoiceDueSoon extends AbstractSalesLifecycleTrigger {

	public $name = 'Invoice due soon';

	public $slug = 'invoice_due_soon';

	public $description = 'Fires once a set number of days before an unpaid invoice is due. Use it to send a payment reminder.';

	public $attributes = array();

	public function load_hooks(): void {
		add_action( 'doublescale_automation_invoice_due_soon', array( $this, 'handle' ), 10, 2 );
		InvoiceReminderSweeper::instance();
	}

	/**
	 * @param mixed $invoice {@see InvoiceModel} instance.
	 * @param int   $days    Days before the due date that matched.
	 */
	public function handle( $invoice, $days = 5 ): void {
		$this->enroll_from_invoice( $invoice, array( 'due_soon_days' => (int) $days ) );
	}

	/**
	 * Only automations whose "days before" setting matches this sweep window.
	 *
	 * @param AutomationModel $automation Automation.
	 * @param array           $args       Trigger arguments.
	 */
	public function is_processable( AutomationModel $automation, $args ) {
		if ( ! ( $args['invoice'] ?? null ) instanceof InvoiceModel ) {
			return false;
		}

		$configured = InvoiceReminderSweeper::normalize_days( $automation->get_setting( 'days', InvoiceReminderSweeper::DEFAULT_DUE_SOON_DAYS ) );
		$actual     = (int) ( $args['data']['due_soon_days'] ?? 0 );

		return $configured > 0 && $configured === $actual;
	}

	public function get_fields() {
		$options = array();
		foreach ( InvoiceReminderSweeper::DUE_SOON_DAYS as $days ) {
			/* translators: %d: number of days */
			$options[ $days ] = sprintf( _n( '%d day before the due date', '%d days before the due date', $days, 'doublescale' ), $days );
		}

		return array(
			'days' => array(
				'label'         => __( 'Send', 'doublescale' ),
				'type'          => 'select',
				'options'       => $options,
				'default-value' => InvoiceReminderSweeper::DEFAULT_DUE_SOON_DAYS,
			),
		);
	}
}
