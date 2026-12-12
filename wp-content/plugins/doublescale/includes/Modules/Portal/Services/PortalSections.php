<?php
/**
 * Section-provider registry for the Client Portal.
 *
 * PHP owns *whether a section exists and what data it serves*; the renderer owns
 * *how it looks* (a static slug → React component registry), except for a
 * section with a `render` callback, whose HTML the portal shows as it is. Each domain module
 * contributes a section descriptor via the `doublescale_portal_sections` filter:
 *
 *     add_filter( 'doublescale_portal_sections', function ( array $sections ) {
 *         $sections[] = array(
 *             'slug'         => 'bookings',
 *             'label'        => __( 'Bookings', 'doublescale' ),
 *             'icon'         => 'calendar',
 *             'order'        => 20,
 *             'is_available' => static fn() => doublescale_is_module_active( 'booking' ),
 *             'badge'        => static fn( $contact ) => 0, // upcoming count
 *         );
 *         return $sections;
 *     } );
 *
 * An add-on's own section also gives `render`: it gets the signed-in contact
 * (ContactModel, never null) and returns the page's HTML. The portal fetches it from
 * `GET /portal/sections/{slug}`, sanitised ({@see RestPortalSectionController}).
 * Without `render`, a slug the portal does not know stays out of the menu.
 *
 *     'render' => static fn( $contact ) => '<h2>Site health</h2>…',
 *
 * Check {@see PortalFeatures::SUPPORTS_RENDERED_SECTIONS} to support older versions.
 * Links between portal pages are written `#/projects`.
 *
 * @package DoubleScale\Modules\Portal
 */

namespace DoubleScale\Modules\Portal\Services;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Modules\Contacts\Models\ContactModel;

/**
 * PortalSections helper.
 */
final class PortalSections {

	/**
	 * Raw, unfiltered section descriptors contributed by every module.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		/**
		 * Filter the registered Client Portal sections.
		 *
		 * @param array<int, array<string, mixed>> $sections Section descriptors.
		 */
		$sections = (array) apply_filters( 'doublescale_portal_sections', array() );

		return array_values( array_filter( $sections, 'is_array' ) );
	}

	/**
	 * Resolve the visible sections for a contact: keep only available ones,
	 * compute badge counts, sort by `order`, and strip the PHP-only callables.
	 *
	 * @param ContactModel|null $contact Resolved contact (may be null).
	 * @return array<int, array<string, mixed>> Renderer-ready section list.
	 */
	public static function for_contact( ?ContactModel $contact ): array {
		$resolved = array();
		$access   = PortalAccess::for_contact( $contact );
		$index    = PortalFeatures::index();

		foreach ( self::all() as $section ) {
			$slug = isset( $section['slug'] ) ? sanitize_key( (string) $section['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}

			if ( ! self::is_available( $section ) ) {
				continue;
			}

			// Hidden for this customer (Settings → Client Portal, or their own access).
			if ( ! PortalAccessGate::visible( 'sections', $slug, $access, $index ) ) {
				continue;
			}

			$resolved[] = array(
				'slug'  => $slug,
				'label' => isset( $section['label'] ) ? (string) $section['label'] : ucfirst( $slug ),
				'icon'  => isset( $section['icon'] ) ? sanitize_key( (string) $section['icon'] ) : $slug,
				'order' => isset( $section['order'] ) ? (int) $section['order'] : 50,
				'badge' => self::resolve_badge( $section, $contact ),
				// The add-on draws it: the portal shows the HTML it returns.
				'rendered' => self::is_rendered( $section ),
			);
		}

		usort(
			$resolved,
			static function ( $a, $b ) {
				if ( $a['order'] === $b['order'] ) {
					return strcmp( (string) $a['slug'], (string) $b['slug'] );
				}
				return $a['order'] <=> $b['order'];
			}
		);

		return $resolved;
	}

	/**
	 * Slugs of the sections this contact can open, without badge counts.
	 * The portal reads it so its widgets never ask a switched-off module
	 * (whose routes are not registered) for data.
	 *
	 * @param ContactModel|null $contact Resolved contact (may be null).
	 * @return string[]
	 */
	public static function slugs_for_contact( ?ContactModel $contact ): array {
		$slugs  = array();
		$access = PortalAccess::for_contact( $contact );
		$index  = PortalFeatures::index();
		foreach ( self::all() as $section ) {
			$slug = isset( $section['slug'] ) ? sanitize_key( (string) $section['slug'] ) : '';
			if ( '' === $slug || ! self::is_available( $section ) ) {
				continue;
			}
			if ( PortalAccessGate::visible( 'sections', $slug, $access, $index ) ) {
				$slugs[] = $slug;
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * The add-on section with this slug that this contact can open and that
	 * draws itself, or null.
	 *
	 * @param string            $slug    Section slug.
	 * @param ContactModel|null $contact Resolved contact (may be null).
	 * @return array<string, mixed>|null Raw descriptor, with its `render` callable.
	 */
	public static function rendered( string $slug, ?ContactModel $contact ): ?array {
		if ( '' === $slug || ! PortalAccessGate::visible( 'sections', $slug, PortalAccess::for_contact( $contact ) ) ) {
			return null;
		}

		foreach ( self::all() as $section ) {
			if ( sanitize_key( (string) ( $section['slug'] ?? '' ) ) === $slug && self::is_rendered( $section ) && self::is_available( $section ) ) {
				return $section;
			}
		}

		return null;
	}

	/**
	 * Whether the section's page is drawn by its own `render` callback.
	 *
	 * @param array<string, mixed> $section Section descriptor.
	 * @return bool
	 */
	private static function is_rendered( array $section ): bool {
		return isset( $section['render'] ) && is_callable( $section['render'] );
	}

	/**
	 * Whether a section descriptor reports itself available right now.
	 *
	 * @param array<string, mixed> $section Section descriptor.
	 * @return bool
	 */
	private static function is_available( array $section ): bool {
		if ( isset( $section['is_available'] ) && is_callable( $section['is_available'] ) ) {
			return (bool) call_user_func( $section['is_available'] );
		}

		return true;
	}

	/**
	 * Resolve a section's badge count for the contact (0 on any failure).
	 *
	 * @param array<string, mixed> $section Section descriptor.
	 * @param ContactModel|null    $contact Resolved contact.
	 * @return int
	 */
	private static function resolve_badge( array $section, ?ContactModel $contact ): int {
		if ( ! isset( $section['badge'] ) || ! is_callable( $section['badge'] ) ) {
			return 0;
		}

		try {
			return max( 0, (int) call_user_func( $section['badge'], $contact ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
	}
}
