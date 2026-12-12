<?php
/**
 * Automation trigger: invoice overdue.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Modules\Automations\Triggers\Sales;

use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Pro\Modules\Automations\Sweepers\InvoiceReminderSweeper;

defined( 'ABSPATH' ) || exit;

/**
 * Fires once, N days after an unpaid invoice passed its due date.
 */
final class InvoiceOverdue extends AbstractSalesLifecycleTrigger {

	public $name = 'Invoice overdue';

	public $slug = 'invoice_overdue';

	public $description = 'Fires once a set number of days after an unpaid invoice passed its due date. Use it to chase late payments.';

	public $attributes = array();

	public function load_hooks(): void {
		add_action( 'doublescale_automation_invoice_overdue', array( $this, 'handle' ), 10, 2 );
		InvoiceReminderSweeper::instance();
	}

	/**
	 * @param mixed $invoice {@see InvoiceModel} instance.
	 * @param int   $days    Days after the due date that matched.
	 */
	public function handle( $invoice, $days = 1 ): void {
		$this->enroll_from_invoice( $invoice, array( 'overdue_days' => (int) $days ) );
	}

	/**
	 * Only automations whose "days after" setting matches this sweep window.
	 *
	 * @param AutomationModel $automation Automation.
	 * @param array           $args       Trigger arguments.
	 */
	public function is_processable( AutomationModel $automation, $args ) {
		if ( ! ( $args['invoice'] ?? null ) instanceof InvoiceModel ) {
			return false;
		}

		$configured = InvoiceReminderSweeper::normalize_days( $automation->get_setting( 'days', InvoiceReminderSweeper::DEFAULT_OVERDUE_DAYS ) );
		$actual     = (int) ( $args['data']['overdue_days'] ?? 0 );

		return $configured > 0 && $configured === $actual;
	}

	public function get_fields() {
		$options = array();
		foreach ( InvoiceReminderSweeper::OVERDUE_DAYS as $days ) {
			/* translators: %d: number of days */
			$options[ $days ] = sprintf( _n( '%d day after the due date', '%d days after the due date', $days, 'doublescale' ), $days );
		}

		return array(
			'days' => array(
				'label'         => __( 'Send', 'doublescale' ),
				'type'          => 'select',
				'options'       => $options,
				'default-value' => InvoiceReminderSweeper::DEFAULT_OVERDUE_DAYS,
			),
		);
	}
}
