<?php
/**
 * AI assistant drafting tools: email campaigns, email templates, automations.
 *
 * Since DoubleScale (free) 1.11.1 these tools are Pro's: free lists them and
 * answers "needs DoubleScale Pro" ({@see \DoubleScale\Core\Abilities\ProOnlyAbilities}).
 * Pro 1.7.1 shipped without them, so Pro sites got "comes in a Pro update"
 * and lost the drafting they had on free 1.11.0 (reported 2026-11-29). Pro
 * now offers them again, replacing free's stand-ins of the same name, with
 * the drafting code free still carries (same rules: drafts only, nothing is
 * sent, scheduled or activated).
 *
 * Only against a free that has the stand-ins (1.11.1+): an older free still
 * registers these tools itself.
 *
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Pro\Core;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityGuard;
use DoubleScale\Core\Abilities\ProOnlyAbilities;
use DoubleScale\Modules\Automations\Abilities\AutomationDraftAbilities;
use DoubleScale\Modules\Campaigns\Abilities\CampaignDraftAbilities;
use DoubleScale\Modules\Campaigns\Abilities\EmailTemplateAbilities;

/**
 * AiDraftingAbilities class.
 */
final class AiDraftingAbilities {

	/** Email template tools that write (free keeps list/get). */
	private const TEMPLATE_WRITES = array( 'doublescale/create-email-template', 'doublescale/update-email-template' );

	/**
	 * Put the drafting tools in place of free's stand-ins.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'doublescale_ability_definitions', array( self::class, 'replace_stand_ins' ) );
	}

	/**
	 * Free's "needs Pro" stand-ins replaced by the real tools, per module.
	 *
	 * @param mixed $definitions Name => definition.
	 * @return mixed
	 */
	public static function replace_stand_ins( $definitions ) {
		if ( ! is_array( $definitions ) || ! class_exists( ProOnlyAbilities::class ) ) {
			return $definitions;
		}

		if ( AbilityGuard::module_active( 'campaigns' ) ) {
			if ( class_exists( CampaignDraftAbilities::class ) ) {
				$definitions = array_merge( $definitions, CampaignDraftAbilities::definitions() );
			}
			if ( class_exists( EmailTemplateAbilities::class ) ) {
				$definitions = array_merge( $definitions, array_intersect_key( EmailTemplateAbilities::definitions(), array_flip( self::TEMPLATE_WRITES ) ) );
			}
		}

		if ( AbilityGuard::module_active( 'automations' ) && class_exists( AutomationDraftAbilities::class ) ) {
			$definitions = array_merge( $definitions, AutomationDraftAbilities::definitions() );
		}

		return $definitions;
	}
}
