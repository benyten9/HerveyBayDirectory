<?php
/**
 * Read-only reporting abilities.
 *
 * @package DoubleScale\Pro\Modules\Analytics
 */

namespace DoubleScale\Pro\Modules\Analytics\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Services\CurrencyResolver;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Modules\Sales\Capabilities;
use DoubleScale\Modules\Contacts\Models\ContactModel;

/**
 * "How are we doing" questions, answered in one call.
 *
 * Restricted to sales-manager tier deliberately: these are whole-company
 * figures with no owner scoping, matching the permission the Analytics REST
 * routes already use for their aggregate endpoints. A Sales Rep asking about
 * their own numbers is served by get-sales-summary and get-deal-summary, which
 * ARE scoped.
 */
final class ReportAbilities {

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'has_sales_manager_access' );

		return array(
			'doublescale/get-revenue-report' => array(
				'module_slug'      => 'analytics',
				'label'            => __( 'Get revenue report', 'doublescale' ),
				'description'      => __( 'Company-wide invoiced and collected totals over a date range, split by currency and month. Drafts are left out. Covers everyone, not just your own records — use get-sales-summary for your own figures.', 'doublescale' ),
				'category'         => AbilityCategories::ANALYTICS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'date_from' => array(
							'type'        => 'string',
							'description' => 'Inclusive lower bound on invoice date, YYYY-MM-DD. Defaults to 12 months ago.',
						),
						'date_to'   => array(
							'type'        => 'string',
							'description' => 'Inclusive upper bound, YYYY-MM-DD. Defaults to today.',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_revenue_report' ),
			),

			'doublescale/get-contact-growth' => array(
				'module_slug'      => 'analytics',
				'label'            => __( 'Get contact growth', 'doublescale' ),
				'description'      => __( 'How many contacts were added per month over a date range, for answering "are we growing".', 'doublescale' ),
				'category'         => AbilityCategories::ANALYTICS,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'date_from' => array(
							'type'        => 'string',
							'description' => 'Start date, YYYY-MM-DD. Defaults to 12 months ago.',
						),
						'date_to'   => array(
							'type'        => 'string',
							'description' => 'End date, YYYY-MM-DD. Defaults to today.',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_contact_growth' ),
			),

			'doublescale/get-task-report' => array(
				'module_slug'      => 'analytics',
				'label'            => __( 'Get task report', 'doublescale' ),
				'description'      => __( 'Task numbers over a period: totals, completed and overdue counts, a trend, and a breakdown by status and priority. Someone who works only their own tasks sees only their own; a task manager sees the whole team, or one person with owner_id.', 'doublescale' ),
				'category'         => AbilityCategories::ANALYTICS,
				'permission'       => array( self::class, 'can_read_task_report' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'date_from' => array(
							'type'        => 'string',
							'description' => 'Start date, YYYY-MM-DD.',
						),
						'date_to'   => array(
							'type'        => 'string',
							'description' => 'End date, YYYY-MM-DD.',
						),
						'days_back' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 730,
							'description' => 'Alternative to a date range: the last N days.',
						),
						'frequency' => array(
							'type'        => 'string',
							'enum'        => array( 'daily', 'weekly', 'monthly' ),
							'description' => 'How the trend is grouped. Defaults to daily.',
						),
						'status'     => array(
							'type'        => 'string',
							'description' => 'Only tasks with this status.',
						),
						'contact_id' => array(
							'type'        => 'integer',
							'description' => 'Only tasks linked to this contact.',
						),
						'owner_id'   => array(
							'type'        => 'integer',
							'description' => 'One person\'s tasks. Task managers only.',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_task_report' ),
			),

			'doublescale/get-contract-report' => array(
				'module_slug'      => 'analytics',
				'label'            => __( 'Get contract report', 'doublescale' ),
				'description'      => __( 'Contract numbers over a period: counts and values by status, a trend, and a breakdown, grouped by currency. Someone who sees only their own sales sees only their own contracts.', 'doublescale' ),
				'category'         => AbilityCategories::ANALYTICS,
				'permission'       => array( self::class, 'can_read_contract_report' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'date_from' => array(
							'type'        => 'string',
							'description' => 'Start date, YYYY-MM-DD.',
						),
						'date_to'   => array(
							'type'        => 'string',
							'description' => 'End date, YYYY-MM-DD.',
						),
						'days_back' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 730,
							'description' => 'Alternative to a date range: the last N days.',
						),
						'frequency' => array(
							'type'        => 'string',
							'enum'        => array( 'daily', 'weekly', 'monthly' ),
							'description' => 'How the trend is grouped. Defaults to daily.',
						),
						'status'     => array(
							'type'        => 'string',
							'description' => 'Only contracts with this status.',
						),
						'contact_id' => array(
							'type'        => 'integer',
							'description' => 'Only contracts for this contact.',
						),
						'owner_id'   => array(
							'type'        => 'integer',
							'description' => 'One person\'s contracts. Sales managers only.',
						),
						'currencies' => array(
							'type'        => 'string',
							'description' => 'Comma-separated currency codes, e.g. USD,EUR.',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_contract_report' ),
			),

			'doublescale/get-pipeline-report' => array(
				'module_slug'      => 'analytics',
				'label'            => __( 'Get pipeline report', 'doublescale' ),
				'description'      => __( 'Sales manager view of the pipeline: deals created over time, and who won and lost how much. Money is grouped by currency and never added across currencies.', 'doublescale' ),
				'category'         => AbilityCategories::ANALYTICS,
				'permission'       => array( self::class, 'can_read_pipeline_report' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'days_back' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 365,
							'description' => 'The last N days. Defaults to 30.',
						),
						'frequency' => array(
							'type'        => 'string',
							'enum'        => array( 'daily', 'weekly', 'monthly' ),
							'description' => 'How deals created are grouped. Defaults to daily.',
						),
					),
				),
				'execute_callback' => array( self::class, 'get_pipeline_report' ),
			),
		);
	}

	/**
	 * Whoever may open the task report screen.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function can_read_task_report(): bool {
		return Permissions::can_access_tasks_api();
	}

	/**
	 * Whoever may open the contract report screen.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function can_read_contract_report(): bool {
		return Capabilities::can_manage_all_sales() || Capabilities::can_view_sales();
	}

	/**
	 * Whoever may open the manager reports on deals.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function can_read_pipeline_report(): bool {
		return Permissions::has_sales_manager_access();
	}

	/**
	 * Task report, through the screen's own route.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_task_report( array $input ) {
		return self::entity_report( '/reports/tasks', $input, array( 'status', 'contact_id', 'owner_id' ) );
	}

	/**
	 * Contract report, through the screen's own route.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_contract_report( array $input ) {
		return self::entity_report( '/reports/contracts', $input, array( 'status', 'contact_id', 'owner_id', 'currencies' ) );
	}

	/**
	 * Deals created over time, plus the leaderboard for those who may see it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_pipeline_report( array $input ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::enum( $input['frequency'] ?? null, array( 'daily', 'weekly', 'monthly' ), 'frequency' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$by_date = RestRead::get( '/reports/deals-by-date', $input, array( 'days_back', 'frequency' ) );
		if ( is_wp_error( $by_date ) ) {
			return $by_date;
		}

		$out = array(
			'deals_by_date' => $by_date['deals_by_date'] ?? array(),
			'date_range'    => $by_date['date_range'] ?? array(),
		);

		// The leaderboard names other people's totals, so it is the route's own
		// refusal that decides; someone it refuses simply does not get that part.
		$board = RestRead::get( '/reports/deals-leaderboard', $input, array( 'days_back' ) );
		if ( ! is_wp_error( $board ) ) {
			$out['leaderboard'] = $board['deals_leaderboard'] ?? array();
		}

		$out['currency_note'] = __( 'Figures are grouped by currency and must not be added together across currencies.', 'doublescale' );

		return $out;
	}

	/**
	 * Shared by the task and contract reports.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $route Report route.
	 * @param array<string, mixed> $input Ability input.
	 * @param array<int, string>   $extra Extra input keys the report accepts.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function entity_report( string $route, array $input, array $extra ) {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::date( $input['date_from'] ?? null, 'date_from' ),
				AbilityInput::date( $input['date_to'] ?? null, 'date_to' ),
				AbilityInput::enum( $input['frequency'] ?? null, array( 'daily', 'weekly', 'monthly' ), 'frequency' ),
				AbilityInput::id( $input['contact_id'] ?? null, 'contact_id' ),
				AbilityInput::id( $input['owner_id'] ?? null, 'owner_id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		if ( ! empty( $input['date_from'] ) && ! empty( $input['date_to'] ) && (string) $input['date_from'] > (string) $input['date_to'] ) {
			return new \WP_Error(
				'doublescale_invalid_date',
				__( 'date_from must not be after date_to.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$report = RestRead::get( $route, $input, array_merge( array( 'date_from', 'date_to', 'days_back', 'frequency' ), $extra ) );

		return is_array( $report ) ? self::unmix_currencies( $report ) : $report;
	}

	/**
	 * Drop a money total that adds several currencies together.
	 *
	 * The screen shows one figure in the display currency beside a per-currency
	 * list; an assistant reading the figure alone would report euros and dollars
	 * summed as one amount. Where the per-currency list holds more than one
	 * currency, the combined figure becomes null and the list stays.
	 *
	 * @param array<string, mixed> $node Report or part of it.
	 * @return array<string, mixed>
	 */
	private static function unmix_currencies( array $node ): array {
		foreach ( array( 'value' => 'value_by_currency', 'previous_value' => 'previous_by_currency' ) as $total => $split ) {
			if ( isset( $node[ $split ] ) && is_array( $node[ $split ] ) && count( $node[ $split ] ) > 1 && array_key_exists( $total, $node ) ) {
				$node[ $total ]            = null;
				$node['change']            = null;
				$node['currencies_note']   = __( 'Several currencies: read the per-currency amounts; they are not added together.', 'doublescale' );
			}
		}

		foreach ( $node as $key => $child ) {
			if ( is_array( $child ) ) {
				$node[ $key ] = self::unmix_currencies( $child );
			}
		}

		return $node;
	}

	/**
	 * Refuse a window that is not real dates, or that runs backwards.
	 *
	 * A made-up date used to reach the database, which raised its own error
	 * and printed it ahead of the JSON reply, so the client lost the
	 * connection instead of being told which date was wrong. A reversed range
	 * silently returned nothing, which reads as "no revenue".
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return \WP_Error|null
	 */
	private static function invalid_window( array $input ): ?\WP_Error {
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::date( $input['date_from'] ?? null, 'date_from' ),
				AbilityInput::date( $input['date_to'] ?? null, 'date_to' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		list( $from, $to ) = self::window( $input );
		if ( $from > $to ) {
			return new \WP_Error(
				'doublescale_invalid_date',
				__( 'date_from must not be after date_to.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Resolve the requested window, defaulting to the last 12 months.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array{0: string, 1: string}
	 */
	private static function window( array $input ): array {
		$to   = ! empty( $input['date_to'] ) ? (string) $input['date_to'] : gmdate( 'Y-m-d' );
		$from = ! empty( $input['date_from'] )
			? (string) $input['date_from']
			: gmdate( 'Y-m-d', strtotime( '-12 months' ) );

		return array( $from, $to );
	}

	/**
	 * Invoiced and collected totals per currency and month.
	 *
	 * Built from the invoice table rather than the ReportPeriod services: those
	 * are shaped for the dashboard's filter UI, and an agent needs the plain
	 * figures with their currency attached.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_revenue_report( array $input ) {
		$invalid = self::invalid_window( $input );
		if ( $invalid ) {
			return $invalid;
		}

		list( $from, $to ) = self::window( $input );

		// A draft has billed nobody yet, so it is not revenue (and its blank
		// currency was being counted in the site's).
		$rows = InvoiceModel::query()
			->where( 'status', '!=', \DoubleScale\Modules\Documents\Constants\InvoiceStatus::DRAFT )
			->where( 'invoice_date', '>=', $from )
			->where( 'invoice_date', '<=', $to )
			->get();

		$by_currency = array();

		foreach ( $rows as $invoice ) {
			$currency = CurrencyResolver::resolve( $invoice );
			$month    = substr( (string) $invoice->invoice_date, 0, 7 );

			if ( ! isset( $by_currency[ $currency ] ) ) {
				$by_currency[ $currency ] = array(
					'currency'  => $currency,
					'invoiced'  => 0.0,
					'collected' => 0.0,
					'count'     => 0,
					'by_month'  => array(),
				);
			}

			$total   = (float) $invoice->total;
			$applied = (float) $invoice->amount_paid;

			$by_currency[ $currency ]['invoiced']  += $total;
			$by_currency[ $currency ]['collected'] += $applied;
			++$by_currency[ $currency ]['count'];

			if ( ! isset( $by_currency[ $currency ]['by_month'][ $month ] ) ) {
				$by_currency[ $currency ]['by_month'][ $month ] = array(
					'invoiced'  => 0.0,
					'collected' => 0.0,
				);
			}
			$by_currency[ $currency ]['by_month'][ $month ]['invoiced']  += $total;
			$by_currency[ $currency ]['by_month'][ $month ]['collected'] += $applied;
		}

		foreach ( $by_currency as $code => $bucket ) {
			ksort( $by_currency[ $code ]['by_month'] );
			$by_currency[ $code ]['outstanding'] = $bucket['invoiced'] - $bucket['collected'];
		}

		return array(
			'date_from'     => $from,
			'date_to'       => $to,
			'currencies'    => array_values( $by_currency ),
			'scope'         => 'all',
			'currency_note' => __( 'Figures are grouped by currency and must not be added together across currencies.', 'doublescale' ),
		);
	}

	/**
	 * Contact growth over the window.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_contact_growth( array $input ) {
		$invalid = self::invalid_window( $input );
		if ( $invalid ) {
			return $invalid;
		}

		list( $from, $to ) = self::window( $input );

		// Deliberately NOT ReportingService::get_contact_growth(): that method
		// calls groupByRaw(), which the vendored Eloquent build does not
		// provide, so it throws. It has no callers anywhere in either plugin —
		// it is dead, broken code, and wrapping it would only surface the
		// breakage to agents.
		// Counted over the contacts the caller may see, like list-contacts.
		$rows = \DoubleScale\Core\Scope\OwnerScope::current()->apply_contact_visibility( ContactModel::query() )
			->where( 'created_at', '>=', $from . ' 00:00:00' )
			->where( 'created_at', '<=', $to . ' 23:59:59' )
			->get();

		$by_month = array();
		foreach ( $rows as $contact ) {
			$month              = substr( (string) $contact->created_at, 0, 7 );
			$by_month[ $month ] = ( $by_month[ $month ] ?? 0 ) + 1;
		}

		ksort( $by_month );

		return array(
			'date_from'   => $from,
			'date_to'     => $to,
			'total_added' => count( $rows ),
			'by_month'    => $by_month,
		);
	}
}
