<?php

namespace SEOPressPro\Actions\Admin;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPress\Helpers\PagesAdmin;

/**
 * Lets the roles checked in Advanced > Security manage the redirections.
 *
 * The free plugin stores the checked roles and gives them the
 * `seopress_manage_redirections` capability, as it does for every other SEO
 * page. This class registers the Redirections page there, and answers the
 * redirection capability checks from that capability.
 *
 * The redirection capabilities are not written on the roles: unchecking a role
 * must not remove what a role manager or custom code gave it.
 *
 * Runs on every request, not only in the admin: the Redirections screen works
 * through the REST API.
 *
 * @since 10.5.0
 */
class RedirectionsAccess implements ExecuteHooks {

	/**
	 * Area, as used in `seopress_manage_{area}`.
	 *
	 * @var string
	 */
	const AREA = 'redirections';

	/**
	 * Slug of the admin page.
	 *
	 * @var string
	 */
	const PAGE = 'seopress-redirections';

	/**
	 * What managing the redirections requires, the same list administrators get
	 * on activation.
	 *
	 * Redirections settings and Import / Export are not in it: they keep
	 * checking `manage_options`.
	 *
	 * @var string[]
	 */
	const CAPABILITIES = array(
		'edit_redirection',
		'edit_redirections',
		'edit_others_redirections',
		'publish_redirections',
		'read_redirection',
		'read_private_redirections',
		'delete_redirection',
		'delete_redirections',
		'delete_others_redirections',
		'delete_published_redirections',
	);

	/**
	 * Option set once the roles saved before 10.5 were cleared on this site.
	 *
	 * @var string
	 */
	const CLEARED_OPTION = 'seopress_pro_redirections_roles_cleared';

	/**
	 * Hooks.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function hooks() {
		add_filter( 'seopress_pages_admin', array( $this, 'add_area' ) );
		add_filter( 'seopress_get_capability_by_page', array( $this, 'area_of_page' ), 10, 2 );
		add_filter( 'seopress_get_page_by_capability', array( $this, 'page_of_area' ), 10, 2 );
		add_filter( 'seopress_settings_all_pages', array( $this, 'add_page' ), 20 );
		add_filter( 'user_has_cap', array( $this, 'grant' ), 10, 2 );

		// Before CustomCapabilities::addCapabilities(), which reads the saved roles on init.
		add_action( 'init', array( $this, 'clear_roles_saved_before' ), 1 );

		add_action( 'seopress_pro_deactivation', array( $this, 'revoke_on_deactivation' ) );
	}

	/**
	 * Remove the capability from the roles checked on the Redirections row.
	 *
	 * Without PRO, the free plugin does not know the Redirections area: a reset
	 * of the Advanced settings drops the row but leaves the capability on the
	 * roles, and the row would show unchecked after reactivation while the role
	 * keeps its access. The free plugin gives the capability back from the
	 * saved roles once PRO is active again.
	 *
	 * Only the roles checked on the row: a capability given by a role manager is
	 * kept.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function revoke_on_deactivation() {
		$options = get_option( 'seopress_advanced_option_name' );
		$key     = 'seopress_advanced_security_metaboxe_' . self::PAGE;

		if ( ! is_array( $options ) || empty( $options[ $key ] ) || ! is_array( $options[ $key ] ) ) {
			return;
		}

		foreach ( $options[ $key ] as $name => $checked ) {
			$role = get_role( $name );

			if ( 'administrator' !== $name && $role && in_array( $checked, array( '1', 1, true ), true ) ) {
				$role->remove_cap( 'seopress_manage_' . self::AREA );
			}
		}
	}

	/**
	 * Which SEO screens linked from the Redirections screens the current user
	 * can open.
	 *
	 * A role allowed to manage the redirections may have no access to them.
	 * The dashboard uses the `menu` context, like its admin page.
	 *
	 * @since 10.5.0
	 *
	 * @return bool[] Keyed by dashboard, settings and tools.
	 */
	public static function screens() {
		return array(
			'dashboard' => current_user_can( seopress_capability( 'manage_options', 'menu' ) ),
			'settings'  => current_user_can( seopress_capability( 'manage_options', 'pro' ) ),
			'tools'     => current_user_can( seopress_capability( 'manage_options', 'tools' ) ),
		);
	}

