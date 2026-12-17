<?php
/**
 * Author avatar helper.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * The avatar of an author, as published in the structured data.
 *
 * `get_avatar()` and the REST users controller follow Settings > Discussion >
 * Show Avatars, `get_avatar_url()` does not: calling it directly prints a
 * Gravatar URL, and the hash of the author's email, on sites that turned
 * avatars off.
 *
 * The default avatar of the site is not an image of the author, and Google asks
 * not to publish one, so an author without a Gravatar has no avatar here.
 *
 * @since 10.5.0
 */
abstract class AuthorAvatar {

	/**
	 * Get the URL of the author's avatar.
	 *
	 * @since 10.5.0
	 *
	 * @param int $user_id The user ID.
	 * @return string The unescaped URL, empty when there is no avatar to publish.
	 */
	public static function getUrl( $user_id ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		$user_id = (int) $user_id;
		$url     = '';

		if ( get_option( 'show_avatars' ) ) {
			$url = self::getSourceUrl( $user_id );

			// Local avatars are not on Gravatar and are published as they are.
			if ( Gravatar::isGravatar( $url ) && Gravatar::isPlaceholder( $url, $user_id ) ) {
				$url = '';
			}
		}

		/**
		 * Filter the avatar URL published in the author schemas.
		 *
		 * A site serving its own avatars can return one here, including when
		 * Show Avatars is off.
		 *
		 * @since 10.5.0
		 *
		 * @param string $url     The avatar URL, empty when Show Avatars is off or the
		 *                        author has no Gravatar.
		 * @param int    $user_id The user ID.
		 */
		return (string) apply_filters( 'seopress_pro_schemas_author_avatar_url', $url, $user_id );
	}

	/**
	 * Get the URL WordPress uses for the avatar, default avatar included.
	 *
	 * @since 10.5.0
	 *
	 * @param int $user_id The user ID.
	 * @return string The unescaped URL, empty when there is none.
	 */
	public static function getSourceUrl( $user_id ) { // phpcs:ignore -- camelCase matches the surrounding helper classes.
		return (string) get_avatar_url( (int) $user_id, array( 'size' => 512 ) );
	}
}
