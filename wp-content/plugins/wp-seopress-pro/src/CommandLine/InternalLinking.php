<?php

namespace SEOPressPro\CommandLine;

defined( 'ABSPATH' ) || exit;

use SEOPressPro\Actions\Admin\SaveSignificantKeywords;

/** Manage the index internal link suggestions are built from. */
class InternalLinking extends \WP_CLI_Command {
	/**
	 * Rebuild the internal linking index of every published post.
	 *
	 * Reads each post the way a save does, content and custom fields
	 * included. Run it once after updating, so the posts published before
	 * custom fields were read become link suggestions without being saved
	 * again one by one.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<types>]
	 * : Comma-separated post types. Defaults to every post type SEOPress
	 *   covers.
	 *
	 * [--batch-size=<number>]
	 * : Posts read per batch.
	 * ---
	 * default: 100
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp seopress internal-linking reindex
	 *     wp seopress internal-linking reindex --post_type=post,product
	 *
	 * @param array $args       Positional arguments. Unused.
	 * @param array $assoc_args Associative arguments.
	 *
	 * @return void
	 */
	public function reindex( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( seopress_get_service( 'AdvancedOption' )->getAppearanceCaMetaboxe() ) {
			\WP_CLI::error( __( 'Content analysis is disabled in SEOPress > Advanced > Appearance, so no internal linking index is kept.', 'wp-seopress-pro' ) );
		}

		$available = array_keys( seopress_get_service( 'WordPressData' )->getPostTypes() );
		$types     = $available;

		if ( isset( $assoc_args['post_type'] ) ) {
			$types   = array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $assoc_args['post_type'] ) ) ) ) );
			$unknown = array_diff( $types, $available );

			if ( empty( $types ) || ! empty( $unknown ) ) {
				\WP_CLI::error(
					sprintf(
						/* translators: %s: comma-separated list of post types */
						__( 'Choose among the post types SEOPress covers: %s.', 'wp-seopress-pro' ),
						implode( ', ', $available )
					)
				);
			}
		}

		$size    = max( 1, (int) \WP_CLI\Utils\get_flag_value( $assoc_args, 'batch-size', 100 ) );
		$indexer = new SaveSignificantKeywords();
		$total   = $indexer->countReindexable( $types );

		if ( 0 === $total ) {
			\WP_CLI::success( __( 'No published post to index.', 'wp-seopress-pro' ) );

			return;
		}

		$progress  = \WP_CLI\Utils\make_progress_bar( __( 'Indexing posts', 'wp-seopress-pro' ), $total );
		$after     = 0;
		$processed = 0;
		$indexed   = 0;

		do {
			$batch = $indexer->reindex( $types, $after, $size );

			$after      = $batch['last_id'];
			$processed += $batch['processed'];
			$indexed   += $batch['indexed'];

			$progress->tick( $batch['processed'] );

			// Every post read stays in the object cache otherwise, which a
			// large site does not survive.
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $batch['processed'] > 0 );

		$progress->finish();

		\WP_CLI::success(
			sprintf(
				/* translators: 1: number of posts read, 2: number of posts whose index was written */
				__( '%1$d posts read, index written for %2$d.', 'wp-seopress-pro' ),
				$processed,
				$indexed
			)
		);
	}
}
