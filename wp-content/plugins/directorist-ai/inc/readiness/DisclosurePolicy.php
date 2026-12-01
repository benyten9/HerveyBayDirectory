<?php
/** Explicit public placement and supported field disclosure policy.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Readiness;

use DirectoristAIPro\Chat\Workflows\PublicListingFacts;

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.VariableComment -- Bounded native disclosure adapter.

/** Admin-only is one exclusion; a verified public placement is also required. */
final class DisclosurePolicy {
	public const WIDGETS = array( 'title', 'description', 'excerpt', 'text', 'textarea', 'number', 'select', 'radio', 'checkbox', 'date', 'time', 'url', 'color_picker', 'category', 'location', 'tag', 'address', 'zip', 'phone', 'phone2', 'fax', 'email', 'website', 'pricing', 'map' );

	/** Form-only controls (owner preferences, consent boxes) are never public listing facts. */
	public const FORM_ONLY_WIDGETS = array( 'hide_contact_owner', 'terms_privacy' );

	/**
	 * Listing names and taxonomy membership are public through archives and results, whatever the single-page layout shows.
	 * This includes terms a plan extension removes from the single-page widgets, because the archives still list them.
	 * Tracking per-plan taxonomy widgets separately is a follow-up.
	 */
	public const IDENTITY_WIDGETS = array( 'title', 'category', 'location', 'tag' );

	/**
	 * Native plan permission predicates Agent Readiness checks conservatively for price and reviews.
	 * Every plan restriction on the public page is applied by the pricing-plan extension to the single-listing
	 * layout and header, which this policy reads per listing instead of mirroring extension rules.
	 */
	public const PLAN_FLAGS = array(
		'pricing'       => 'is_plan_allowed_price',
		'pricing_range' => 'is_plan_allowed_average_price_range',
		'reviews'       => 'is_plan_allowed_listing_review',
	);

	/**
	 * Verified general-section and header placements.
	 *
	 * This is the base view; scope() adds the header-only placements on top (the action placeholder's contacts, the
	 * slider, the tagline and the map block's address, phone and price). Visitor chat and Agent Readiness both read
	 * scope(), so a placement is never decided by one of them alone.
	 */
	public static function placements( array $native, array $layout, array $header ): array {
		$result = array();
		foreach ( (array) ( $layout['groups'] ?? array() ) as $group ) {
			if ( ! is_array( $group ) || 'general_group' !== ( $group['type'] ?? '' ) || ! self::public_definition( $group ) ) {
				continue;
			}
			foreach ( (array) ( $group['fields'] ?? array() ) as $key ) {
				$field = is_scalar( $key ) ? ( $layout['fields'][ $key ] ?? null ) : null;
				if ( ! is_array( $field ) || ! self::public_definition( $field ) ) {
					continue;
				}
				$source = $field['original_widget_key'] ?? null;
				if ( is_scalar( $source ) && isset( $native[ $source ] ) && self::public_definition( $native[ $source ] ) && ( $field['widget_name'] ?? '' ) === ( $native[ $source ]['widget_name'] ?? '' ) ) {
					$result[ $source ] = array( $group, $field );
				}
			}
		}
		foreach ( $header as $group ) {
			if ( ! is_array( $group ) || ! self::public_definition( $group ) ) {
				continue;
			}
			$placeholder = $group['placeholderKey'] ?? '';
			if ( ! in_array( $placeholder, array( 'listing-title-placeholder', 'more-widgets-placeholder' ), true ) ) {
				continue;
			}
			foreach ( (array) ( $group['selectedWidgets'] ?? array() ) as $widget ) {
				if ( ! is_array( $widget ) || ! self::public_definition( $widget ) ) {
					continue;
				}
				$name = $widget['widget_name'] ?? '';
				$name = 'price' === $name ? 'pricing' : $name;
				if ( ! in_array( $name, array( 'title', 'pricing', 'category' ), true ) || ( 'title' === $name && 'listing-title-placeholder' !== $placeholder ) ) {
					continue;
				}
				foreach ( $native as $source => $field ) {
					if ( is_array( $field ) && ( $field['widget_name'] ?? '' ) === $name && self::public_definition( $field ) ) {
						$result[ $source ] = array( $group, $widget );
					}
				}
			}
		}
		return $result;
	}

	/** Whether an installed extension filters the public layout or header per listing. */
	private static function listing_layout_filtered(): bool {
		return has_filter( 'directorist_single_listings_contents' ) || has_filter( 'directorist_single_listing_header' );
	}

	/**
	 * Whether the per-listing decision runs extension callbacks.
	 *
	 * Those callbacks fire native hooks while facts are hydrated, which a bounded query cannot treat as an
	 * unchanged native profile, so such sites use the complete native traversal instead of the bounded prefilters.
	 */
	public static function runs_extension_callbacks(): bool {
		return self::listing_layout_filtered() || has_filter( 'directorist_single_listing_thumbnails' ) || has_filter( 'atbdp_listing_map_info_window' );
	}

