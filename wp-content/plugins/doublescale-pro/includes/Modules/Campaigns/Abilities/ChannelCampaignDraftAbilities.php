<?php
/**
 * Draft text-message and WhatsApp campaigns for AI assistants.
 *
 * Moved from free (2026-11-28): SMS and WhatsApp campaigns are Pro features,
 * so their tools live here. Offered only where Pro's engine runs the channel,
 * and refused, like the campaign screen, while no provider is connected.
 *
 * @package DoubleScale\Pro\Modules\Campaigns
 */

namespace DoubleScale\Pro\Modules\Campaigns\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\DraftThrottle;
use DoubleScale\Core\Constants\CampaignChannel;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Campaigns\Abilities\CampaignDraftAbilities;
use DoubleScale\Modules\Campaigns\Models\CampaignModel;
use DoubleScale\Modules\Campaigns\Models\TemplateModel;
use DoubleScale\Modules\Campaigns\Services\ChannelAvailability;
use DoubleScale\Modules\Campaigns\Services\ChannelEngineRegistry;

/**
 * Creates SMS and WhatsApp campaigns as drafts only.
 *
 * Same rules as the email draft tool: the status is written here and nowhere
 * else, nothing an agent passes can release or schedule a campaign, and the
 * sender comes from the site. Audiences use the email tool's list and tag
 * filters.
 *
 * SMS takes plain text, never a builder document. WhatsApp takes only a saved
 * template Meta has approved, so an unapproved message can never be drafted.
 */
final class ChannelCampaignDraftAbilities {

	/** Longest text message accepted, in characters (two concatenated SMS). */
	private const MAX_SMS_CHARS = 1600;

	/** Longest name accepted for a campaign. */
	private const MAX_NAME = 190;

	/**
	 * Add the tools to free's ability registry (same gates as free's own).
	 *
	 * Needs free 1.11.1+: the email draft tool's audience rules and the
	 * registry's filter. Against an older free nothing is added.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! class_exists( CampaignDraftAbilities::class ) || ! class_exists( ChannelEngineRegistry::class ) || ! class_exists( ChannelAvailability::class ) ) {
			return;
		}

		add_filter(
			'doublescale_ability_definitions',
			static function ( $definitions ) {
				if ( ! is_array( $definitions ) || ! \DoubleScale\Core\Abilities\AbilityGuard::module_active( 'campaigns' ) ) {
					return $definitions;
				}
				return array_merge( $definitions, self::definitions() );
			}
		);
	}

	/**
	 * The campaign screen's refusal when the channel can't send yet: no engine
	 * runs it, or no provider is connected. Null when it can send.
	 *
	 * @param string $channel 'sms' or 'whatsapp'.
	 * @return \WP_Error|null
	 */
	private static function unsendable( string $channel ): ?\WP_Error {
		if ( ChannelAvailability::is_channel_sendable( $channel ) ) {
			return null;
		}
		if ( ! ChannelAvailability::has_engine( $channel ) ) {
			return ChannelAvailability::engine_unavailable_error( $channel );
		}
		return new \WP_Error(
			"{$channel}_provider_not_configured",
			sprintf(
				/* translators: %s: channel name, e.g. "whatsapp". */
				__( 'No %s provider is connected. Connect one in Settings → Integrations before creating this campaign.', 'doublescale' ),
				$channel
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Ability definitions: only the channels Pro's engine runs on this site.
	 *
	 * @since 1.11.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'can_manage_campaigns' );
		$audience   = array(
			'list_ids'         => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'description' => 'Lists to send to (ids from the Contacts screen).',
			),
			'tag_ids'          => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'description' => 'Tags to send to.',
			),
			'exclude_list_ids' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
			'exclude_tag_ids'  => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
		);
		$meta       = array(
			'annotations' => array(
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'openWorldHint' => false,
			),
		);

