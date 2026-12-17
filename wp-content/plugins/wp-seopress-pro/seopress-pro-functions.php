<?php
/**
 * SEOPress PRO functions.
 *
 * @package SEOPress
 * @subpackage Functions
 */

defined( 'ABSPATH' ) || exit( 'Please don&rsquo;t call the plugin directly. Thanks :)' );

use SEOPressPro\Core\Kernel;

/**
 * Get a service.
 *
 * @param string $service The service name.
 *
 * @return object
 */
function seopress_pro_get_service( $service ) {
	return Kernel::getContainer()->getServiceByName( $service );
}

/**
 * Get the ID of the post being requested.
 *
 * Proxies seopress_get_the_id(), which the free plugin ships since 10.3, and
 * falls back to the same resolution when an older free plugin is running. The
 * two plugins update through different channels, so Pro cannot assume the free
 * plugin is as recent as itself.
 *
 * @since 10.3.0
 *
 * @return int The requested post ID, 0 when there is none.
 */
function seopress_pro_get_the_id() {
	if ( function_exists( 'seopress_get_the_id' ) ) {
		return seopress_get_the_id();
	}

	return seopress_pro_resolve_the_id();
}

/**
 * Get the post being requested.
 *
 * Proxies seopress_get_the_post(), with the same fallback as
 * seopress_pro_get_the_id().
 *
 * @since 10.3.0
 *
 * @return WP_Post|null The requested post, null when there is none.
 */
function seopress_pro_get_the_post() {
	if ( function_exists( 'seopress_get_the_post' ) ) {
		return seopress_get_the_post();
	}

	return seopress_pro_resolve_the_post();
}

/**
 * Resolve the requested post ID without the free plugin helper.
 *
 * Mirror of seopress_get_the_id() for free plugins older than 10.3. get_the_ID()
 * reads the global $post, which page builders can leave on the last item of a
 * query loop before wp_head runs, so singular requests read the main query.
 *
 * @since 10.3.0
 *
 * @return int The requested post ID, 0 when there is none.
 */
function seopress_pro_resolve_the_id() {
	if ( did_action( 'wp' ) && is_singular() ) {
		$queried_id = get_queried_object_id();

		if ( $queried_id ) {
			return (int) $queried_id;
		}
	}

	return (int) get_the_ID();
}

/**
 * Resolve the requested post without the free plugin helper.
 *
 * Mirror of seopress_get_the_post() for free plugins older than 10.3. Falls back
 * to the global $post for the virtual posts some plugins push into the loop
 * (BuddyPress and bbPress theme compatibility), which get_post() cannot resolve.
 *
 * @since 10.3.0
 *
 * @return WP_Post|null The requested post, null when there is none.
 */
function seopress_pro_resolve_the_post() {
	$post_id = seopress_pro_resolve_the_id();
	$post    = $post_id ? get_post( $post_id ) : null;

	if ( null === $post && isset( $GLOBALS['post'] ) ) {
		$post = $GLOBALS['post'];
	}

	return $post;
}

/**
 * Resolve the robots.txt URL used by the SEO alerts, accounting for multisite
 * and language plugins.
 *
 * On a subdirectory multisite, robots.txt is served globally by WordPress at
 * the network root only — a subsite lives at a virtual path (e.g. /site2) that
 * has no physical directory, so /site2/robots.txt returns a 404 and produces a
 * false alert. In that case the URL must target the network root (the main
 * site home) instead of the subsite home. Subdomain multisite (each subsite has
 * its own host) and single-site installs already serve robots.txt from their
 * own home URL.
 *
 * The raw `home` option is read directly rather than through home_url() /
 * get_home_url() on purpose: those go through the `home_url` filter that
 * language plugins such as WPML hook to prepend a language segment (e.g. /fr/),
 * which would point the check at /fr/robots.txt — another false 404.
 *
 * @return string The absolute robots.txt URL to check.
 */
function seopress_pro_get_robots_txt_alert_url() {
	if ( is_multisite() && ! is_subdomain_install() ) {
		$home = get_blog_option( get_main_site_id(), 'home' );
	} else {
		$home = get_option( 'home' );
	}

	return untrailingslashit( $home ) . '/robots.txt';
}

/**
 * Enable Google Suggestions
 *
 * @param boolean true Whether to enable Google Suggestions.
 *
 * @return boolean
 */
add_filter( 'seopress_ui_metabox_google_suggest', '__return_true' );

/**
 * Get Page Speed Mobile Score
 *
 * @since 5.3
 *
 * @return string
 * @param mixed $json The JSON data.
 * @param mixed $is_mobile Whether to get the score for mobile.
 */
function seopress_pro_get_ps_score( $json, $is_mobile = false ) {
	if ( ! is_array( $json ) ) {
		return;
	}
	if ( 'error' === array_key_first( $json ) ) {
		return;
	}

	$ps_score = $json['lighthouseResult']['categories']['performance']['score'] ? ( $json['lighthouseResult']['categories']['performance']['score'] ) * 100 : '';
	if ( true === $is_mobile ) {
		$i18n = __( 'Mobile', 'wp-seopress-pro' );
	} else {
		$i18n = __( 'Desktop', 'wp-seopress-pro' );
	}

	if ( $ps_score >= 0 && $ps_score < 49 ) {
		$class_score = 'red';
	} elseif ( $ps_score >= 50 && $ps_score < 90 ) {
		$class_score = 'yellow';
	} elseif ( $ps_score >= 90 && $ps_score <= 100 ) {
		$class_score = 'green';
	} else {
		$class_score = 'grey';
	}

	$perf_score = '<div class="wrap-chart">
	<p>' . $i18n . '</p>
		<div class="ps-score ' . $class_score . '">
			<svg role="img" aria-hidden="true" focusable="false" width="100%" height="100%" viewBox="0 0 36 36" version="1.1" xmlns="http://www.w3.org/2000/svg">
				<path stroke-dasharray="100, 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"></path>
				<path id="bar" stroke-dasharray="' . $ps_score . ', 100" d="M18 2.0845 a 15.9155 15.9155 0 0 1 0 31.831 a 15.9155 15.9155 0 0 1 0 -31.831"></path>
			</svg>
			<span>' . $ps_score . '%</span>
		</div>
	</div>';

	return $perf_score;
}

/**
 * Get Core Web Vitals Score
 *
 * @return string
 * @param mixed $json The JSON data.
 */
function seopress_pro_get_cwv_score( $json ) {
	if ( array_key_first( $json ) === 'error' ) {
		return;
	}
	$core_web_vitals_score = false;

	if ( ! isset( $json['loadingExperience']['metrics'] ) ) {
		$core_web_vitals_score = null;
		return $core_web_vitals_score;
	}

	if (
		( isset( $json['loadingExperience']['metrics']['FIRST_INPUT_DELAY_MS']['category'] ) && 'FAST' === $json['loadingExperience']['metrics']['FIRST_INPUT_DELAY_MS']['category'] ) &&
			( isset( $json['loadingExperience']['metrics']['LARGEST_CONTENTFUL_PAINT_MS']['category'] ) && 'FAST' === $json['loadingExperience']['metrics']['LARGEST_CONTENTFUL_PAINT_MS']['category'] ) &&
			( isset( $json['loadingExperience']['metrics']['CUMULATIVE_LAYOUT_SHIFT_SCORE']['category'] ) && 'FAST' === $json['loadingExperience']['metrics']['CUMULATIVE_LAYOUT_SHIFT_SCORE']['category'] ) ) {
		$core_web_vitals_score = true;
	} elseif (
		( isset( $json['loadingExperience']['metrics']['LARGEST_CONTENTFUL_PAINT_MS']['category'] ) && 'FAST' === $json['loadingExperience']['metrics']['LARGEST_CONTENTFUL_PAINT_MS']['category'] ) &&
		( isset( $json['loadingExperience']['metrics']['CUMULATIVE_LAYOUT_SHIFT_SCORE']['category'] ) && 'FAST' === $json['loadingExperience']['metrics']['CUMULATIVE_LAYOUT_SHIFT_SCORE']['category'] )
	) {
		$core_web_vitals_score = true;
	}

	return $core_web_vitals_score;
}

/**
 * Get GA Dashboard widget role option
 *
 * @return string
 */
function seopress_advanced_security_ga_widget_role_option() {
	$service = seopress_get_service( 'AdvancedOption' );

	if ( ! empty( $service ) || ! method_exists( $service, 'getSecurityGaWidgetRole' ) ) {
		$data = get_option( 'seopress_advanced_option_name' );
		if ( isset( $data['seopress_advanced_security_ga_widget_role'] ) ) {
			return $data['seopress_advanced_security_ga_widget_role'];
		}
	}

	return $service->getSecurityGaWidgetRole();
}

/**
 * Check GA Dashboard widget capability
 *
 * @return boolean
 */
function seopress_advanced_security_ga_widget_check() {
	if ( empty( seopress_advanced_security_ga_widget_role_option() ) ) {
		$seopress_ga_dashboard_widget_cap = 'edit_dashboard';
		$seopress_ga_dashboard_widget_cap = apply_filters( 'seopress_ga_dashboard_widget_cap', $seopress_ga_dashboard_widget_cap );

		return current_user_can( $seopress_ga_dashboard_widget_cap );
	}

	global $wp_roles;

	// Get current user role.
	if ( ! isset( wp_get_current_user()->roles[0] ) ) {
		return;
	}
	$seopress_user_role = wp_get_current_user()->roles[0];

	if ( array_key_exists( $seopress_user_role, seopress_advanced_security_ga_widget_role_option() ) ) {
		return true;
	}

	return;
}

/**
 * Get Matomo Dashboard widget role option
 *
 * @return string
 */
function seopress_advanced_security_matomo_widget_role_option() {
	$service = seopress_get_service( 'AdvancedOption' );

	if ( ! empty( $service ) || ! method_exists( $service, 'getSecurityMatomoWidgetRole' ) ) {
		$data = get_option( 'seopress_advanced_option_name' );
		if ( isset( $data['seopress_advanced_security_matomo_widget_role'] ) ) {
			return $data['seopress_advanced_security_matomo_widget_role'];
		}
	}

	return $service->getSecurityMatomoWidgetRole();
}

/**
 * Check Matomo Dashboard widget capability
 *
 * @return boolean
 */
function seopress_advanced_security_matomo_widget_check() {
	if ( empty( seopress_advanced_security_matomo_widget_role_option() ) ) {
		$cap = 'edit_dashboard';
		$cap = apply_filters( 'seopress_matomo_dashboard_widget_cap', $cap );

		return current_user_can( $cap );
	}

	global $wp_roles;

	// Get current user role.
	if ( ! isset( wp_get_current_user()->roles[0] ) ) {
		return;
	}
	$seopress_user_role = wp_get_current_user()->roles[0];

	if ( array_key_exists( $seopress_user_role, seopress_advanced_security_matomo_widget_role_option() ) ) {
		return true;
	}

	return;
}

/**
 * Get the AI generation allowed-roles option.
 *
 * Stored alongside the other Advanced > Security role gates in the free
 * plugin option array. Read directly so PRO does not depend on a free-side
 * getter being present.
 *
 * @since 10.1.0
 *
 * @return array Role-keyed array of allowed roles (empty = everyone allowed).
 */
function seopress_ai_generation_role_option() {
	$data = get_option( 'seopress_advanced_option_name' );

	if ( is_array( $data ) && isset( $data['seopress_advanced_security_ai_role'] ) && is_array( $data['seopress_advanced_security_ai_role'] ) ) {
		return $data['seopress_advanced_security_ai_role'];
	}

	return array();
}

/**
 * Get the supported AI providers and the wp-config.php constant that pins each
 * one's API key.
 *
 * Single source of truth for the provider list: the settings tab, the wizard
 * step and the key hints all read it, so adding a provider is a one-line change
 * here. Order matches the AI settings tab, SEOPress Credits first — it is the
 * only one that needs no provider account of its own.
 *
 * @since 10.2.0
 *
 * @return array Map of provider slug => array( 'label', 'constant' ).
 */