	/**
	 * Whether the installed single-listing renderer hides stored values by submission-form conditions.
	 *
	 * Detected from the renderer itself, not a version string: Directorist 8.9.4 renders the single page without
	 * evaluating conditions, later releases evaluate them. An unreadable renderer is treated as evaluating, which is
	 * the conservative reading.
	 */
	public static function renderer_evaluates_conditions(): bool {
		static $evaluates = null;
		if ( null !== $evaluates ) {
			return $evaluates;
		}
		$evaluates = true;
		$class     = '\\Directorist\\Directorist_Single_Listing';
		if ( class_exists( $class ) && method_exists( $class, 'build_content_data' ) ) {
			$method = new \ReflectionMethod( $class, 'build_content_data' );
			$file   = $method->getFileName();
			if ( is_string( $file ) && is_readable( $file ) ) {
				$lines     = file( $file );
				$body      = is_array( $lines ) ? implode( '', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) ) : '';
				$evaluates = '' === $body || str_contains( $body, 'Conditional_Logic' ) || str_contains( $body, 'should_show_field' );
			}
		}
		return $evaluates;
	}

	/**
	 * The directory's own saved single-listing layout and header.
	 *
	 * A directory-level read has no listing, so a plan extension would resolve a guest with no plan and empty the layout.
	 * Per-listing reads (scope() with listing context) apply the extension's real answer on top of this baseline.
	 *
	 * @param int $directory Native directory term ID.
	 * @return array{0:array,1:array} Layout and header.
	 */
	public static function baseline( int $directory ): array {
		if ( self::listing_layout_filtered() ) {
			$layout = get_term_meta( $directory, 'single_listings_contents', true );
			$header = get_term_meta( $directory, 'single_listing_header', true );
			return array( is_array( $layout ) ? $layout : array(), is_array( $header ) ? $header : array() );
		}
		return array( directorist_single_listings_contents( $directory ), directorist_single_listing_header( $directory ) );
	}

	/** Run one public-visitor decision with no ambient request, cookie or user state, as a guest renders the page. */
	private static function public_view( callable $read ) {
		$fees = function_exists( 'is_fee_manager_active' ) && is_fee_manager_active();
		if ( ! $fees && ! self::listing_layout_filtered() && ! has_filter( 'directorist_single_listing_thumbnails' ) ) {
			return $read();
		}
		return NativeFacts::anonymous( $read );
	}

	/** Whether a layout or field item carries a condition the evaluator must decide (including unreadable data). */
	private static function evaluates( array $item ): bool {
		if ( null !== self::condition( $item ) ) {
			return true;
		}
		foreach ( array( 'conditional_logic_data', 'conditional_logic' ) as $key ) {
			if ( ! empty( $item[ $key ] ) && ! is_array( $item[ $key ] ) && ! is_array( json_decode( (string) $item[ $key ], true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Per-directory disclosure scope, computed once per schema read and shared by every listing.
	 *
	 * Visitor chat and Agent Readiness both start from the verified public placements. A directory with no
	 * single-listing layout at all, or with single listings disabled has no layout the plugin can verify; its scope
	 * is unrestricted and only the per-field visibility keys apply.
	 *
	 * A custom single page is read by SingleTemplateReader: when it can be read with confidence the scope is
	 * restricted to what that page renders (shortcodes against the layout, Gutenberg, Elementor and Divi elements
	 * against the listing). When it cannot be read (unknown element, dynamic binding, block template owning the
	 * page) the scope stays as it was, unrestricted with per-field visibility keys, and 'template' records why.
	 *
	 * @param int        $directory Native directory term ID.
	 * @param array      $native Every native submission form field keyed by source key, including unplaced ones.
	 * @param array|null $data Native listing context (listing_id, listing_owner_id, directory_type_id) so extension layout filters apply for that listing.
	 * @param bool|null  $restricted Directory-level restriction, reused for listing scopes so an extension-emptied layout never becomes unrestricted.
	 * @param array|null $template Directory template already read by SingleTemplateReader, reused for listing scopes so a page is parsed once.
	 */
	public static function scope( int $directory, array $native, ?array $data = null, ?bool $restricted = null, ?array $template = null ): array {
		if ( null === $data ) {
			list( $layout, $header ) = self::baseline( $directory );
		} else {
			$layout = directorist_single_listings_contents( $directory, $data );
			$header = directorist_single_listing_header( $directory, $data );
		}
		$template = $template ?? SingleTemplateReader::read( $directory );
		$builder  = SingleTemplateReader::VERIFIED === $template['status'];
		$bound    = array();
		if ( null === $restricted ) {
			$configured = ! empty( $layout['groups'] ) || ! empty( $layout['fields'] ) || ! empty( $header );
			$restricted = $builder || ( $configured && ! get_directorist_option( 'disable_single_listing', false ) && ! (bool) get_directorist_type_option( $directory, 'enable_single_listing_page', false ) );
		}
		if ( $builder && $restricted ) {
			list( $layout, $header, $bound ) = SingleTemplateReader::effective( $template, $layout, $header, $native );
		}
		$placements = self::placements( $native, $layout, $header );
		$via_map    = array();
		$map        = null;
		$info       = false;
		$tagline    = null;
		if ( $restricted ) {
			// The native slider renderer serves both the header slider and a body-section gallery; the core-spelled
			// single-page option turns both off.
			$slider_on = (bool) get_directorist_option( 'dsiplay_slider_single_page', true );
			$slider    = null;
			$actions   = array();
			foreach ( $header as $group ) {
				if ( ! is_array( $group ) || ! self::public_definition( $group ) ) {
					continue;
				}
				$kind = $group['placeholderKey'] ?? '';
				foreach ( (array) ( $group['selectedWidgets'] ?? array() ) as $widget ) {
					if ( ! is_array( $widget ) || ! self::public_definition( $widget ) ) {
						continue;
					}
					if ( $slider_on && 'slider-placeholder' === $kind && 'slider' === ( $widget['widget_name'] ?? '' ) ) {
						$slider = array( $group, $widget );
					}
					// The native action section renders phone, email and button widgets from this header group.
					if ( 'action-placeholder' === $kind && in_array( $widget['widget_name'] ?? '', array( 'phone', 'email', 'button' ), true ) ) {
						$actions[] = array( $group, $widget );
					}
					// The title widget prints the stored tagline only while its tagline switch is on (a plan can switch it off).
					if ( 'listing-title-placeholder' === $kind && 'title' === ( $widget['widget_name'] ?? '' ) && ! empty( $widget['enable_tagline'] ) ) {
						$tagline = array( $group, $widget );
					}
				}
			}
			if ( ! $slider_on ) {
				foreach ( array_keys( $placements ) as $key ) {
					if ( 'image_upload' === ( $native[ $key ]['widget_name'] ?? '' ) ) {
						unset( $placements[ $key ] );
					}
				}
			}
			foreach ( $native as $key => $field ) {
				if ( is_array( $field ) && 'map' === ( $field['widget_name'] ?? '' ) && isset( $placements[ $key ] ) ) {
					$map = $key;
				}
			}
			// The map info window prints title, rating, price, phone and address while the window itself is enabled.
			// A map block with its own popup content replaces the default info window, whose phone and price then print nowhere.
			$default_popup = ! $builder || ! $template['targets']['map_seen'] || $template['targets']['map_default'];
			$info          = $default_popup && null !== $map && (bool) ( has_filter( 'atbdp_listing_map_info_window' ) ? apply_filters( 'atbdp_listing_map_info_window', get_directorist_option( 'display_map_info', 1 ) ) : get_directorist_option( 'display_map_info', 1 ) );
			foreach ( $native as $key => $field ) {
				if ( ! is_array( $field ) || ! self::public_definition( $field ) || isset( $placements[ $key ] ) ) {
					continue;
				}
				$widget = $field['widget_name'] ?? '';
				if ( null !== $slider && 'image_upload' === $widget ) {
					$placements[ $key ] = $slider;
				} elseif ( null !== $tagline && 'tagline' === $widget ) {
					$placements[ $key ] = $tagline;
				} else {
					foreach ( $actions as $action ) {
						// The action section reads one exact storage key per widget: _phone, _email, or the button's own field key.
						$stored = sanitize_key( (string) ( $field['field_key'] ?? '' ) );
						$exact  = 'button' === $widget ? sanitize_key( (string) ( $action[1]['field_key'] ?? 'custom-button' ) ) === $stored : $widget === $stored;
						if ( $action[1]['widget_name'] === $widget && $exact ) {
							$placements[ $key ] = $action;
						}
					}
				}
				if ( isset( $placements[ $key ] ) || null === $map ) {
					continue;
				}
				// Rendered by the map block or its info window; the map's final visibility for the listing decides them.
				// The map block prints address from _address and the info window phone from _phone, whatever the field is called.
				$stored      = sanitize_key( (string) ( $field['field_key'] ?? '' ) );
				$through_map = ( 'address' === $widget && 'address' === $stored && get_directorist_option( 'display_address_map', 1 ) )
					|| ( $info && 'phone' === $widget && 'phone' === $stored && get_directorist_option( 'display_phone_map', 1 ) )
					|| ( $info && 'pricing' === $widget && get_directorist_option( 'display_price_map', 1 ) );
				if ( $through_map ) {
					$placements[ $key ] = $placements[ $map ];
					$via_map[ $key ]    = $map;
				}
			}
		}
		$conditions   = array();
		$dependencies = array();
		// Only a renderer that evaluates submission-form conditions can hide a stored value by them (Directorist 8.9.4 renders without).
		$evaluating = self::renderer_evaluates_conditions();
		foreach ( $native as $key => $field ) {
			if ( ! $evaluating || ! is_array( $field ) || empty( $field['widget_name'] ) || in_array( $field['widget_name'], self::FORM_ONLY_WIDGETS, true ) || ! self::public_definition( $field ) ) {
				continue;
			}
			if ( $restricted && ! isset( $placements[ $key ] ) && ! in_array( $field['widget_name'], self::IDENTITY_WIDGETS, true ) ) {
				continue;
			}
			foreach ( array_merge( array( $field ), $placements[ $key ] ?? array() ) as $item ) {
				if ( ! is_array( $item ) || ! self::evaluates( $item ) ) {
					continue;
				}
				$conditions[ $key ] = true;
				foreach ( (array) ( self::condition( $item )['groups'] ?? array() ) as $group ) {
					foreach ( (array) ( is_array( $group ) ? $group['conditions'] ?? array() : array() ) as $rule ) {
						if ( is_array( $rule ) && is_string( $rule['field'] ?? null ) ) {
							$dependencies[ $rule['field'] ] = true;
						}
					}
				}
			}
		}
		// Computed facts follow the placement of the native widget that renders them, and that widget's own conditions.
		$header_price = PublicListingFacts::header_price( $directory, $native, $header );
		$direct_price = PublicListingFacts::visible( $layout, $native, 'pricing' ) || $header_price;
		$computed     = array(
			'price'          => $direct_price || ( $info && (bool) get_directorist_option( 'display_price_map', 1 ) ),
			'map'            => PublicListingFacts::visible( $layout, $native, 'map' ),
			'business_hours' => PublicListingFacts::visible( $layout, $native, 'business_hours' ),
			'faqs'           => PublicListingFacts::visible( $layout, $native, 'faqs' ),
		);
		$sources      = array(
			'price'          => array(),
			'map'            => array(),
			'business_hours' => array(),
			'faqs'           => array(),
		);
		foreach ( $native as $key => $field ) {
			$widget = is_array( $field ) ? ( $field['widget_name'] ?? '' ) : '';
			$name   = 'pricing' === $widget ? ( $header_price ? '' : 'price' ) : $widget;
			if ( isset( $sources[ $name ] ) && isset( $placements[ $key ] ) && ! isset( $via_map[ $key ] ) ) {
				$sources[ $name ][] = $key;
			}
		}
		// Rating and review count render in the review section, a ratings header widget, or the map info window.
		$reviews_direct = false;
		foreach ( (array) ( $layout['groups'] ?? array() ) as $group ) {
			$reviews_direct = $reviews_direct || ( is_array( $group ) && 'review' === ( $group['widget_name'] ?? '' ) && self::public_definition( $group ) );
		}
		foreach ( $header as $group ) {
			$widgets = is_array( $group ) ? (array) ( $group['selectedWidgets'] ?? array() ) : array();
			foreach ( is_array( $group ) ? (array) ( $group['placeholders'] ?? array() ) : array() as $inner ) {
				$widgets = array_merge( $widgets, is_array( $inner ) ? (array) ( $inner['selectedWidgets'] ?? array() ) : array() );
			}
			foreach ( $widgets as $widget ) {
				$reviews_direct = $reviews_direct || ( is_array( $widget ) && 'ratings_count' === ( $widget['widget_name'] ?? '' ) && self::public_definition( $widget ) );
			}
		}
		$reviews_map = $info && (bool) get_directorist_option( 'display_review_map', 1 );
		// Partial displays release only the part shown: one thumbnail, the excerpt length, no schedule, no numeric price.
		$limits      = array();
		$hours_limit = '';
		$price_limit = '';
		if ( $builder && $restricted ) {
			foreach ( $native as $key => $field ) {
				$widget = is_array( $field ) ? ( $field['widget_name'] ?? '' ) : '';
				if ( isset( $placements[ $key ] ) && ! in_array( (string) $key, $bound, true ) && isset( $template['targets']['limits'][ $widget ] ) && in_array( $widget, array( 'image_upload', 'excerpt', 'pricing' ), true ) ) {
					$limits[ $key ] = $template['targets']['limits'][ $widget ];
				}
			}
			$hours_limit = (string) ( $template['targets']['limits']['business_hours'] ?? '' );
			$price_limit = (string) ( $template['targets']['limits']['pricing'] ?? '' );
		}
		return array(
			'limits'         => $limits,
			'hours_limit'    => $hours_limit,
			'price_limit'    => $price_limit,
			'directory_id'   => $directory,
			'restricted'     => $restricted,
			'template'       => $template,
			'layout'         => $layout,
			'header'         => $header,
			'placements'     => $placements,
			'via_map'        => $via_map,
			'map_key'        => $map,
			'computed'       => $computed,
			'price_via_map'  => $computed['price'] && ! $direct_price,
			'sources'        => $sources,
			'reviews'        => ! $restricted || $reviews_direct || $reviews_map,
			'reviews_direct' => ! $restricted || $reviews_direct,
			'conditions'     => $conditions,
			'dependencies'   => array_keys( $dependencies ),
			'inputs'         => $native,
		);
	}

	/** Native form fields a guest can see on the public listing; ambient requests choose nothing. */
	public static function public_fields( array $scope, array $native ): array {
		$result = array();
		foreach ( $native as $key => $field ) {
			if ( ! is_array( $field ) || empty( $field['widget_name'] ) ) {
				continue;
			}
			$widget = (string) $field['widget_name'];
			if ( in_array( $widget, self::FORM_ONLY_WIDGETS, true ) || ! self::public_definition( $field ) ) {
				continue;
			}
			if ( $scope['restricted'] && ! isset( $scope['placements'][ $key ] ) && ! in_array( $widget, self::IDENTITY_WIDGETS, true ) ) {
				continue;
			}
			$result[ $key ] = $field;
		}
		return $result;
	}

	/**
	 * Conservative native plan permission used by Agent Readiness for price and reviews.
	 *
	 * Visitor chat does not call this for price: on the public single page Directorist renders the header price through
	 * Helper::has_price(), which is not plan-aware, so only the layout an extension returns decides it.
	 *
	 * @param int         $listing Native listing ID.
	 * @param string      $widget Native widget name.
	 * @param string|null $pricing Native pricing mode when the widget is pricing.
	 */
	public static function plan_allows( int $listing, string $widget, ?string $pricing = null ): bool {
		$flag = 'pricing' === $widget ? self::PLAN_FLAGS[ 'range' === $pricing ? 'pricing_range' : 'pricing' ] : ( 'reviews' === $widget ? self::PLAN_FLAGS['reviews'] : '' );
		if ( '' === $flag ) {
			return true;
		}
		if ( ! function_exists( 'is_fee_manager_active' ) ) {
			return false;
		}
		if ( ! is_fee_manager_active() ) {
			return true;
		}
		return function_exists( $flag ) && (bool) $flag( get_post_meta( $listing, '_fm_plans', true ) );
	}

	/**
	 * Per-listing withholding for fields already admitted by the directory scope.
	 *
	 * The whole decision, including extension layout filters and plan predicates, runs in a public guest view.
	 *
	 * @param int   $listing Native listing ID.
	 * @param array $scope Directory scope from scope().
	 * @param array $native Eligible native fields keyed by logical field ID.
	 * @param array $source_keys Native source key to logical field ID map.
	 * @return array<string,string> Withheld logical field IDs with a structural reason.
	 */
	public static function withheld( int $listing, array $scope, array $native, array $source_keys ): array {
		return self::public_view( static fn(): array => self::withheld_in_view( $listing, $scope, $native, $source_keys ) );
	}

	private static function withheld_in_view( int $listing, array $scope, array $native, array $source_keys ): array {
		$ids      = array_flip( $source_keys );
		$hide_map = (bool) get_post_meta( $listing, '_hide_map', true );
		// Core renders the map block only when both coordinates are present and the owner has not hidden it.
		$map_shown = ! $hide_map && get_post_meta( $listing, '_manual_lat', true ) && get_post_meta( $listing, '_manual_lng', true );
		$result    = array();
		// An extension that restricts a plan (for example Pricing Plans) removes widgets from the layout it returns for
		// that listing. A field is withheld only when the extension hides it on the public listing for its plan.
		$current = $scope;
		if ( $scope['restricted'] && self::listing_layout_filtered() ) {
			$current = self::scope(
				$scope['directory_id'],
				$scope['inputs'],
				array(
					'listing_id'        => $listing,
					'listing_owner_id'  => (int) get_post_field( 'post_author', $listing ),
					'directory_type_id' => $scope['directory_id'],
				),
				true,
				$scope['template']
			);
		}
		// The page was read earlier in this request; a stored edit since then (read fresh, not from request caches) withholds
		// everything the template alone had placed, so the old page cannot authorize a release after it changed.
		$stale    = SingleTemplateReader::VERIFIED === ( $scope['template']['status'] ?? '' ) && ! SingleTemplateReader::current( $scope['template'] );
		$computed = array(
			'ai_price'    => 'price',
			'ai_distance' => 'map',
			'ai_open_now' => 'business_hours',
			'ai_hours'    => 'business_hours',
			'ai_faqs'     => 'faqs',
		);
		// Conditions first: a field's final visibility (including the map's) feeds everything that renders through it.
		$failed = array();
		if ( $current['conditions'] ) {
			$choices = self::choice_fields( $scope['inputs'] );
			$posted  = self::condition_inputs( $listing, $scope['inputs'], $current['dependencies'] );
			foreach ( array_keys( $current['conditions'] ) as $key ) {
				$visible = self::visible( $scope['inputs'][ $key ], $posted, $choices );
				foreach ( $current['placements'][ $key ] ?? array() as $placement ) {
					$visible = $visible && self::visible( $placement, $posted, $choices );
				}
				if ( ! $visible ) {
					$failed[ $key ] = true;
				}
			}
		}
		$map_key     = $current['map_key'];
		$map_visible = $map_shown && null !== $map_key && ! isset( $failed[ $map_key ] );
		foreach ( $native as $field_id => $field ) {
			$widget = (string) ( $field['widget_name'] ?? '' );
			$key    = $ids[ $field_id ] ?? null;
			if ( $stale && ! in_array( $widget, self::IDENTITY_WIDGETS, true ) ) {
				$result[ $field_id ] = 'template_changed';
			} elseif ( ( 'ai_hours' === $widget && 'no_schedule' === ( $scope['hours_limit'] ?? '' ) ) || ( 'ai_price' === $widget && 'range_only' === ( $scope['price_limit'] ?? '' ) ) ) {
				$result[ $field_id ] = 'not_displayed_on_page';
			} elseif ( 'map' === $widget && ! $map_shown ) {
				$result[ $field_id ] = 'map_hidden';
			} elseif ( null !== $key && isset( $scope['placements'][ $key ] ) && ! isset( $current['placements'][ $key ] ) && ! in_array( $widget, self::IDENTITY_WIDGETS, true ) ) {
				$result[ $field_id ] = 'hidden_for_listing_plan';
			} elseif ( null !== $key && isset( $failed[ $key ] ) ) {
				$result[ $field_id ] = 'native_condition_not_public';
			} elseif ( null !== $key && isset( $current['via_map'][ $key ] ) && ! $map_visible ) {
				// Address, phone and price printed by the map block or its info window need the map to be visible.
				$result[ $field_id ] = 'map_hidden';
			} elseif ( isset( $computed[ $widget ] ) ) {
				$name = $computed[ $widget ];
				$fail = $scope['restricted'] && ( ! $current['computed'][ $name ] || ( 'price' === $name && $current['price_via_map'] && ! $map_visible ) );
				// The rendering widget's own conditions apply: every placed source field must fail to withhold.
				$sources = $current['sources'][ $name ];
				if ( ! $fail && $sources && ! array_diff_key( array_flip( $sources ), $failed ) ) {
					$fail = true;
				}
				if ( $fail ) {
					$result[ $field_id ] = 'hidden_for_listing_plan';
				}
			} elseif ( in_array( $widget, array( 'ai_rating', 'ai_review_count' ), true ) && ( ! $current['reviews'] || ( ! $current['reviews_direct'] && ! $map_visible ) || ! self::plan_allows( $listing, 'reviews' ) ) ) {
				$result[ $field_id ] = 'hidden_for_listing_plan';
			}
		}
		return $result;
	}

	/**
	 * The gallery images core would render for this listing, after a plan extension trims them.
	 *
	 * @param int   $listing Native listing ID.
	 * @param int   $preview Preview attachment ID, or zero.
	 * @param int[] $gallery Gallery attachment IDs.
	 * @return array|null Null when nothing filters the slider; otherwise the released preview flag and gallery IDs.
	 */
	public static function released_images( int $listing, int $preview, array $gallery ): ?array {
		if ( ! has_filter( 'directorist_single_listing_thumbnails' ) ) {
			return null;
		}
		return self::public_view(
			static function () use ( $listing, $preview, $gallery ): array {
				// The filter receives what core's slider hands it: the real attachment URL at the slider's size and the real
				// alt text (attachment alt, then its title; a gallery image falls back to the listing title), preview first.
				// Only attachment IDs leave this method, so a URL or alt a callback rewrites or invents never reaches an
				// answer. An image is kept when the filter returns an item with the same URL; a callback that rewrites URLs
				// (for example to a CDN) therefore withholds the image, the safe reading, never a guess.
				$size  = apply_filters( 'directorist_single_listing_slider_image_size', 'large' );
				$title = get_the_title( $listing );
				$alt   = static function ( int $id, string $fallback ): string {
					$text = get_post_meta( $id, '_wp_attachment_image_alt', true );
					$text = $text ? $text : get_the_title( $id );
					return (string) ( $text ? $text : $fallback );
				};
				$src   = static fn( int $id ) => function_exists( 'atbdp_get_image_source' ) ? atbdp_get_image_source( $id, $size ) : wp_get_attachment_image_url( $id, $size );
				$items = array();
				$owner = array();
				// Core offers the preview only when it has a URL; one without cannot be trimmed by the filter.
				$preview_url = $preview ? $src( $preview ) : '';
				if ( $preview && ! empty( $preview_url ) ) {
					$items[] = array(
						'alt' => $alt( $preview, '' ),
						'src' => $preview_url,
					);
					$owner[] = array( 'preview', $preview );
				}
				foreach ( $gallery as $id ) {
					$items[] = array(
						'alt' => $alt( (int) $id, (string) $title ),
						'src' => $src( (int) $id ),
					);
					$owner[] = array( 'gallery', (int) $id );
				}
				$returned = apply_filters( 'directorist_single_listing_thumbnails', $items, $listing );
				// Nothing is released unless the filter's result matches exactly one offered image on every attribute that
				// would be disclosed (URL and alt text): a callback that redacts alt text, rewrites a URL, duplicates or
				// reorders ambiguously cannot be mapped back to an attachment, so that image is withheld.
				$pool = array();
				foreach ( is_array( $returned ) ? $returned : array() as $item ) {
					if ( is_array( $item ) && isset( $item['src'], $item['alt'] ) && is_scalar( $item['src'] ) && is_scalar( $item['alt'] ) && '' !== (string) $item['src'] ) {
						$pool[] = (string) $item['src'] . "\0" . (string) $item['alt'];
					}
				}
				$offered = array();
				foreach ( $items as $item ) {
					$offered[] = (string) $item['src'] . "\0" . (string) $item['alt'];
				}
				$counts       = array_count_values( $offered );
				$returned_set = array_count_values( $pool );
				$preview_kept = false;
				$kept_gallery = array();
				foreach ( $owner as $index => $entry ) {
					$identity = $offered[ $index ];
					if ( '' === (string) $items[ $index ]['src'] || 1 !== $counts[ $identity ] || 1 !== ( $returned_set[ $identity ] ?? 0 ) ) {
						continue;
					}
					if ( 'preview' === $entry[0] ) {
						$preview_kept = true;
					} else {
						$kept_gallery[] = $entry[1];
					}
				}
				return array(
					'preview' => $preview_kept,
					'gallery' => array_values( array_filter( $gallery, static fn( $id ): bool => in_array( (int) $id, $kept_gallery, true ) ) ),
				);
			}
		);
	}

	/** Core's choice definitions for conditional rules, keyed by field key and source key. */
	private static function choice_fields( array $inputs ): array {
		if ( function_exists( 'directorist_get_choice_fields' ) ) {
			return directorist_get_choice_fields( $inputs );
		}
		$choices = array();
		foreach ( $inputs as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['field_key'] ) && in_array( $field['widget_name'] ?? $field['type'] ?? '', array( 'checkbox', 'radio', 'select' ), true ) && is_array( $field['options'] ?? null ) ) {
				$choices[ $field['field_key'] ] = $field['options'];
				$choices[ $key ]                = $field['options'];
			}
		}
		return $choices;
	}

	/**
	 * Raw stored values of only the fields that active conditions read, as core reads them for the single page.
	 *
	 * Unplaced and admin-only fields are private inputs here: they decide visibility but are never released.
	 */
	private static function condition_inputs( int $listing, array $inputs, array $dependencies ): array {
		$specials = array(
			'title'                            => 'title',
			'listing_title'                    => 'title',
			'description'                      => 'description',
			'content'                          => 'description',
			'listing_content'                  => 'description',
			'categories'                       => 'category',
			'category'                         => 'category',
			'admin_category_select[]'          => 'category',
			'tax_input[at_biz_dir-category][]' => 'category',
			'in_cat'                           => 'category',
			'tags'                             => 'tag',
			'tag'                              => 'tag',
			'tax_input[at_biz_dir-tags][]'     => 'tag',
			'in_tag[]'                         => 'tag',
			'locations'                        => 'location',
			'location'                         => 'location',
			'tax_input[at_biz_dir-location][]' => 'location',
			'in_loc'                           => 'location',
		);
		$posted   = array();
		$loaded   = array();
		foreach ( $dependencies as $ref ) {
			foreach ( $inputs as $key => $field ) {
				if ( ! is_array( $field ) || isset( $loaded[ $key ] ) ) {
					continue;
				}
				$name  = 1 === preg_match( '/^([a-zA-Z0-9_-]+)\[[a-zA-Z0-9_-]+\]$/D', $ref, $path ) ? $path[1] : $ref;
				$match = (string) $key === $name || ( isset( $field['field_key'] ) && (string) $field['field_key'] === $name ) || ( isset( $specials[ $ref ] ) && ( $field['widget_name'] ?? '' ) === $specials[ $ref ] );
				if ( $match ) {
					$loaded[ $key ] = true;
					self::posted( $posted, (string) $key, $field, self::stored( $listing, $field ) );
				}
			}
		}
		return $posted;
	}

	/** Raw native stored value, as the single-listing conditional evaluator reads it (including legacy unprefixed meta). */
	private static function stored( int $listing, array $field ) {
		$widget   = (string) ( $field['widget_name'] ?? '' );
		$taxonomy = array(
			'category' => ATBDP_CATEGORY,
			'location' => ATBDP_LOCATION,
			'tag'      => ATBDP_TAGS,
		)[ $widget ] ?? null;
		if ( null !== $taxonomy ) {
			$terms = wp_get_object_terms( $listing, $taxonomy );
			return array_map( static fn( $term ): object => (object) array( 'id' => (int) $term->term_id ), is_wp_error( $terms ) ? array() : (array) $terms );
		}
		$post = get_post( $listing );
		if ( 'title' === $widget ) {
			return $post ? (string) $post->post_title : '';
		}
		if ( 'description' === $widget ) {
			return $post ? (string) $post->post_content : '';
		}
		$key   = (string) ( $field['field_key'] ?? '' );
		$value = get_post_meta( $listing, '_' . sanitize_key( $key ), true );
		if ( '' === $value && '' !== $key ) {
			// Older listings stored the value under the unprefixed key; core falls back to it.
			$value = get_post_meta( $listing, $key, true );
		}
		return $value;
	}

	/** Mirror one value into every key the native conditional evaluator can reference. */
	public static function posted( array &$posted, string $key, array $field, $value ): void {
		$widget             = $field['widget_name'];
		$storage            = (string) ( $field['field_key'] ?? $key );
		$posted[ $key ]     = $value;
		$posted[ $storage ] = $value;
		if ( in_array( $widget, array( 'title', 'description', 'excerpt', 'category', 'location', 'tag', 'pricing', 'map', 'phone', 'phone2', 'email', 'website', 'address', 'zip', 'fax' ), true ) ) {
			$posted[ $widget ] = $value;
		}
		$posted['custom_field'][ $storage ] = $value;
		$taxonomies                         = array(
			'category' => ATBDP_CATEGORY,
			'location' => ATBDP_LOCATION,
			'tag'      => ATBDP_TAGS,
		);
		if ( isset( $taxonomies[ $widget ] ) ) {
			$ids = array_map( static fn( $term ): int => (int) $term->id, is_array( $value ) ? $value : array() );
			$posted['tax_input'][ $taxonomies[ $widget ] ] = $ids;
			$posted[ $key ]                                = $ids;
			$posted[ $storage ]                            = $ids;
			$posted[ $widget ]                             = $ids;
			$posted[ array(
				'category' => 'categories',
				'location' => 'locations',
				'tag'      => 'tags',
			)[ $widget ] ]                                 = $ids;
		}
	}

	/**
	 * Remove hidden dependencies as well as their dependent facts; cycles cannot add visibility.
	 *
	 * @param array $items Items with field, placement, value and source_key, keyed by any stable ID.
	 * @return array{allowed:array,removed:array} Remaining items and removed keys.
	 */
	public static function resolve( array $items ): array {
		$removed = array();
		$posted  = array();
		foreach ( $items as $item ) {
			self::posted( $posted, (string) $item['source_key'], $item['field'], $item['value'] );
		}
		$condition_rounds = count( $items );
		for ( $round = 0; $round <= $condition_rounds; ++$round ) {
			$changed = false;
			foreach ( $items as $id => $item ) {
				$visible = self::visible( $item['field'], $posted );
				foreach ( $item['placement'] as $placement ) {
					$visible = $visible && self::visible( $placement, $posted );
				}
				if ( ! $visible ) {
					$removed[ $id ] = true;
					unset( $items[ $id ] );
					$changed = true;
				}
			}
			if ( ! $changed ) {
				break;
			}
			$posted = array();
			foreach ( $items as $item ) {
				self::posted( $posted, (string) $item['source_key'], $item['field'], $item['value'] );
			}
		}
		return array(
			'allowed' => $items,
			'removed' => $removed,
		);
	}

	public static function public_definition( array $field ): bool {
		foreach ( array( 'only_for_admin', 'hidden', 'hide', 'logged_in_only', 'members_only' ) as $key ) {
			if ( ! empty( $field[ $key ] ) ) {
				return false;
			}
		}
		foreach ( array( 'visibility', 'display_for', 'show_for' ) as $key ) {
			if ( isset( $field[ $key ] ) && ! in_array( $field[ $key ], array( '', 'all', 'public', 'everyone' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	public static function condition( array $field ): ?array {
		$value = $field['conditional_logic_data'] ?? $field['options']['conditional_logic']['value'] ?? $field['options']['conditional_logic'] ?? $field['conditional_logic'] ?? null;
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		return is_array( $value ) && in_array( $value['enabled'] ?? false, array( true, 1, '1', 'true' ), true ) ? $value : null;
	}

	/** Malformed or unavailable dependencies never rely on the evaluator's permissive default. */
	public static function visible( array $field, array $posted, array $choice_fields = array() ): bool {
		if ( ! self::public_definition( $field ) ) {
			return false;
		}
		$condition = self::condition( $field );
		if ( null === $condition ) {
			// Unknown nonempty conditional data cannot establish public visibility.
			foreach ( array( 'conditional_logic_data', 'conditional_logic' ) as $key ) {
				if ( ! empty( $field[ $key ] ) && ! is_array( $field[ $key ] ) && ! is_array( json_decode( (string) $field[ $key ], true ) ) ) {
					return false;
				}
			}
			return true;
		}
		if ( ! class_exists( '\Directorist\Fields\Conditional_Logic' ) || empty( $condition['groups'] ) || ! is_array( $condition['groups'] ) ) {
			return false;
		}
		$operators = array( 'is', '==', '=', 'is not', '!=', 'not', 'contains', 'does not contain', 'greater than', '>', 'less than', '<', 'greater than or equal', '>=', 'less than or equal', '<=', 'starts with', 'ends with', 'empty', 'is empty', 'not empty', 'is not empty' );
		foreach ( $condition['groups'] as $group ) {
			if ( ! is_array( $group ) || empty( $group['conditions'] ) || ! is_array( $group['conditions'] ) ) {
				return false;
			}
			foreach ( $group['conditions'] as $rule ) {
				$key = $rule['field'] ?? null;
				if ( ! is_string( $key ) || ! ( array_key_exists( $key, $posted ) || self::composite_parent( $key, $posted ) ) || ! in_array( strtolower( trim( (string) ( $rule['operator'] ?? '' ) ) ), $operators, true ) ) {
					return false;
				}
			}
		}
		return self::evaluate( $field, $condition, $posted, $choice_fields );
	}

	/** A rule may read one child of a composite field with the evaluator's `parent[child]` syntax. */
	private static function composite_parent( string $key, array $posted ): ?string {
		return 1 === preg_match( '/^([a-zA-Z0-9_-]+)\[([a-zA-Z0-9_-]+)\]$/D', $key, $path ) && array_key_exists( $path[1], $posted ) ? $path[1] : null;
	}

	/**
	 * Evaluate with the stored-choice semantics core uses for the single page.
	 *
	 * Directorist 8.12 normalizes configured, browser, stored and legacy choice spellings itself when it receives the
	 * choice definitions; older evaluators do not. The same normalization is applied here for both, without calling
	 * WordPress escaping helpers, because those fire native hooks that a bounded query must not observe mid-read.
	 * A stored "A&amp;B" therefore meets a rule written "A&B" on every supported version.
	 */
	private static function evaluate( array $field, array $condition, array $posted, array $choice_fields ): bool {
		if ( ! $choice_fields ) {
			return \Directorist\Fields\Conditional_Logic::should_show_field( $field, $posted );
		}
		foreach ( $condition['groups'] as $group_index => $group ) {
			foreach ( $group['conditions'] as $rule_index => $rule ) {
				$key = $rule['field'] ?? '';
				if ( isset( $choice_fields[ $key ], $rule['value'] ) && is_scalar( $rule['value'] ) ) {
					$choice = self::selected_choices( $choice_fields[ $key ], $rule['value'], 'configured' );
					if ( $choice ) {
						$condition['groups'][ $group_index ]['conditions'][ $rule_index ]['value'] = $choice[0];
					}
				}
			}
		}
		foreach ( $choice_fields as $key => $options ) {
			if ( isset( $posted[ $key ] ) && null !== $posted[ $key ] ) {
				$selected = self::selected_choices( $options, $posted[ $key ], 'stored' );
				if ( $selected ) {
					$posted[ $key ] = is_array( $posted[ $key ] ) ? $selected : $selected[0];
				}
			}
		}
		$field['conditional_logic_data'] = $condition;
		return \Directorist\Fields\Conditional_Logic::should_show_field( $field, $posted );
	}

	/**
	 * Core's sanitize_text_field() applied to a configured choice, which is how releases before 8.12 stored selected values.
	 *
	 * The installed sanitizer itself runs, so its octet handling (which differs between WordPress releases) is exact. Its
	 * filters, and the ones its helpers reach, are set aside for the call: a bounded query must not observe or be changed by
	 * hooks that fire mid-read.
	 */
	public static function legacy_choice( string $value ): string {
		global $wp_filter;
		$tags  = array( 'sanitize_text_field', 'esc_html', 'pre_option_blog_charset', 'option_blog_charset', 'default_option_blog_charset', 'pre_option', 'option' );
		$saved = array();
		foreach ( $tags as $tag ) {
			if ( isset( $wp_filter[ $tag ] ) ) {
				$saved[ $tag ] = $wp_filter[ $tag ];
				unset( $wp_filter[ $tag ] );
			}
		}
		try {
			return (string) sanitize_text_field( $value );
		} finally {
			foreach ( $saved as $tag => $hook ) {
				$wp_filter[ $tag ] = $hook;
			}
		}
	}

	/** Mirror of core's selected-choice matching for evaluators that predate it. */
	private static function selected_choices( $options, $value, string $source ): array {
		$choices = array();
		foreach ( (array) $options as $option ) {
			if ( ! is_array( $option ) || ! isset( $option['option_value'] ) || ! is_scalar( $option['option_value'] ) ) {
				continue;
			}
			$configured = (string) $option['option_value'];
			$browser    = html_entity_decode( htmlspecialchars( $configured, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$choices[]  = array(
				'configured' => $configured,
				'browser'    => $browser,
				'stored'     => str_replace( '\\', '&#92;', htmlspecialchars( $browser, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) ),
				'legacy'     => self::legacy_choice( $browser ),
			);
		}
		$priorities = array(
			'stored'     => array( 'stored', 'configured', 'browser', 'legacy' ),
			'configured' => array( 'configured', 'browser', 'stored' ),
		);
		$selected   = array();
		foreach ( (array) $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			foreach ( $priorities[ $source ] as $representation ) {
				$matches = array();
				foreach ( $choices as $choice ) {
					if ( (string) $item === $choice[ $representation ] ) {
						$matches[] = $choice['browser'];
					}
				}
				if ( $matches ) {
					if ( 1 === count( array_unique( $matches ) ) ) {
						$selected[] = $matches[0];
					}
					break;
				}
			}
		}
		return array_values( array_unique( $selected ) );
	}
}
