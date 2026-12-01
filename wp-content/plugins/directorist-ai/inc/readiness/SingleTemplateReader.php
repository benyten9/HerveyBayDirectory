<?php
/** Read-only reader for the listing fields a builder-designed single page renders.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Readiness;

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.VariableComment -- Bounded native disclosure adapter.

/**
 * Which listing fields a custom single listing page actually renders.
 *
 * Directorist core's own setting comes first: a directory with a custom single page (enable_single_listing_page plus
 * single_listing_page) renders that page's content instead of its saved single-listing layout. The page is read, never
 * rendered, so no builder or shortcode callback runs. The page's content is then read as core would render it:
 *
 * - core single-listing shortcodes (header, section, field), which render only what the saved layout contains;
 * - Gutenberg blocks of the Directorist Gutenberg adapter (directorist-gb-integration/...), including core post blocks;
 * - Elementor widgets of the page's saved element data (directorist_listing_card_* and directorist_single_listing_*);
 * - Divi 5 modules (directorist/listings-* and friends), which are stored as blocks.
 *
 * The reader never guesses and never widens. The template that is ACTIVE for the directory is resolved first (a directory
 * block template of the Gutenberg integration, an Elementor Pro or Divi Theme Builder template, then the selected page).
 * Guest visibility is applied before anything is collected or descended into. Anything it cannot place (an unknown block,
 * widget, module or shortcode, a dynamic binding, an unregistered renderer, a condition it cannot evaluate) contributes no
 * fields and is recorded in `notes`; the template stays verified, so verified placements are answerable and everything
 * else is unavailable on that page. Only a page nothing can be read from (Bricks, Divi 4 shortcodes, unreadable data)
 * keeps the pre-reader behaviour, with the reason recorded.
 *
 * The element-to-field tables below are this plugin's own copy of the adapters' names. An element that is not in a table
 * contributes nothing, so an adapter that adds or renames elements narrows disclosure instead of widening it.
 *
 * Known limits (documented, not fixed here):
 * - Display conditions are not evaluated: any Elementor/Divi condition withholds its subtree; Gutenberg only honours
 *   boolean blockVisibility false.
 * - Template ownership is resolved from stored assignments (directory block template, one Elementor Pro or Divi Theme
 *   Builder template); several candidates are treated as unreadable and restrict a custom page to nothing verified.
 * - The element-to-field tables are a copy of the adapters' names; partial-display limits for Elementor and Divi use
 *   conservative defaults (one thumbnail, the site excerpt length) because their attributes are not read.
 * - Parsed templates are memoised by a database digest of the source rows; the freshness check at withheld() costs two
 *   light queries per call when a builder template is active.
 */
final class SingleTemplateReader {
	public const NONE       = 'none';
	public const VERIFIED   = 'verified';
	public const UNVERIFIED = 'unverified';

	private const ADAPTER_PREFIXES = array(
		'directorist-gb-integration/' => 'gutenberg',
		'directorist/'                => 'divi',
	);

	/** Slugs rendered straight from the listing by widget name. */
	private const WIDGET_SLUGS = array(
		'title'          => 'title',
		'tagline'        => 'tagline',
		'excerpt'        => 'excerpt',
		'description'    => 'description',
		'category'       => 'category',
		'location'       => 'location',
		'tag'            => 'tag',
		'pricing'        => 'pricing',
		'map'            => 'map',
		'address'        => 'address',
		'zip'            => 'zip',
		'phone'          => 'phone',
		'phone2'         => 'phone2',
		'fax'            => 'fax',
		'email'          => 'email',
		'website'        => 'website',
		'business_hours' => 'business_hours',
		'faq'            => 'faqs',
		'faqs'           => 'faqs',
		'video'          => 'video',
		'social_info'    => 'social_info',
		'thumbnail'      => 'image_upload',
		'image'          => 'image_upload',
		'images_slider'  => 'image_upload',
		'image_slider'   => 'image_upload',
		'gallery_image'  => 'image_upload',
	);

	/** Aliases from adapter spellings to the slugs above. */
	private const ALIASES = array(
		'zip_code'      => 'zip',
		'social_fields' => 'social_info',
		'faq_fields'    => 'faq',
		'phone_two'     => 'phone2',
		'pricing'       => 'pricing',
		'listing_map'   => 'map',
		'faq'           => 'faq',
		'slider'        => 'images_slider',
	);

	/** Slugs bound to one stored field by a key attribute (the block's meta key, the widget's custom field, the module's field key). */
	private const KEYED_SLUGS = array( 'phone', 'phone2', 'fax', 'email', 'website', 'address', 'zip', 'video', 'text', 'textarea', 'number', 'url', 'date', 'time', 'color', 'file', 'select', 'radio', 'checkbox', 'button', 'html' );

	/** Stock storage key of a contact element with no selector. */
	private const DEFAULT_KEYS = array(
		'phone'   => 'phone',
		'phone2'  => 'phone2',
		'email'   => 'email',
		'address' => 'address',
		'website' => 'website',
		'fax'     => 'fax',
		'zip'     => 'zip',
	);

	/** Slugs that always need an explicit key (there is no native widget to fall back to). */
	private const CUSTOM_SLUGS = array( 'text', 'textarea', 'number', 'url', 'date', 'time', 'color', 'file', 'select', 'radio', 'checkbox', 'button', 'html' );

	/** Ratings and reviews. */
	private const FLAG_SLUGS = array(
		'review' => 'review',
		'rating' => 'rating',
	);

	/** Adapter elements that show no stored native listing field: navigation, actions, other listings, author and badge UI. */
	private const IGNORED_SLUGS = array(
		'back',
		'back_button',
		'bookmark',
		'share',
		'social_share',
		'report',
		'report_abuse',
		'contact_owner_form',
		'author_info',
		'author_profile',
		'user_avatar',
		'author',
		'posted_date',
		'view_count',
		'listing_id',
		'owner_edit',
		'claim_listing',
		'compare',
		'live_chat',
		'badge_featured',
		'badge_new',
		'badge_popular',
		'badge_favorite',
		'badge_custom',
		'badges',
		'featured',
		'new',
		'popular',
		'favourite_badge',
		'claim_badge',
		'compare_badge',
		'custom_badge',
		'formgent_form',
		'directory_linking',
		'booking',
		'custom_content',
		'section_heading',
		'ai_chat',
		'link_directory',
	);

	/** Elements that render other listings; their contents are not this listing's facts. */
	private const LOOP_SLUGS = array( 'related_listings', 'listings_loop', 'listing_card_template', 'listings_header', 'listings_filters', 'listings_pagination', 'listings_search', 'all_listings', 'card_template', 'template', 'loop', 'archive', 'card' );