	/**
	 * Clear, once per site, the roles saved for this page before 10.5.
	 *
	 * The classic Security screen of free 9.6 and older drew one row per SEO
	 * submenu. With PRO 9.8 or newer that included Redirections, and the checked
	 * roles were saved without any effect. They must not receive access on
	 * update.
	 *
	 * A per-site option and not the version in `seopress_versions`: on a network
	 * the upgrader writes the new version on every site at once, and only runs
	 * on one of them.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function clear_roles_saved_before() {
		if ( '1' === get_option( self::CLEARED_OPTION ) ) {
			return;
		}

		update_option( self::CLEARED_OPTION, '1', true );

		$key     = 'seopress_advanced_security_metaboxe_' . self::PAGE;
		$options = get_option( 'seopress_advanced_option_name' );

		if ( is_array( $options ) && ! empty( $options[ $key ] ) ) {
			$options[ $key ] = array();
			update_option( 'seopress_advanced_option_name', $options );
		}
	}

	/**
	 * Declare the area.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $areas Areas.
	 *
	 * @return string[]
	 */
	public function add_area( $areas ) {
		$areas   = (array) $areas;
		$areas[] = self::AREA;

		return array_values( array_unique( $areas ) );
	}

	/**
	 * Area of an admin page.
	 *
	 * The free plugin passes the page since 10.5. Before, the page cannot be
	 * known here and the value is left as is.
	 *
	 * @since 10.5.0
	 *
	 * @param string|null $area Area.
	 * @param string      $page Page slug.
	 *
	 * @return string|null
	 */
	public function area_of_page( $area, $page = '' ) {
		return self::PAGE === $page ? self::AREA : $area;
	}

	/**
	 * Admin page of an area.
	 *
	 * @since 10.5.0
	 *
	 * @param string|null $page Page slug.
	 * @param string      $area Area.
	 *
	 * @return string|null
	 */
	public function page_of_area( $page, $area = '' ) {
		return self::AREA === $area ? self::PAGE : $page;
	}

	/**
	 * Add the page to the list Advanced > Security draws its rows from.
	 *
	 * Not with a free plugin older than 10.5: the row would be drawn, but the
	 * free plugin would not apply the checked roles.
	 *
	 * @since 10.5.0
	 *
	 * @param array $pages Pages.
	 *
	 * @return array
	 */
	public function add_page( $pages ) {
		if ( self::AREA !== PagesAdmin::getCapabilityByPage( self::PAGE ) ) {
			return $pages;
		}

		$pages[] = array(
			'slug'    => self::PAGE,
			'type'    => 'redirections',
			'feature' => '404',
			'label'   => __( 'Redirections', 'wp-seopress-pro' ),
			'url'     => admin_url( 'admin.php?page=' . self::PAGE ),
		);

		return $pages;
	}

	/**
	 * Give the redirection capabilities to the users allowed to manage them.
	 *
	 * Off with the Advanced module, like the other allowed roles. A capability
	 * explicitly denied on the role or on the user stays denied.
	 *
	 * @since 10.5.0
	 *
	 * @param bool[]   $allcaps  Capabilities of the user.
	 * @param string[] $required Primitive capabilities being checked.
	 *
	 * @return bool[]
	 */
	public function grant( $allcaps, $required ) {
		$asked = array_intersect( self::CAPABILITIES, (array) $required );

		if ( empty( $asked ) || empty( $allcaps[ 'seopress_manage_' . self::AREA ] ) ) {
			return $allcaps;
		}

		if ( '1' !== seopress_get_toggle_option( 'advanced' ) ) {
			return $allcaps;
		}

		foreach ( $asked as $capability ) {
			if ( ! isset( $allcaps[ $capability ] ) ) {
				$allcaps[ $capability ] = true;
			}
		}

		return $allcaps;
	}
}
