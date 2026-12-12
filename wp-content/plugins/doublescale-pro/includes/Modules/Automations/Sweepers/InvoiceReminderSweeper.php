<?php
/**
 * Sweep unpaid invoices and announce "due soon" / "overdue" windows (idempotent).
 *
 * Only the day counts that active automations are configured for are checked,
 * so a site without these automations pays nothing for the sweep.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Modules\Automations\Sweepers;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Tasks;
use DoubleScale\Modules\Automations\Models\AutomationModel;
use DoubleScale\Modules\Documents\Constants\InvoiceStatus;
use DoubleScale\Modules\Documents\Models\InvoiceModel;

/**
 * InvoiceReminderSweeper class.
 */
class InvoiceReminderSweeper {

	/**
	 * Option key storing announced event keys => timestamp.
	 */
	const OPTION_KEY = 'doublescale_invoice_reminders_announced';

	/**
	 * Hook name registered on the automations Action Scheduler group.
	 */
	const SWEEP_HOOK = 'process_invoice_reminder_sweep';

	/**
	 * Days before the due date offered in the trigger settings.
	 *
	 * @var int[]
	 */
	const DUE_SOON_DAYS = array( 1, 2, 3, 5, 7, 14, 30 );

	/**
	 * Days after the due date offered in the trigger settings.
	 *
	 * @var int[]
	 */
	const OVERDUE_DAYS = array( 1, 3, 7, 14, 30, 60 );

	const DEFAULT_DUE_SOON_DAYS = 5;

	const DEFAULT_OVERDUE_DAYS = 1;

	/**
	 * A window still counts this many days after its exact day, so a missed
	 * sweep (site down, cron lag) does not lose the reminder.
	 */
	const GRACE_DAYS = 1;

	/**
	 * @var self|null
	 */
	private static $instance;

	/**
	 * @var Tasks
	 */
	private $tasks;

	/**
	 * @return self
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->tasks = new Tasks( 'doublescale_automations' );
		$this->tasks->register_callback( self::SWEEP_HOOK, array( $this, 'process_sweep' ) );
		add_action( 'init', array( $this, 'schedule_sweep' ) );
	}

	/**
	 * Schedule the recurring sweep every 6 hours.
	 */
	public function schedule_sweep(): void {
		if ( false === $this->tasks->get_next_timestamp( self::SWEEP_HOOK ) ) {
			$this->tasks->schedule_recurring( time(), 6 * HOUR_IN_SECONDS, self::SWEEP_HOOK );
		}
	}

	/**
	 * @param mixed $days Raw setting.
	 */
	public static function normalize_days( $days ): int {
		return max( 0, (int) $days );
	}

	/**
	 * Run both sweeps.
	 */
	public function process_sweep(): void {
		$this->sweep(
			'invoice_due_soon',
			'due_soon',
			'doublescale_automation_invoice_due_soon',
			self::DEFAULT_DUE_SOON_DAYS,
			-1
		);
		$this->sweep(
			'invoice_overdue',
			'overdue',
			'doublescale_automation_invoice_overdue',
			self::DEFAULT_OVERDUE_DAYS,
			1
		);
		$this->prune_announced();
	}

	/**
	 * @param string $trigger  Trigger slug.
	 * @param string $event    Event label used in the dedupe key.
	 * @param string $action   Action fired per matching invoice.
	 * @param int    $default  Default window when the setting is empty.
	 * @param int    $sign     -1 = before the due date, 1 = after it.
	 */
	private function sweep( string $trigger, string $event, string $action, int $default, int $sign ): void {
		$windows = $this->configured_windows( $trigger, $default );
		if ( empty( $windows ) ) {
			return;
		}

		$today     = current_time( 'Y-m-d' );
		$today_ts  = strtotime( $today . ' UTC' );
		$max       = max( $windows ) + self::GRACE_DAYS;
		$announced = $this->get_announced();
		$last_id   = 0;

		// Bounds on the due date: due soon looks ahead, overdue looks back.
		$from = $sign < 0 ? $today : gmdate( 'Y-m-d', $today_ts - ( $max * DAY_IN_SECONDS ) );
		$to   = $sign < 0 ? gmdate( 'Y-m-d', $today_ts + ( $max * DAY_IN_SECONDS ) ) : $today;

		for ( $batch = 0; $batch < 40; $batch++ ) {
			$invoices = InvoiceModel::query()
				->whereIn( 'status', array( InvoiceStatus::UNPAID, InvoiceStatus::PARTIALLY_PAID, InvoiceStatus::OVERDUE ) )
				->where( 'total', '>', 0 )
				->whereNotNull( 'due_date' )
				->where( 'due_date', '>=', $from )
				->where( 'due_date', '<=', $to )
				->where( 'id', '>', $last_id )
				->orderBy( 'id', 'asc' )
				->limit( 100 )
				->get();

			if ( $invoices->isEmpty() ) {
				break;
			}

			foreach ( $invoices as $invoice ) {
				$last_id  = (int) $invoice->id;
				$due_day  = substr( (string) $invoice->due_date, 0, 10 );
				$due_ts   = strtotime( $due_day . ' UTC' );
				if ( ! $due_ts ) {
					continue;
				}
				// Whole days between today and the due date, positive for the window we look at.
				$distance = (int) round( ( $sign < 0 ? $due_ts - $today_ts : $today_ts - $due_ts ) / DAY_IN_SECONDS );

				foreach ( $windows as $window ) {
					if ( $distance > $window || $distance < $window - self::GRACE_DAYS ) {
						continue;
					}

					$key = $invoice->id . ':' . $event . '_' . $window . ':' . $due_day;
					if ( isset( $announced[ $key ] ) ) {
						continue;
					}

					$announced[ $key ] = time();
					// Persist before firing so a fatal in an automation never re-sends.
					$this->save_announced( $announced );

					/**
					 * Fires once per invoice, window and due date.
					 *
					 * @param InvoiceModel $invoice Invoice.
					 * @param int          $days    Window in days.
					 */
					do_action( $action, $invoice, $window );
				}
			}

			if ( $invoices->count() < 100 ) {
				break;
			}
		}
	}

	/**
	 * Unique positive day counts configured on active automations.
	 *
	 * @param string $trigger Trigger slug.
	 * @param int    $default Default when the setting is empty.
	 * @return int[]
	 */
	private function configured_windows( string $trigger, int $default ): array {
		$windows = array();
		foreach ( AutomationModel::get_automations_by_trigger( $trigger ) as $automation ) {
			$days = self::normalize_days( $automation->get_setting( 'days', $default ) );
			if ( $days > 0 ) {
				$windows[ $days ] = $days;
			}
		}
		return array_values( $windows );
	}

	/**
	 * @return array<string,int>
	 */
	private function get_announced(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * @param array<string,int> $announced Map.
	 */
	private function save_announced( array $announced ): void {
		update_option( self::OPTION_KEY, $announced, false );
	}

	/**
	 * Drop announcement keys older than 120 days.
	 */
	private function prune_announced(): void {
		$announced = $this->get_announced();
		$cutoff    = time() - ( 120 * DAY_IN_SECONDS );
		$changed   = false;

		foreach ( $announced as $key => $ts ) {
			if ( (int) $ts < $cutoff ) {
				unset( $announced[ $key ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			$this->save_announced( $announced );
		}
	}
}