	/** Core and Divi blocks that carry only authored content. */
	private const STATIC_BLOCKS = array(
		'core/paragraph',
		'core/heading',
		'core/list',
		'core/list-item',
		'core/quote',
		'core/pullquote',
		'core/group',
		'core/columns',
		'core/column',
		'core/row',
		'core/stack',
		'core/spacer',
		'core/separator',
		'core/buttons',
		'core/button',
		'core/image',
		'core/cover',
		'core/details',
		'core/code',
		'core/preformatted',
		'core/verse',
		'core/table',
		'core/media-text',
		'core/more',
		'core/nextpage',
		'core/freeform',
		'core/social-links',
		'core/social-link',
		'core/html',
		'core/shortcode',
		'core/video',
		'core/audio',
		'core/embed',
		'divi/placeholder',
		'divi/section',
		'divi/row',
		'divi/row-inner',
		'divi/column',
		'divi/column-inner',
		'divi/group',
		'divi/text',
		'divi/heading',
		'divi/button',
		'divi/image',
		'divi/divider',
		'divi/blurb',
		'divi/cta',
		'divi/icon',
		'divi/code',
		'divi/accordion',
		'divi/accordion-item',
		'divi/tabs',
		'divi/tab',
		'divi/toggle',
	);

	/** Core post blocks bound to the current listing. */
	private const POST_BLOCKS = array(
		'core/post-title'          => 'title',
		'core/post-content'        => 'description',
		'core/post-excerpt'        => 'excerpt',
		'core/post-featured-image' => 'image_upload',
	);

	private const STATIC_ELEMENTOR = array( 'heading', 'text-editor', 'image', 'button', 'divider', 'spacer', 'icon', 'icon-box', 'image-box', 'video', 'html', 'shortcode', 'menu-anchor', 'social-icons', 'tabs', 'accordion', 'toggle', 'alert', 'counter', 'progress', 'testimonial', 'icon-list', 'google_maps', 'directorist_section_heading' );

	/** Elementor widgets whose names do not follow the card or single prefixes. */
	private const ELEMENTOR_EXACT = array(
		'directorist_listings_loop' => 'listings_loop',
		'directorist_social_fields' => 'social_info',
		'directorist_ai_chat'       => 'ai_chat',
	);

	private const POST_ELEMENTOR = array(
		'theme-post-title'          => 'title',
		'post-title'                => 'title',
		'theme-post-content'        => 'description',
		'post-content'              => 'description',
		'theme-post-excerpt'        => 'excerpt',
		'post-excerpt'              => 'excerpt',
		'theme-post-featured-image' => 'image_upload',
		'post-featured-image'       => 'image_upload',
	);

	/** Shortcodes WordPress itself ships that print only what the author wrote. */
	private const HARMLESS_SHORTCODES = array( 'caption', 'wp_caption', 'audio', 'video', 'embed' );

	/** Core's legacy placeholders, registered to print nothing. */
	private const EMPTY_SHORTCODES = array( 'directorist_listing_top_area', 'directorist_listing_tags', 'directorist_listing_custom_fields', 'directorist_listing_video', 'directorist_listing_map', 'directorist_listing_contact_information', 'directorist_listing_author_info', 'directorist_listing_contact_owner', 'directorist_listing_review', 'directorist_related_listings' );

	/** Parsed templates by source fingerprint (array<string,array>). */
	private static array $memo = array();

	/** Reads of read() since the last flush (tests assert a directory template is read once per scope pass). */
	public static int $reads = 0;

	/** Forget parsed pages (tests, or after block registrations change). */
	public static function flush(): void {
		self::$memo  = array();
		self::$reads = 0;
	}

	/**
	 * Read the single template one directory renders.
	 *
	 * Status is NONE when the directory renders its saved layout, VERIFIED when what the template renders was read
	 * (unknown parts contribute no fields and are listed in `notes`), and UNVERIFIED only when nothing on the page
	 * could be read at all, which keeps the pre-reader behaviour.
	 *
	 * @param int $directory Native directory term ID.
	 * @return array{status:string,source:string,reason:string,notes:array,page_id:int,fingerprint:string,targets:array}
	 */
	public static function read( int $directory ): array {
		++self::$reads;
		if ( get_directorist_option( 'disable_single_listing', false ) ) {
			return self::result( self::NONE );
		}
		$plan = self::plan( $directory );
		if ( 'none' === $plan['mode'] ) {
			return self::result( self::NONE, $plan['reason'] );
		}
		$read            = self::read_plan( $plan );
		$read['sources'] = $plan['sources'];
		return $read;
	}

	private static function read_plan( array $plan ): array {
		if ( 'unreadable' === $plan['mode'] ) {
			// Nothing can be read. A directory on its saved layout keeps it; a custom page that something else may
			// override is restricted to nothing it can verify rather than widened.
			if ( $plan['custom'] && $plan['override'] ) {
				return self::result( self::VERIFIED, $plan['reason'], $plan['source'], $plan['page_id'], null, array( $plan['reason'] ), $plan['fingerprint'] );
			}
			return self::result( $plan['custom'] ? self::UNVERIFIED : self::NONE, $plan['reason'], $plan['source'], $plan['page_id'], null, array(), $plan['fingerprint'] );
		}
		$key = md5( $plan['fingerprint'] . "\0" . $plan['mode'] . "\0" . wp_json_encode( array( get_directorist_option( 'excerpt_limit', 20 ), (bool) get_directorist_option( 'disable_list_price', 0 ), $plan['custom'] ) ) . self::registry_print() );
		if ( ! isset( self::$memo[ $key ] ) ) {
			self::$memo[ $key ] = self::parse( $plan );
			if ( count( self::$memo ) > 64 ) {
				array_shift( self::$memo );
			}
		}
		$parsed = self::$memo[ $key ];
		if ( '' !== $parsed['unreadable'] ) {
			// Nothing on the page could be read (Divi 4 shortcodes, unreadable element data): pre-reader behaviour, reason recorded.
			return self::result( self::UNVERIFIED, $parsed['unreadable'], $parsed['source'], $plan['page_id'], null, array(), $plan['fingerprint'] );
		}
		return self::result( self::VERIFIED, $parsed['notes'][0] ?? '', $parsed['source'], $plan['page_id'], $parsed['targets'], $parsed['notes'], $plan['fingerprint'] );
	}

	/**
	 * Whether the stored sources a template was read from are unchanged, read fresh from the database.
	 *
	 * Request caches are bypassed, so an edit made while a long read was running is seen at the final boundary.
	 *
	 * @param array $template A result of read().
	 */
	public static function current( array $template ): bool {
		if ( '' === ( $template['fingerprint'] ?? '' ) ) {
			return true;
		}
		$fresh = self::fingerprint( (array) ( $template['sources'] ?? array() ) );
		return hash_equals( (string) $template['fingerprint'], $fresh );
	}