		$tools = array(
			'doublescale/create-sms-campaign-draft'      => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Create an SMS campaign draft', 'doublescale' ),
				'description'      => __( 'Create a DRAFT text-message campaign for chosen lists or tags. The text is plain, with merge tags allowed; no HTML. Nothing is sent or scheduled: a person reviews it in DoubleScale and sends it. Tell the user it is a draft.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'name' => array( 'type' => 'string' ),
							'body' => array(
								'type'        => 'string',
								'description' => 'The message text, up to 1600 characters.',
							),
						),
						$audience
					),
					'required'   => array( 'name', 'body' ),
				),
				'meta'             => $meta,
				'execute_callback' => array( self::class, 'create_sms_draft' ),
			),

			'doublescale/create-whatsapp-campaign-draft' => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Create a WhatsApp campaign draft', 'doublescale' ),
				'description'      => __( 'Create a DRAFT WhatsApp campaign for chosen lists or tags. template_id must be a WhatsApp template already saved in the picker AND approved by Meta; anything else is refused. Nothing is sent or scheduled. Tell the user it is a draft.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'name'        => array( 'type' => 'string' ),
							'template_id' => array(
								'type'        => 'integer',
								'description' => 'An approved WhatsApp template in the picker.',
							),
						),
						$audience
					),
					'required'   => array( 'name', 'template_id' ),
				),
				'meta'             => $meta,
				'execute_callback' => array( self::class, 'create_whatsapp_draft' ),
			),
		);

		if ( ! ChannelEngineRegistry::has( CampaignChannel::STR_SMS ) ) {
			unset( $tools['doublescale/create-sms-campaign-draft'] );
		}
		if ( ! ChannelEngineRegistry::has( CampaignChannel::STR_WHATSAPP ) ) {
			unset( $tools['doublescale/create-whatsapp-campaign-draft'] );
		}

		return $tools;
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_sms_draft( $input ) {
		$unsendable = self::unsendable( CampaignChannel::STR_SMS );
		if ( $unsendable ) {
			return $unsendable;
		}

		$input   = (array) $input;
		$invalid = AbilityInput::required( $input, array( 'name', 'body' ) );
		if ( $invalid ) {
			return $invalid;
		}

		$name = trim( sanitize_text_field( (string) $input['name'] ) );
		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
			return self::bad( 'name', __( 'must be between 1 and 190 characters.', 'doublescale' ) );
		}

		// Plain text: tags are removed, so the message reads the same on a phone.
		$body = trim( wp_strip_all_tags( (string) $input['body'] ) );
		if ( '' === $body ) {
			return self::bad( 'body', __( 'must not be empty.', 'doublescale' ) );
		}
		if ( mb_strlen( $body ) > self::MAX_SMS_CHARS ) {
			return self::bad( 'body', __( 'is too long (maximum 1600 characters).', 'doublescale' ) );
		}

		$filters = CampaignDraftAbilities::build_audience( $input, true );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		return self::save(
			CampaignChannel::STR_SMS,
			$name,
			array(
				'name'     => $name,
				'subject'  => '',
				'body'     => $body,
				'settings' => array(),
			),
			$filters
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_whatsapp_draft( $input ) {
		$unsendable = self::unsendable( CampaignChannel::STR_WHATSAPP );
		if ( $unsendable ) {
			return $unsendable;
		}

		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'name', 'template_id' ) ),
				AbilityInput::id( $input['template_id'] ?? null, 'template_id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$name = trim( sanitize_text_field( (string) $input['name'] ) );
		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
			return self::bad( 'name', __( 'must be between 1 and 190 characters.', 'doublescale' ) );
		}

		$template = TemplateModel::query()
			->where( 'id', (int) $input['template_id'] )
			->where( 'type', CampaignChannel::CHANNEL_WHATSAPP )
			->where( 'hidden', 0 )
			->first();
		if ( ! $template ) {
			return AbilityResult::not_found( __( 'No saved WhatsApp template has that id.', 'doublescale' ) );
		}

		// Only a template Meta has approved may be drafted: an unapproved one
		// is refused by WhatsApp when the campaign is finally sent.
		if ( ! $template->is_whatsapp_business_template() ) {
			return new \WP_Error(
				'doublescale_whatsapp_not_approved',
				__( 'That WhatsApp template is not an approved one. Only approved templates can be used in a campaign.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$filters = CampaignDraftAbilities::build_audience( $input, true );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		$settings = is_array( $template->settings ) ? $template->settings : array();

		return self::save(
			CampaignChannel::STR_WHATSAPP,
			$name,
			array(
				'name'     => $name,
				'subject'  => '',
				'body'     => (string) $template->body,
				// The approved template id and its variables, nothing else.
				'settings' => array_intersect_key( $settings, array_flip( array( 'external_id', 'variable_mappings', 'header_media', 'button_params', 'card_params' ) ) ),
			),
			$filters
		);
	}

	/**
	 * Write the draft. The model stores its message inside its saving hook and
	 * can keep going when that fails, so the result is checked.
	 *
	 * @param string                       $channel  'sms' or 'whatsapp'.
	 * @param string                       $name     Campaign name.
	 * @param array<string, mixed>         $message  The one message the draft holds.
	 * @param array<int, array<string, mixed>> $filters Audience filters.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function save( string $channel, string $name, array $message, array $filters ) {
		$campaign = CampaignModel::create(
			array(
				// Written here and nowhere else. No input reaches it.
				'status'     => 'draft',
				'type'       => $channel,
				'name'       => $name,
				'count'      => CampaignDraftAbilities::audience_count( $filters ),
				'created_by' => get_current_user_id() > 0 ? get_current_user_id() : null,
				'settings'   => array(
					'templates' => array( $message ),
					'filters'   => $filters,
				),
			)
		);

		if ( ! $campaign || array() === $campaign->get_template_ids() ) {
			if ( $campaign ) {
				$campaign->delete();
			}

			return new \WP_Error(
				'doublescale_campaign_not_saved',
				__( 'The campaign draft could not be saved. Check the text and try again.', 'doublescale' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'created'        => true,
			'id'             => (int) $campaign->id,
			'name'           => (string) $campaign->name,
			'status'         => 'draft',
			'channel'        => $channel,
			'audience_count' => (int) $campaign->count,
			'sent'           => false,
			'notice'         => CampaignDraftAbilities::draft_notice(),
		);
	}

	/**
	 * @param string $field   Field name.
	 * @param string $problem What is wrong.
	 * @return \WP_Error
	 */
	private static function bad( string $field, string $problem ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_field',
			$field . ' ' . $problem,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
