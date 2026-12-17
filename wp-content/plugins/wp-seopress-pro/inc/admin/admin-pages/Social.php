<?php //phpcs:ignore
/**
 * SEOPress PRO Social Networks page.
 *
 * Adds the generated social images tab, next to the free tabs that decide
 * which image is shared. Tab content is rendered by a React component
 * registered through the extension registry.
 *
 * @package SEOPress PRO
 * @subpackage Admin_Pages
 */

defined( 'ABSPATH' ) || exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );

/**
 * Add the generated images tab to Social Networks.
 *
 * It sits right after Facebook (Open Graph): both answer the same question,
 * which image a shared link carries.
 *
 * @param array $plugin_settings_tabs The plugin settings tabs.
 * @return array The plugin settings tabs.
 */
function seopress_pro_social_tabs( $plugin_settings_tabs ) {
	$ordered = array();

	foreach ( $plugin_settings_tabs as $key => $label ) {
		$ordered[ $key ] = $label;

		if ( 'tab_seopress_social_facebook' === $key ) {
			$ordered['tab_seopress_social_images'] = __( 'Generated images', 'wp-seopress-pro' );
		}
	}

	if ( ! isset( $ordered['tab_seopress_social_images'] ) ) {
		$ordered['tab_seopress_social_images'] = __( 'Generated images', 'wp-seopress-pro' );
	}

	return $ordered;
}
add_filter( 'seopress_social_tabs', 'seopress_pro_social_tabs' );
