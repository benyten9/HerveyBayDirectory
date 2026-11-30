<?php
/**
 * The site key OttoKit connects with.
 *
 * One key per site, handled the way the Zapier connection handles its key:
 * it is made on its own the first time a manager opens the OttoKit screen,
 * stays readable there with a copy button, and can be replaced. It belongs to
 * the team member it was made for: OttoKit's calls run as that person, with
 * their permissions, and their name shows on what OttoKit changes. Like the
 * Zapier key it is stored readable, so it is only ever returned by the
 * manager-only settings routes.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

defined( 'ABSPATH' ) || exit;

/**
 * Site key storage.
 */
final class KeyStore {

	public const OPTION = 'doublescale_ottokit_key';

	/**
	 * When the key was last used. Kept apart from the key row so recording a
	 * use can never write an old key back over a newer one.
	 */
	public const USED_OPTION = 'doublescale_ottokit_key_used';

	/**
	 * Every key starts with this, so a leaked one is easy to recognise.
	 */
	public const PREFIX = 'dsok_';

	/**
	 * Make a new key for a team member, replacing any key that existed.
	 *
	 * @param int $user_id Key owner.
	 * @return string The key.
	 */
	public static function create( int $user_id ): string {
		$row = self::row( $user_id );

		update_option( self::OPTION, $row, false );
		delete_option( self::USED_OPTION );

		return $row['key'];
	}

	/**
	 * A fresh key row.
	 *
	 * @param int $user_id Key owner.
	 * @return array{key: string, user_id: int, created_at: string}
	 */
	private static function row( int $user_id ): array {
		return array(
			'key'        => self::PREFIX . bin2hex( random_bytes( 24 ) ),
			'user_id'    => $user_id,
			'created_at' => gmdate( 'c' ),
		);
	}

	/**
	 * The key, made for this team member first if there is none yet.
	 *
	 * @param int $user_id Owner when a key has to be made.
	 * @return string The key.
	 */
	public static function ensure( int $user_id ): string {
		$stored = self::stored();
		if ( '' !== $stored['key'] ) {
			return $stored['key'];
		}

		// Two first openings at once must not each make a key and show one
		// that no longer works: only the first insert lands, and both read
		// back whichever key that was.
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				self::OPTION,
				maybe_serialize( self::row( $user_id ) )
			)
		);
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		$key = self::stored()['key'];
		return '' !== $key ? $key : self::create( $user_id );
	}

	/**
	 * Delete the key. Opening the OttoKit screen again makes a new one.
	 */
	public static function revoke(): void {
		delete_option( self::OPTION );
		delete_option( self::USED_OPTION );
	}

	/**
	 * Whether a key exists.
	 */
	public static function exists(): bool {
		return '' !== self::stored()['key'];
	}

	/**
	 * The team member a presented key belongs to, or 0.
	 *
	 * @param string $presented Key from the request.
	 */
	public static function resolve_user( string $presented ): int {
		$presented = trim( $presented );
		if ( '' === $presented || 0 !== strpos( $presented, self::PREFIX ) ) {
			return 0;
		}

		$stored = self::stored();
		if ( '' === $stored['key'] || ! hash_equals( $stored['key'], $presented ) ) {
			return 0;
		}

		return $stored['user_id'];
	}

	/**
	 * Record that the key was just used (at most once a minute).
	 */
	public static function touch(): void {
		$last = strtotime( (string) get_option( self::USED_OPTION, '' ) );
		if ( false !== $last && time() - $last < MINUTE_IN_SECONDS ) {
			return;
		}

		update_option( self::USED_OPTION, gmdate( 'c' ), false );
	}

	/**
	 * What the settings screen shows about the key, the key included.
	 * Only the manager-only settings routes may return this.
	 *
	 * @return array{exists: bool, key: string, user_id: int, user_name: string, created_at: string, last_used: string}
	 */
	public static function describe(): array {
		$stored = self::stored();
		$user   = $stored['user_id'] > 0 ? get_userdata( $stored['user_id'] ) : false;

		return array(
			'exists'     => '' !== $stored['key'],
			'key'        => $stored['key'],
			'user_id'    => $stored['user_id'],
			'user_name'  => $user ? (string) $user->display_name : '',
			'created_at' => $stored['created_at'],
			'last_used'  => $stored['last_used'],
		);
	}

	/**
	 * Stored row with every field present.
	 *
	 * @return array{key: string, user_id: int, created_at: string, last_used: string}
	 */
	private static function stored(): array {
		$row = get_option( self::OPTION );
		$row = is_array( $row ) ? $row : array();
		$key = isset( $row['key'] ) ? (string) $row['key'] : '';

		return array(
			'key'        => $key,
			'user_id'    => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0,
			'created_at' => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
			'last_used'  => '' !== $key ? (string) get_option( self::USED_OPTION, '' ) : '',
		);
	}
}
