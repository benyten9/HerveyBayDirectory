<?php
/**
 * Background check of the authors' Gravatars.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Actions;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Helpers\Gravatar;

/**
 * Runs the check scheduled by `Gravatar::isPlaceholder()`.
 *
 * @since 10.5.0
 */
class CheckAuthorGravatar implements ExecuteHooks {

	/**
	 * Hook into WordPress.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( Gravatar::HOOK, array( Gravatar::class, 'check' ) );
	}
}
