<?php
/**
 * Creating a draft contract.
 *
 * @package DoubleScale\Pro\Modules\Contracts
 */

namespace DoubleScale\Pro\Modules\Contracts\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\SafeHtml;
use DoubleScale\Core\Scope\OwnerScope;
use DoubleScale\Core\Services\DocumentCurrency;
use DoubleScale\Modules\Contacts\Models\ContactModel;
use DoubleScale\Modules\Sales\Capabilities;
use DoubleScale\Modules\Sales\Services\SalesNumbering;
use DoubleScale\Pro\Modules\Contracts\Constants\ContractStatus;
use DoubleScale\Pro\Modules\Contracts\Models\ContractModel;
use DoubleScale\Pro\Modules\Contracts\Models\ContractTypeModel;

/**
 * Draft only: no input names a status, a sender or a signature, and the answer
 * carries no public link, so the client sees nothing until a person sends it.
 */
final class ContractDraftAbilities {

	private const MAX_SUBJECT = 255;
	private const MAX_BODY    = 100000;
	private const MAX_VALUE   = 999999999.99;

	/**
	 * Ability definitions.
	 *
	 * @since 1.7.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'doublescale/create-contract-draft' => array(
				'module_slug'      => 'contracts',
				'label'            => __( 'Create a draft contract', 'doublescale' ),
				'description'      => __( 'Create a DRAFT contract for an existing contact, assigned to you. Nothing is sent and the client cannot see it in the portal: a person reviews it and sends it from the Contracts screen. Tell the user it is a draft.', 'doublescale' ),
				'category'         => AbilityCategories::SALES,
				'permission'       => array( self::class, 'can_create' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'contact_id'       => array( 'type' => 'integer' ),
						'subject'          => array( 'type' => 'string' ),
						'description'      => array(
							'type'        => 'string',
							'description' => 'The contract text. Simple HTML is allowed.',
						),
						'contract_value'   => array(
							'type'    => 'number',
							'minimum' => 0,
						),
						'currency'         => array(
							'type'        => 'string',
							'description' => 'Three-letter code. Leave out to follow the site currency.',
						),
						'start_date'       => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD.',
						),
						'end_date'         => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD.',
						),
						'contract_type_id' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'contact_id', 'subject' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_contract_draft' ),
			),
		);
	}

	/**
	 * The screen's own rule for adding a contract.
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
	public static function create_contract_draft( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'contact_id', 'subject' ) ),
				AbilityInput::id( $input['contact_id'] ?? null, 'contact_id' ),
				AbilityInput::date( $input['start_date'] ?? null, 'start_date' ),
				AbilityInput::date( $input['end_date'] ?? null, 'end_date' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$contact = OwnerScope::current()->apply_contact_visibility( ContactModel::query() )->where( 'id', (int) $input['contact_id'] )->first();
		if ( ! $contact ) {
			return AbilityResult::not_found( __( 'No contact found with that id.', 'doublescale' ) );
		}

		$subject = sanitize_text_field( (string) $input['subject'] );
		if ( '' === $subject || mb_strlen( $subject ) > self::MAX_SUBJECT ) {
			return self::invalid( 'subject', __( 'subject must be between 1 and 255 characters of plain text.', 'doublescale' ) );
		}

		$body = (string) ( $input['description'] ?? '' );
		if ( mb_strlen( $body ) > self::MAX_BODY ) {
			return self::invalid( 'description', __( 'description is too long.', 'doublescale' ) );
		}

		$value = (float) ( $input['contract_value'] ?? 0 );
		if ( ! is_finite( $value ) || $value < 0 || $value > self::MAX_VALUE ) {
			return self::invalid( 'contract_value', __( 'contract_value must be zero or more.', 'doublescale' ) );
		}

		$currency = DocumentCurrency::sanitize_input( $input['currency'] ?? null );
		if ( is_wp_error( $currency ) ) {
			return $currency;
		}

		$start = ! empty( $input['start_date'] ) ? (string) $input['start_date'] : null;
		$end   = ! empty( $input['end_date'] ) ? (string) $input['end_date'] : null;
		if ( $start && $end && $end < $start ) {
			return self::invalid( 'end_date', __( 'end_date cannot be before start_date.', 'doublescale' ) );
		}

		$type_id = (int) ( $input['contract_type_id'] ?? 0 );
		if ( $type_id && ! ContractTypeModel::query()->where( 'id', $type_id )->exists() ) {
			return self::invalid( 'contract_type_id', __( 'No contract type has that id.', 'doublescale' ) );
		}

		$contract = new ContractModel();
		$contract->fill(
			array(
				'contact_id'       => (int) $contact->id,
				'subject'          => $subject,
				'description'      => SafeHtml::clean( $body ),
				'status'           => ContractStatus::DRAFT,
				'assigned_user_id' => get_current_user_id(),
				'contract_type_id' => $type_id ? $type_id : null,
				'contract_value'   => $value,
				'currency'         => $currency,
				'start_date'       => $start,
				'end_date'         => $end,
			)
		);
		SalesNumbering::save_with_retry( $contract );

		return array(
			'created'         => true,
			'contract_id'     => (int) $contract->id,
			'contract_number' => (string) $contract->contract_number,
			'status'          => (string) $contract->status,
			'sent'            => false,
			'note'            => __( 'This is a draft. Nothing was sent.', 'doublescale' ),
		);
	}

	/**
	 * An error naming what was wrong.
	 *
	 * @param string $field Input name.
	 * @param string $message Message for the caller.
	 * @return \WP_Error
	 */
	private static function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_value',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
