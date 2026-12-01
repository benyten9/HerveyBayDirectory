<?php
/**
 * The one place that builds the WordPress prompt for an own-provider route.
 *
 * Runtime generation and the non-generating readiness preflight both call this class, so the preflight
 * can never drift from the constraints the runtime enforces.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\AI;

use DirectoristAIPro\Orchestration\ModelException;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

// phpcs:disable WordPress.WP.CapitalPDangit -- This literal is an AI source identifier, not display text.

/** Builder constraints: WordPress AI support, route binding, temperature, function declarations. */
final class OwnProviderRequest {

	/** Sampling temperature every text request sets, and therefore every readiness check. */
	public const TEMPERATURE = 0.1;

	/** Timeout of an image request. */
	public const IMAGE_TIMEOUT = 120.0;

	/** Name of the representative declaration a preflight carries; chat, listing and builder text requests declare functions. */
	public const PROBE_FUNCTION = 'directorist_ai_preflight';

	/**
	 * Fail unless WordPress AI support is available.
	 *
	 * @throws ModelException When support is disabled or missing.
	 */
	public static function assert_available(): void {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! function_exists( 'wp_supports_ai' ) || ! wp_supports_ai() ) {
			throw new ModelException( 'provider_unavailable', 'WordPress AI support is disabled or unavailable.' );
		}
	}

	/**
	 * The native text builder with every constraint a text request carries.
	 *
	 * @param string     $prompt Prompt text.
	 * @param string     $system System instruction.
	 * @param int        $max_tokens Output token cap.
	 * @param float      $timeout Request timeout in seconds.
	 * @param array|null $declarations Exact function declarations, or null to use abilities.
	 * @param array      $abilities Ability names used when no declarations are given.
	 * @param array      $snapshot Captured source policy.
	 * @param string     $task Modality the route is bound for.
	 * @param array      $omit Constraints a diagnosis leaves out: temperature, tools. A request never passes this.
	 * @throws ModelException When the selected route cannot be bound.
	 */
	public static function text_builder( string $prompt, string $system, int $max_tokens, float $timeout, ?array $declarations, array $abilities, array $snapshot, string $task, array $omit = array() ): object {
		$builder = wp_ai_client_prompt( $prompt )
			->using_system_instruction( $system )
			->using_max_tokens( $max_tokens );
		if ( ! in_array( 'temperature', $omit, true ) ) {
			$builder = $builder->using_temperature( self::TEMPERATURE );
		}
		$builder = $builder
			->using_candidate_count( 1 )
			->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => $timeout ) ) );
		$builder = Routing::bind( $builder, $snapshot, $task );
		if ( in_array( 'tools', $omit, true ) ) {
			return $builder;
		}
		if ( null !== $declarations && $declarations ) {
			$builder->using_function_declarations( ...$declarations );
		} elseif ( null === $declarations && $abilities ) {
			$builder->using_abilities( ...$abilities );
		}
		return $builder;
	}

	/**
	 * The native image builder.
	 *
	 * @param string $prompt Image brief.
	 * @param array  $snapshot Captured source policy.
	 * @throws ModelException When the selected route cannot be bound.
	 */
	public static function image_builder( string $prompt, array $snapshot ): object {
		$builder = wp_ai_client_prompt( $prompt )
			->using_candidate_count( 1 )
			->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => self::IMAGE_TIMEOUT ) ) );
		return Routing::bind( $builder, $snapshot, 'image' );
	}

	/**
	 * Admit generation only on an explicit native yes.
	 *
	 * @param object $builder Configured native builder.
	 * @param string $task Modality, for the failure notice.
	 * @throws ModelException When support is absent or cannot be established.
	 */
	public static function assert_supported( object $builder, string $task ): void {
		$code = self::support_code( $builder, $task );
		if ( null !== $code ) {
			throw new ModelException( $code, FailureNotice::message( $code, 'wordpress', $task ) );
		}
	}

	/**
	 * Null when generation is supported, otherwise the stable refusal code.
	 *
	 * @param object $builder Configured native builder.
	 * @param string $task Modality.
	 */
	private static function support_code( object $builder, string $task ): ?string {
		try {
			$supported = 'image' === $task ? $builder->is_supported_for_image_generation() : $builder->is_supported_for_text_generation();
		} catch ( \Throwable $error ) {
			return 'provider_capability_unknown';
		}
		// Some native wrapper errors return the builder; only an explicit true admits generation.
		if ( true === $supported ) {
			return null;
		}
		return false === $supported ? 'unsupported_provider_capability' : 'provider_capability_unknown';
	}

	/**
	 * Evaluate, without generating, whether the runtime would accept this route.
	 *
	 * @param array  $snapshot Captured source policy for the feature.
	 * @param string $task Modality: text, image or vision.
	 * @return array ready, code, reason and the constraints the route lacks.
	 */
	public static function preflight( array $snapshot, string $task ): array {
		$fail = static fn( string $code, string $reason, array $missing = array() ): array => array(
			'ready'   => false,
			'code'    => $code,
			'reason'  => $reason,
			'missing' => $missing,
		);
		try {
			self::assert_available();
		} catch ( ModelException $error ) {
			return $fail( 'provider_unavailable', __( 'WordPress AI support is turned off on this site.', 'directorist-ai' ) );
		}
		try {
			$build   = static fn( array $omit = array() ): object => 'image' === $task
				? self::image_builder( 'Provider capability check.', $snapshot )
				: self::text_builder(
					'Provider capability check.',
					'Provider capability check.',
					16,
					self::IMAGE_TIMEOUT,
					array( new FunctionDeclaration( self::PROBE_FUNCTION, 'Capability probe that is never sent.', array( 'type' => 'object' ) ) ),
					array(),
					$snapshot,
					$task,
					$omit
				);
			$builder = $build();
		} catch ( ModelException $error ) {
			if ( 'provider_configuration_changed' === $error->error_code() ) {
				return $fail( 'provider_configuration_changed', __( 'The connector model changed after this route was saved. Choose the model again.', 'directorist-ai' ) );
			}
			return $fail( 'provider_unavailable', __( 'The selected provider or model is not available on this site.', 'directorist-ai' ) );
		} catch ( \Throwable $error ) {
			return $fail( 'provider_capability_unknown', __( 'WordPress could not verify this connection.', 'directorist-ai' ) );
		}
		$code = self::support_code( $builder, $task );
		if ( null === $code ) {
			return array(
				'ready'   => true,
				'code'    => '',
				'reason'  => '',
				'missing' => array(),
			);
		}
		if ( 'provider_capability_unknown' === $code ) {
			return $fail( $code, __( 'WordPress could not verify this connection.', 'directorist-ai' ) );
		}
		// Support is a conjunction of constraints: probe each alone on top of the bare request.
		$missing = array();
		try {
			if ( 'image' === $task ) {
				$missing[] = 'image_generation';
			} elseif ( null !== self::support_code( $build( array( 'temperature', 'tools' ) ), $task ) ) {
				$missing[] = 'text_generation';
			} else {
				if ( null !== self::support_code( $build( array( 'temperature' ) ), $task ) ) {
					$missing[] = 'function_calling';
				}
				if ( null !== self::support_code( $build( array( 'tools' ) ), $task ) ) {
					$missing[] = 'temperature';
				}
			}
		} catch ( \Throwable $error ) {
			$missing = array();
		}
		$names  = array(
			'image_generation' => __( 'image creation', 'directorist-ai' ),
			'text_generation'  => __( 'text generation with the basic request settings this plugin sends', 'directorist-ai' ),
			'function_calling' => __( 'tool calling', 'directorist-ai' ),
			'temperature'      => __( 'the temperature setting', 'directorist-ai' ),
		);
		$reason = $missing
			/* translators: %s: comma-separated list of capabilities the model lacks. */
			? sprintf( __( 'The selected model does not support %s.', 'directorist-ai' ), implode( ' ' . __( 'and', 'directorist-ai' ) . ' ', array_map( static fn( string $key ): string => $names[ $key ], $missing ) ) )
			: __( 'The selected model does not support the request settings this plugin sends.', 'directorist-ai' );
		return $fail( $code, $reason, $missing );
	}

	/** Longest a cached result is trusted when nothing visible about the connector changed. */
	public const CACHE_SECONDS = 900;

	/**
	 * Signature of everything the result depends on besides the route: WordPress AI support, WordPress and plugin
	 * versions, the active plugins (connectors are plugins) and which registered providers are configured.
	 */
	private static function connector_signature(): string {
		$providers = array();
		if ( class_exists( \WordPress\AiClient\AiClient::class ) ) {
			$registry = \WordPress\AiClient\AiClient::defaultRegistry();
			foreach ( $registry->getRegisteredProviderIds() as $id ) {
				try {
					$providers[ $id ] = (bool) $registry->isProviderConfigured( $id );
				} catch ( \Throwable $error ) {
					$providers[ $id ] = null;
				}
			}
		}
		$active = (array) get_option( 'active_plugins', array() );
		sort( $active );
		return hash(
			'sha256',
			wp_json_encode(
				array(
					function_exists( 'wp_supports_ai' ) && wp_supports_ai(),
					get_bloginfo( 'version' ),
					defined( 'DIRECTORIST_AI_PRO_VERSION' ) ? DIRECTORIST_AI_PRO_VERSION : '',
					defined( 'ATBDP_VERSION' ) ? ATBDP_VERSION : '',
					$active,
					$providers,
				)
			)
		);
	}

	/**
	 * Reuse a preflight result until the route or the connector changes.
	 *
	 * @param string   $route Modality, provider and model.
	 * @param callable $compute Produces the result.
	 */
	private static function cached( string $route, callable $compute ): array {
		$key    = 'dai_pf_' . substr( hash( 'sha256', $route . '|' . self::connector_signature() ), 0, 40 );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['ready'], $cached['code'], $cached['reason'], $cached['missing'] ) ) {
			return $cached;
		}
		$result = $compute();
		// A transient inability to verify is retried on the next read rather than remembered.
		if ( 'provider_capability_unknown' !== $result['code'] ) {
			set_transient( $key, $result, self::CACHE_SECONDS );
		}
		return $result;
	}

	/**
	 * Preflight every own-provider task of the saved policy, one check per distinct route.
	 *
	 * @param array $settings Normalized saved policy.
	 * @return array Result by task key; managed and workflow tasks are absent.
	 */
	public static function readiness( array $settings ): array {
		$profiles = array(
			'visitor' => 'visitor',
			'listing' => 'owner',
			'builder' => 'builder',
			'admin'   => 'admin',
			'image'   => 'admin',
		);
		$modality = array( 'image' => 'image' );
		$results  = array();
		$memo     = array();
		foreach ( Settings::TASKS as $task ) {
			$route  = $settings['task_routes'][ $task ];
			$source = 'inherit' === $route['source'] ? $settings['default_source'] : $route['source'];
			if ( 'wordpress' !== $source ) {
				continue;
			}
			// No own-provider runtime path builds a vision request yet, so there is no constraint set to mirror.
			if ( 'vision' === $task ) {
				continue;
			}
			$type = $modality[ $task ] ?? 'text';
			$key  = $type . '|' . $route['provider_id'] . '|' . $route['model_id'];
			if ( ! isset( $memo[ $key ] ) ) {
				$memo[ $key ] = self::cached( $key, static fn(): array => self::preflight( Settings::snapshot( $profiles[ $task ] ), $type ) );
			}
			$results[ $task ] = array(
				'provider_id' => $route['provider_id'],
				'model_id'    => $route['model_id'],
			) + $memo[ $key ];
		}
		return $results;
	}
}
