<?php
/**
 * Sends events to OttoKit in the background.
 *
 * Each delivery is one background task. A failure is retried three times
 * (after 1, 5 and 30 minutes). OttoKit answering 410 means the workflow is
 * gone, so the subscription is removed. Too many failures in a row pause it;
 * the settings screen shows why and can switch it back on.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Core\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * Background delivery.
 */
final class Delivery {

	public const GROUP = 'doublescale_ottokit';
	public const HOOK  = 'deliver';

	/**
	 * Seconds to wait before the next try, keyed by attempts already made.
	 */
	private const RETRY_DELAYS = array(
		1 => 60,
		2 => 300,
		3 => 1800,
	);

	private const TIMEOUT = 15;

	/**
	 * Task queue.
	 *
	 * @var Tasks|null
	 */
	private static $tasks = null;

	/**
	 * Register the background handler.
	 */
	public static function register(): void {
		self::tasks()->register_callback( self::HOOK, array( self::class, 'run' ), true );
	}

	/**
	 * Queue one event for one subscription.
	 *
	 * @param string               $subscription_id Subscription id.
	 * @param array<string, mixed> $payload         Event data.
	 * @param int                  $attempt         Attempt number, from 1.
	 * @param int                  $delay           Seconds to wait first.
	 */
	public static function queue( string $subscription_id, array $payload, int $attempt = 1, int $delay = 0 ): void {
		// Action Scheduler cannot queue before its store is ready; events that
		// early wait for it.
		if ( ! did_action( 'action_scheduler_init' ) ) {
			add_action(
				'action_scheduler_init',
				static function () use ( $subscription_id, $payload, $attempt, $delay ) {
					self::queue( $subscription_id, $payload, $attempt, $delay );
				}
			);
			return;
		}

		$job = array(
			'subscription_id' => $subscription_id,
			'payload'         => $payload,
			'attempt'         => $attempt,
		);

		try {
			$queued = $delay > 0
				? self::tasks()->schedule_single( time() + $delay, self::HOOK, $job )
				: self::tasks()->enqueue_async( self::HOOK, $job );
		} catch ( \Throwable $e ) {
			$queued = false;
		}

		// Nothing else shows a lost event: count it on the connection so the
		// settings screen says something went wrong.
		if ( ! $queued ) {
			Subscriptions::mark_failure( $subscription_id, __( 'The event could not be queued for sending.', 'doublescale' ) );
		}
	}

	/**
	 * Background handler.
	 *
	 * @param mixed $job Queued job.
	 */
	public static function run( $job ): void {
		if ( ! is_array( $job ) || empty( $job['subscription_id'] ) || ! is_array( $job['payload'] ?? null ) ) {
			return;
		}

		$id           = (string) $job['subscription_id'];
		$attempt      = max( 1, (int) ( $job['attempt'] ?? 1 ) );
		$subscription = Subscriptions::get( $id );

		// Removed or paused since the event: nothing to send.
		if ( null === $subscription || Subscriptions::STATUS_ACTIVE !== ( $subscription['status'] ?? '' ) ) {
			return;
		}

		$result = self::send( $subscription, $job['payload'] );

		if ( $result['ok'] ) {
			Subscriptions::mark_success( $id );
			return;
		}

		if ( 410 === $result['status'] ) {
			Subscriptions::remove( $id );
			return;
		}

		$paused = Subscriptions::mark_failure( $id, $result['error'] );
		if ( ! $paused && isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			self::queue( $id, $job['payload'], $attempt + 1, self::RETRY_DELAYS[ $attempt ] );
		}
	}

	/**
	 * POST one payload to a subscription's address.
	 *
	 * @param array<string, mixed> $subscription Subscription row.
	 * @param array<string, mixed> $payload      Event data.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public static function send( array $subscription, array $payload ): array {
		$url = (string) ( $subscription['url'] ?? '' );
		if ( '' === $url ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => __( 'No webhook address.', 'doublescale' ),
			);
		}

		// The address was checked when it was added; its DNS can change since.
		if ( ! Subscriptions::host_is_public( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => __( 'The webhook address now points inside a private network, so nothing was sent.', 'doublescale' ),
			);
		}

		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'          => 'application/json; charset=utf-8',
					'User-Agent'            => 'DoubleScale-OttoKit/' . ( defined( 'DOUBLESCALE_PRO_VERSION' ) ? DOUBLESCALE_PRO_VERSION : '1' ),
					'X-DoubleScale-Trigger' => (string) ( $payload['trigger_type'] ?? '' ),
					'X-DoubleScale-Event'   => (string) ( $payload['event_id'] ?? '' ),
				),
				'body'        => (string) wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => $response->get_error_message(),
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return array(
				'ok'     => true,
				'status' => $status,
				'error'  => '',
			);
		}

		return array(
			'ok'     => false,
			'status' => $status,
			/* translators: %d: HTTP status code */
			'error'  => sprintf( __( 'OttoKit answered with status %d.', 'doublescale' ), $status ),
		);
	}

	/**
	 * Drop every delivery still waiting (after a disconnect).
	 */
	public static function cancel_all(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::GROUP . '_' . self::HOOK );
		}
	}

	/**
	 * The task queue for this group.
	 */
	private static function tasks(): Tasks {
		if ( null === self::$tasks ) {
			self::$tasks = new Tasks( self::GROUP );
		}
		return self::$tasks;
	}
}
