<?php

namespace SEOPressPro\Helpers\LinksGraph;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The on/off switch of the links graph, kept with the other SEO modules.
 *
 * The page arrived switched on, so a site that has never touched the card is
 * given `'1'` the first time it loads: the dashboard card reads the stored
 * value, and an absent one would draw it as off while the page is there.
 * A site that turned it off has `'0'`, which is never overwritten.
 *
 * @since {VERSION}
 */
class Module {

	/**
	 * Key of the module in `seopress_toggle`, without its `toggle-` prefix.
	 *
	 * @var string
	 */
	const FEATURE = 'links-graph';

	/**
	 * Whether the page, its menu entry and its route are on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return function_exists( 'seopress_get_toggle_option' ) && '1' === (string) seopress_get_toggle_option( self::FEATURE );
	}

	/**
	 * Store the default state when the site has none yet.
	 *
	 * @return void
	 */
	public static function seed() {
		$toggle = get_option( 'seopress_toggle' );

		if ( ! is_array( $toggle ) ) {
			$toggle = array();
		}

		if ( array_key_exists( 'toggle-' . self::FEATURE, $toggle ) ) {
			return;
		}

		$toggle[ 'toggle-' . self::FEATURE ] = '1';

		update_option( 'seopress_toggle', $toggle );
	}
}
