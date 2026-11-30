<?php
/**
 * Creating a draft credit note against an invoice.
 *
 * @package DoubleScale\Pro\Modules\CreditNotes
 */

namespace DoubleScale\Pro\Modules\CreditNotes\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Services\CurrencyResolver;
use DoubleScale\Modules\Documents\Constants\InvoiceStatus;
use DoubleScale\Modules\Documents\Models\InvoiceModel;
use DoubleScale\Modules\Documents\Services\TotalsCalculator;
use DoubleScale\Modules\Sales\Capabilities;
use DoubleScale\Modules\Sales\Services\SalesNumbering;
use DoubleScale\Pro\Modules\CreditNotes\Constants\CreditNoteStatus;
use DoubleScale\Pro\Modules\CreditNotes\Models\CreditNoteModel;

/**
 * Draft only, and always tied to an invoice.
 *
 * The invoice decides the customer and the currency, and caps the amount: this
 * note plus every other note on that invoice that is not void may not exceed it.
 * A draft cannot be applied to an invoice, so nothing moves until a person
 * reviews it.
 */
final class CreditNoteDraftAbilities {

	private const MAX_LINES  = 100;
	private const MAX_AMOUNT = 999999999.99;
	private const MAX_REASON = 191;

	/**
	 * Ability definitions.
	 *
	 * @since 1.7.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'doublescale/create-credit-note-draft' => array(
				'module_slug'      => 'credit_notes',
				'label'            => __( 'Create a draft credit note', 'doublescale' ),
				'description'      => __( 'Create a DRAFT credit note against an existing invoice. The customer and currency come from the invoice, and the total (with any other credit notes on that invoice) cannot exceed the invoice total. Nothing is sent or applied: a person reviews it on the Credit Notes screen. Tell the user it is a draft.', 'doublescale' ),
				'category'         => AbilityCategories::SALES,
				'permission'       => array( self::class, 'can_create' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'invoice_id'       => array( 'type' => 'integer' ),
						'line_items'       => array(
							'type'        => 'array',
							'description' => 'What is credited. Each accepts: description, qty (default 1), rate, and tax_rate (percent). All zero or more.',
						),
						'reason'           => array( 'type' => 'string' ),
						'credit_note_date' => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD. Defaults to today.',
						),
						'client_note'      => array(
							'type'        => 'string',
							'description' => 'Note shown to the customer once the credit note is issued.',
						),
					),
					'required'   => array( 'invoice_id', 'line_items' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_credit_note_draft' ),
			),
		);
	}

	/**
	 * The screen's own rule for adding a credit note.
	 */
	public static function can_create(): bool {
		return Capabilities::can_view_sales()
			&& (
				Capabilities::can_manage_all_sales()
				|| Capabilities::current_user_can( 'doublescale_manage_own_sales' )
				|| Capabilities::can_assign_sales_rep()
			);
	}

