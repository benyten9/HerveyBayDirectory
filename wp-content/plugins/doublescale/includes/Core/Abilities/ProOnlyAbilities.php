<?php
/**
 * AI assistant tools that come with DoubleScale Pro, as free shows them.
 *
 * Drafting email campaigns, email templates, SMS and WhatsApp campaigns and
 * automation workflows is a Pro tool: it builds with Pro's email blocks and
 * reaches every Pro trigger and action. On a free site the same tools are
 * listed and callable, and every call answers that DoubleScale Pro is needed,
 * so an agent tells the user what unlocks the job instead of failing silently
 * or improvising another way. Nothing here reads or writes anything.
 *
 * Each module offers its own (campaigns, automations), so a tool is listed
 * only while its module is switched on, with the same permission as the Pro
 * tool. Pro's real tool, registered later under the same name, replaces it.
 *
 * @package DoubleScale\Core
 */

namespace DoubleScale\Core\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\UserRoles\Permissions;

/**
 * ProOnlyAbilities class.
 */
final class ProOnlyAbilities {

	/** Error code every call answers with. */
	public const CODE = 'doublescale_needs_pro';

	/**
	 * The Pro tools a module offers on a free site.
	 *
	 * @since 1.11.1
	 *
	 * @param string $module 'campaigns' or 'automations'.
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions( string $module ): array {
		$tools = array(
			'campaigns'   => array(
				'permission' => array( Permissions::class, 'can_manage_campaigns' ),
				'tools'      => array(
					'doublescale/create-campaign'                => array( __( 'Create an email campaign draft', 'doublescale' ), __( 'Draft an email campaign with builder blocks: headings, buttons, images, countdown timer, latest posts and your brand styles.', 'doublescale' ) ),
					'doublescale/update-campaign'                => array( __( 'Change an email campaign draft', 'doublescale' ), __( 'Change a draft email campaign, block by block.', 'doublescale' ) ),
					'doublescale/create-email-template'          => array( __( 'Create an email template', 'doublescale' ), __( 'Save a new email template built with builder blocks.', 'doublescale' ) ),
					'doublescale/update-email-template'          => array( __( 'Change an email template', 'doublescale' ), __( 'Change a saved email template.', 'doublescale' ) ),
					'doublescale/create-sms-campaign-draft'      => array( __( 'Create an SMS campaign draft', 'doublescale' ), __( 'Draft a text-message campaign.', 'doublescale' ) ),
					'doublescale/create-whatsapp-campaign-draft' => array( __( 'Create a WhatsApp campaign draft', 'doublescale' ), __( 'Draft a WhatsApp campaign from an approved template.', 'doublescale' ) ),
				),
			),
			'automations' => array(
				'permission' => array( Permissions::class, 'can_manage_all_automations' ),
				'tools'      => array(
					'doublescale/create-automation'        => array( __( 'Create an automation draft', 'doublescale' ), __( 'Draft an automation workflow with any trigger and action, including plugin integrations.', 'doublescale' ) ),
					'doublescale/update-automation'        => array( __( 'Change an automation draft', 'doublescale' ), __( 'Change a draft automation workflow.', 'doublescale' ) ),
					'doublescale/list-automation-triggers' => array( __( 'List automation triggers', 'doublescale' ), __( 'List the triggers a workflow can start from, with their settings.', 'doublescale' ) ),
					'doublescale/list-automation-actions'  => array( __( 'List automation actions', 'doublescale' ), __( 'List the actions a workflow can run, with their settings.', 'doublescale' ) ),
				),
			),
		);

		if ( ! isset( $tools[ $module ] ) ) {
			return array();
		}

		$out = array();
		foreach ( $tools[ $module ]['tools'] as $name => $words ) {
			$out[ $name ] = array(
				'module_slug'      => $module,
				'label'            => $words[0],
				'description'      => self::pro_active()
					/* translators: %s: what the tool does. */
					? sprintf( __( 'Coming in a DoubleScale Pro update. %s The DoubleScale Pro version on this site does not include it yet: it does nothing and says so. Tell the user it arrives with a Pro update, and do not attempt the job another way.', 'doublescale' ), $words[1] )
					/* translators: %s: what the tool does. */
					: sprintf( __( 'Needs DoubleScale Pro. %s On this site it does nothing and answers that DoubleScale Pro is required: tell the user an upgrade to DoubleScale Pro unlocks it, and do not attempt the job another way.', 'doublescale' ), $words[1] ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $tools[ $module ]['permission'],
				// Any input is accepted so a call always reaches the answer.
				// One property is needed: the registrar drops a schema without
				// any, and WordPress then refuses every call that sends input.
				'input_schema'     => array(
					'type'                 => 'object',
					'properties'           => array(
						'request' => array(
							'type'        => 'string',
							'description' => 'Optional: what the user asked for.',
						),
					),
					'additionalProperties' => true,
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => true,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'needs_pro' ),
			);
		}

		return $out;
	}

	/**
	 * Every call: DoubleScale Pro is needed.
	 *
	 * @since 1.11.1
	 *
	 * @param mixed $input Ignored.
	 * @return \WP_Error
	 */
	public static function needs_pro( $input = null ): \WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- ability callback signature.
		if ( self::pro_active() ) {
			return new \WP_Error(
				self::CODE,
				__( 'This comes in a DoubleScale Pro update: the Pro version on this site does not include AI drafting of email campaigns, email templates, SMS and WhatsApp campaigns and automation workflows yet. Nothing was created.', 'doublescale' ),
				array( 'status' => 403 )
			);
		}

		return new \WP_Error(
			self::CODE,
			__( 'This needs DoubleScale Pro. Drafting email campaigns, email templates, SMS and WhatsApp campaigns and automation workflows comes with DoubleScale Pro: https://doublescale.io/pricing/ Nothing was created.', 'doublescale' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether DoubleScale Pro is active (any version).
	 *
	 * @since 1.11.1
	 *
	 * @return bool
	 */
	private static function pro_active(): bool {
		return defined( 'DOUBLESCALE_PRO_VERSION' );
	}
}
