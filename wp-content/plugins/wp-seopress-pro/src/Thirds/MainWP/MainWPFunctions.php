<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );
}

/**
 * Activate a PRO licence key sent by MainWP Child.
 *
 * Runs the same activation as the License page, the automatic activation and
 * the REST endpoint, so a key activated from a MainWP Dashboard leaves the
 * site in the same state: stale error cleared, expiry stored, updater caches
 * invalidated, and the key left alone when SEOPRESS_LICENSE_KEY is defined.
 *
 * @param string $licence The licence key.
 *
 * @return true|\WP_Error
 */
function seopress_save_pro_licence( $licence ) {
	// The shared activation helper sits with the License page callbacks, which
	// only load in wp-admin. MainWP Child calls this from its own request.
	if ( ! function_exists( 'seopress_pro_run_license_activation' ) ) {
		require_once SEOPRESS_PRO_PLUGIN_DIR_PATH . 'inc/admin/callbacks/License.php';
	}

	$licence = trim( (string) $licence );

	if ( '' === $licence ) {
		return new \WP_Error( 500, __( 'Please enter a license key.', 'wp-seopress-pro' ) );
	}

	$result = seopress_pro_run_license_activation( $licence );

	if ( $result['success'] ) {
		return true;
	}

	if ( '' !== $result['message'] ) {
		// Shown on the License page, as for the other activation paths.
		update_option( 'seopress_pro_license_key_error', $result['message'] );

		return new \WP_Error( 500, $result['message'] );
	}

	// The store answered, but the licence is not valid for this site.
	return new \WP_Error( 500, seopress_pro_license_error_message( '' ) );
}

/**
 * Reset licence key
 *
 * @return void
 */
function seopress_reset_pro_licence() {
	delete_option( 'seopress_pro_license_status' );
	delete_option( 'seopress_pro_license_key' );
}
