<?php
/**
 * Declaration-aware input reservations without provider or network access.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Orchestration;

use DirectoristAIPro\Validation\ContractException;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

/**
 * Calibrated, script-aware input reservation plus bounded framing.
 *
 * The estimate is an upper bound, not a measurement. Calibration (managed layout
 * and chat receipts, 399 distinct requests, DeepSeek-V4-Flash): the service
 * reported 3.67 to 4.90 request bytes per input token, 3.98 median for layout and
 * 4.75 for chat. ASCII therefore reserves one token per 3.0 bytes, a 22% margin
 * over the worst observed 3.67. The eval corpus has no long Arabic or CJK
 * request, so those scripts cannot be calibrated from real usage. They reserve
 * deliberately pessimistic per-character costs instead (see script_tokens), and
 * any provider rejection still surfaces as a provider error, never silent
 * truncation. Unverified context keeps its separate 64,000 ceiling.
 */
final class ProviderInputBudget {
	private const MAX_INPUT    = 64000;
	private const FRAME_TOKENS = 16;

	/**
	 * The service admits ceil(serialized body bytes / 3) + 4096. The plugin never estimates lower, so it
	 * reserves the same 4096 plus 512 tokens for the body envelope it does not serialize here.
	 */
	public const SERVICE_RESERVE_TOKENS = 4608;

	/** Reserve one token per this many ASCII bytes; worst observed ratio was 3.67. */
	public const ASCII_BYTES_PER_TOKEN = 3.0;

	/** Two-byte scripts (Arabic, Hebrew, Cyrillic, accented Latin): tokens per character. */
	public const TWO_BYTE_TOKENS = 1;

	/** Three-byte scripts (CJK, Thai, Devanagari): tokens per character. */
	public const THREE_BYTE_TOKENS = 2;

	/** Four-byte characters (emoji, rare CJK): tokens per character. */
	public const FOUR_BYTE_TOKENS = 3;

	/**
	 * Reserve tokens for one UTF-8 string by script class.
	 *
	 * @param string $text Valid UTF-8 text, unescaped.
	 * @return int Upper-bound token estimate.
	 */
	public static function script_tokens( string $text ): int {
		$two   = (int) preg_match_all( '/[\xC0-\xDF]/', $text );
		$three = (int) preg_match_all( '/[\xE0-\xEF]/', $text );
		$four  = (int) preg_match_all( '/[\xF0-\xF7]/', $text );
		$ascii = max( 0, strlen( $text ) - ( 2 * $two + 3 * $three + 4 * $four ) );
		return (int) ceil( $ascii / self::ASCII_BYTES_PER_TOKEN ) + self::TWO_BYTE_TOKENS * $two + self::THREE_BYTE_TOKENS * $three + self::FOUR_BYTE_TOKENS * $four;
	}

	/**
	 * Numeric observations from this instance's latest complete serialization.
	 *
	 * This is local admission policy evidence, never a model context capacity,
	 * provider usage report, or authority to enlarge a reservation.
	 *
	 * @var array|null
	 */
	private ?array $last_accounting = null;

	/**
	 * Read the latest redacted accounting without serializing declarations again.
	 *
	 * Oversized input retains its measured accounting. Invalid or unprepared
	 * requests clear it, so a later failure cannot inherit an earlier observation.
	 *
	 * @return array|null Detached scalar observations, or no complete observation.
	 */
	public function last_accounting(): ?array {
		return $this->last_accounting;
	}