function seopress_ai_get_providers() {
	return array(
		'seopress' => array(
			'label'    => __( 'SEOPress AI Credits', 'wp-seopress-pro' ),
			'constant' => 'SEOPRESS_CREDITS_KEY',
		),
		'openai'   => array(
			'label'    => 'OpenAI',
			'constant' => 'SEOPRESS_OPENAI_KEY',
		),
		'deepseek' => array(
			'label'    => 'DeepSeek',
			'constant' => 'SEOPRESS_DEEPSEEK_KEY',
		),
		'gemini'   => array(
			'label'    => 'Gemini',
			'constant' => 'SEOPRESS_GEMINI_KEY',
		),
		'mistral'  => array(
			'label'    => 'Mistral',
			'constant' => 'SEOPRESS_MISTRAL_KEY',
		),
		'claude'   => array(
			'label'    => 'Claude',
			'constant' => 'SEOPRESS_CLAUDE_KEY',
		),
	);
}

/**
 * Get the White Label state resolved for the PRO React admin.
 *
 * The free plugin owns the resolution rules (which of the White Label titles
 * wins, how the PRO name falls back on the free one) and already reads PRO's
 * own options to answer, so this is a pass-through rather than a second
 * implementation: two copies of those rules would drift.
 *
 * When the free plugin predates the helper (PRO and free update through
 * different channels), the neutral default is returned and the React screens
 * keep the wording they have today.
 *
 * @since 10.3.0
 *
 * @return array{enabled:bool,pluginName:string,proPluginName:string}
 */
function seopress_pro_get_white_label_state() {
	if ( ! class_exists( '\SEOPress\Helpers\WhiteLabel' ) ) {
		return array(
			'enabled'       => false,
			'pluginName'    => 'SEOPress',
			'proPluginName' => 'SEOPress PRO',
		);
	}

	return array(
		'enabled'       => (bool) \SEOPress\Helpers\WhiteLabel::isEnabled(),
		'pluginName'    => (string) \SEOPress\Helpers\WhiteLabel::pluginName(),
		'proPluginName' => (string) \SEOPress\Helpers\WhiteLabel::proPluginName(),
	);
}

/**
 * Get the AI providers the admin is allowed to offer.
 *
 * SEOPress AI Credits is not only a brand on a card, it is a billed service the
 * site owner subscribes to on seopress.org. Renaming it under White Label would
 * misdescribe an invoice the client can read, so the option is removed from the
 * picker instead.
 *
 * The one exception is a site that already runs on credits: hiding the provider
 * it selected would make the AI features look broken and push it onto another
 * provider it has no key for. An existing setup is therefore left visible, and
 * the filter below lets an agency hide it there too.
 *
 * @since 10.3.0
 *
 * @return array Map of provider slug => array( 'label', 'constant' ).
 */
function seopress_ai_get_visible_providers() {
	$providers = seopress_ai_get_providers();

	$white_label = seopress_pro_get_white_label_state();

	if ( ! empty( $white_label['enabled'] ) ) {
		$selected = '';
		if ( function_exists( 'seopress_pro_get_service' ) ) {
			$options = seopress_pro_get_service( 'OptionPro' );
			if ( is_object( $options ) && method_exists( $options, 'getAIProvider' ) ) {
				$selected = (string) $options->getAIProvider();
			}
		}

		if ( 'seopress' !== $selected ) {
			unset( $providers['seopress'] );
		}
	}

	/**
	 * Filter the AI providers offered in the admin.
	 *
	 * @since 10.3.0
	 *
	 * @param array $providers   Map of provider slug => array( 'label', 'constant' ).
	 * @param array $white_label Resolved White Label state.
	 */
	return (array) apply_filters( 'seopress_ai_visible_providers', $providers, $white_label );
}

/**
 * Get the provider list shaped for a React <SelectControl>.
 *
 * Built from the visible providers, so the White Label rule above applies
 * everywhere the list is rendered rather than on one screen only.
 *
 * @since 10.2.0
 *
 * @return array List of array( 'value' => slug, 'label' => name ).
 */
function seopress_ai_get_providers_list() {
	$options = array();

	foreach ( seopress_ai_get_visible_providers() as $slug => $provider ) {
		$options[] = array(
			'value' => $slug,
			'label' => $provider['label'],
		);
	}

	return $options;
}

/**
 * Get the wp-config.php constant that overrides a provider's API key.
 *
 * @since 10.2.0
 *
 * @param string $provider Provider slug.
 * @return string Constant name, or an empty string for an unknown provider.
 */
function seopress_ai_get_provider_constant( $provider ) {
	$providers = seopress_ai_get_providers();

	return isset( $providers[ $provider ] ) ? $providers[ $provider ]['constant'] : '';
}

/**
 * Whether a provider's API key is pinned in wp-config.php.
 *
 * Matches what Usage::getLicenseKey() actually honors: a constant defined but
 * left empty is ignored there, so it must not read as "pinned" here either —
 * otherwise the settings UI locks the field and claims a key that is never used.
 *
 * @since 10.2.0
 *
 * @param string $provider Provider slug.
 * @return bool
 */
function seopress_ai_provider_key_is_constant( $provider ) {
	$constant = seopress_ai_get_provider_constant( $provider );

	return '' !== $constant && defined( $constant ) && ! empty( constant( $constant ) );
}

/**
 * Whether the current user may use AI generation features.
 *
 * ALLOW semantics: when no role is configured the behavior is unchanged
 * (every user holding the base capability keeps AI). When at least one role
 * is checked, only those roles (plus administrators) are allowed. The base
 * capability is always required so the gate can never grant more than the
 * user already had.
 *
 * @since 10.1.0
 *
 * @param int|null $post_id  Post being edited, if any (used for the base cap check).
 * @param string   $base_cap Base capability to require (edit_post / edit_posts).
 * @param string   $context  Surface being gated (metabox, social, image_meta, upload, bulk, chat,
 *                           ability, for a call arriving through the Abilities API or MCP).
 *
 * @return bool
 */
function seopress_ai_generation_check( $post_id = null, $base_cap = 'edit_posts', $context = '' ) {
	// Base capability: never grant AI to a user who cannot edit the content.
	$allowed = null !== $post_id ? current_user_can( $base_cap, $post_id ) : current_user_can( $base_cap );

	// Administrators are never restricted (they are not listed in the UI).
	if ( $allowed && ! current_user_can( 'manage_options' ) ) {
		$roles = seopress_ai_generation_role_option();

		// No role configured: default behavior, everyone keeps AI.
		if ( ! empty( $roles ) ) {
			$allowed = false;
			foreach ( (array) wp_get_current_user()->roles as $role ) {
				if ( array_key_exists( $role, $roles ) ) {
					$allowed = true;
					break;
				}
			}
		}
	}

	/**
	 * Filter whether the current user may use AI generation features.
	 *
	 * Lets developers implement finer-grained rules (per post type, per
	 * field, per surface) than the role selector exposes.
	 *
	 * @since 10.1.0
	 *
	 * @param bool     $allowed Whether AI generation is allowed.
	 * @param int|null $post_id Post being edited, if any.
	 * @param string   $context Surface being gated.
	 */
	return (bool) apply_filters( 'seopress_ai_generation_user_can', $allowed, $post_id, $context );
}

/**
 * Retrocompatibility for PHP < 8.0
 */
if ( ! function_exists( 'str_starts_with' ) ) {
	/**
	 * Check if a string starts with a given substring.
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle The substring to search for.
	 *
	 * @return boolean
	 */
	function str_starts_with( $haystack, $needle ) {
		return '' !== (string) $needle && 0 === strncmp( $haystack, $needle, strlen( $needle ) );
	}
}

/**
 * Extract the days list from a Local Business opening hours schema meta.
 *
 * The value is stored under an inner key, and two shapes exist in the wild:
 *
 * - `array( 'seopress_pro_rich_snippets_lb_opening_hours' => $days )`, posted
 *   by the classic PHP schema form.
 * - `array( 0 => array( 'seopress_pro_rich_snippets_lb_opening_hours' => $days ) )`,
 *   written by the React schema editor, which mistook the numeric level added
 *   by `get_post_meta( $id, $key, false )` for part of the payload.
 *
 * Accept both so a schema keeps outputting its hours whichever UI saved it.
 *
 * @since 10.1.0
 *
 * @param mixed $value The raw meta value.
 *
 * @return array|string The days list (0-6), or '' when absent.
 */
function seopress_pro_get_lb_opening_hours_days( $value ) {
	$inner_key = 'seopress_pro_rich_snippets_lb_opening_hours';

	if ( ! is_array( $value ) ) {
		return '';
	}

	// Unwrap the extra numeric level written by the React editor.
	if ( ! isset( $value[ $inner_key ] ) && isset( $value[0] ) && is_array( $value[0] ) ) {
		$value = $value[0];
	}

	if ( ! isset( $value[ $inner_key ] ) || ! is_array( $value[ $inner_key ] ) ) {
		return '';
	}

	return $value[ $inner_key ];
}

/**
 * Whether the free plugin is recent enough to drive the per-post opening hours.
 *
 * The property is rendered and saved by the universal metabox, which lives in
 * the free plugin. An older free build renders the field but writes it back in
 * the shape its own tab expects, without the weekday translations and without
 * the override merge, so the option is not offered there. Schemas that already
 * opted in keep working: the resolver reads the meta whatever the free version
 * is, and the callers below keep showing the option when it is the stored one,
 * so saving such a schema never silently resets it.
 *
 * @since 10.2.0
 *
 * @return bool
 */
function seopress_pro_has_per_post_opening_hours_support() {
	$free_version = defined( 'SEOPRESS_VERSION' ) ? SEOPRESS_VERSION : '0';

	// In development the version is the literal `{VERSION}` placeholder, which
	// version_compare() would read as older than any release.
	if ( '{VERSION}' === $free_version ) {
		return true;
	}

	return version_compare( $free_version, '10.2', '>=' );
}

/**
 * Output the mount point of the shared SEOPress admin header.
 *
 * The DataViews screens used to draw a breadcrumb bar of their own, so a
 * SEOPress install had two different headers depending on the screen. They
 * now feed the one the free plugin renders everywhere else: it carries the
 * breadcrumb, Help, Notifications and the screen's own actions.
 *
 * Nothing is output when the header cannot take the screen's buttons: the
 * free plugin drops the function when the admin header is white-labelled
 * off, and a free plugin older than 10.5 has no slot for them. The React
 * side sees no mount point and draws its own bar at once.
 *
 * @since 10.5.0
 *
 * @param string|null $free_version The free plugin's version, for tests.
 *                                  Defaults to SEOPRESS_VERSION.
 * @return void
 */
function seopress_pro_render_admin_header( $free_version = null ) {
	if ( seopress_pro_admin_header_has_page_actions( $free_version ) ) {
		seopress_admin_header();
	}
}

/**
 * Whether the free plugin's admin header has a slot for page actions.
 *
 * Free 10.4 already renders the header and localises its data on every
 * SEOPress screen, but has neither the `#seopress-admin-header-page-actions`
 * slot nor the `seopress:admin-header-ready` event, both added in 10.5. A
 * DataViews screen given that header would show it with no buttons, then
 * draw its own bar under it: two breadcrumbs.
 *
 * @since 10.5.0
 *
 * @param string|null $free_version The free plugin's version. Defaults to
 *                                  SEOPRESS_VERSION.
 * @return bool
 */
function seopress_pro_admin_header_has_page_actions( $free_version = null ) {
	if ( ! function_exists( 'seopress_admin_header' ) ) {
		return false;
	}

	if ( null === $free_version ) {
		$free_version = defined( 'SEOPRESS_VERSION' ) ? SEOPRESS_VERSION : '';
	}

	// A development checkout carries the placeholder the release replaces.
	// This file is not one deploy.php rewrites, so the literal survives the
	// release: in seopress-pro.php it would become PRO's own version number.
	return '{VERSION}' === $free_version || version_compare( $free_version, '10.5', '>=' );
}

