<?php
/**
 * Gravatar helper.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the author of a Gravatar URL has an image on Gravatar.
 *
 * Gravatar always answers with an image: the default avatar of the site when
 * the email has none. The answer is asked with `d=404` from a background task
 * and stored with the user, per site: a page view reads it and never waits for
 * Gravatar.
 *
 * @since 10.5.0
 */
abstract class Gravatar {

	/**
	 * The cron event that asks Gravatar about one author.
	 *
	 * @since 10.5.0
	 */
	const HOOK = 'seopress_pro_check_author_gravatar';

	/**
	 * The user option holding the answer. `get_user_option()` prefixes it with
	 * the one of the site: the maximum rating is a setting of the site.
	 *
	 * @since 10.5.0
	 */
	const OPTION = '_seopress_pro_gravatar';

	/**
	 * Whether a URL is an avatar served by Gravatar for an email.
	 *
	 * @since 10.5.0
	 *
	 * @param string $url The avatar URL.
	 * @return bool
	 */
	public static function isGravatar( $url ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return 1 === preg_match( '/(^|\.)gravatar\.com$/', $host ) && 1 === preg_match( '#^/avatar(/|$)#', $path );
	}

	/**
	 * Whether a Gravatar URL is known to show the default avatar.
	 *
	 * An author never checked yet, or whose check failed, is not known to have
	 * no Gravatar. Schedules a check when the stored answer is missing or old.
	 *
	 * @since 10.5.0
	 *
	 * @param string $url     The Gravatar URL.
	 * @param int    $user_id The user ID.
	 * @return bool
	 */
	public static function isPlaceholder( $url, $user_id ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = self::getQuery( $url );

		// An author without an email has no hash in the URL, and `f=y` asks
		// for the default avatar even when the author has a Gravatar.
		if ( '' === trim( (string) substr( $path, strlen( '/avatar' ) ), '/' ) || 'y' === ( $query['f'] ?? '' ) ) {
			return true;
		}

		$stored = self::getStored( $url, $user_id );

		if ( null === $stored || time() >= $stored['next'] ) {
			self::schedule( $user_id );
		}

		return null !== $stored && false === $stored['exists'];
	}

	/**
	 * Ask Gravatar whether the author has an image and store the answer.
	 *
	 * @since 10.5.0
	 *
	 * @param int $user_id The user ID.
	 * @return void
	 */
	public static function check( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! get_option( 'show_avatars' ) || ! get_userdata( $user_id ) ) {
			return;
		}

		$url = AuthorAvatar::getSourceUrl( $user_id );

		if ( ! self::isGravatar( $url ) ) {
			return;
		}

		$response = wp_safe_remote_head(
			add_query_arg( 'd', '404', $url ),
			array(
				'timeout'     => 5,
				'redirection' => 2,
			)
		);
		$code     = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $code || 404 === $code ) {
			$exists = 200 === $code;
			$next   = WEEK_IN_SECONDS;
		} else {
			// Not an answer: keep the last one, and ask again later.
			$stored = self::getStored( $url, $user_id );
			$exists = null === $stored ? null : $stored['exists'];
			$next   = HOUR_IN_SECONDS;
		}

		update_user_option(
			$user_id,
			self::OPTION,
			array(
				'key'    => self::getKey( $url ),
				'exists' => $exists,
				'next'   => time() + $next,
			)
		);
	}

	/**
	 * Schedule a check of the author.
	 *
	 * @since 10.5.0
	 *
	 * @param int $user_id The user ID.
	 * @return void
	 */
	protected static function schedule( $user_id ) {
		// WordPress refuses it while the same event is pending.
		wp_schedule_single_event( time(), self::HOOK, array( (int) $user_id ) );
	}

	/**
	 * The stored answer for a Gravatar URL.
	 *
	 * @since 10.5.0
	 *
	 * @param string $url     The Gravatar URL.
	 * @param int    $user_id The user ID.
	 * @return array|null Null when there is none, or it is about another email or rating.
	 */
	protected static function getStored( $url, $user_id ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$stored = get_user_option( self::OPTION, $user_id );

		if ( ! is_array( $stored ) || ! array_key_exists( 'exists', $stored ) || ! isset( $stored['key'], $stored['next'] ) ) {
			return null;
		}

		return self::getKey( $url ) === $stored['key'] ? $stored : null;
	}

	/**
	 * What the answer depends on: the email, by its hash, and the maximum rating.
	 *
	 * @since 10.5.0
	 *
	 * @param string $url The Gravatar URL.
	 * @return string
	 */
	protected static function getKey( $url ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$query = self::getQuery( $url );

		return md5( wp_parse_url( $url, PHP_URL_PATH ) . '|' . ( $query['r'] ?? '' ) );
	}

	/**
	 * The query arguments of a Gravatar URL.
	 *
	 * @since 10.5.0
	 *
	 * @param string $url The Gravatar URL.
	 * @return array
	 */
	protected static function getQuery( $url ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$query = array();

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}
}
