<?php

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * Reading the automatic schemas printed on a post.
 *
 * Applies the conditions `inc/functions/options-automatic-rich-snippets.php`
 * checks before printing an automatic schema: the structured data module and
 * the structured data types turned on, no per-post opt out of all automatic
 * schemas, a published schema whose rules match the post, and no per-post opt
 * out of that schema.
 *
 * @since 10.5.0
 */
abstract class AutomaticSchemas {

	/**
	 * Post meta disabling every automatic schema on a post.
	 *
	 * @var string
	 */
	const DISABLE_ALL_META_KEY = '_seopress_pro_rich_snippets_disable_all';

	/**
	 * Post meta disabling some automatic schemas on a post, keyed by schema ID.
	 *
	 * @var string
	 */
	const DISABLE_META_KEY = '_seopress_pro_rich_snippets_disable';

	/**
	 * Schema meta storing the type of an automatic schema.
	 *
	 * @var string
	 */
	const TYPE_META_KEY = '_seopress_pro_rich_snippets_type';

	/**
	 * The stored types of the automatic schemas printed on a post.
	 *
	 * @param int $post_id The post.
	 *
	 * @return string[] One stored type (`services`, `localbusiness`...) per schema.
	 */
	public static function getPrintedTypes( $post_id ) { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		$post_id = (int) $post_id;

		if ( $post_id <= 0 || ! self::isEnabled() ) {
			return array();
		}

		if ( get_post_meta( $post_id, self::DISABLE_ALL_META_KEY, true ) ) {
			return array();
		}

		$matcher = seopress_pro_get_service( 'AutomaticSchemasMatcher' );

		if ( ! $matcher ) {
			return array();
		}

		$disabled = get_post_meta( $post_id, self::DISABLE_META_KEY, true );
		$types    = array();

		foreach ( array_unique( $matcher->forPost( $post_id ) ) as $schema_id ) {
			if ( is_array( $disabled ) && array_key_exists( $schema_id, $disabled ) ) {
				continue;
			}

			$types[] = (string) get_post_meta( $schema_id, self::TYPE_META_KEY, true );
		}

		return $types;
	}

	/**
	 * Whether automatic schemas are printed at all.
	 *
	 * @return bool
	 */
	private static function isEnabled() { // phpcs:ignore -- camelCase matches the surrounding service/helper classes.
		if ( ! function_exists( 'seopress_get_toggle_option' ) || '1' !== (string) seopress_get_toggle_option( 'rich-snippets' ) ) {
			return false;
		}

		$option = seopress_pro_get_service( 'OptionPro' );

		return $option && '1' === $option->getRichSnippetEnable();
	}
}