/**
 * Resolve the opening hours of an automatic Local Business schema for the post
 * being rendered.
 *
 * Two modes, kept apart on purpose:
 *
 * - Opt-in (`_source` meta set to `manual_opening_hours_single`): the schema
 *   delegates the property to each post, so the post value is authoritative,
 *   including when the post left it empty.
 * - Default (no `_source` meta, which is every schema created before 10.2):
 *   the historical precedence applies untouched — a post that filled the hours
 *   through the classic metabox wins, otherwise the schema global applies.
 *
 * @since 10.2.0
 *
 * @param int    $schema_id            The `seopress_schemas` post ID.
 * @param string $meta_key             The global opening hours meta key.
 * @param string $schema_name          The schema short name (e.g. `lb`).
 * @param array  $seopress_pro_schemas The `_seopress_pro_schemas` post meta of the current post.
 *
 * @return array|string The days list (0-6), or '' when absent.
 */
function seopress_pro_resolve_lb_opening_hours( $schema_id, $meta_key, $schema_name, $seopress_pro_schemas ) {
	$section  = 'rich_snippets_' . $schema_name;
	$per_post = isset( $seopress_pro_schemas[0][ $schema_id ][ $section ]['opening_hours'] )
		? $seopress_pro_schemas[0][ $schema_id ][ $section ]['opening_hours']
		: null;

	// The React field keeps its seven days wrapped; the meta stores them bare.
	// Accept both, the way the global hours already do, so the JSON-LD does not
	// depend on which save path wrote the value.
	if ( is_array( $per_post ) && isset( $per_post['seopress_local_business_opening_hours'] ) && is_array( $per_post['seopress_local_business_opening_hours'] ) ) {
		$per_post = $per_post['seopress_local_business_opening_hours'];
	}

	if ( 'manual_opening_hours_single' === get_post_meta( $schema_id, $meta_key . '_source', true ) ) {
		return ! empty( $per_post ) && is_array( $per_post ) ? $per_post : '';
	}

	if ( ! empty( $per_post ) && is_array( $per_post ) && function_exists( 'seopress_if_key_exists' ) && true === seopress_if_key_exists( $per_post, 'open' ) ) {
		$hours = $per_post;
	} else {
		$hours = seopress_pro_get_lb_opening_hours_days( get_post_meta( $schema_id, $meta_key, true ) );
	}

	// Imported or migrated settings may omit days. Preserve their indexes so
	// the renderer keeps the correct weekdays instead of dropping every hour.
	return is_array( $hours ) && ! empty( $hours ) ? $hours : '';
}

/**
 * Get LB types list
 */
function seopress_lb_types_list() {
	$seopress_lb_types = array(
		'LocalBusiness'               => __( 'Local Business (default)', 'wp-seopress-pro' ),
		'AnimalShelter'               => __( 'Animal Shelter', 'wp-seopress-pro' ),
		'AutomotiveBusiness'          => __( 'Automotive Business', 'wp-seopress-pro' ),
		'AutoBodyShop'                => __( '|-Auto Body Shop', 'wp-seopress-pro' ),
		'AutoDealer'                  => __( '|-Auto Dealer', 'wp-seopress-pro' ),
		'AutoPartsStore'              => __( '|-Auto Parts Store', 'wp-seopress-pro' ),
		'AutoRental'                  => __( '|-Auto Rental', 'wp-seopress-pro' ),
		'AutoRepair'                  => __( '|-Auto Repair', 'wp-seopress-pro' ),
		'AutoWash'                    => __( '|-AutoWash', 'wp-seopress-pro' ),
		'GasStation'                  => __( '|-Gas Station', 'wp-seopress-pro' ),
		'MotorcycleDealer'            => __( '|-Motorcycle Dealer', 'wp-seopress-pro' ),
		'MotorcycleRepair'            => __( '|-Motorcycle Repair', 'wp-seopress-pro' ),
		'ChildCare'                   => __( 'Child Care', 'wp-seopress-pro' ),
		'DryCleaningOrLaundry'        => __( 'Dry Cleaning Or Laundry', 'wp-seopress-pro' ),
		'EmergencyService'            => __( 'Emergency Service', 'wp-seopress-pro' ),
		'FireStation'                 => __( '|-Fire Station', 'wp-seopress-pro' ),
		'Hospital'                    => __( '|-Hospital', 'wp-seopress-pro' ),
		'PoliceStation'               => __( '|-Police Station', 'wp-seopress-pro' ),
		'EmploymentAgency'            => __( 'Employment Agency', 'wp-seopress-pro' ),
		'EntertainmentBusiness'       => __( 'Entertainment Business', 'wp-seopress-pro' ),
		'AdultEntertainment'          => __( '|-Adult Entertainment', 'wp-seopress-pro' ),
		'AmusementPark'               => __( '|-Amusement Park', 'wp-seopress-pro' ),
		'ArtGallery'                  => __( '|-Art Gallery', 'wp-seopress-pro' ),
		'Casino'                      => __( '|-Casino', 'wp-seopress-pro' ),
		'ComedyClub'                  => __( '|-Comedy Club', 'wp-seopress-pro' ),
		'MovieTheater'                => __( '|-Movie Theater', 'wp-seopress-pro' ),
		'NightClub'                   => __( '|-Night Club', 'wp-seopress-pro' ),
		'FinancialService'            => __( 'Financial Service', 'wp-seopress-pro' ),
		'AccountingService'           => __( '|-Accounting Service', 'wp-seopress-pro' ),
		'AutomatedTeller'             => __( '|-Automated Teller', 'wp-seopress-pro' ),
		'BankOrCreditUnion'           => __( '|-Bank Or Credit Union', 'wp-seopress-pro' ),
		'InsuranceAgency'             => __( '|-Insurance Agency', 'wp-seopress-pro' ),
		'FoodEstablishment'           => __( 'Food Establishment', 'wp-seopress-pro' ),
		'Bakery'                      => __( '|-Bakery', 'wp-seopress-pro' ),
		'BarOrPub'                    => __( '|-Bar Or Pub', 'wp-seopress-pro' ),
		'Brewery'                     => __( '|-Brewery', 'wp-seopress-pro' ),
		'CafeOrCoffeeShop'            => __( '|-Cafe Or Coffee Shop', 'wp-seopress-pro' ),
		'FastFoodRestaurant'          => __( '|-Fast Food Restaurant', 'wp-seopress-pro' ),
		'IceCreamShop'                => __( '|-Ice Cream Shop', 'wp-seopress-pro' ),
		'Restaurant'                  => __( '|-Restaurant', 'wp-seopress-pro' ),
		'Winery'                      => __( '|-Winery', 'wp-seopress-pro' ),
		'GovernmentOffice'            => __( 'Government Office', 'wp-seopress-pro' ),
		'PostOffice'                  => __( '|-PostOffice', 'wp-seopress-pro' ),
		'HealthAndBeautyBusiness'     => __( 'Health And Beauty Business', 'wp-seopress-pro' ),
		'BeautySalon'                 => __( '|-Beauty Salon', 'wp-seopress-pro' ),
		'DaySpa'                      => __( '|-Day Spa', 'wp-seopress-pro' ),
		'HairSalon'                   => __( '|-Hair Salon', 'wp-seopress-pro' ),
		'HealthClub'                  => __( '|-Health Club', 'wp-seopress-pro' ),
		'NailSalon'                   => __( '|-Nail Salon', 'wp-seopress-pro' ),
		'TattooParlor'                => __( '|-Tattoo Parlor', 'wp-seopress-pro' ),
		'HomeAndConstructionBusiness' => __( 'Home And Construction Business', 'wp-seopress-pro' ),
		'Electrician'                 => __( '|-Electrician', 'wp-seopress-pro' ),
		'HVACBusiness'                => __( '|-HVAC Business', 'wp-seopress-pro' ),
		'HousePainter'                => __( '|-House Painter', 'wp-seopress-pro' ),
		'Locksmith'                   => __( '|-Locksmith', 'wp-seopress-pro' ),
		'MovingCompany'               => __( '|-Moving Company', 'wp-seopress-pro' ),
		'Plumber'                     => __( '|-Plumber', 'wp-seopress-pro' ),
		'RoofingContractor'           => __( '|-Roofing Contractor', 'wp-seopress-pro' ),
		'InternetCafe'                => __( 'Internet Cafe', 'wp-seopress-pro' ),
		'MedicalBusiness'             => __( 'Medical Business', 'wp-seopress-pro' ),
		'CommunityHealth'             => __( '|-Community Health', 'wp-seopress-pro' ),
		'Dentist'                     => __( '|-Dentist', 'wp-seopress-pro' ),
		'Dermatology'                 => __( '|-Dermatology', 'wp-seopress-pro' ),
		'DietNutrition'               => __( '|-Diet Nutrition', 'wp-seopress-pro' ),
		'Emergency'                   => __( '|-Emergency', 'wp-seopress-pro' ),
		'Gynecologic'                 => __( '|-Gynecologic', 'wp-seopress-pro' ),
		'MedicalClinic'               => __( '|-Medical Clinic', 'wp-seopress-pro' ),
		'Midwifery'                   => __( '|-Midwifery', 'wp-seopress-pro' ),
		'Nursing'                     => __( '|-Nursing', 'wp-seopress-pro' ),
		'Obstetric'                   => __( '|-Obstetric', 'wp-seopress-pro' ),
		'Oncologic'                   => __( '|-Oncologic', 'wp-seopress-pro' ),
		'Optician'                    => __( '|-Optician', 'wp-seopress-pro' ),
		'Optometric'                  => __( '|-Optometric', 'wp-seopress-pro' ),
		'Otolaryngologic'             => __( '|-Otolaryngologic', 'wp-seopress-pro' ),
		'Pediatric'                   => __( '|-Pediatric', 'wp-seopress-pro' ),
		'Pharmacy'                    => __( '|-Pharmacy', 'wp-seopress-pro' ),
		'Physician'                   => __( '|-Physician', 'wp-seopress-pro' ),
		'Physiotherapy'               => __( '|-Physiotherapy', 'wp-seopress-pro' ),
		'PlasticSurgery'              => __( '|-Plastic Surgery', 'wp-seopress-pro' ),
		'Podiatric'                   => __( '|-Podiatric', 'wp-seopress-pro' ),
		'PrimaryCare'                 => __( '|-Primary Care', 'wp-seopress-pro' ),
		'Psychiatric'                 => __( '|-Psychiatric', 'wp-seopress-pro' ),
		'PublicHealth'                => __( '|-Public Health', 'wp-seopress-pro' ),
		'VeterinaryCare'              => __( '|-Veterinary Care', 'wp-seopress-pro' ),
		'LegalService'                => __( 'Legal Service', 'wp-seopress-pro' ),
		'Attorney'                    => __( '|-Attorney', 'wp-seopress-pro' ),
		'Notary'                      => __( '|-Notary', 'wp-seopress-pro' ),
		'Library'                     => __( 'Library', 'wp-seopress-pro' ),
		'LodgingBusiness'             => __( 'Lodging Business', 'wp-seopress-pro' ),
		'BedAndBreakfast'             => __( '|-Bed And Breakfast', 'wp-seopress-pro' ),
		'Campground'                  => __( '|-Campground', 'wp-seopress-pro' ),
		'Hostel'                      => __( '|-Hostel', 'wp-seopress-pro' ),
		'Hotel'                       => __( '|-Hotel', 'wp-seopress-pro' ),
		'Motel'                       => __( '|-Motel', 'wp-seopress-pro' ),
		'Resort'                      => __( '|-Resort', 'wp-seopress-pro' ),
		'ProfessionalService'         => __( 'Professional Service', 'wp-seopress-pro' ),
		'RadioStation'                => __( 'Radio Station', 'wp-seopress-pro' ),
		'RealEstateAgent'             => __( 'Real Estate Agent', 'wp-seopress-pro' ),
		'RecyclingCenter'             => __( 'Recycling Center', 'wp-seopress-pro' ),
		'SelfStorage'                 => __( 'Real Self Storage', 'wp-seopress-pro' ),
		'ShoppingCenter'              => __( 'Shopping Center', 'wp-seopress-pro' ),
		'SportsActivityLocation'      => __( 'Sports Activity Location', 'wp-seopress-pro' ),
		'BowlingAlley'                => __( '|-Bowling Alley', 'wp-seopress-pro' ),
		'ExerciseGym'                 => __( '|-Exercise Gym', 'wp-seopress-pro' ),
		'GolfCourse'                  => __( '|-Golf Course', 'wp-seopress-pro' ),
		'HealthClub'                  => __( '|-Health Club', 'wp-seopress-pro' ), //phpcs:ignore
		'PublicSwimmingPool'          => __( '|-Public Swimming Pool', 'wp-seopress-pro' ),
		'SkiResort'                   => __( '|-Ski Resort', 'wp-seopress-pro' ),
		'SportsClub'                  => __( '|-Sports Club', 'wp-seopress-pro' ),
		'StadiumOrArena'              => __( '|-Stadium Or Arena', 'wp-seopress-pro' ),
		'TennisComplex'               => __( '|-Tennis Complex', 'wp-seopress-pro' ),
		'Store'                       => __( 'Store', 'wp-seopress-pro' ),
		'AutoPartsStore'              => __( '|-Auto Parts Store', 'wp-seopress-pro' ), //phpcs:ignore
		'BikeStore'                   => __( '|-Bike Store', 'wp-seopress-pro' ),
		'BookStore'                   => __( '|-Book Store', 'wp-seopress-pro' ),
		'ClothingStore'               => __( '|-Clothing Store', 'wp-seopress-pro' ),
		'ComputerStore'               => __( '|-Computer Store', 'wp-seopress-pro' ),
		'ConvenienceStore'            => __( '|-Convenience Store', 'wp-seopress-pro' ),
		'DepartmentStore'             => __( '|-Department Store', 'wp-seopress-pro' ),
		'ElectronicsStore'            => __( '|-Electronics Store', 'wp-seopress-pro' ),
		'Florist'                     => __( '|-Florist', 'wp-seopress-pro' ),
		'FurnitureStore'              => __( '|-Furniture Store', 'wp-seopress-pro' ),
		'GardenStore'                 => __( '|-Garden Store', 'wp-seopress-pro' ),
		'GroceryStore'                => __( '|-Grocery Store', 'wp-seopress-pro' ),
		'HardwareStore'               => __( '|-Hardware Store', 'wp-seopress-pro' ),
		'HobbyShop'                   => __( '|-Hobby Shop', 'wp-seopress-pro' ),
		'HomeGoodsStore'              => __( '|-Home Goods Store', 'wp-seopress-pro' ),
		'JewelryStore'                => __( '|-Jewelry Store', 'wp-seopress-pro' ),
		'LiquorStore'                 => __( '|-Liquor Store', 'wp-seopress-pro' ),
		'MensClothingStore'           => __( '|-Mens Clothing Store', 'wp-seopress-pro' ),
		'MobilePhoneStore'            => __( '|-Mobile Phone Store', 'wp-seopress-pro' ),
		'MovieRentalStore'            => __( '|-Movie Rental Store', 'wp-seopress-pro' ),
		'MusicStore'                  => __( '|-Music Store', 'wp-seopress-pro' ),
		'OfficeEquipmentStore'        => __( '|-Office Equipment Store', 'wp-seopress-pro' ),
		'OutletStore'                 => __( '|-Outlet Store', 'wp-seopress-pro' ),
		'PawnShop'                    => __( '|-Pawn Shop', 'wp-seopress-pro' ),
		'PetStore'                    => __( '|-Pet Store', 'wp-seopress-pro' ),
		'ShoeStore'                   => __( '|-Shoe Store', 'wp-seopress-pro' ),
		'SportingGoodsStore'          => __( '|-Sporting Goods Store', 'wp-seopress-pro' ),
		'TireShop'                    => __( '|-Tire Shop', 'wp-seopress-pro' ),
		'ToyStore'                    => __( '|-Toy Store', 'wp-seopress-pro' ),
		'WholesaleStore'              => __( '|-Wholesale Store', 'wp-seopress-pro' ),
		'TelevisionStation'           => __( '|-Wholesale Store', 'wp-seopress-pro' ),
		'TouristInformationCenter'    => __( 'Tourist Information Center', 'wp-seopress-pro' ),
		'TravelAgency'                => __( 'Travel Agency', 'wp-seopress-pro' ),
	);

	$seopress_lb_types = apply_filters( 'seopress_schemas_lb_types', $seopress_lb_types );

	return $seopress_lb_types;
}

