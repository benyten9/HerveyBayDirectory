<?php
/**
 * Hourly cap on the drafts an agent can create.
 *
 * @package DoubleScale\Core
 */

namespace DoubleScale\Core\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps an agent that loops, or one steered by hostile text, from filling the
 * campaigns and automations lists with drafts a person then has to clear out.
 *
 * Counted per user over a rolling hour, in a transient. Only creation is
 * counted: editing a draft that already exists adds nothing to clean up.
 */
final class DraftThrottle {

	/**
	 * Drafts one user may create per hour unless the filter says otherwise.
	 *
	 * @var int
	 */
	private const DEFAULT_LIMIT = 30;

	/**
	 * Count one creation and refuse it when the hour's allowance is spent.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error|null Null when the creation may go ahead.
	 */
	public static function take(): ?\WP_Error {
		/**
		 * Filters how many drafts one user may create per hour through the
		 * agent tools. Return 0 to turn the cap off.
		 *
		 * @since 1.0.0
		 *
		 * @param int $limit Drafts per user per hour.
		 */
		$limit = (int) apply_filters( 'doublescale_ability_draft_limit', self::DEFAULT_LIMIT );

		if ( $limit < 1 ) {
			return null;
		}

		$key  = 'doublescale_draft_throttle_' . get_current_user_id();
		$used = (int) get_transient( $key );

		if ( $used >= $limit ) {
			return new \WP_Error(
				'doublescale_draft_limit',
				sprintf(
					/* translators: %d: drafts per hour. */
					__( 'Draft limit reached: at most %d campaign or automation drafts can be created per hour through this tool. Ask the user to review the existing drafts first.', 'doublescale' ),
					$limit
				),
				array( 'status' => 429 )
			);
		}

		// The window starts with the first draft and is not extended by later
		// ones, so the allowance really is per hour.
		if ( 0 === $used ) {
			set_transient( $key, 1, HOUR_IN_SECONDS );
		} else {
			$expires = (int) get_option( '_transient_timeout_' . $key );
			$ttl     = $expires > time() ? $expires - time() : HOUR_IN_SECONDS;
			set_transient( $key, $used + 1, $ttl );
		}

		return null;
	}
}