	/**
	 * Run the tool.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_credit_note_draft( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'invoice_id', 'line_items' ) ),
				AbilityInput::id( $input['invoice_id'] ?? null, 'invoice_id' ),
				AbilityInput::date( $input['credit_note_date'] ?? null, 'credit_note_date' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		if ( ! doublescale_module_data_ready( 'documents' ) ) {
			return self::refuse( 'doublescale_module_inactive', __( 'Invoices are switched off, so there is no invoice to credit.', 'doublescale' ) );
		}

		$invoice = InvoiceModel::query()->where( 'id', (int) $input['invoice_id'] )->first();
		if ( ! $invoice || ! Capabilities::user_can_manage_record(
			get_current_user_id(),
			$invoice->sale_agent_user_id ? (int) $invoice->sale_agent_user_id : null
		) ) {
			// One answer for a missing invoice and for someone else's.
			return AbilityResult::not_found( __( 'No invoice found with that id.', 'doublescale' ) );
		}

		if ( InvoiceStatus::DRAFT === (string) $invoice->status ) {
			return self::refuse( 'doublescale_invoice_is_draft', __( 'This invoice is still a draft: edit it instead of crediting it.', 'doublescale' ) );
		}

		$lines = self::lines( $input['line_items'] ?? null );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}

		$total = (float) TotalsCalculator::compute( $lines )['total'];
		if ( $total <= 0 ) {
			return self::refuse( 'doublescale_invalid_value', __( 'The credited total must be more than zero.', 'doublescale' ) );
		}

		$reason = sanitize_text_field( (string) ( $input['reason'] ?? '' ) );
		if ( mb_strlen( $reason ) > self::MAX_REASON ) {
			return self::refuse( 'doublescale_invalid_value', __( 'reason must be at most 191 characters.', 'doublescale' ) );
		}

		$credit_note = new CreditNoteModel();
		$credit_note->fill(
			array(
				'status'             => CreditNoteStatus::DRAFT,
				'contact_id'         => (int) $invoice->contact_id,
				'invoice_id'         => (int) $invoice->id,
				'sale_agent_user_id' => get_current_user_id(),
				'credit_note_date'   => ! empty( $input['credit_note_date'] ) ? (string) $input['credit_note_date'] : current_time( 'Y-m-d' ),
				// A blank invoice currency follows the site's; the note must not
				// drift from it if that setting changes.
				'currency'           => (string) CurrencyResolver::resolve( $invoice ),
				'discount_type'      => 'none',
				'discount_value'     => 0,
				'adjustment'         => 0,
				'line_items'         => $lines,
				'reason'             => $reason,
				'client_note'        => sanitize_textarea_field( (string) ( $input['client_note'] ?? '' ) ),
			)
		);

		// The cap and the save happen under one lock per invoice, so two calls
		// at once cannot both fit under it.
		global $wpdb;
		$lock = 'ds_credit_' . md5( $wpdb->prefix . (int) $invoice->id );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return self::refuse( 'doublescale_busy', __( 'This invoice is being credited right now. Try again.', 'doublescale' ) );
		}

		try {
			$over = self::over_invoice( $invoice, $total );
			if ( $over ) {
				return $over;
			}
			SalesNumbering::save_with_retry( $credit_note );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		$fresh = $credit_note->fresh();

		return array(
			'created'            => true,
			'credit_note_id'     => (int) $fresh->id,
			'credit_note_number' => (string) $fresh->credit_note_number,
			'status'             => (string) $fresh->status,
			'invoice_id'         => (int) $invoice->id,
			'total'              => (float) $fresh->total,
			'currency'           => (string) $fresh->currency,
			'sent'               => false,
			'note'               => __( 'This is a draft. Nothing was sent or applied to the invoice.', 'doublescale' ),
		);
	}

	/**
	 * Whether this credit would pass what the invoice can still take.
	 *
	 * @param InvoiceModel $invoice Invoice.
	 * @param float        $total   Requested credit.
	 * @return \WP_Error|null
	 */
	private static function over_invoice( $invoice, float $total ): ?\WP_Error {
		$credited  = (float) CreditNoteModel::query()
			->where( 'invoice_id', (int) $invoice->id )
			->where( 'status', '!=', CreditNoteStatus::VOID )
			->sum( 'total' );
		$available = round( (float) $invoice->total - $credited, 2 );
		if ( $total > $available + 0.001 ) {
			return self::refuse(
				'doublescale_credit_over_invoice',
				sprintf(
					/* translators: 1: requested total, 2: invoice total, 3: amount already on credit notes, 4: amount left */
					__( 'The credit (%1$s) is more than this invoice can still take. Invoice total: %2$s, already on credit notes (drafts included): %3$s, left: %4$s.', 'doublescale' ),
					number_format( $total, 2, '.', '' ),
					number_format( (float) $invoice->total, 2, '.', '' ),
					number_format( $credited, 2, '.', '' ),
					number_format( max( 0, $available ), 2, '.', '' )
				)
			);
		}

		return null;
	}

	/**
	 * Validate the lines and shape them as documents store them.
	 *
	 * @param mixed $raw Agent-supplied lines.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function lines( $raw ) {
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > self::MAX_LINES ) {
			return self::refuse( 'doublescale_invalid_value', __( 'line_items must be a list of 1 to 100 objects.', 'doublescale' ) );
		}

		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				return self::refuse( 'doublescale_invalid_value', __( 'line_items must be a list of 1 to 100 objects.', 'doublescale' ) );
			}

			$numbers = array(
				'qty'      => $item['qty'] ?? ( $item['quantity'] ?? 1 ),
				'rate'     => $item['rate'] ?? null,
				'tax_rate' => $item['tax_rate'] ?? 0,
			);
			foreach ( $numbers as $key => $number ) {
				if ( ! is_numeric( $number ) || ! is_finite( (float) $number ) || (float) $number < 0 || (float) $number > self::MAX_AMOUNT ) {
					/* translators: %s: line item key */
					return self::refuse( 'doublescale_invalid_value', sprintf( __( 'Every line item needs %s as a number of zero or more.', 'doublescale' ), $key ) );
				}
			}

			$line = array(
				'description' => sanitize_text_field( (string) ( $item['description'] ?? '' ) ),
				'qty'         => (float) $numbers['qty'],
				'rate'        => (float) $numbers['rate'],
				'amount'      => (float) $numbers['qty'] * (float) $numbers['rate'],
			);
			if ( (float) $numbers['tax_rate'] > 0 ) {
				$line['tax'] = array(
					array(
						'name' => __( 'Tax', 'doublescale' ),
						'rate' => (float) $numbers['tax_rate'],
					),
				);
			}
			$out[] = $line;
		}

		return $out;
	}

	/**
	 * An error naming what was wrong.
	 *
	 * @param string $code Error code.
	 * @param string $message Message for the caller.
	 * @return \WP_Error
	 */
	private static function refuse( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