$versions       = get_option( 'seopress_versions' );
$actual_version = isset( $versions['free'] ) ? $versions['free'] : 0;

if ( version_compare( $actual_version, '6.7', '>=' ) || ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG === true ) ) {
	add_filter( 'seopress_notifications_center_item', 'seopress_pro_notifications_list', 10, 5 );
	/**
	 * Filter Notifications manager
	 *
	 * @param array $args The array of notifications.
	 * @param int   $alerts_info The number of info alerts.
	 * @param int   $alerts_low The number of low alerts.
	 * @param int   $alerts_medium The number of medium alerts.
	 * @param int   $alerts_high The number of high alerts.
	 * @return array
	 */
	function seopress_pro_notifications_list( $args, $alerts_info, $alerts_low, $alerts_medium, $alerts_high ) {
		$option_pro_service    = seopress_pro_get_service( 'OptionPro' );
		$notice_option_service = seopress_pro_get_service( 'NoticeOption' );

		if ( null !== $option_pro_service && method_exists( $option_pro_service, 'get404Cleaning' ) ) {
			if ( $option_pro_service->get404Cleaning() === '1' && ! wp_next_scheduled( 'seopress_404_cron_cleaning' ) ) {

				$args[] = array(
					'id'         => 'notice-title-tag',
					'title'      => __( 'You have enabled 404 cleaning BUT the scheduled task is not running.', 'wp-seopress-pro' ),
					'desc'       => __( 'To solve this, please disable and re-enable SEOPress PRO. No data will be lost.', 'wp-seopress-pro' ),
					'impact'     => array(
						'medium' => __( 'Medium impact', 'wp-seopress-pro' ),
					),
					'deleteable' => false,
					'status'     => true,
				);
			}
		}
		if ( '1' === seopress_get_toggle_option( 'rich-snippets' ) ) {
			if ( '1' !== $option_pro_service->getRichSnippetEnable() ) {
				++$alerts_high;

				$args[] = array(
					'id'         => 'notice-schemas-metabox',
					'title'      => __( 'Structured data types is not correctly enabled', 'wp-seopress-pro' ),
					'desc'       => __( 'Please enable <strong>Structured Data Types metabox for your posts, pages and custom post types</strong> option in order to use automatic and manual schemas. (SEO > PRO > Structured Data Types (schema.org)', 'wp-seopress-pro' ),
					'impact'     => array(
						'high' => __( 'High impact', 'wp-seopress-pro' ),
					),
					'link'       => array(
						'en'       => esc_url( admin_url( 'admin.php?page=seopress-pro-page#tab=tab_seopress_rich_snippets' ) ),
						'title'    => __( 'Fix this!', 'wp-seopress-pro' ),
						'external' => false,
					),
					'deleteable' => false,
					'status'     => true,
				);
			}
		}

		if ( 'valid' !== get_option( 'seopress_pro_license_status' ) ) {
			++$alerts_info;

			$args[] = array(
				'id'         => 'notice-license',
				'title'      => __( 'You have to enter your licence key to get updates and support', 'wp-seopress-pro' ),
				'desc'       => __( 'Please activate the SEOPress PRO license key to automatically receive updates to guarantee you the best user experience possible.', 'wp-seopress-pro' ),
				'impact'     => array(
					'info' => __( 'License', 'wp-seopress-pro' ),
				),
				'link'       => array(
					'en'       => admin_url( 'admin.php?page=seopress-license' ),
					'title'    => __( 'Fix this!', 'wp-seopress-pro' ),
					'external' => false,
				),
				'deleteable' => false,
				'status'     => true,
			);
		}

		$status = false;
		if ( null !== $notice_option_service && file_exists( ABSPATH . 'robots.txt' ) && '1' !== $notice_option_service->getNoticeRobotsTxt() ) {
			++$alerts_high;
			$status = true;

			$args[] = array(
				'id'         => 'notice-robots-txt',
				'title'      => __( 'A physical robots.txt file has been found', 'wp-seopress-pro' ),
				'desc'       => __( 'A robots.txt file already exists at the root of your site. We invite you to remove it so we can handle it virtually.', 'wp-seopress-pro' ),
				'impact'     => array(
					'high' => __( 'High impact', 'wp-seopress-pro' ),
				),
				'deleteable' => true,
				'status'     => $status ? $status : false,
			);
		}

		// GA4: property ID === measurement.
		if ( '1' === seopress_get_toggle_option( 'google-analytics' ) ) {
			if ( ! empty( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId() ) && ! empty( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4() ) ) {
				$status = false;
				if ( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId() === seopress_get_service( 'GoogleAnalyticsOption' )->getGA4() ) {
					++$alerts_info;
					$status = true;

					$args[] = array(
						'id'         => 'notice-ga4-property-id',
						'title'      => __( 'Your GA4 property ID is incorrectly set!', 'wp-seopress-pro' ),
						'desc'       => __( 'To get your Google Analytics stats in dashboard, your GA4 property ID must NOT be equal to your GA4 measurement ID.', 'wp-seopress-pro' ),
						'impact'     => array(
							'high' => __( 'High impact', 'wp-seopress-pro' ),
						),
						'link'       => array(
							'en'       => admin_url( 'admin.php?page=seopress-google-analytics#seopress-analytics-stats' ),
							'title'    => __( 'Fix this!', 'wp-seopress-pro' ),
							'external' => false,
						),
						'deleteable' => false,
						'status'     => ( $status ? $status : false ),
					);
				}
			}
		}

		$args['impact']['high']   = $alerts_high;
		$args['impact']['medium'] = $alerts_medium;
		$args['impact']['low']    = $alerts_low;
		$args['impact']['info']   = $alerts_info;

		return $args;
	}
}

/**
 * Attach the seopress_seo_issues rows for $post_id to the content-analysis
 * REST payload. The React panel uses this map to render per-check ignore
 * controls (button + greyed state) without an extra round trip.
 *
 * The map is keyed by issue_type so the editor side can look up entries
 * the same way the audit DataViews does. Each entry exposes only what
 * the UI needs: id (primary key, used by the bulk-ignore endpoint),
 * issue_name (granularity inside the type), and ignored (boolean).
 *
 * @since 9.9.0
 *
 * @param array $data    The analysis payload.
 * @param int   $post_id Post id being analyzed.
 *
 * @return array
 */
function seopress_pro_attach_seo_issues_to_content_analysis( $data, $post_id ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}

	$post_id = absint( $post_id );
	if ( ! $post_id ) {
		return $data;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'seopress_seo_issues';

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			"SELECT id, issue_name, issue_type, issue_ignore FROM {$table} WHERE post_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post_id
		)
	);

	$by_type = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$type = isset( $row->issue_type ) ? (string) $row->issue_type : '';
			if ( '' === $type ) {
				continue;
			}
			if ( ! isset( $by_type[ $type ] ) ) {
				$by_type[ $type ] = array();
			}
			$by_type[ $type ][] = array(
				'id'         => (int) $row->id,
				'issue_name' => (string) $row->issue_name,
				'ignored'    => 1 === (int) $row->issue_ignore,
			);
		}
	}

	$data['seo_issues'] = $by_type;

	return $data;
}
add_filter( 'seopress_content_analysis_response', 'seopress_pro_attach_seo_issues_to_content_analysis', 10, 2 );