	/** Compact digest of the database rows a template is read from (digest computed by the database, uncached). */
	private static function fingerprint( array $sources ): string {
		global $wpdb;
		$out = array();
		foreach ( $sources as $source ) {
			list( $kind, $id, $meta ) = $source;
			if ( 'post' === $kind ) {
				$out[] = 'p' . $id . ':' . (string) ( $wpdb->get_var( $wpdb->prepare( "SELECT SHA2(post_content, 256) FROM {$wpdb->posts} WHERE ID = %d", $id ) ) ?? uniqid( 'gone', true ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh read is the point.
			} elseif ( 'meta' === $kind ) {
				$out[] = 'm' . $id . $meta . ':' . (string) ( $wpdb->get_var( $wpdb->prepare( "SELECT SHA2(meta_value, 256) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $id, $meta ) ) ?? uniqid( 'gone', true ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh read is the point.
			} else {
				$out[] = 'c' . $id . ':' . $meta;
			}
		}
		// A row that cannot be read (deleted, database error) never compares equal, so it fails closed.
		return md5( implode( '|', $out ) );
	}

	/** A fresh raw value for one source. */
	private static function raw( array $source ): string {
		global $wpdb;
		list( $kind, $id, $meta ) = $source;
		if ( 'post' === $kind ) {
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh read is the point.
		}
		if ( 'meta' === $kind ) {
			return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $id, $meta ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A fresh read is the point.
		}
		return $meta;
	}

	/** Which adapter surfaces exist right now; a change of registry changes what a saved element renders. */
	private static function registry_print(): string {
		$names = array();
		foreach ( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			if ( 0 === strpos( $name, 'directorist' ) ) {
				$names[] = $name;
			}
		}
		$elementor = '';
		if ( class_exists( '\Elementor\Plugin', false ) && isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			$elementor = implode( ',', array_filter( array_keys( (array) \Elementor\Plugin::$instance->widgets_manager->get_widget_types() ), static fn( $n ): bool => 0 === strpos( (string) $n, 'directorist' ) ) );
		}
		return md5( implode( ',', $names ) . '|' . $elementor );
	}

	/* ------------------------------------------------------------------ which template is active */

	/**
	 * Decide what renders the single page: the saved layout, the selected custom page, or a template that overrides it.
	 *
	 * @return array{mode:string,reason:string,source:string,custom:bool,override:bool,page_id:int,fingerprint:string,sources:array,owner:?array}
	 */
	private static function plan( int $directory ): array {
		$custom  = (bool) get_directorist_type_option( $directory, 'enable_single_listing_page', false );
		$page_id = (int) get_directorist_type_option( $directory, 'single_listing_page' );
		$plan    = array(
			'mode'        => 'page',
			'reason'      => '',
			'source'      => '',
			'custom'      => $custom,
			'override'    => false,
			'page_id'     => $page_id,
			'fingerprint' => '',
			'sources'     => array(),
			'owner'       => null,
		);
		$owner   = self::owner( $directory );
		if ( null !== $owner ) {
			$plan['override'] = true;
			$plan['owner']    = $owner;
			if ( ! $owner['readable'] ) {
				return self::unreadable( $plan, $owner['reason'], $owner['kind'] );
			}
			$plan['mode']    = 'owner';
			$plan['sources'] = $owner['sources'];
			if ( $custom && $page_id > 0 ) {
				$plan['sources'][] = array( 'post', $page_id, '' );
			}
			$plan['fingerprint'] = self::fingerprint( $plan['sources'] );
			return $plan;
		}
		if ( ! $custom ) {
			$plan['mode'] = 'none';
			return $plan;
		}
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return self::unreadable( $plan, 'custom_page_unavailable', '' );
		}
		if ( '' !== (string) get_post_meta( $page_id, '_bricks_page_content_2', true ) ) {
			return self::unreadable( $plan, 'bricks_page_unreadable', 'bricks' );
		}
		$elementor           = ( did_action( 'elementor/loaded' ) || class_exists( '\Elementor\Plugin', false ) ) && 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true );
		$plan['sources']     = array( $elementor ? array( 'meta', $page_id, '_elementor_data' ) : array( 'post', $page_id, '' ) );
		$plan['source']      = $elementor ? 'elementor' : '';
		$plan['fingerprint'] = self::fingerprint( $plan['sources'] );
		return $plan;
	}

	private static function unreadable( array $plan, string $reason, string $source ): array {
		$plan['mode']        = 'unreadable';
		$plan['reason']      = $reason;
		$plan['source']      = $source;
		$plan['fingerprint'] = self::fingerprint( $plan['sources'] );
		return $plan;
	}

	/**
	 * The template that replaces the selected page for a listing of this directory, if any.
	 *
	 * Resolved from stored assignments, not from hooks (the Gutenberg integration detaches Directorist's hooks on the
	 * listing request itself): a directory single block template of the active block theme, the one Elementor Pro Theme
	 * Builder single template that targets listings, or the one Divi Theme Builder template with a body layout.
	 * Several candidates cannot be ordered here and are reported unreadable.
	 *
	 * @return array{kind:string,readable:bool,reason:string,sources:array,content:string,parts:bool}|null
	 */
	private static function owner( int $directory ): ?array {
		$post_type = defined( 'ATBDP_POST_TYPE' ) ? ATBDP_POST_TYPE : 'at_biz_dir';
		// Gutenberg block template of the directory (a stored template of a classic theme is never printed, but treating it
		// as the owner can only narrow what chat releases).
		if ( function_exists( 'get_block_template' ) && class_exists( '\DirectoristGBIntegration\Services\BlockAssetsService' ) ) {
			$term = get_term( $directory, defined( 'ATBDP_DIRECTORY_TYPE' ) ? ATBDP_DIRECTORY_TYPE : 'atbdp_listing_types' );
			$slug = $term instanceof \WP_Term ? sanitize_key( $term->slug ) : '';
			if ( '' !== $slug ) {
				foreach ( array( 'single-at_biz_dir-', 'single-at-biz-dir-', 'single-listing-' ) as $prefix ) {
					$template = get_block_template( get_stylesheet() . '//' . $prefix . $slug, 'wp_template' );
					if ( $template instanceof \WP_Block_Template ) {
						$source = ! empty( $template->wp_id ) ? array( 'post', (int) $template->wp_id, '' ) : array( 'content', $template->id, md5( (string) $template->content ) );
						return array(
							'kind'     => 'gutenberg_template',
							'readable' => true,
							'reason'   => '',
							'sources'  => array( $source ),
							'content'  => (string) $template->content,
							'parts'    => true,
						);
					}
				}
			}
		}
		// Elementor Pro Theme Builder.
		$conditions = get_option( 'elementor_pro_theme_builder_conditions', array() );
		if ( is_array( $conditions ) && ! empty( $conditions['single'] ) ) {
			$hits = array();
			foreach ( (array) $conditions['single'] as $id => $rules ) {
				$text = strtolower( (string) wp_json_encode( $rules ) );
				if ( false !== strpos( $text, strtolower( $post_type ) ) || false !== strpos( $text, 'directorist' ) || false !== strpos( $text, 'include/general' ) || false !== strpos( $text, 'include/singular"' ) ) {
					$hits[ (int) $id ] = false === strpos( $text, 'exclude/' );
				}
			}
			if ( $hits ) {
				$only = 1 === count( $hits ) && reset( $hits );
				$id   = (int) key( $hits );
				return array(
					'kind'     => 'elementor_theme_builder',
					'readable' => $only,
					'reason'   => $only ? '' : 'active_template_unreadable:elementor_theme_builder',
					'sources'  => array( array( 'meta', $id, '_elementor_data' ) ),
					'content'  => '',
					'parts'    => false,
				);
			}
		}
		// Divi Theme Builder: published templates enabled with a body layout that apply to singular listings.
		$templates = ! function_exists( 'get_posts' ) || ! function_exists( 'post_type_exists' ) || ! post_type_exists( 'et_template' ) ? array() : get_posts(
			array(
				'post_type'        => 'et_template',
				'post_status'      => 'publish',
				'numberposts'      => 50,
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded theme-builder lookup.
					array(
						'key'   => '_et_body_layout_enabled',
						'value' => '1',
					),
				),
			)
		);
		$hits      = array();
		foreach ( $templates as $template ) {
			if ( '1' !== (string) get_post_meta( $template->ID, '_et_enabled', true ) ) {
				continue;
			}
			$use = array_map( 'strval', (array) get_post_meta( $template->ID, '_et_use_on' ) );
			$not = array_map( 'strval', (array) get_post_meta( $template->ID, '_et_exclude_from' ) );
			$hit = false;
			foreach ( $use as $rule ) {
				$hit = $hit || false !== strpos( $rule, $post_type ) || 'singular:all' === $rule || 'all' === $rule || 0 === strpos( $rule, 'singular:post_type:' . $post_type );
			}
			if ( $hit ) {
				$hits[ $template->ID ] = array() === $not;
			}
		}
		if ( $hits ) {
			$template_id = (int) key( $hits );
			$layout_id   = (int) get_post_meta( $template_id, '_et_body_layout_id', true );
			$only        = 1 === count( $hits ) && reset( $hits ) && $layout_id > 0;
			return array(
				'kind'     => 'divi_theme_builder',
				'readable' => $only,
				'reason'   => $only ? '' : 'active_template_unreadable:divi_theme_builder',
				'sources'  => $layout_id > 0 ? array( array( 'post', $layout_id, '' ) ) : array(),
				'content'  => '',
				'parts'    => false,
			);
		}
		return null;
	}

	/* ------------------------------------------------------------------ parsing */

	private static function acc( string $source = '' ): array {
		return array(
			'targets'    => self::targets(),
			'notes'      => array(),
			'source'     => $source,
			'full'       => array(),
			'limit'      => array(),
			'unreadable' => '',
		);
	}

	/** Record a part the reader could not place; it contributes no fields. */
	private static function note( array &$acc, string $reason ): void {
		if ( count( $acc['notes'] ) < 20 && ! in_array( $reason, $acc['notes'], true ) ) {
			$acc['notes'][] = $reason;
		}
	}

	private static function parse( array $plan ): array {
		$acc = self::acc( $plan['source'] );
		$ctx = array(
			'depth'  => 0,
			'inline' => null,
		);
		if ( 'owner' === $plan['mode'] ) {
			$owner         = $plan['owner'];
			$acc['source'] = $owner['kind'];
			// A Divi or Elementor body prints the post content where it holds one, which is the selected page (or the saved layout).
			// Core's single-contents prints the selected custom page when one is enabled, else the saved layout.
			$single        = static function ( array &$acc ) use ( $plan ): void {
				if ( $plan['custom'] && $plan['page_id'] > 0 ) {
					$page = self::parse( self::page_plan( $plan['page_id'] ) );
					self::merge( $acc, $page );
				} else {
					$acc['targets']['all_layout'] = true;
				}
			};
			$ctx['single'] = $single;
			if ( 'gutenberg_template' !== $owner['kind'] ) {
				$ctx['inline'] = $single;
			}
			if ( 'elementor_theme_builder' === $owner['kind'] ) {
				$data = json_decode( self::raw( $owner['sources'][0] ), true );
				if ( is_array( $data ) ) {
					self::walk_elementor( $data, $acc, $ctx );
				} else {
					self::note( $acc, 'elementor_data_unreadable' );
				}
			} else {
				$content = 'gutenberg_template' === $owner['kind'] ? $owner['content'] : self::raw( $owner['sources'][0] );
				self::walk_blocks( parse_blocks( $content ), $acc, $ctx + array( 'parts' => 'gutenberg_template' === $owner['kind'] ) );
			}
			return self::finish( $acc );
		}
		$source = $plan['sources'][0];
		$raw    = self::raw( $source );
		if ( 'meta' === $source[0] ) {
			$acc['source'] = 'elementor';
			$data          = json_decode( $raw, true );
			if ( is_array( $data ) ) {
				self::walk_elementor( $data, $acc, $ctx );
			} else {
				$acc['unreadable'] = 'elementor_data_unreadable';
			}
			return self::finish( $acc );
		}
		if ( '' !== trim( $raw ) && false !== strpos( $raw, '[et_pb_' ) ) {
			// Divi 4 shortcodes: the whole page is in a format this reader does not parse, so nothing on it is verified.
			$acc['unreadable'] = 'divi_legacy_shortcodes';
			return self::finish( $acc );
		}
		self::walk_blocks( function_exists( 'parse_blocks' ) ? parse_blocks( $raw ) : array(), $acc, $ctx );
		return self::finish( $acc );
	}

	private static function page_plan( int $page_id ): array {
		$elementor = ( did_action( 'elementor/loaded' ) || class_exists( '\Elementor\Plugin', false ) ) && 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true );
		return array(
			'mode'    => 'page',
			'sources' => array( $elementor ? array( 'meta', $page_id, '_elementor_data' ) : array( 'post', $page_id, '' ) ),
			'source'  => '',
			'owner'   => null,
		);
	}

	private static function merge( array &$acc, array $other ): void {
		foreach ( array( 'sections', 'layout_fields', 'keys', 'widgets' ) as $list ) {
			$acc['targets'][ $list ] = array_merge( $acc['targets'][ $list ], $other['targets'][ $list ] );
		}
		foreach ( array( 'header', 'review', 'rating', 'all_layout', 'map_default' ) as $flag ) {
			$acc['targets'][ $flag ] = $acc['targets'][ $flag ] || $other['targets'][ $flag ];
		}
		$acc['targets']['map_seen'] = $acc['targets']['map_seen'] || $other['targets']['map_seen'];
		$acc['targets']['limits']   = array_merge( $acc['targets']['limits'], array_diff_key( $other['targets']['limits'], $acc['targets']['limits'] ) );
		foreach ( $other['notes'] as $note ) {
			self::note( $acc, $note );
		}
	}

	/** Partial displays release only what is shown: a widget with a limit keeps it unless another element shows it in full. */
	private static function finish( array $acc ): array {
		$limits = array();
		foreach ( $acc['limit'] as $widget => $specs ) {
			if ( empty( $acc['full'][ $widget ] ) ) {
				$limits[ $widget ] = 'excerpt' === $widget ? max( array_map( 'intval', $specs ) ) : $specs[0];
			}
		}
		$acc['targets']['limits']  = array_merge( $limits, $acc['targets']['limits'] );
		$acc['targets']['widgets'] = array_values( array_unique( $acc['targets']['widgets'] ) );
		$acc['targets']['keys']    = array_values( array_unique( $acc['targets']['keys'] ) );
		return $acc;
	}

	/* ------------------------------------------------------------------ blocks (Gutenberg, Divi 5) */

	private static function block_hidden( string $name, array $attrs ): bool {
		// WordPress removes a registered block whose visibility is boolean false, with everything inside it.
		if ( false === ( $attrs['metadata']['blockVisibility'] ?? null ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			return true;
		}
		// Divi display conditions (logged-in status and the like) are not evaluated here: an unevaluable condition hides the subtree.
		return ! empty( $attrs['module']['decoration']['conditions'] );
	}

	private static function walk_blocks( array $blocks, array &$acc, array $ctx ): void {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name  = $block['blockName'] ?? null;
			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$html  = (string) ( $block['innerHTML'] ?? '' );
			if ( null === $name || '' === $name ) {
				self::scan_text( $html, $acc );
				continue;
			}
			if ( self::block_hidden( $name, $attrs ) ) {
				self::note( $acc, 'hidden_for_guest:' . $name );
				continue;
			}
			if ( ! empty( $attrs['metadata']['bindings'] ) ) {
				self::note( $acc, 'block_binding:' . $name );
				continue;
			}
			if ( 'core/post-content' === $name ) {
				if ( is_callable( $ctx['inline'] ?? null ) ) {
					( $ctx['inline'] )( $acc );
				} else {
					self::place_widget( $acc, 'description' );
				}
				continue;
			}
			if ( 'divi/post-content' === $name && is_callable( $ctx['inline'] ?? null ) ) {
				( $ctx['inline'] )( $acc );
				continue;
			}
			if ( isset( self::POST_BLOCKS[ $name ] ) ) {
				self::place_widget( $acc, self::POST_BLOCKS[ $name ], self::limit_for( self::POST_BLOCKS[ $name ] ) );
				continue;
			}
			if ( 'core/template-part' === $name && ! empty( $ctx['parts'] ) ) {
				self::walk_part( $attrs, $acc, $ctx );
				continue;
			}
			if ( 'directorist/single-listing' === $name ) {
				// Directorist core's own block (the default single template of every block theme) renders single-contents.
				// On a custom single page core refuses to render it, so there it contributes nothing.
				if ( is_callable( $ctx['single'] ?? null ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
					( $ctx['single'] )( $acc );
				} else {
					self::note( $acc, 'single_listing_block_outside_template' );
				}
				continue;
			}
			foreach ( self::ADAPTER_PREFIXES as $prefix => $family ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					self::adapter_block( $name, $family, substr( $name, strlen( $prefix ) ), $attrs, $block, $acc, $ctx );
					continue 2;
				}
			}
			if ( in_array( $name, self::STATIC_BLOCKS, true ) ) {
				if ( 0 === strpos( $name, 'divi/' ) ) {
					$acc['source'] = '' === $acc['source'] ? 'divi' : $acc['source'];
					if ( self::has_dynamic( $attrs ) ) {
						self::note( $acc, 'divi_dynamic_content' );
						continue;
					}
					self::scan_divi_content( $attrs, $acc );
				}
				self::scan_text( $html, $acc );
				self::walk_blocks( (array) ( $block['innerBlocks'] ?? array() ), $acc, $ctx );
				continue;
			}
			self::note( $acc, 'unknown_block:' . $name );
		}
	}

	private static function walk_part( array $attrs, array &$acc, array $ctx ): void {
		if ( ( $ctx['depth'] ?? 0 ) >= 4 || ! function_exists( 'get_block_template' ) ) {
			self::note( $acc, 'template_part_unreadable' );
			return;
		}
		$slug  = isset( $attrs['slug'] ) && is_string( $attrs['slug'] ) ? $attrs['slug'] : '';
		$theme = isset( $attrs['theme'] ) && is_string( $attrs['theme'] ) ? $attrs['theme'] : get_stylesheet();
		$part  = '' !== $slug ? get_block_template( $theme . '//' . $slug, 'wp_template_part' ) : null;
		if ( ! $part instanceof \WP_Block_Template ) {
			self::note( $acc, 'template_part_unreadable' );
			return;
		}
		$ctx['depth'] = ( $ctx['depth'] ?? 0 ) + 1;
		self::walk_blocks( parse_blocks( (string) $part->content ), $acc, $ctx );
	}

	private static function adapter_block( string $name, string $family, string $rest, array $attrs, array $block, array &$acc, array $ctx ): void {
		$slug = self::slug( $family, $rest );
		if ( '' === $slug ) {
			self::note( $acc, 'unknown_' . $family . '_block:' . $name );
			return;
		}
		$acc['source'] = '' === $acc['source'] || 'shortcodes' === $acc['source'] ? $family : $acc['source'];
		if ( in_array( $slug, self::LOOP_SLUGS, true ) || in_array( $slug, self::IGNORED_SLUGS, true ) ) {
			if ( 'custom_content' === $slug ) {
				self::scan_text( (string) ( $attrs['content'] ?? '' ), $acc );
			}
			return;
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! $registry->is_registered( $name ) ) {
			// An unregistered block renders nothing, so it contributes nothing.
			self::note( $acc, 'adapter_block_unregistered:' . $name );
			return;
		}
		if ( 'divi' === $family && self::has_dynamic( $attrs ) ) {
			self::note( $acc, 'divi_dynamic_content' );
			return;
		}
		$default = null;
		$type    = $registry->get_registered( $name );
		if ( $type && isset( $type->attributes['meta_key']['default'] ) && is_string( $type->attributes['meta_key']['default'] ) ) {
			$default = $type->attributes['meta_key']['default'];
		}
		$key = 'gutenberg' === $family ? ( array_key_exists( 'meta_key', $attrs ) ? $attrs['meta_key'] : $default ) : self::divi_key( $attrs );
		if ( 'map' === $slug ) {
			$popup                      = self::map_popup_blocks( $attrs, $block );
			$acc['targets']['map_seen'] = true;
			if ( array() === $popup ) {
				$acc['targets']['map_default'] = true;
			} else {
				// The block's own popup replaces the default info window: its elements are what the popup shows.
				self::walk_blocks( $popup, $acc, $ctx );
			}
		}
		self::place( $slug, $key, $acc, $family, $attrs );
	}

	/** Popup content a Gutenberg single map prints instead of the default info window. */
	private static function map_popup_blocks( array $attrs, array $block ): array {
		$inner = array_values( array_filter( (array) ( $block['innerBlocks'] ?? array() ), 'is_array' ) );
		if ( $inner ) {
			return $inner;
		}
		$markup = $attrs['template_markup'] ?? '';
		if ( is_string( $markup ) && false !== strpos( $markup, '<!-- wp:' ) ) {
			return parse_blocks( $markup );
		}
		return array();
	}

	/** Canonical slug for one adapter element, or '' when the adapter's element is not in this reader's tables. */
	private static function slug( string $family, string $rest ): string {
		$rest  = str_replace( '-', '_', strtolower( $rest ) );
		$whole = self::known_slug( $rest );
		if ( 'divi' === $family && '' !== $whole ) {
			return $whole;
		}
		if ( 'gutenberg' === $family ) {
			foreach ( array( 'listing_card_custom_', 'listing_card_', 'single_listing_' ) as $prefix ) {
				if ( 0 === strpos( $rest, $prefix ) ) {
					$rest = substr( $rest, strlen( $prefix ) );
					break;
				}
			}
		} elseif ( 'divi' === $family ) {
			foreach ( array( 'listings_', 'listing_' ) as $prefix ) {
				if ( 0 === strpos( $rest, $prefix ) ) {
					$rest = substr( $rest, strlen( $prefix ) );
					break;
				}
			}
		}
		return self::known_slug( self::ALIASES[ $rest ] ?? $rest );
	}

	private static function known_slug( string $slug ): string {
		$slug = self::ALIASES[ $slug ] ?? $slug;
		$all  = array_merge( array_keys( self::WIDGET_SLUGS ), array_keys( self::FLAG_SLUGS ), self::KEYED_SLUGS, self::IGNORED_SLUGS, self::LOOP_SLUGS );
		return in_array( $slug, $all, true ) ? $slug : '';
	}

	/** Divi stores a selected field as attrs.field_key.innerContent.<breakpoint>.value. */
	private static function divi_key( array $attrs ) {
		if ( ! array_key_exists( 'field_key', $attrs ) ) {
			return null;
		}
		$value = $attrs['field_key']['innerContent']['desktop']['value'] ?? ( is_string( $attrs['field_key'] ) ? $attrs['field_key'] : null );
		return is_string( $value ) ? $value : false;
	}

	/** Core's featured-image block shows one image. */
	private static function limit_for( string $widget ): ?string {
		return 'image_upload' === $widget ? 'preview' : null;
	}

	/** Record a widget as rendered, with the part of its value the element shows (null: in full). */
	private static function place_widget( array &$acc, string $widget, $limit = null ): void {
		$acc['targets']['widgets'][] = $widget;
		if ( null === $limit ) {
			$acc['full'][ $widget ] = true;
		} else {
			$acc['limit'][ $widget ][] = $limit;
		}
	}

	/**
	 * Record what one adapter element renders.
	 *
	 * @param string            $slug Canonical element slug.
	 * @param string|false|null $key Bound key: string when set (empty means unbound), null when the adapter says nothing, false when unreadable.
	 * @param string            $family Adapter family.
	 * @param array             $attrs Element attributes.
	 */
	private static function place( string $slug, $key, array &$acc, string $family = '', array $attrs = array() ): void {
		if ( isset( self::FLAG_SLUGS[ $slug ] ) ) {
			$acc['targets'][ self::FLAG_SLUGS[ $slug ] ] = true;
			return;
		}
		if ( in_array( $slug, self::KEYED_SLUGS, true ) ) {
			if ( false === $key || ( null === $key && in_array( $slug, self::CUSTOM_SLUGS, true ) ) ) {
				self::note( $acc, 'field_binding_unreadable:' . $slug );
				return;
			}
			if ( is_string( $key ) ) {
				// An empty selector is an unbound element and renders nothing.
				if ( '' !== self::key( $key ) ) {
					$acc['targets']['keys'][] = self::key( $key );
				}
				return;
			}
		}
		if ( null === $key && isset( self::DEFAULT_KEYS[ $slug ] ) ) {
			// Contact elements read their stock meta key when no selector says otherwise.
			$acc['targets']['keys'][] = self::DEFAULT_KEYS[ $slug ];
			return;
		}
		if ( ! isset( self::WIDGET_SLUGS[ $slug ] ) ) {
			self::note( $acc, 'unplaced_element:' . $slug );
			return;
		}
		$widget = self::WIDGET_SLUGS[ $slug ];
		$limit  = null;
		if ( 'image_upload' === $widget && in_array( $slug, array( 'thumbnail', 'image' ), true ) ) {
			$limit = 'preview';
		} elseif ( 'excerpt' === $widget ) {
			$words = 'gutenberg' === $family && isset( $attrs['words_limit'] ) ? (int) $attrs['words_limit'] : (int) get_directorist_option( 'excerpt_limit', 20 );
			$limit = max( 5, $words );
		} elseif ( 'business_hours' === $widget && 'gutenberg' === $family && array_key_exists( 'show_schedule', $attrs ) && empty( $attrs['show_schedule'] ) ) {
			$limit = 'no_schedule';
		} elseif ( 'pricing' === $widget && get_directorist_option( 'disable_list_price', 0 ) ) {
			$limit = 'range_only';
		}
		self::place_widget( $acc, $widget, $limit );
	}

	/** Whether an attribute tree carries a dynamic content binding. */
	private static function has_dynamic( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			if ( in_array( (string) $key, array( 'dynamicContent', '__dynamic__' ), true ) && ! empty( $item ) ) {
				return true;
			}
			if ( '$$type' === (string) $key && 'dynamic' === $item ) {
				return true;
			}
			if ( is_array( $item ) && self::has_dynamic( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/** A Divi module prints its text from content.innerContent; nothing else in its attributes is output. */
	private static function scan_divi_content( array $attrs, array &$acc ): void {
		$content = $attrs['content'] ?? null;
		if ( ! is_array( $content ) ) {
			return;
		}
		array_walk_recursive(
			$content,
			static function ( $value ) use ( &$acc ): void {
				if ( is_string( $value ) && false !== strpos( $value, '[' ) ) {
					self::scan_text( $value, $acc );
				}
			}
		);
	}

	/** Shortcodes in rendered text only, run the way core runs them; enclosed content counts only when the callback prints it. */
	private static function scan_text( string $text, array &$acc ): void {
		if ( '' === $text || false === strpos( $text, '[' ) ) {
			return;
		}
		if ( false !== strpos( $text, '[et_pb_' ) ) {
			self::note( $acc, 'divi_legacy_shortcodes' );
			return;
		}
		if ( ! preg_match_all( '/' . get_shortcode_regex() . '/', $text, $matches, PREG_SET_ORDER ) ) {
			return;
		}
		foreach ( $matches as $match ) {
			// "[[tag]]" is an escaped literal.
			if ( '[' === $match[1] && ']' === $match[6] ) {
				continue;
			}
			$tag  = $match[2];
			$atts = shortcode_parse_atts( $match[3] );
			$atts = is_array( $atts ) ? $atts : array();
			if ( in_array( $tag, self::EMPTY_SHORTCODES, true ) ) {
				continue;
			}
			if ( in_array( $tag, self::HARMLESS_SHORTCODES, true ) ) {
				if ( '' !== $match[5] ) {
					self::scan_text( $match[5], $acc );
				}
				continue;
			}
			if ( in_array( $tag, array( 'directorist_single_listings_header', 'directorist_single_listing_section', 'directorist_single_listing_field' ), true ) ) {
				if ( isset( $atts['post_id'] ) && is_numeric( $atts['post_id'] ) && (int) $atts['post_id'] > 0 ) {
					// A fixed listing is a different page's facts, not this listing's.
					self::note( $acc, 'shortcode_fixed_listing:' . $tag );
					continue;
				}
				if ( 'directorist_single_listings_header' === $tag ) {
					$acc['targets']['header'] = true;
				} elseif ( 'directorist_single_listing_section' === $tag ) {
					// Mirrors core: the list is split on comma-space and a missing key matches sections with no id.
					$key                        = trim( (string) preg_replace( '/\s{2,}/', ' ', (string) ( $atts['key'] ?? '' ) ) );
					$acc['targets']['sections'] = array_merge( $acc['targets']['sections'], (array) preg_split( '/\s*[,]\s/', $key ) );
				} elseif ( ! empty( $atts['field_key'] ) && is_string( $atts['field_key'] ) ) {
					$acc['targets']['layout_fields'][] = $atts['field_key'];
				}
				continue;
			}
			self::note( $acc, 'unknown_shortcode:' . $tag );
		}
	}

	/* ------------------------------------------------------------------ Elementor element data */

	private static function elementor_widget_available( string $widget ): bool {
		if ( ! class_exists( '\Elementor\Plugin', false ) || ! isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			return false;
		}
		return null !== \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $widget );
	}

	private static function walk_elementor( array $elements, array &$acc, array $ctx ): void {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$settings = is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
			$type     = (string) ( $element['elType'] ?? '' );
			if ( ! empty( $settings['e_display_conditions'] ) || ! empty( $settings['display-conditions'] ) ) {
				// Display conditions (logged-in status, roles, dates) are not evaluated here: the subtree is withheld.
				self::note( $acc, 'unevaluable_display_condition' );
				continue;
			}
			if ( 'widget' !== $type ) {
				if ( ! in_array( $type, array( 'section', 'column', 'container', 'e-div-block', 'e-flexbox' ), true ) && 0 !== strpos( $type, 'e-' ) ) {
					self::note( $acc, 'unknown_elementor_element:' . $type );
					continue;
				}
				self::walk_elementor( (array) ( $element['elements'] ?? array() ), $acc, $ctx );
				continue;
			}
			$widget = (string) ( $element['widgetType'] ?? '' );
			if ( self::has_dynamic( $settings ) ) {
				self::note( $acc, 'elementor_dynamic_tag' );
				continue;
			}
			if ( ! self::elementor_widget_available( $widget ) ) {
				// A saved widget whose renderer is gone is skipped by Elementor and prints nothing.
				self::note( $acc, 'elementor_widget_unavailable:' . $widget );
				continue;
			}
			if ( in_array( $widget, array( 'theme-post-content', 'post-content' ), true ) && is_callable( $ctx['inline'] ?? null ) ) {
				( $ctx['inline'] )( $acc );
				continue;
			}
			if ( isset( self::POST_ELEMENTOR[ $widget ] ) ) {
				self::place_widget( $acc, self::POST_ELEMENTOR[ $widget ], self::limit_for( self::POST_ELEMENTOR[ $widget ] ) );
				continue;
			}
			$slug = self::ELEMENTOR_EXACT[ $widget ] ?? '';
			foreach ( '' !== $slug ? array() : array( 'directorist_listing_card_custom_', 'directorist_listing_card_', 'directorist_single_listing_' ) as $prefix ) {
				if ( 0 === strpos( $widget, $prefix ) ) {
					$slug = self::known_slug( substr( $widget, strlen( $prefix ) ) );
					if ( '' === $slug ) {
						self::note( $acc, 'unknown_elementor_widget:' . $widget );
						continue 2;
					}
					break;
				}
			}
			if ( '' !== $slug ) {
				if ( in_array( $slug, self::LOOP_SLUGS, true ) || in_array( $slug, self::IGNORED_SLUGS, true ) ) {
					if ( 'custom_content' === $slug ) {
						self::scan_elementor_settings( $settings, $acc );
					}
					continue;
				}
				// The selected field is stored as "<directory>|<field key>", or the bare key in older data.
				$key = null;
				if ( array_key_exists( 'custom_field', $settings ) ) {
					$key = is_string( $settings['custom_field'] ) ? (string) preg_replace( '/^\d+\|/', '', $settings['custom_field'] ) : false;
				} elseif ( array_key_exists( 'meta_key', $settings ) ) {
					$key = is_string( $settings['meta_key'] ) ? $settings['meta_key'] : false;
				}
				self::place( $slug, $key, $acc, 'elementor', $settings );
				continue;
			}
			if ( ! in_array( $widget, self::STATIC_ELEMENTOR, true ) && 0 !== strpos( $widget, 'e-' ) ) {
				self::note( $acc, 'unknown_elementor_widget:' . $widget );
				continue;
			}
			self::scan_elementor_settings( $settings, $acc );
		}
	}

	/** Strings an Elementor widget prints; styling, ids and class settings are not output. */
	private static function scan_elementor_settings( array $settings, array &$acc ): void {
		foreach ( $settings as $key => $value ) {
			if ( 0 === strpos( (string) $key, '_' ) || in_array( (string) $key, array( 'custom_css', 'css_classes', 'html_tag', 'link', 'url' ), true ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				self::scan_elementor_settings( $value, $acc );
			} elseif ( is_string( $value ) && false !== strpos( $value, '[' ) ) {
				self::scan_text( $value, $acc );
			}
		}
	}

	/* ------------------------------------------------------------------ applying a template */

	/**
	 * Apply a verified template to the layout and header the directory would otherwise render.
	 *
	 * Shortcode targets stay layout-bound (core renders only what the layout holds); adapter targets read the listing
	 * directly, so they are added as their own placements whatever the layout holds.
	 *
	 * @return array{0:array,1:array,2:array} Effective layout, header, and the native keys the layout part placed.
	 */
	public static function effective( array $template, array $layout, array $header, array $native ): array {
		$t = $template['targets'];
		if ( $t['all_layout'] ) {
			// A theme-builder body prints the post content, which is the saved single layout.
			$groups = (array) ( $layout['groups'] ?? array() );
			$t      = array_merge( $t, array( 'header' => true ) );
		} else {
			$groups = array();
		}
		$bound = array();
		foreach ( $t['all_layout'] ? array() : (array) ( $layout['groups'] ?? array() ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			// Core compares section ids as loosely as the shortcode's own list does.
			$section = isset( $group['section_id'] ) ? strval( $group['section_id'] ) : '';
			foreach ( $t['sections'] as $wanted ) {
				if ( $section == $wanted ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Core's shortcode compares ids loosely.
					$groups[] = $group;
					continue 2;
				}
			}
			if ( 'general_group' === ( $group['type'] ?? '' ) && $t['layout_fields'] ) {
				$keep = array();
				foreach ( (array) ( $group['fields'] ?? array() ) as $key ) {
					if ( is_scalar( $key ) && self::layout_field_targeted( $layout, $native, (string) $key, $t['layout_fields'] ) ) {
						$keep[] = $key;
					}
				}
				if ( $keep ) {
					$group['fields'] = $keep;
					$groups[]        = $group;
				}
			}
		}
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $key ) {
				$source = is_scalar( $key ) ? ( $layout['fields'][ $key ]['original_widget_key'] ?? null ) : null;
				if ( is_scalar( $source ) ) {
					$bound[] = (string) $source;
				}
			}
		}
		$fields = (array) ( $layout['fields'] ?? array() );
		$direct = array();
		foreach ( $native as $key => $field ) {
			if ( ! is_array( $field ) || empty( $field['widget_name'] ) ) {
				continue;
			}
			$stored = self::key( $field['field_key'] ?? '' );
			if ( in_array( $field['widget_name'], $t['widgets'], true ) || ( '' !== $stored && in_array( $stored, $t['keys'], true ) ) ) {
				$id            = 'dai_template_' . $key;
				$fields[ $id ] = array(
					'widget_name'         => $field['widget_name'],
					'widget_group'        => $field['widget_group'] ?? 'preset_widgets',
					'original_widget_key' => $key,
				);
				$direct[]      = $id;
			}
		}
		foreach ( array( 'business_hours', 'faqs' ) as $widget ) {
			if ( in_array( $widget, $t['widgets'], true ) ) {
				$id            = 'dai_template_' . $widget;
				$fields[ $id ] = array(
					'widget_name'  => $widget,
					'widget_group' => 'other_widgets',
				);
				$direct[]      = $id;
			}
		}
		if ( $direct ) {
			$groups[] = array(
				'type'   => 'general_group',
				'label'  => '',
				'fields' => $direct,
			);
		}
		if ( $t['review'] ) {
			$groups[] = array(
				'type'        => 'dai_template_review',
				'widget_name' => 'review',
			);
		}
		$layout['groups'] = $groups;
		$layout['fields'] = $fields;
		$out_header       = $t['header'] ? $header : array();
		if ( $t['rating'] ) {
			$out_header[] = array(
				'placeholderKey'  => 'dai-template-placeholder',
				'selectedWidgets' => array( array( 'widget_name' => 'ratings_count' ) ),
			);
		}
		return array( $layout, $out_header, array_values( array_unique( $bound ) ) );
	}

	private static function result( string $status, string $reason = '', string $source = '', int $page_id = 0, ?array $targets = null, array $notes = array(), string $fingerprint = '' ): array {
		return array(
			'sources'     => array(),
			'status'      => $status,
			'source'      => $source,
			'reason'      => $reason,
			'notes'       => $notes,
			'page_id'     => $page_id,
			'fingerprint' => $fingerprint,
			'targets'     => $targets ?? self::targets(),
		);
	}

	private static function targets(): array {
		return array(
			'header'        => false,
			'sections'      => array(),
			'layout_fields' => array(),
			'keys'          => array(),
			'widgets'       => array(),
			'review'        => false,
			'rating'        => false,
			'all_layout'    => false,
			'map_seen'      => false,
			'map_default'   => false,
			'limits'        => array(),
		);
	}

	/** Stored-key identity: core's block reader tries the key and its underscore-prefixed form. */
	private static function key( $value ): string {
		return is_string( $value ) ? ltrim( strtolower( trim( $value ) ), '_' ) : '';
	}

	/** The field_key core's `single_listing_field()` compares: the submission form's key (the layout's own for widgets with no form field). */
	private static function resolved_field_key( array $layout, array $native, string $key ): string {
		$field = $layout['fields'][ $key ] ?? null;
		if ( ! is_array( $field ) ) {
			return '';
		}
		$source = $field['original_widget_key'] ?? null;
		if ( 'other_widgets' !== ( $field['widget_group'] ?? '' ) && is_scalar( $source ) && isset( $native[ $source ] ) && is_array( $native[ $source ] ) ) {
			return is_string( $native[ $source ]['field_key'] ?? null ) ? $native[ $source ]['field_key'] : '';
		}
		return is_string( $field['field_key'] ?? null ) ? $field['field_key'] : '';
	}

	private static function layout_field_targeted( array $layout, array $native, string $key, array $targets ): bool {
		$resolved = self::resolved_field_key( $layout, $native, $key );
		return '' !== $resolved && in_array( $resolved, $targets, true );
	}
}
