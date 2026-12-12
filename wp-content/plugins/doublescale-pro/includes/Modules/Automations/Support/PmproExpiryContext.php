<?php
/**
 * Tells whether a Paid Memberships Pro level change is an expiry.
 *
 * PMPro's expiry cron runs, per membership:
 *   do_action( 'pmpro_membership_pre_membership_expiry', $user_id, $level_id );
 *   pmpro_cancelMembershipLevel() / pmpro_changeMembershipLevel( ..., 'expired' )
 *     -> do_action( 'pmpro_after_change_membership_level', 0, $user_id, $level_id );
 *   do_action( 'pmpro_membership_post_membership_expiry', $user_id, $level_id );
 *
 * so the "Cancelled" and "Level Changed" triggers (hooked on
 * pmpro_after_change_membership_level) must skip that change: only the
 * "Membership Expired" trigger should fire on expiry.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Modules\Automations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * PMPro expiry detection.
 */
class PmproExpiryContext {

	/**
	 * Whether the current level change was made by PMPro's expiry.
	 *
	 * @param int      $level_id     New level id (0 when the level was removed).
	 * @param int      $user_id      User id.
	 * @param int|null $cancel_level Level being removed, when PMPro passes it.
	 * @return bool
	 */
	public static function is_expiry( $level_id, $user_id, $cancel_level = null ): bool {
		if ( (int) $level_id !== 0 ) {
			return false;
		}

		// Inside an expiry iteration of the cron: the pre hook ran once more than the post hook.
		if ( did_action( 'pmpro_membership_pre_membership_expiry' ) > did_action( 'pmpro_membership_post_membership_expiry' ) ) {
			return true;
		}

		// Other expiry paths: PMPro marks the removed membership row 'expired' before the hook.
		global $wpdb;
		$table = isset( $wpdb->pmpro_memberships_users ) ? $wpdb->pmpro_memberships_users : '';
		if ( '' === $table || (int) $user_id <= 0 ) {
			return false;
		}

		$cancel_level = (int) $cancel_level;
		if ( $cancel_level > 0 ) {
			$status = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT status FROM {$table} WHERE user_id = %d AND membership_id = %d ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $user_id,
					$cancel_level
				)
			);
		} else {
			$status = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT status FROM {$table} WHERE user_id = %d ORDER BY modified DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $user_id
				)
			);
		}

		return 'expired' === $status;
	}
}