/**
 * Neutralize a CSV cell a spreadsheet would evaluate as a formula.
 *
 * Excel, LibreOffice Calc and Google Sheets treat a cell starting with =, +,
 * - or @ as a formula, so a value that reached the database from an untrusted
 * source (a 404 URL logged from a visitor request, a title written by a
 * contributor) can run DDE or exfiltrate the sheet when a site owner opens the
 * export. Prefixing a single quote makes the cell a literal string.
 *
 * The tab and carriage return are included because a leading whitespace does
 * not stop the parsers from evaluating what follows.
 *
 * The importer strips the quote back (SEOPRESS_Importer::unescape_data()), so
 * an export/import round trip is lossless.
 *
 * @since 10.2.0
 *
 * @param mixed $value The cell value.
 *
 * @return mixed The value, quoted when it would otherwise be evaluated.
 */
function seopress_pro_escape_csv_value( $value ) {
	if ( ! is_string( $value ) || '' === $value ) {
		return $value;
	}

	if ( in_array( mb_substr( $value, 0, 1 ), array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
		return "'" . $value;
	}

	return $value;
}

/**
 * Turn a stored string into the plain text a JSON payload should carry.
 *
 * REST responses are read by React, which escapes whatever it renders, so
 * escaping server-side is not protection: it is corruption that reaches the
 * screen. Two escapers were being used as if they were sanitizers here.
 *
 * `sanitize_text_field()` deletes every percent-encoded octet, and WordPress
 * percent-encodes non-Latin slugs itself in `sanitize_title_with_dashes()`, so
 * a Korean or Cyrillic URL came out as a run of hyphens.
 *
 * `esc_html()` and `esc_url()` go the other way and add entities. A title is
 * already entity-encoded before it gets here anyway, because `wptexturize()`
 * writes an en dash as `&#8211;`, and the scan stores anchors through
 * `esc_attr()`. React shows those literally.
 *
 * So: decode the entities and fold control characters into spaces, nothing
 * else. Tags are not stripped: the value is rendered as text, never as markup,
 * and an anchor such as "the <title> tag" is common on the sites this runs on.
 *
 * The return value is therefore not safe as HTML. It is meant for a payload
 * that React renders as text children, or for a CSV cell once it has gone
 * through `seopress_pro_escape_csv_value()`. Anything that outputs it as markup,
 * in PHP or through `dangerouslySetInnerHTML`, must escape it first.
 *
 * @since 10.3.0
 *
 * @param mixed $value The stored value.
 *
 * @return string
 */
function seopress_pro_plain_text( $value ) {
	if ( ! is_string( $value ) || '' === $value ) {
		return '';
	}

	$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	return trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value ) );
}

/**
 * Spell a stored date and time the way the site asked for it.
 *
 * The scans write their date with `current_time()`, so what is stored is the
 * site's local time with no timezone on it ("2026-09-28 13:49"). Screens used
 * to print that string as it came, which is neither the format the site chose
 * under Settings > General nor a date a reader of another language recognises.
 *
 * `mysql2date()` reads the string in the site's timezone and formats it with
 * `wp_date()`, so month names are translated and the hour is the one the scan
 * ran at. Anything it cannot read, an option never written among it, comes
 * back empty rather than as today's date: the screens read that as "no scan
 * has been run yet".
 *
 * @since {VERSION}
 *
 * @param mixed $stored A date and time as `current_time( 'mysql' )` writes it.
 *
 * @return string The formatted date, or an empty string when there is none.
 */
function seopress_pro_local_datetime( $stored ) {
	if ( ! is_string( $stored ) ) {
		return '';
	}

	$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	$label  = mysql2date( '' === $format ? 'Y-m-d H:i' : $format, trim( $stored ) );

	return is_string( $label ) ? $label : '';
}

/**
 * Spell a list of file extensions for a message.
 *
 * Built rather than concatenated into a translated string: the separator and
 * the leading dot are punctuation, not something a translator should have to
 * reassemble a sentence around.
 *
 * @since 10.3.0
 *
 * @param string[] $extensions Extensions without their leading dot.
 *
 * @return string e.g. ".csv, .txt"
 */
function seopress_pro_list_extensions( $extensions ) {
	return implode(
		', ',
		array_map(
			function ( $extension ) {
				return '.' . $extension;
			},
			(array) $extensions
		)
	);
}

/**
 * Reverse seopress_pro_escape_csv_value() when reading a cell back.
 *
 * Keeps an export/import round trip lossless: a redirection whose source path
 * legitimately starts with a dash must come back without the quote the export
 * added.
 *
 * @since 10.2.0
 *
 * @param mixed $value The cell value read from the CSV.
 *
 * @return mixed The value without the leading quote guard.
 */
function seopress_pro_unescape_csv_value( $value ) {
	if ( ! is_string( $value ) || '' === $value ) {
		return $value;
	}

	if ( in_array( mb_substr( $value, 0, 2 ), array( "'=", "'+", "'-", "'@", "'\t", "'\r" ), true ) ) {
		return mb_substr( $value, 1 );
	}

	return $value;
}

/**
 * One row of the redirections CSV export, in the columns the CSV import reads.
 *
 * The origin and the destination are written as stored. get_the_title() turned
 * `l'offre` into `l’offre` and `--` into `–`, kses dropped the backslashes of a
 * pattern, and urldecode() read a `+` as a space: the imported redirection no
 * longer matched the same URL.
 *
 * A path is still decoded, for a readable file, and the importer decodes it
 * the same way. A pattern is never decoded: the importer reads it as written.
 * Neither is a destination: decoding `?to=https%3A%2F%2Fa.com%2F%3Fx%3D1%26y%3D2`
 * would turn the `&` of the inner URL into a separator of the outer one. The
 * importer reads the destination of a SEOPress file as written.
 *
 * @since 10.5.0
 *
 * @param int $post_id Redirection.
 *
 * @return array Cells, not yet escaped for a spreadsheet.
 */
function seopress_pro_redirection_export_row( $post_id ) {
	$is_regex    = 'yes' === get_post_meta( $post_id, '_seopress_redirections_enabled_regex', true );
	$origin      = (string) get_post_field( 'post_title', $post_id, 'raw' );
	$destination = (string) get_post_meta( $post_id, '_seopress_redirections_value', true );

	$categories = get_the_terms( $post_id, 'seopress_404_cat' );
	$categories = ! empty( $categories ) && ! is_wp_error( $categories ) ? join( ', ', wp_list_pluck( $categories, 'term_id' ) ) : '';

	return array(
		$is_regex ? $origin : rawurldecode( $origin ),
		$destination,
		get_post_meta( $post_id, '_seopress_redirections_type', true ),
		get_post_meta( $post_id, '_seopress_redirections_enabled', true ),
		get_post_meta( $post_id, '_seopress_redirections_param', true ),
		get_post_meta( $post_id, 'seopress_404_count', true ),
		$categories,
		get_post_meta( $post_id, '_seopress_redirections_enabled_regex', true ),
		get_post_meta( $post_id, '_seopress_redirections_logged_status', true ),
		get_post_meta( $post_id, '_seopress_404_redirect_date_request', true ),
		get_post_meta( $post_id, 'seopress_redirections_ua', true ),
		get_post_meta( $post_id, 'seopress_redirections_referer', true ),
	);
}

/**
 * Write one row of the redirections CSV export.
 *
 * Without an escape character: with `\`, a cell ending in a backslash was
 * written `"ends\"`, and the importer read that closing quote as escaped, so
 * the row and the rows after it ran into one cell. The importer reads the file
 * the same way (RedirectionsImport::read_csv()).
 *
 * @since 10.5.0
 *
 * @param resource $handle Open file.
 * @param array    $cells  Cells, not yet escaped for a spreadsheet.
 *
 * @return int|false Length of the written line, false on failure.
 */
function seopress_pro_put_redirections_csv_row( $handle, $cells ) {
	return fputcsv( $handle, array_map( 'seopress_pro_escape_csv_value', $cells ), ',', '"', '' );
}

/**
 * The .htaccess line of a redirection.
 *
 * Written as stored, for the same reasons as the CSV export: esc_attr() also
 * turned the `&` of a query string in the destination into `&amp;`. Only the
 * trailing slash of the path goes, not a trailing backslash.
 *
 * Apache refuses a destination on a status outside 3xx ("Redirect URL not
 * valid for this status"), so a 410 or a 451 names none, even one left in
 * its settings.
 *
 * A redirection whose path or destination holds a line break or another
 * control character has no line. The 404 log stores the decoded path of
 * `/x%0AHeader%20set%20X-Injected%201`, line break included, and written out
 * it became a directive of its own. Quotes do not help: Apache ends a
 * directive at the line break. Nor can a .htaccess line match such a path.
 *
 * @since 10.5.0
 *
 * @param int $post_id Redirection.
 *
 * @return string Line, without its line break. Empty when it cannot be written.
 */
function seopress_pro_redirection_htaccess_line( $post_id ) {
	$type = (string) get_post_meta( $post_id, '_seopress_redirections_type', true );
	$path = '/' . rtrim( (string) get_post_field( 'post_title', $post_id, 'raw' ), '/' );

	if ( seopress_pro_has_control_character( $path ) ) {
		return '';
	}

	$line = 'redirect ' . $type . '  ' . seopress_pro_htaccess_argument( $path );

	if ( ! preg_match( '/^3\d\d$/', $type ) ) {
		return $line;
	}

	$destination = (string) get_post_meta( $post_id, '_seopress_redirections_value', true );

	if ( seopress_pro_has_control_character( $destination ) ) {
		return '';
	}

	return $line . ' ' . seopress_pro_htaccess_argument( $destination );
}

/**
 * The .htaccess export of some redirections, one line each.
 *
 * A redirection that has no line (see seopress_pro_redirection_htaccess_line())
 * is left out.
 *
 * @since 10.5.0
 *
 * @param int[] $post_ids Redirections.
 *
 * @return string
 */
function seopress_pro_redirections_htaccess_file( $post_ids ) {
	$file = '';

	foreach ( $post_ids as $post_id ) {
		$line = seopress_pro_redirection_htaccess_line( $post_id );

		if ( '' !== $line ) {
			$file .= $line . "\n";
		}
	}

	return $file;
}

/**
 * Whether a string holds a control character other than a tab.
 *
 * A tab is a space for Apache, and a quoted argument keeps it.
 *
 * @since 10.5.0
 *
 * @param string $value String.
 *
 * @return bool
 */
function seopress_pro_has_control_character( $value ) {
	return 1 === preg_match( '/[\x00-\x08\x0A-\x1F\x7F]/', $value );
}

/**
 * One argument of an Apache directive.
 *
 * Apache splits a line on spaces, so an argument holding one is quoted.
 * It also reads a backslash at the end of a line as a line continuation and
 * glues the next line on, so an argument ending in one is quoted too.
 * Inside the quotes, Apache reads `\"` as a quote and `\\` as a backslash.
 *
 * @since 10.5.0
 *
 * @param string $value Argument.
 *
 * @return string
 */
function seopress_pro_htaccess_argument( $value ) {
	if ( ! preg_match( '/\s|\\\\\z/', $value ) ) {
		return $value;
	}

	return '"' . addcslashes( $value, '"\\' ) . '"';
}

/**
 * Encode schema data for a `<script type="application/ld+json">` element.
 *
 * A thin wrapper over the free plugin's seopress_json_ld_encode(), which
 * decodes the HTML entities WordPress stores and re-escapes the result with
 * JSON's own escapes, so nothing printed here needs an HTML unescaping pass to
 * be read. Google applies that pass exactly once and asks publishers to move
 * away from it.
 *
 * The wrapper exists because these call sites all run on the front end, where
 * an undefined function is a white page, and nothing stops a site from updating
 * Pro before the free plugin. On an older free plugin the schema keeps the
 * output it had rather than the process dying over it.
 *
 * @since 10.2.0
 *
 * @param mixed $data The schema data.
 *
 * @return string|false The JSON-LD, or false if the data cannot be encoded.
 */