	/**
	 * Freeze the same declaration DTOs produced by native using_abilities.
	 *
	 * @param ModelRequest $request Bounded request with exact ability names.
	 * @param bool         $omit_child_controls Whether to use native styles on newly generated factory children.
	 * @return ModelRequest Detached request with transport declaration snapshots.
	 * @throws ModelException Native declaration preparation is unavailable or invalid.
	 * @throws ContractException Complete input cannot fit after history compaction.
	 * @throws \UnexpectedValueException Unavailable declaration caught at the redacted boundary.
	 */
	public function prepare( ModelRequest $request, bool $omit_child_controls = false ): ModelRequest {
		$this->last_accounting           = null;
		$prepared                        = clone $request;
		$prepared->function_declarations = array();
		try {
			if ( ( null !== $request->builder_initial_factory || null !== $request->builder_initial_factory_json ) && ( ! $request->builder_initial_layout || null !== $request->visitor_plan_function || ! in_array( BuilderFactoryTransport::ABILITY_NAME, $request->ability_names, true ) ) ) {
				throw new \UnexpectedValueException( 'The admitted factory ability is unavailable.' );
			}
			if ( ( null !== $request->builder_read_targets || null !== $request->builder_read_targets_json ) && ( $request->builder_initial_layout || null !== $request->visitor_plan_function || ! in_array( BuilderReadTargetTransport::ABILITY_NAME, $request->ability_names, true ) ) ) {
				throw new \UnexpectedValueException( 'The admitted native read ability is unavailable.' );
			}
			if ( ( null !== $request->builder_style_targets || null !== $request->builder_style_targets_json ) && ( $request->builder_initial_layout || null !== $request->visitor_plan_function || 'set_control' !== $request->builder_change_operation || ! in_array( BuilderStyleTargetTransport::ABILITY_NAME, $request->ability_names, true ) || ( null === $request->builder_read_targets && null === $request->builder_read_targets_json ) ) ) { throw new \UnexpectedValueException( 'The admitted paired native style ability is unavailable.' ); }
			foreach ( $request->ability_names as $name ) {
				if ( ! class_exists( '\WP_AI_Client_Ability_Function_Resolver' ) ) {
					throw new \UnexpectedValueException( 'Native declaration APIs are unavailable.' );
				}
				$ability = wp_get_ability( $name );
				if ( ! $ability instanceof \WP_Ability ) {
					throw new \UnexpectedValueException( 'An exact allowlisted ability is unavailable.' );
				}
				// Reject recursive/non-JSON schemas before native lowering can recurse.
				$source = $ability->get_input_schema();
				json_encode( $source, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64 );
				// Core 7.0 passes raw schemas; 7.1 uses its public native preparation API.
				$schema  = function_exists( 'wp_prepare_json_schema_for_client' ) ? wp_prepare_json_schema_for_client( $source ) : $source;
				$factory = null;
				$read_target_declaration = null;
				$style_target_declaration = null;
				$function                 = \WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( $ability->get_name() );
				if ( BuilderReadTargetTransport::ABILITY_NAME === $ability->get_name() && ( null !== $request->builder_read_targets || null !== $request->builder_read_targets_json ) ) {
					$prepared->builder_read_targets = BuilderReadTargetTransport::prepare( $request->builder_read_targets_json ?? $request->builder_read_targets, $request->builder_read_authority_hash, $schema );
					$read_target_declaration = BuilderReadTargetTransport::declaration( $prepared->builder_read_targets );
				}
				if ( null !== $request->builder_change_operation && ! in_array( $request->builder_change_operation, array( 'insert', 'configure_saved_variants', 'set_control' ), true ) ) {
					throw new \UnexpectedValueException( 'Invalid builder declaration restriction.' ); }
				if ( ! $request->builder_initial_layout && null !== $request->builder_change_operation && BuilderFactoryTransport::ABILITY_NAME === $ability->get_name() ) {
					$schema = BuilderCreationPrompt::declaration( $schema, $request->builder_change_operation );
				}
				if ( BuilderStyleTargetTransport::ABILITY_NAME === $ability->get_name() && ( null !== $request->builder_style_targets || null !== $request->builder_style_targets_json ) ) {
					$prepared->builder_style_targets = BuilderStyleTargetTransport::prepare( $request->builder_style_targets_json ?? $request->builder_style_targets, $request->builder_read_authority_hash, $schema );
					$style_target_declaration = BuilderStyleTargetTransport::declaration( $prepared->builder_style_targets );
				}
				if ( $request->builder_initial_layout && BuilderFactoryTransport::ABILITY_NAME === $ability->get_name() ) {
					if ( null !== $request->builder_initial_factory || null !== $request->builder_initial_factory_json ) {
						$prepared->builder_initial_factory = BuilderFactoryTransport::prepare( $request->builder_initial_factory_json ?? $request->builder_initial_factory, BuilderCreationPrompt::declaration( $schema ), $omit_child_controls );
						$factory                           = BuilderFactoryTransport::declaration( $prepared->builder_initial_factory );
					} else {
						$schema = BuilderDraftTransport::declaration( BuilderCreationPrompt::declaration( $schema ) );
					}
				}
				if ( $request->builder_editor_direct && ! $request->builder_initial_layout && null === $request->visitor_plan_function
					&& null === $read_target_declaration && null === $style_target_declaration && in_array( $ability->get_name(), BuilderDraftTransport::EDITOR_ABILITIES, true ) ) {
					$schema = BuilderDraftTransport::editor_declaration( $function, $schema );
				}
				if ( null !== $request->visitor_plan_function ) {
					if ( \WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( $ability->get_name() ) !== $request->visitor_plan_function ) {
						continue; }
					$schema = $request->visitor_response ? VisitorReply::schema( $request->visitor_response_max_length ) : VisitorPlan::schema();
					if ( ! $request->visitor_response && $request->visitor_language_gate ) {
						$schema = \DirectoristAIPro\AI\LanguagePolicy::planner_schema( $schema );
					}
				}
				$declaration = $read_target_declaration ?? $style_target_declaration ?? $factory ?? new FunctionDeclaration(
					$function,
					null !== $request->visitor_plan_function ? ( $request->visitor_response ? 'Write the final concise answer from current native evidence using the exact response schema.' : 'Choose one visitor task using the current public directory catalog. Omit unused fields. Site topics use current native facts.' ) : $ability->get_description(),
					$schema ? $schema : null
				);
				json_encode( $declaration->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64 );
				$prepared->function_declarations[] = FunctionDeclaration::fromArray( $this->detach( $declaration->toArray() ) );
			}
		} catch ( \Throwable $error ) {
			throw new ModelException( 'unsupported_provider_capability', 'The native WordPress ability declarations could not be prepared safely.' );
		}
		try {
			$this->input_tokens( $prepared );
		} catch ( ContractException $error ) {
			if ( 'input_context_too_large' !== $error->error_code() ) {
				throw $error;
			}
			// This local pass happens before admission or billing. Never shorten native evidence.
			$original = $prepared->prompt;
			foreach ( array( 8, 4, 1 ) as $keep ) {
				$compact = ConversationContext::compact( $original, $keep );
				if ( null === $compact ) {
					continue;
				}
				$prepared->prompt = $compact;
				try {
					$this->input_tokens( $prepared );
					return $prepared;
				} catch ( ContractException $next ) {
					if ( 'input_context_too_large' !== $next->error_code() ) {
						throw $next;
					}
					$error = $next;
				}
			}
			throw $error;
		}
		return $prepared;
	}

