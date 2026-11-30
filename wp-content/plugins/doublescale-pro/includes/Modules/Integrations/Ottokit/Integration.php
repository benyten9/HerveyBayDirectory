<?php
/**
 * OttoKit integration.
 *
 * OttoKit (formerly SureTriggers) reaches DoubleScale through the app
 * defined in OttoKit's App Builder: a customer pastes their site address and
 * the key made here, OttoKit subscribes to triggers and runs actions over the
 * routes in PublicRestController, and events go back to OttoKit from the
 * background queue.
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use DoubleScale\Pro\Modules\Integrations\Abstracts\Integration as Integration_Abstract;

defined( 'ABSPATH' ) || exit;

/**
 * OttoKit integration.
 */
class Integration extends Integration_Abstract {

	/**
	 * Name.
	 *
	 * @var string
	 */
	public $name = 'OttoKit';

	/**
	 * Slug.
	 *
	 * @var string
	 */
	public $slug = 'ottokit';

	/**
	 * Description (see get_description()).
	 *
	 * @var string
	 */
	public $description = 'Connect DoubleScale to OttoKit and automate your CRM with hundreds of apps.';

	/**
	 * Card on the Integrations page.
	 *
	 * @var bool
	 */
	public $show_in_catalog = true;

	/**
	 * Catalog tab.
	 *
	 * @var string
	 */
	public $catalog_category = 'automation';

	/**
	 * Classes.
	 *
	 * @var array<string, string>
	 */
	protected static $classes = array(
		'rest_controller' => AdminRestController::class,
	);

	/**
	 * OttoKit-facing routes.
	 *
	 * @var PublicRestController
	 */
	public $public_controller;

	/**
	 * Boot.
	 */
	public function __construct() {
		parent::__construct();

		$this->public_controller = new PublicRestController();
		EventListener::register();
		Delivery::register();
		SiteEntry::register();
	}

	/**
	 * Catalog description.
	 */
	public function get_description(): string {
		return __( 'Connect DoubleScale to OttoKit and automate your CRM with hundreds of apps.', 'doublescale' );
	}

	/**
	 * Catalog icon.
	 */
	public function get_icon_url(): string {
		return $this->plugin_asset_url( 'assets/images/ottokit/ottokit.png' );
	}

	/**
	 * Kept small: this runs on every page load when the catalog is built.
	 * The settings screen reads the full state from its own route.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings() {
		return array(
			'has_key' => KeyStore::exists(),
		);
	}

	/**
	 * The shared settings route saves nothing here: the key and connections
	 * have their own routes. Empty settings are the catalog card's
	 * "Disconnect", which removes the key and every connection so nothing
	 * reaches OttoKit any more.
	 *
	 * @param array<string, mixed> $settings Settings from the shared route.
	 */
	public function update_settings( $settings ) {
		if ( empty( $settings ) ) {
			KeyStore::revoke();
			Subscriptions::remove_all();
		}
	}

	/**
	 * Connected once a key exists.
	 */
	public function is_connected() {
		return KeyStore::exists();
	}
}