function seopress_pro_json_ld_encode( $data ) {
	$data = seopress_pro_resolve_schema_images( $data );
	if ( function_exists( 'seopress_json_ld_encode' ) ) {
		return seopress_json_ld_encode( $data );
	}

	return seopress_pro_json_ld_encode_fallback( $data );
}

/**
 * Encode schema data on a site whose free plugin predates the encoder.
 *
 * The values are left as they are found, entities and all, because decoding
 * them is what the free plugin's encoder is for: a site running an older one
 * keeps the output it has always had rather than getting a different one out
 * of Pro alone.
 *
 * What is not kept is the bare `<` this used to print. `wp_json_encode()`
 * escapes the slash of a `</script>` by default, so no value could close the
 * element, but a value opening with `<!--<script>` still put the parser in the
 * double-escaped state where the element's own `</script>` no longer ends it
 * and the rest of the document is swallowed as script data. The How-to block
 * made that reachable: the block serializer used to escape its payload as
 * HTML, and rebuilding it from the attributes prints it raw.
 *
 * `JSON_HEX_TAG` and its three companions settle it. A JSON reader sees the
 * same strings it saw before — `\u003C` and `<` decode alike — so nothing
 * downstream changes; only the markup stops carrying characters a parser can
 * act on. The slashes and the unicode stay escaped, as they were.
 *
 * @since 10.2.0
 *
 * @param mixed $data The schema data.
 *
 * @return string|false The JSON-LD, or false if the data cannot be encoded.
 */
function seopress_pro_json_ld_encode_fallback( $data ) {
	return wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
}

/**
 * The only script type a custom schema is allowed to carry.
 *
 * @since 10.2.0
 *
 * @return string
 */
function seopress_pro_json_ld_script_type() {
	return 'application/ld+json';
}

/**
 * The id a JSON-LD script tag carries, or an empty string.
 *
 * An id on a `<script type="application/ld+json">` is valid HTML and inert:
 * it names the element so a script or a stylesheet elsewhere on the page can
 * address that specific block. It is the one attribute besides the type that
 * a custom schema has a reason to keep, so it survives the rewrite below
 * while everything else still goes.
 *
 * The attributes are read with `wp_kses_hair()`, the parser `wp_kses()` uses,
 * so only the element's own `id` answers: not `data-id`, not `xml:id`, and not
 * an `id=` written inside the value of another attribute. When the attribute
 * is repeated the first one wins, as it does in a browser.
 *
 * HTML accepts any character in an id except ASCII whitespace, and a page
 * selects the element by the exact value, so the value is kept as written
 * with only whitespace and control characters removed. Changing it any
 * further would break the selector without telling anyone. An id left empty,
 * or that is not valid UTF-8, is treated as absent.
 *
 * `wp_kses_hair()` hands a double-quoted value back raw before WordPress 7.0
 * and entity-encoded since, so the value is escaped with `esc_attr()` where
 * the tag is printed. That keeps a quote or a bracket from ending the
 * attribute on every supported version, and does not encode an entity twice.
 *
 * @since 10.4.0
 *
 * @param string $tag The opening script tag, as matched.
 *
 * @return string The id, unescaped, or an empty string.
 */
function seopress_pro_json_ld_script_id( $tag ) {
	// The attributes alone, without the tag name and the closing bracket.
	$attributes = preg_replace( '#^<script\b|/?\s*>$#i', '', (string) $tag );

	foreach ( wp_kses_hair( (string) $attributes, wp_allowed_protocols() ) as $name => $attribute ) {
		if ( 'id' !== strtolower( $name ) ) {
			continue;
		}

		$id = preg_replace( '/[\x00-\x20\x7F]+/', '', wp_check_invalid_utf8( (string) $attribute['value'] ) );

		return is_string( $id ) ? $id : '';
	}

	return '';
}

/**
 * Drop every script element a JSON-LD payload has no business carrying.
 *
 * The custom schema field is the one place SEOPress lets an editor store a
 * `<script>` tag, so `wp_kses()` is called there with `script` on the
 * allowlist. An allowlist entry covers the tag, not the value of its
 * attributes: `<script type="text/javascript">` matches it just as well as
 * `<script type="application/ld+json">`, and the field is echoed into
 * `wp_head()` untouched. Constraining the attribute in the allowlist does not
 * help either — `wp_kses_check_attr_val()` knows `maxlen` and `minval`, not a
 * list of accepted values, and a failed check drops the attribute while
 * keeping the tag, which turns the payload into a bare `<script>` and makes
 * things worse.
 *
 * So the tags are filtered here instead. Every opening tag is rewritten from
 * what it declares: a JSON-LD one comes back canonical, stripped of whatever
 * a paste or a filter attached to it, and anything else disappears. A field
 * holding several schemas keeps all of them, which is what the metabox
 * allows.
 *
 * @since 10.2.0
 *
 * @param string $value The custom schema.
 *
 * @return string
 */
function seopress_pro_strip_foreign_script_tags( $value ) {
	if ( ! is_string( $value ) || false === stripos( $value, '<script' ) ) {
		return $value;
	}

	$type = preg_quote( seopress_pro_json_ld_script_type(), '#' );

	// `(?<![\w-])type` so that a `data-type` carrying the right value does not
	// vouch for a tag whose own type is `text/javascript`, and `\b` after the
	// type so that `application/ld+jsonx` is not read as a match while
	// `application/ld+json; charset=utf-8` still is.
	$declared = '(?<![\w-])type\s*=\s*["\']?\s*' . $type . '\b';

	// A foreign script goes with its body, so its source does not stay behind
	// as text. The body is matched as "holding no other script tag", which is
	// what stops a payload that never closes from swallowing the schema that
	// follows it: the pair simply fails to match and the tag alone is removed
	// by the pass below.
	$paired = preg_replace(
		'#<script\b(?![^>]*' . $declared . ')[^>]*>(?:(?!</?script\b).)*</script\s*>#is',
		'',
		$value
	);

	if ( null !== $paired ) {
		$value = $paired;
	}

	$rebuilt = preg_replace_callback(
		'#<script\b[^>]*>#i',
		function ( $matches ) use ( $declared ) {
			if ( ! preg_match( '#' . $declared . '#i', $matches[0] ) ) {
				return '';
			}

			// The type is normalized and every other attribute dropped, except
			// the id, which is inert and is what lets a page address this
			// block. See seopress_pro_json_ld_script_id().
			$id = seopress_pro_json_ld_script_id( $matches[0] );

			return '<script type="' . seopress_pro_json_ld_script_type() . '"'
				. ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' )
				. '>';
		},
		$value
	);

	return null === $rebuilt ? $value : $rebuilt;
}

/**
 * Sanitize a custom JSON-LD field on its way into the database.
 *
 * Every path that stores a custom schema ran its own copy of the same
 * `wp_kses()` call with the same `script` allowlist: the REST route the
 * manual schemas metabox talks to, the registered post meta the Block Editor
 * writes through, the Classic Editor fallback, and the two routes behind the
 * automatic Custom schema (the template saved from the schema editor and its
 * per-post override). They share this instead, so the script type is
 * constrained, and the id kept, in one place.
 *
 * @since 10.2.0
 *
 * @param mixed $value The submitted field value.
 *
 * @return string
 */
function seopress_pro_kses_json_ld( $value ) {
	if ( ! is_scalar( $value ) ) {
		return '';
	}

	// Everything but a script tag goes, so nothing outside a schema can carry
	// an event handler. The type is then constrained on what is left.
	//
	// `id` is on the allowlist because the rewrite below cannot keep what
	// never reaches it: wp_kses() runs first, and an attribute it drops is
	// gone before the tag is rebuilt. Its value is escaped there, not here.
	$value = wp_kses(
		(string) $value,
		array(
			'script' => array(
				'type' => array(),
				'id'   => array(),
			),
		)
	);

	return seopress_pro_strip_foreign_script_tags( $value );
}

/**
 * Re-encode a custom JSON-LD payload with JSON escapes.
 *
 * A custom schema is a raw string an administrator pastes, with `%%variables%%`
 * resolved into it afterwards. Those values come out of WordPress
 * entity-encoded, so the JSON-LD reaches the page carrying `&#038;`, `&quot;`
 * and friends, and can only be read by a consumer that unescapes HTML. Google
 * now applies that pass exactly once and asks publishers to use standard JSON
 * escapes instead.
 *
 * Decoding the string as a whole is not an option — a `&quot;` sitting inside a
 * value would become the quote that ends it — so the payload is parsed and
 * re-encoded through seopress_pro_json_ld_encode(), which decodes the values and
 * escapes them at the JSON level. Anything that does not parse is handed back
 * untouched, so a schema that was already broken stays exactly as it was.
 *
 * @since 10.2.0
 *
 * @param string $html The custom schema, usually a full script element.
 *
 * @return string
 */
function seopress_pro_json_ld_normalize_custom( $html ) {
	if ( ! is_string( $html ) ) {
		return $html;
	}

	// A value stored before the field was sanitized on the way in is still in
	// the database, and nothing rewrites it until its post is saved again.
	// Filtering here is what keeps it from reaching wp_head(). It has to run
	// before the early return below: a payload that carries no brace has
	// nothing to re-encode but may still carry markup.
	$html = seopress_pro_strip_foreign_script_tags( $html );
	$html = seopress_pro_strip_markup_outside_json_ld( $html );

	if ( false === strpos( $html, '{' ) ) {
		return $html;
	}

	if ( false !== stripos( $html, '<script' ) ) {
		// The field may hold several script elements. Each body is normalized
		// on its own and everything around them is left alone.
		$normalized = preg_replace_callback(
			'#(<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>)(.*?)(</script\s*>)#is',
			function ( $matches ) {
				return $matches[1] . seopress_pro_json_ld_normalize_body( $matches[2] ) . $matches[3];
			},
			$html
		);

		return null === $normalized ? $html : $normalized;
	}

	return seopress_pro_json_ld_normalize_body( $html );
}

/**
 * Remove every tag found outside the JSON-LD script elements of a payload.
 *
 * Stripping foreign script tags left any other markup, an `<img onerror>`
 * for one, printed into wp_head() as stored. The script bodies are left
 * alone: a browser reads them as text up to `</script`, and running wp_kses()
 * over JSON mangles values such as `&lt;5 minutes`, which it takes for the
 * start of a tag. The bodies are re-encoded as JSON afterwards anyway.
 *
 * @since 10.4.0
 *
 * @param string $html Custom schema, script tags already rebuilt.
 *
 * @return string
 */
function seopress_pro_strip_markup_outside_json_ld( $html ) {
	$parts = preg_split(
		'#(<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>.*?</script\s*>)#is',
		$html,
		-1,
		PREG_SPLIT_DELIM_CAPTURE
	);

	if ( false === $parts ) {
		return wp_kses( $html, array() );
	}

	foreach ( $parts as $index => $part ) {
		// Odd indexes are the captured script elements.
		if ( 0 === $index % 2 ) {
			$parts[ $index ] = wp_kses( $part, array() );
			continue;
		}

		// A body carrying "<!--" or "<script" moves the HTML tokenizer into the
		// escaped script states, where its own "</script>" no longer ends the
		// element and the rest of the page is read as JSON-LD text. The encoder
		// escapes those with JSON_HEX_TAG; a body that is not valid JSON never
		// reaches it, so the "<" is escaped here. < keeps valid JSON valid.
		$escaped = preg_replace_callback(
			'#^(<script\b[^>]*>)(.*)(</script\s*>)$#is',
			function ( $matches ) {
				return $matches[1] . preg_replace( '#<(?=!--|/?script)#i', '\\\\u003C', $matches[2] ) . $matches[3];
			},
			$part
		);

		$parts[ $index ] = null === $escaped ? '' : $escaped;
	}

	return implode( '', $parts );
}