	/**
	 * Reserve calibrated serialized content/tool tokens plus chat and tool framing tokens.
	 *
	 * @param ModelRequest $request Prepared native request.
	 * @return int Calibrated input upper bound with bounded framing.
	 * @throws ContractException Missing snapshots or an oversized bounded input.
	 * @throws \UnexpectedValueException Invalid snapshot caught at the redacted boundary.
	 */
	public function input_tokens( ModelRequest $request ): int {
		$this->last_accounting = null;
		if ( null === $request->function_declarations ) {
			throw new ContractException( 'unsupported_provider_capability', 'A native declaration snapshot is required for input reservation.' );
		}
		try {
			$tools = array();
			foreach ( $request->function_declarations as $declaration ) {
				if ( ! $declaration instanceof FunctionDeclaration ) {
					throw new \UnexpectedValueException( 'Invalid native declaration snapshot.' );
				}
				$tools[] = array(
					'type'     => 'function',
					'function' => $declaration->toArray(),
				);
			}
			$input = array(
				'messages'    => array(
					array(
						'role'    => 'system',
						'content' => array(
							array(
								'type' => 'text',
								'text' => $request->system_instruction,
							),
						),
					),
					array(
						'role'    => 'user',
						'content' => array(
							array(
								'type' => 'text',
								'text' => $request->prompt,
							),
						),
					),
				),
				'max_tokens'  => $request->max_tokens,
				'temperature' => 0.1,
				'n'           => 1,
			);
			if ( $tools ) {
				$input['tools'] = $tools;
			}
			// Unescaped, so script classes are measured; escaped, as wp_json_encode sends it, so the service count is met.
			$json      = json_encode( $input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 64 );
			$escaped   = json_encode( $input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64 );
			$bytes     = strlen( $json );
			$estimated = max( self::script_tokens( $json ), (int) ceil( strlen( $escaped ) / 3 ) );
		} catch ( \Throwable $error ) {
			throw new ContractException( 'unsupported_provider_capability', 'The native request declarations could not be serialized safely.' );
		}
		// Two input roles, one assistant prefill, and one frame per declared tool.
		$framing               = self::FRAME_TOKENS * ( 3 + count( $tools ) );
		$tokens                = $estimated + $framing + self::SERVICE_RESERVE_TOKENS;
		$limit                 = $request->context_capacity_verified ? min( ModelRequest::MAX_INPUT_UNITS, max( 1, $request->input_limit ) ) : min( self::MAX_INPUT, max( 1, $request->input_limit ) );
		$this->last_accounting = array(
			'revision'                        => 'calibrated-script-token-estimate-v2',
			'unit'                            => 'calibrated_token_upper_bound',
			'prompt_bytes'                    => strlen( $request->prompt ),
			'system_bytes'                    => strlen( $request->system_instruction ),
			'declared_tool_count'             => count( $tools ),
			'serialized_request_bytes'        => $bytes,
			'estimated_input_tokens'          => $estimated,
			'framing_reservation'             => $framing,
			'service_reserve'                 => self::SERVICE_RESERVE_TOKENS,
			'input_reservation'               => $tokens,
			'input_policy_limit'              => $limit,
			'fits_input_policy'               => $tokens <= $limit,
			'model_context_capacity_verified' => $request->context_capacity_verified,
		);
		if ( $tokens > $limit ) {
			throw new ContractException( 'input_context_too_large', 'The complete declared model input exceeds the bounded request size.', array( 'declared_input_limit' ) );
		}
		return $tokens;
	}

	/**
	 * Detach native JSON values while preserving array and object identity.
	 *
	 * @param mixed $value Syntax-checked native declaration value.
	 * @return mixed Detached value with unchanged shape.
	 * @throws \UnexpectedValueException Unsupported native schema value.
	 */
	private function detach( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'detach' ), $value );
		}
		if ( $value instanceof \stdClass ) {
			$copy = new \stdClass();
			foreach ( get_object_vars( $value ) as $key => $child ) {
				$copy->{$key} = $this->detach( $child );
			}
			return $copy;
		}
		if ( null !== $value && ! is_scalar( $value ) ) {
			throw new \UnexpectedValueException( 'Unsupported native schema value.' );
		}
		return $value;
	}
}