/**
 * Re-encode the body of a single JSON-LD payload.
 *
 * @since 10.2.0
 *
 * @param string $body The JSON, without its script element.
 *
 * @return string
 */
function seopress_pro_json_ld_normalize_body( $body ) {
	$decoded = json_decode( $body, true );

	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
		return $body;
	}

	$encoded = seopress_pro_json_ld_encode( $decoded );

	return false === $encoded ? $body : $encoded;
}

/**
 * Read REQUEST_URI without destroying percent-encoded characters.
 *
 * `sanitize_text_field()` runs `_sanitize_text_fields()`, which strips every
 * `%XX` sequence. That rule is meant for text; on a URL it deletes the
 * percent-encoded UTF-8 that makes up any non-ASCII path. A Japanese slug
 * such as `/topics/news/%E5%BB%BA%E8%A8%AD/` comes back as `/topics/news//`,
 * so the Markdown URL we advertise to agents points at a page that does not
 * exist. Reported on a live site; the same mechanism was fixed on redirection
 * origins in #1356.
 *
 * `esc_url_raw()` keeps `%XX` intact while still dropping tags and encoding
 * spaces, and it is already what the free plugin uses on this exact
 * superglobal (`Render.php`, `template-xml-sitemaps-single-term.php`,
 * `options-redirections.php`). #1356 could not use it because redirection
 * origins may hold regex patterns, whose metacharacters it would mangle;
 * nothing regex-shaped passes through here.
 *
 * It lives here rather than next to its Agent Readiness call sites because
 * `options-llms-txt.php` uses it too, and the two features sit behind two
 * toggles a site owner sets independently. Declared inside
 * `options-agent-ready.php`, it was simply absent whenever LLMS.txt was on and
 * Agent Readiness was off, and `seopress_serve_llms_txt()` fatals on
 * `do_parse_request` — every front-end page and every admin screen that calls
 * `wp()`. `seopress-pro.php` loads this file unconditionally, so a shared
 * helper is reachable here whatever the toggles say. See #1722.
 *
 * @since 10.2.0
 *
 * @param string $fallback Value to return when the superglobal is absent.
 *
 * @return string
 */
function seopress_agent_ready_request_uri( $fallback = '' ) {
	if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return $fallback;
	}

	return esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw() is the sanitizer; sanitize_text_field() would strip percent-encoding.
}

/**
 * The path WordPress is installed under, as a bare segment.
 *
 * `/blog`, `/wp`, the `/fr` of a subdirectory network's subsite: `blog`, `wp`,
 * `fr`. An empty string for a site at the domain root, which is most of them.
 *
 * Read from the `home` option, never from `home_url()`. A multilingual plugin
 * serving its languages from directories filters `home_url()` per request: on a
 * German page WPML answers `https://example.com/de/`, Polylang and
 * TranslatePress do the same. Taking the prefix from there made callers treat
 * the language directory as the install path, so `de/aktuelles/page/` was
 * looked up as `aktuelles/page/` and every localized redirection stopped
 * firing. The option holds the one path WordPress is actually installed under,
 * which is the only thing that belongs here.
 *
 * MultilingualPress is the case where the two genuinely coincide: it builds its
 * languages as sites of a network, so `/fr` really is that subsite's install
 * path and really does come off.
 *
 * @since 10.2.1
 *
 * @return string Path segment, no slashes.
 */
function seopress_pro_home_path_segment() {
	$home_path = wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );

	return is_string( $home_path ) ? trim( $home_path, '/' ) : '';
}

/**
 * The shapes one request path can be stored under as a redirection origin.
 *
 * The install path is optional in an origin, because the two ways of creating a
 * redirection disagree about it and always have. `seopress_404_create_redirect()`
 * writes `$wp->request`, which core already stripped: `support/page/`. Pasting a
 * full URL into the origin field keeps everything after the domain, and so do
 * the CSV and third-party imports: `fr/support/page/`.
 *
 * 10.2 picked the first shape and looked up nothing else, on the reasoning that
 * one representation is better than two. It is — but the second shape was
 * already sitting in thousands of databases, and every redirection stored that
 * way went dark. On a subdirectory network the whole of a subsite's
 * redirections could disappear at once, which is what happened to the French
 * site of seopress.org. See #1756.
 *
 * So both are looked up, canonical shape first. Nothing new is written: this
 * only decides what an incoming request is compared against.
 *
 * @since 10.2.1
 *
 * @param string $path Path taken from a request or typed into the tester.
 *
 * @return string[] One or two shapes, without a leading slash, canonical first.
 */
function seopress_pro_origin_path_variants( $path ) {
	$path      = ltrim( (string) $path, '/' );
	$home_path = seopress_pro_home_path_segment();

	if ( '' === $home_path || '' === $path ) {
		return array( $path );
	}

	$stripped = ltrim( seopress_pro_strip_home_path( $path ), '/' );
	$prefixed = $home_path . '/' . $stripped;

	if ( $stripped === $prefixed ) {
		return array( $stripped );
	}

	return array( $stripped, $prefixed );
}

/**
 * Remove the path WordPress serves the site from.
 *
 * `WP::parse_request()` strips that prefix from `$wp->request`, so a request for
 * `/blog/tag/promo/` on a site installed in `/blog` arrives as `tag/promo/`, and
 * that is the shape the 404 log stores an origin under. The redirection matcher
 * rebuilds an absolute URL with `home_url( $wp->request )`, which puts the
 * prefix straight back, and then compares `blog/tag/promo/` against a stored
 * `tag/promo/`. The two can never be equal, so redirections created the normal
 * way never fired.
 *
 * Affects every install whose home URL carries a path: WordPress in a
 * subdirectory (`/blog`, `/wp`), and every subsite of a subdirectory multisite.
 * Subdomain multisite has no prefix and is unaffected, as is a site at the
 * domain root, where this returns the path untouched.
 *
 * The prefix is only removed when a full segment matches, so a site at `/blog`
 * does not shorten a request for `/blogging/`.
 *
 * The prefix is read from the `home` option, never from `home_url()`. A
 * multilingual plugin serving its languages from directories filters
 * `home_url()` per request: on a German page WPML answers
 * `https://example.com/de/`, Polylang and TranslatePress do the same. Taking the
 * prefix from there made this strip the language directory as if it were the
 * install path, so `de/aktuelles/page/` was looked up as `aktuelles/page/` and
 * every localized redirection stopped firing — including the ones Auto Redirect
 * had created itself, and every regex anchored on a language (`^/es/…`). The
 * option holds the one path WordPress is actually installed under, which is the
 * only thing that belongs here. See #1756.
 *
 * Only the default matcher and `getCurrentUrl()` use this. The WPML and Weglot
 * branches build their URL from a home URL this function cannot reason about —
 * WPML deliberately unhooks its own filter around the call, Weglot returns a URL
 * of its own — and they exist precisely to offer an alternative prefix, so they
 * are left exactly as they were.
 *
 * @since 10.2.0
 *
 * @param string $path Path taken from the current URL.
 *
 * @return string The same path, without the site prefix.
 */
function seopress_pro_strip_home_path( $path ) {
	$path = (string) $path;

	$home_path = seopress_pro_home_path_segment();

	if ( '' === $home_path ) {
		return $path;
	}

	$leading = ( '' !== $path && '/' === $path[0] ) ? '/' : '';
	$rest    = ltrim( $path, '/' );

	if ( 0 === stripos( $rest, $home_path . '/' ) ) {
		return $leading . substr( $rest, strlen( $home_path ) + 1 );
	}

	if ( 0 === strcasecmp( $rest, $home_path ) ) {
		return $leading;
	}

	return $path;
}

/**
 * Reduce a redirection origin to the path it stands for.
 *
 * Origins travel decoded through the plugin, so `parse_url()` cannot be used to
 * take one apart: it replaces every byte in the C1 range (0x80-0x9F, plus 0xAD)
 * with an underscore. That destroys `ß`, every uppercase Latin accent, `í`, the
 * Polish, Czech, Turkish and Romanian letters, and every non-Latin script:
 *
 *     parse_url( 'tag/остров/' )['path']  →  tag/о_ _ _ов/
 *     parse_url( 'tag/straße/' )['path']  →  tag/stra_e/
 *
 * The result is invalid UTF-8, which the database then refuses outright — so
 * the save failed — or, on a three-byte `utf8` column, silently stores mangled.
 *
 * Only the scheme and the authority have to go, and they are ASCII by
 * definition, so removing them as text leaves everything after them untouched.
 * A value that is already a relative path comes back unchanged apart from its
 * leading slash.
 *
 * The fragment is dropped: browsers never send it.
 *
 * @since 10.2.0
 *
 * @param string $origin Origin as typed or pasted, decoded.
 *
 * @return string Path and query string, without a leading slash. Empty when the
 *                value carries no path at all, e.g. a bare domain.
 */
function seopress_pro_redirection_origin_path( $origin ) {
	$origin = (string) $origin;

	// `https://example.com`, `http://example.com`, or protocol-relative `//example.com`.
	$rest = preg_replace( '#^(?:[a-z][a-z0-9+.\-]*:)?//[^/?\#]*#i', '', $origin, 1 );

	if ( null === $rest ) {
		$rest = $origin;
	}

	$hash = strpos( $rest, '#' );
	if ( false !== $hash ) {
		$rest = substr( $rest, 0, $hash );
	}

	return ltrim( $rest, '/' );
}

/**
 * Sanitize a regex origin without changing what it matches.
 *
 * wp_strip_all_tags() and kses take the `<` of `(?<year>`, `(?P<year>`, `(?<=`
 * and `(?<!` for an HTML tag and remove it with what follows, so the stored
 * pattern was invalid, or wider than the typed one.
 *
 * Named groups, references to them and lookbehinds are kept as typed. Such a
 * group name has no attributes; `script` and `style` are written with quotes,
 * which PCRE reads the same: `(?'script'`. Any other `<` that could open a tag,
 * a closing tag or a comment is written `\x3c`, which matches the same character.
 *
 * @since 10.5.0
 *
 * @param string $pattern Pattern as typed, unslashed.
 *
 * @return string
 */
function seopress_pro_sanitize_regex_origin( $pattern ) {
	// `\0` is a valid escape in a pattern, so only the control characters go.
	$pattern = wp_kses_no_null( wp_check_invalid_utf8( (string) $pattern ), array( 'slash_zero' => 'keep' ) );

	$sanitized = preg_replace_callback(
		'~
			(?<quoted>\\\\Q.*?(?:\\\\E|\z))          # Literal text.
			|(?<name>
				\(\?P?<\w+>                       # Named group.
				|\(\?\(<\w+>\)                    # Condition on a named group.
				|\\\\[kg]<[+-]?\w+>               # Reference to a group.
			)
			|\(\?<[=!]                            # Lookbehind.
			|(?<html>\\\\?<(?=[A-Za-z/!?]))       # Could open a tag, escaped or not.
			|\\\\.                                # Any other escaped character.
		~xs',
		static function ( $matches ) {
			if ( ! empty( $matches['quoted'] ) ) {
				return preg_replace( '~<(?=[A-Za-z/!?])~', '\E\x3c\Q', $matches['quoted'] );
			}

			if ( ! empty( $matches['name'] ) ) {
				return preg_match( '~<(?:script|style)>~i', $matches['name'] )
					? str_replace( array( 'P<', '<', '>' ), "'", $matches['name'] )
					: $matches['name'];
			}

			return empty( $matches['html'] ) ? $matches[0] : '\x3c';
		},
		$pattern
	);

	// PCRE gives up on some very long patterns.
	return null === $sanitized ? wp_strip_all_tags( $pattern ) : $sanitized;
}

/**
 * Parse a URL, then decode its components, in that order.
 *
 * `parse_url()` replaces every byte in the C1 range (0x80-0x9F) with an
 * underscore. Handing it a URL whose path has already been percent-decoded
 * therefore destroys any character whose UTF-8 continuation byte falls in
 * that range:
 *
 *     parse_url( '/tag/' . "\xd0\xbe\xd1\x81" )['path']  →  /tag/о_
 *
 * In Cyrillic that is every letter from `р` to `я`, so a redirection stored
 * for `остров` could never match the request it was created from. Greek,
 * Hebrew, Arabic and Thai are hit the same way; Latin accents are spared
 * (`é` is C3 A9), which is why this stayed invisible on Western sites.
 *
 * Parsing the encoded URL is safe, and decoding each component afterwards
 * gives back exactly the characters the origin was stored with.
 *
 * @since 10.2.0
 *
 * @param string $url URL to parse, percent-encoded.
 *
 * @return array|false|null|int|string Same shape as wp_parse_url().
 */
function seopress_pro_parse_url_decoded( $url ) {
	$parts = wp_parse_url( (string) $url );

	if ( ! is_array( $parts ) ) {
		return $parts;
	}

	// The htmlspecialchars() call mirrors what the callers used to apply to
	// the whole URL: the query keeps travelling escaped, and the existing
	// htmlspecialchars_decode() downstream still gives back a usable `&`.
	foreach ( array( 'path', 'query', 'fragment' ) as $component ) {
		if ( isset( $parts[ $component ] ) && '' !== $parts[ $component ] ) {
			$parts[ $component ] = htmlspecialchars(
				rawurldecode( $parts[ $component ] ),
				ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401
			);
		}
	}

	return $parts;
}

/**
 * The path of the current request, without the install path, percent-encoded.
 *
 * WP::parse_request() copies it from `$_SERVER['REQUEST_URI']`, which
 * wp_magic_quotes() slashed. Browsers send an apostrophe as it is, so
 * `$wp->request` is `l\'offre` for the URL `/l'offre`.
 *
 * Unslashed before it is decoded: the backslash of a `%5C` is the visitor's.
 *
 * @since 10.5.0
 *
 * @return string
 */
function seopress_pro_requested_path() {
	global $wp;

	return isset( $wp->request ) ? wp_unslash( (string) $wp->request ) : '';
}

/**
 * The path a logged 404 was requested under.
 *
 * The 404 logger stores the path escaped with htmlspecialchars(), while the
 * front-end matcher compares unescaped paths, so a redirection on that URL has
 * to store the unescaped one.
 *
 * Only for a title the logger wrote. On a redirection, `&amp;` is a literal
 * `&amp;`: the request `/a&amp;b` is matched against that exact title.
 *
 * A title holding an escaped `<` is returned as logged: the path comes from
 * the visitor, and unescaping it would give their HTML back.
 *
 * @since 10.5.0
 *
 * @param string $title Title of the logged 404.
 *
 * @return string
 */
function seopress_pro_unescape_logged_404( $title ) {
	$title = (string) $title;
	$path  = htmlspecialchars_decode( $title, ENT_QUOTES | ENT_HTML401 );

	return false === strpos( $path, '<' ) ? $path : $title;
}

/**
 * Store the origin of a redirection as it was given, whoever saves it.
 *
 * For a user without `unfiltered_html` (the administrators of a multisite
 * network, or everyone with DISALLOW_UNFILTERED_HTML), core runs kses on the
 * title of every post they save. It turns `terms&conditions` into
 * `terms&amp;conditions` and `a>b` into `a&gt;b`, which the matcher never
 * finds. Any update rewrites the title, so restoring from the trash did it too.
 *
 * Only undone when kses did nothing else, and never for a title holding a `<`:
 * without one there is no HTML for kses to remove.
 *
 * @since 10.5.0
 *
 * @param array $data                Slashed, sanitized post data.
 * @param array $postarr             Slashed, sanitized post array.
 * @param array $unsanitized_postarr Slashed post array as given to wp_insert_post().
 * @return array Data.
 */
function seopress_pro_keep_redirection_origin( $data, $postarr, $unsanitized_postarr = array() ) {
	if ( ! isset( $data['post_type'], $data['post_title'], $unsanitized_postarr['post_title'] ) || 'seopress_404' !== $data['post_type'] ) {
		return $data;
	}

	// The control characters kses removes stay removed.
	$origin = trim( wp_kses_no_null( wp_unslash( $unsanitized_postarr['post_title'] ), array( 'slash_zero' => 'keep' ) ) );
	$saved  = wp_unslash( $data['post_title'] );

	if ( $origin === $saved || false !== strpos( $origin, '<' ) ) {
		return $data;
	}

	// The context core gives kses on `title_save_pre`.
	if ( wp_kses( $origin, 'title_save_pre' ) === $saved ) {
		$data['post_title'] = wp_slash( $origin );
	}

	return $data;
}
// Before seopress_filter_post_title(), which reads the title as a path.
add_filter( 'wp_insert_post_data', 'seopress_pro_keep_redirection_origin', 10, 3 );

/**
 * Drop the query string from a URI that has already been decoded.
 *
 * The redirection matcher falls back to "ignore all parameters" when no exact
 * match is found, and at that point the URI it holds has been through
 * `rawurldecode()` already. Sending it back through `parse_url()` to get the
 * path is what `seopress_pro_parse_url_decoded()` exists to avoid: every byte
 * in the C1 range comes back as an underscore, so `tag/остров/?utm_source=x`
 * became `tag/о_ _ _ов/` and no non-Latin origin could ever be matched once a
 * query string was present.
 *
 * Ignoring the parameters only means cutting at the first `?`, so that is all
 * this does. Anything a decoded path may legitimately carry — a `#` that came
 * in as `%23`, raw UTF-8 — is left untouched, exactly as the exact-match pass
 * left it.
 *
 * @since 10.2.0
 *
 * @param string $uri URI, already decoded.
 *
 * @return string The URI without its query string.
 */
function seopress_pro_strip_query_string( $uri ) {
	$uri = (string) $uri;
	$pos = strpos( $uri, '?' );

	return false === $pos ? $uri : substr( $uri, 0, $pos );
}

/**
 * Remove a leading `index.php` segment, the way `WP::parse_request()` does.
 *
 * WordPress blanks a request for `/index.php` before it reaches
 * `$wp->request`, and keeps only what follows it in `/index.php/page/`. The
 * front-end matcher builds the current URL from `$wp->request`, so a legacy
 * URL such as `/index.php?route=product/category` (OpenCart and most PHP
 * shops) is compared as `?route=product/category`. An origin stored with
 * `index.php` in it never fired, while the URL tester, which works on the URL
 * as typed, reported a match. See #1986.
 *
 * Only a full segment is removed: `index.php5` and `index.phpx/` are left as
 * they are. A request for the root comes back as `/`, with its query string
 * if any, so that callers keep telling the homepage apart from an empty value.
 *
 * @since 10.5.0
 *
 * @param string $path Path, with or without a leading slash or a query string,
 *                     without the install path.
 *
 * @return string The path WordPress resolves, or `$path` unchanged when it
 *                does not start with `index.php`.
 */
function seopress_pro_strip_index_php( $path ) {
	$path = (string) $path;
	$rest = ltrim( $path, '/' );

	if ( 0 !== strpos( $rest, 'index.php' ) ) {
		return $path;
	}

	$after = (string) substr( $rest, strlen( 'index.php' ) );

	if ( '' !== $after && '/' !== $after[0] && '?' !== $after[0] ) {
		return $path;
	}

	$after = ltrim( $after, '/' );

	return ( '' === $after || '?' === $after[0] ) ? '/' . $after : $after;
}

/**
 * Whether the current request went through `index.php`.
 *
 * Read from `REQUEST_URI`, since `$wp->request` has lost it by then. See
 * seopress_pro_strip_index_php().
 *
 * @since 10.5.0
 *
 * @return bool
 */
function seopress_pro_request_is_through_index_php() {
	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$path = seopress_pro_strip_query_string( wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared, never output.
	$path = ltrim( seopress_pro_strip_home_path( $path ), '/' );

	return seopress_pro_strip_index_php( $path ) !== $path;
}

/**
 * Put `index.php` back in front of a request URI built from `$wp->request`.
 *
 * The reverse of seopress_pro_strip_index_php(): `?a=1` becomes `index.php?a=1`
 * and `page/` becomes `index.php/page/`. A leading slash is kept, so the same
 * helper serves the exact matcher (origins without one) and the regex matcher
 * (candidates with one).
 *
 * @since 10.5.0
 *
 * @param string $uri Request URI, without the install path.
 *
 * @return string
 */
function seopress_pro_add_index_php( $uri ) {
	$uri     = (string) $uri;
	$leading = ( '' !== $uri && '/' === $uri[0] ) ? '/' : '';
	$rest    = ltrim( $uri, '/' );

	if ( '' === $rest || '?' === $rest[0] ) {
		return $leading . 'index.php' . $rest;
	}

	return $leading . 'index.php/' . $rest;
}

/**
 * Resolve attachment IDs only in schema image properties at render time.
 *
 * @param mixed $data Schema node or value.
 * @param bool  $image_value Whether a scalar occupies an image property.
 * @return mixed
 */
function seopress_pro_resolve_schema_images( $data, $image_value = false ) {
	if ( ! is_array( $data ) ) {
		if ( $image_value && ( is_int( $data ) || ( is_string( $data ) && ctype_digit( $data ) ) ) && (int) $data > 0 ) {
			$url = wp_get_attachment_url( (int) $data );
			if ( $url ) {
				return $url;
			}
		}
		return $data;
	}

	$is_image = isset( $data['@type'] ) && in_array( 'ImageObject', (array) $data['@type'], true );
	foreach ( $data as $key => $value ) {
		$resolve = in_array( $key, array( 'image', 'logo', 'thumbnailUrl' ), true )
			|| ( $is_image && in_array( $key, array( 'url', 'contentUrl' ), true ) )
			|| ( $image_value && is_int( $key ) );
		$data[ $key ] = seopress_pro_resolve_schema_images( $value, $resolve );
	}
	return $data;
}

// Manual schemas reach this filter after their dynamic tags have been resolved.
add_filter( 'seopress_json_schema_generator_get_jsons', 'seopress_pro_resolve_schema_images' );

/**
 * Whether the .htaccess editor must refuse to write.
 *
 * DISALLOW_FILE_EDIT and SEOPRESS_BLOCK_HTACCESS turn it off, and so does
 * DISALLOW_FILE_MODS: a site locked against every file change should not be
 * the one place a server configuration file can still be rewritten. Read
 * through wp_is_file_mod_allowed() so its `file_mod_allowed` filter applies.
 * The handler and the settings screen ask the same question here, so the
 * screen never offers what the handler refuses.
 *
 * @since 10.4.0
 *
 * @return bool
 */
function seopress_htaccess_editing_is_disabled() {
	if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
		return true;
	}

	if ( defined( 'SEOPRESS_BLOCK_HTACCESS' ) && SEOPRESS_BLOCK_HTACCESS ) {
		return true;
	}

	return ! wp_is_file_mod_allowed( 'seopress_htaccess' );
}

/**
 * Report a background failure without writing to the PHP error log.
 *
 * The cron jobs behind Google Analytics, the Site Audit and Broken Links used
 * to call error_log() directly when a batch failed. A plugin has no business
 * writing to a host's error log on its own, and the WooCommerce.com security
 * scan reports every one of those calls as debug code left in production, so
 * the message is handed to an action instead. Anyone who wants the old
 * behaviour back hooks it:
 *
 *     add_action( 'seopress_pro_log', function ( $message ) {
 *         error_log( $message );
 *     } );
 *
 * @since 10.5.0
 *
 * @param string $message Human readable description of what failed.
 * @param string $context Which subsystem reported it, for filtering.
 * @return void
 */
function seopress_pro_log( $message, $context = '' ) {
	/**
	 * Fires when a SEOPress PRO background task reports a failure.
	 *
	 * @since 10.5.0
	 *
	 * @param string $message Human readable description of what failed.
	 * @param string $context Which subsystem reported it.
	 */
	do_action( 'seopress_pro_log', (string) $message, (string) $context );
}
