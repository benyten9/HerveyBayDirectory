<?php
/**
 * Draft-only email campaign abilities.
 *
 * @package DoubleScale\Modules\Campaigns
 */

namespace DoubleScale\Modules\Campaigns\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Core\Abilities\BuilderDocument;
use DoubleScale\Core\Abilities\DraftThrottle;
use DoubleScale\Core\Abilities\SafeHtml;
use DoubleScale\Core\Constants\CampaignChannel;
use DoubleScale\Core\UserRoles\Permissions;
use DoubleScale\Modules\Campaigns\Models\CampaignModel;
use DoubleScale\Modules\Campaigns\Models\TemplateModel;
use DoubleScale\Modules\Campaigns\Services\CampaignContactFilter;
use DoubleScale\Modules\Contacts\Models\ListModel;
use DoubleScale\Modules\Contacts\Models\TagModel;

/**
 * Lets an agent write an email campaign, and only ever as a DRAFT.
 *
 * A campaign draft reaches nobody: it has no schedule, nothing is queued, and
 * the send path only runs once a person presses Send (or Schedule) in the app.
 * That is the whole safety argument, so it is enforced structurally rather
 * than by convention:
 *
 * - There is no `status`, `execute_at` or `type` input. Nothing an agent
 *   passes can move a campaign out of `draft`, schedule it, or change its
 *   channel. {@see self::create_campaign()} writes the literal status itself.
 * - Updating refuses any campaign that is not a plain email draft, so a
 *   campaign a person already scheduled, sent or paused is never edited from
 *   here, and neither is an automated campaign or a sequence.
 * - No sender address is accepted. From and reply-to come from the site
 *   defaults; a person checks them in the app before sending, and an agent
 *   cannot pick a From address on the mailer's behalf.
 *
 * SMS and WhatsApp are not offered: they have their own approved-template
 * rules, and the request was for email.
 */
final class CampaignDraftAbilities {

	/**
	 * Most ids accepted in any one audience list.
	 *
	 * @var int
	 */
	private const MAX_AUDIENCE_IDS = 50;

	/**
	 * Longest campaign body accepted, in characters.
	 *
	 * @var int
	 */
	private const MAX_BODY_CHARS = 200000;

	/**
	 * Audience inputs, in the order they are documented.
	 *
	 * @var array<int, string>
	 */
	private const AUDIENCE_KEYS = array( 'list_ids', 'tag_ids', 'exclude_list_ids', 'exclude_tag_ids', 'to_all_subscribers' );

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'can_manage_campaigns' );

		$audience_properties = array(
			'list_ids'           => array(
				'type'        => 'array',
				'description' => 'Send to contacts on any of these lists. Ids come from list-contact-segments.',
			),
			'tag_ids'            => array(
				'type'        => 'array',
				'description' => 'Send to contacts with any of these tags. Ids come from list-contact-segments.',
			),
			'exclude_list_ids'   => array(
				'type'        => 'array',
				'description' => 'Never send to contacts on these lists.',
			),
			'exclude_tag_ids'    => array(
				'type'        => 'array',
				'description' => 'Never send to contacts with these tags.',
			),
			'to_all_subscribers' => array(
				'type'        => 'boolean',
				'description' => 'Target every subscribed contact instead of lists or tags. Must be set on purpose; it is never the default.',
			),
		);

		return array(
			'doublescale/create-campaign' => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Create an email campaign draft', 'doublescale' ),
				'description'      => __( 'Create an email campaign as a DRAFT. It is never sent and never scheduled by this tool: the campaign stays a draft until a person opens it in DoubleScale, reviews it, and sends or schedules it there. Tell the user it was saved as a draft. Give the audience as list_ids and/or tag_ids (or set to_all_subscribers on purpose). The sender name and address come from the site defaults and are checked in the app. The body is a simple HTML fragment (paragraphs, headings, lists, links, images, bold and italic, inline styles) and may use merge tags such as {{contact:first_name}}, and should include an unsubscribe link written exactly as <a href="{{contact:unsubscribe_link}}">Unsubscribe</a>. It is saved as one text block that the user can edit in the email builder; style blocks and scripts are removed.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'name'         => array(
								'type'        => 'string',
								'description' => 'Internal campaign name, shown in the campaigns list.',
							),
							'subject'      => array(
								'type'        => 'string',
								'description' => 'Email subject line.',
							),
							'body'         => array(
								'type'        => 'string',
								'description' => 'Email body as HTML. Scripts and unsafe markup are removed.',
							),
							'preview_text' => array(
								'type'        => 'string',
								'description' => 'Inbox preview text shown after the subject.',
							),
							'template_id'  => array(
								'type'        => 'integer',
								'description' => 'Start from a saved email template (id from list-email-templates) instead of giving body. The template is copied; the saved one is not changed. Subject comes from the template unless you give one.',
							),
						),
						$audience_properties
					),
					'required'   => array( 'name' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						// A draft emails nobody.
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_campaign' ),
			),

			'doublescale/update-campaign' => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Update an email campaign draft', 'doublescale' ),
				'description'      => __( 'Change the name, subject, body, preview text or audience of an email campaign that is still a DRAFT. Refuses a campaign that is scheduled, sending, sent, paused, automated or a sequence: those are changed by a person in the app. A new body replaces the whole message, so it is refused for a campaign designed with several blocks in the email builder. This tool never sends or schedules. Giving any audience field replaces the whole audience.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge(
						array(
							'id'           => array(
								'type'        => 'integer',
								'description' => 'Campaign id.',
							),
							'name'         => array(
								'type'        => 'string',
								'description' => 'New internal name.',
							),
							'subject'      => array(
								'type'        => 'string',
								'description' => 'New subject line.',
							),
							'body'         => array(
								'type'        => 'string',
								'description' => 'New body as HTML. Replaces the current body.',
							),
							'preview_text' => array(
								'type'        => 'string',
								'description' => 'New inbox preview text.',
							),
						),
						$audience_properties
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'update_campaign' ),
			),
		);
	}

	/**
	 * Create an email campaign draft.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_campaign( $input ) {
		$input = (array) $input;

		// A campaign is written out in full, or started from a saved template.
		// Giving both would leave it unclear which message is meant.
		$source = null;
		if ( array_key_exists( 'template_id', $input ) ) {
			$bad_id = AbilityInput::id( $input['template_id'], 'template_id' );
			if ( $bad_id ) {
				return $bad_id;
			}

			if ( array_key_exists( 'body', $input ) ) {
				return new \WP_Error(
					'doublescale_conflicting_message',
					__( 'Give either template_id or body, not both.', 'doublescale' ),
					array( 'status' => 400 )
				);
			}

			$source = self::template_source( (int) $input['template_id'] );
			if ( is_wp_error( $source ) ) {
				return $source;
			}
		}

		$invalid = AbilityInput::required( $input, null === $source ? array( 'name', 'subject', 'body' ) : array( 'name' ) );
		if ( $invalid ) {
			return $invalid;
		}

		$content = self::clean_content( $input );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		// The subject comes from the call, else from the template.
		if ( null !== $source ) {
			$content['subject'] = $content['subject'] ?? $source['subject'];

			if ( '' === $content['subject'] ) {
				return self::bad_field( 'subject', __( 'is required: the template has no subject of its own.', 'doublescale' ) );
			}
		}

		$filters = self::build_audience( $input, true );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		// Counted last, after every check, so a refused call costs nothing.
		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		// Copied, never linked: no template_id is passed on, so the campaign
		// gets a message of its own and the saved template is left as it was.
		$template = array(
			'name'         => $content['name'],
			'subject'      => $content['subject'],
			'body'         => null === $source ? $content['body'] : $source['body'],
			'preview_text' => $content['preview_text'] ?? ( null === $source ? '' : $source['preview_text'] ),
			'settings'     => null === $source ? array() : $source['settings'],
		);

		$campaign = CampaignModel::create(
			array(
				// The status is written here and nowhere else. No input can
				// reach it, which is what keeps this tool incapable of
				// sending anything.
				'status'     => 'draft',
				'type'       => CampaignChannel::STR_EMAIL,
				'name'       => $content['name'],
				'count'      => self::audience_count( $filters ),
				'created_by' => get_current_user_id() > 0 ? get_current_user_id() : null,
				'settings'   => array(
					'templates' => array( $template ),
					'filters'   => $filters,
				),
			)
		);

		// The model saves the template inside its saving hook and silently
		// keeps going when that fails. A draft with no message would look
		// fine in the list and then fail when someone opened it.
		if ( ! $campaign || array() === $campaign->get_template_ids() ) {
			if ( $campaign ) {
				$campaign->delete();
			}

			return new \WP_Error(
				'doublescale_campaign_not_saved',
				__( 'The campaign draft could not be saved. Check the subject and body and try again.', 'doublescale' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'created'        => true,
			'id'             => (int) $campaign->id,
			'name'           => (string) $campaign->name,
			'status'         => 'draft',
			'channel'        => CampaignChannel::STR_EMAIL,
			'subject'        => $content['subject'],
			'audience_count' => (int) $campaign->count,
			'sent'           => false,
			'notice'         => self::draft_notice(),
		);
	}

	/**
	 * Update an email campaign that is still a draft.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_campaign( $input ) {
		$input = (array) $input;

		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$campaign = CampaignModel::find( (int) $input['id'] );
		if ( ! $campaign ) {
			return AbilityResult::not_found( __( 'Campaign not found.', 'doublescale' ) );
		}

		$settings = is_array( $campaign->settings ) ? $campaign->settings : array();

		if ( CampaignChannel::STR_EMAIL !== $campaign->type || ! empty( $settings['automated'] ) ) {
			return self::refuse( 'doublescale_campaign_not_supported', __( 'Only plain email campaigns can be changed here. Automated campaigns, sequences, SMS and WhatsApp are edited in DoubleScale.', 'doublescale' ) );
		}

		if ( 'draft' !== $campaign->status ) {
			return self::refuse(
				'doublescale_campaign_not_draft',
				sprintf(
					/* translators: %s: campaign status, e.g. sent. */
					__( 'This campaign is "%s", not a draft, so it cannot be changed here. Only drafts can be edited by this tool.', 'doublescale' ),
					(string) $campaign->status
				)
			);
		}

		$touches_audience = array() !== array_intersect( self::AUDIENCE_KEYS, array_keys( $input ) );
		$touches_content  = array() !== array_intersect( array( 'name', 'subject', 'body', 'preview_text' ), array_keys( $input ) );

		if ( ! $touches_audience && ! $touches_content ) {
			return new \WP_Error(
				'doublescale_nothing_to_update',
				__( 'Nothing to change. Provide at least one of name, subject, body, preview_text or an audience field.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		// A campaign built in the app can carry what this tool cannot represent.
		// Rewriting it would silently drop that, so it is left to a person.
		$touches_message = array() !== array_intersect( array( 'subject', 'body', 'preview_text' ), array_keys( $input ) );

		if ( $touches_message && count( $campaign->get_template_ids() ) > 1 ) {
			return self::refuse( 'doublescale_campaign_has_variants', __( 'This campaign has more than one message version (an A/B test). Edit its message in DoubleScale; changing it here would drop the other versions.', 'doublescale' ) );
		}

		// A new body replaces the whole message with one text block, so a draft
		// designed in the email builder (images, buttons, columns, Pro blocks
		// such as Latest Posts) would lose its design. Same rule as
		// update-email-template: only a plain one-text-block body is rewritten.
		if ( array_key_exists( 'body', $input ) ) {
			$ids     = $campaign->get_template_ids();
			$current = $ids ? TemplateModel::find( (int) reset( $ids ) ) : null;
			$blocks  = $current ? EmailTemplateAbilities::summarise_body( (string) $current->body )['block_types'] : array();
			if ( count( $blocks ) > 1 || array_diff( $blocks, array( 'text' ) ) ) {
				return self::refuse( 'doublescale_campaign_designed', __( 'This campaign has a design with several blocks, which a new body would erase. Change its text in the email builder in DoubleScale. Its name, subject, preview text and audience can still be changed here.', 'doublescale' ) );
			}
		}

		if ( $touches_audience && self::has_custom_audience_rules( (array) ( $settings['filters'] ?? array() ) ) ) {
			return self::refuse( 'doublescale_campaign_custom_audience', __( 'This campaign has audience rules set in DoubleScale (not just lists and tags). Changing the audience here would drop them; edit the audience in DoubleScale.', 'doublescale' ) );
		}

		$content = self::clean_content( $input );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$new_settings = $settings;

		if ( $touches_audience ) {
			$filters = self::build_audience( $input, true );
			if ( is_wp_error( $filters ) ) {
				return $filters;
			}

			$new_settings['filters'] = $filters;
			$campaign->count         = self::audience_count( $filters );
		}

		if ( $touches_message ) {
			$new_settings['templates'] = array( self::merged_template( $campaign, $content ) );
		}

		if ( isset( $content['name'] ) ) {
			$campaign->name = $content['name'];
		}

		$campaign->settings = $new_settings;
		$campaign->save();

		$fresh = CampaignModel::find( (int) $campaign->id );

		return array(
			'updated'        => true,
			'id'             => (int) $fresh->id,
			'name'           => (string) $fresh->name,
			'status'         => (string) $fresh->status,
			'subject'        => (string) $fresh->subject,
			'audience_count' => (int) $fresh->count,
			'sent'           => false,
			'notice'         => self::draft_notice(),
		);
	}

	/**
	 * A saved template to start a campaign from.
	 *
	 * Only the saved ones (the template picker), not the hidden per-campaign
	 * copies that belong to other campaigns.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Template id.
	 * @return array{body: string, subject: string, preview_text: string, settings: array<string, mixed>}|\WP_Error
	 */
	private static function template_source( int $id ) {
		$template = TemplateModel::query()
			->where( 'id', $id )
			->where( 'type', CampaignChannel::CHANNEL_EMAIL )
			->where( 'hidden', 0 )
			->first();

		if ( ! $template ) {
			return new \WP_Error(
				'doublescale_unknown_template',
				sprintf(
					/* translators: %d: template id. */
					__( 'No saved email template has id %d. Call list-email-templates for the ids that exist.', 'doublescale' ),
					$id
				),
				array(
					'status' => 400,
					'field'  => 'template_id',
				)
			);
		}

		$settings = is_array( $template->settings ) ? $template->settings : array();
		$subject  = (string) ( $settings['subject'] ?? '' );
		$preview  = (string) ( $settings['preview_text'] ?? '' );

		// Only the link-tracking choices come across. The sender (from,
		// reply-to) and attachments stay out: a campaign made here takes the
		// site's sender, which a person checks before sending, even when an
		// older template names someone else.
		$kept = array();
		foreach ( $settings as $key => $value ) {
			if ( 'enable_utm' === $key || 0 === strpos( (string) $key, 'utm_' ) ) {
				$kept[ $key ] = $value;
			}
		}
		$settings = $kept;

		return array(
			'body'         => (string) $template->body,
			'subject'      => $subject,
			'preview_text' => $preview,
			'settings'     => $settings,
		);
	}

	/**
	 * What the agent is told about the result, and what it should tell the user.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function draft_notice(): string {
		return __( 'Saved as a DRAFT. Nothing was sent and nothing is scheduled. Tell the user it is a draft: they need to open it in DoubleScale under Campaigns, review it, and send or schedule it themselves.', 'doublescale' );
	}

	/**
	 * Clean the text fields that were provided.
	 *
	 * Only the keys present come back, so an update changes only what the
	 * caller named. The body is stripped to what a post may contain: the draft
	 * is rendered for review inside the admin.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, string>|\WP_Error
	 */
	private static function clean_content( array $input ) {
		$out = array();

		foreach ( array(
			'name'         => 190,
			'subject'      => 255,
			'preview_text' => 255,
		) as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}

			$value = trim( sanitize_text_field( (string) $input[ $field ] ) );

			if ( 'preview_text' !== $field && '' === $value ) {
				return self::bad_field( $field, __( 'must not be empty.', 'doublescale' ) );
			}

			if ( mb_strlen( $value ) > $max ) {
				return self::bad_field(
					$field,
					sprintf(
						/* translators: %d: maximum characters. */
						__( 'is too long (maximum %d characters).', 'doublescale' ),
						$max
					)
				);
			}

			$out[ $field ] = $value;
		}

		if ( array_key_exists( 'body', $input ) ) {
			// Sized before cleaning, so a huge body is refused without paying
			// to clean it.
			if ( mb_strlen( (string) $input['body'] ) > self::MAX_BODY_CHARS ) {
				return self::bad_field( 'body', __( 'is too long.', 'doublescale' ) );
			}

			$body = trim( SafeHtml::clean( (string) $input['body'] ) );

			if ( '' === $body ) {
				return self::bad_field( 'body', __( 'must not be empty.', 'doublescale' ) );
			}

			// Saved in the builder's own structure. A plain HTML body opens as
			// an empty canvas in the app, which is where a person reviews it.
			$out['body'] = BuilderDocument::from_html( $body );
		}

		return $out;
	}

	/**
	 * Build the stored audience filters from list and tag ids.
	 *
	 * Uses the tagged flat shape the campaign builder itself sends: one row per
	 * list or tag, each marked include or exclude.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input    Ability input.
	 * @param bool                 $required Whether an audience must be chosen.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function build_audience( array $input, bool $required ) {
		$groups = array(
			'list_ids'         => array( 'list', 'include', ListModel::class ),
			'tag_ids'          => array( 'tag', 'include', TagModel::class ),
			'exclude_list_ids' => array( 'list', 'exclude', ListModel::class ),
			'exclude_tag_ids'  => array( 'tag', 'exclude', TagModel::class ),
		);

		$filters  = array();
		$includes = 0;

		foreach ( $groups as $field => $spec ) {
			if ( empty( $input[ $field ] ) ) {
				continue;
			}

			$ids = self::clean_ids( $input[ $field ], $field );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}

			$known   = array();
			$model   = $spec[2];
			$records = $model::query()->whereIn( 'id', $ids )->pluck( 'id' );
			foreach ( $records as $found_id ) {
				$known[] = (int) $found_id;
			}
			$missing = array_values( array_diff( $ids, $known ) );

			if ( array() !== $missing ) {
				return new \WP_Error(
					'doublescale_unknown_ids',
					sprintf(
						/* translators: 1: field name, 2: comma-separated ids. */
						__( 'Unknown ids in %1$s: %2$s. Call list-contact-segments for ids that exist.', 'doublescale' ),
						$field,
						implode( ', ', $missing )
					),
					array(
						'status' => 400,
						'field'  => $field,
						'ids'    => $missing,
					)
				);
			}

			foreach ( $ids as $id ) {
				$filters[] = array(
					$spec[0] => $id,
					'mode'   => $spec[1],
				);
			}

			if ( 'include' === $spec[1] ) {
				++$includes;
			}
		}

		// The schema accepts the text "false" as a boolean, and any non-empty
		// text is truthy in PHP: read it the way the REST layer does, or
		// "false" would target every subscriber.
		$everyone = rest_sanitize_boolean( $input['to_all_subscribers'] ?? false );

		if ( $everyone && $includes > 0 ) {
			return new \WP_Error(
				'doublescale_conflicting_audience',
				__( 'Choose either to_all_subscribers or specific list_ids/tag_ids, not both.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		if ( $required && ! $everyone && 0 === $includes ) {
			return new \WP_Error(
				'doublescale_missing_audience',
				__( 'Say who the campaign is for: provide list_ids and/or tag_ids, or set to_all_subscribers to true on purpose.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		return $filters;
	}

	/**
	 * Whether stored audience filters hold anything beyond plain list and tag
	 * rows, which is all this tool writes.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int|string, mixed> $filters Stored filters.
	 * @return bool
	 */
	private static function has_custom_audience_rules( array $filters ): bool {
		foreach ( $filters as $row ) {
			if ( ! is_array( $row ) ) {
				return true;
			}

			$is_term_row = array_key_exists( 'list', $row ) || array_key_exists( 'tag', $row );
			$is_rule_row = array_key_exists( 'filter', $row ) || array_key_exists( 'rule', $row );

			if ( ! $is_term_row || $is_rule_row ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate a list of ids.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $raw   Raw input.
	 * @param string $field Field name for messages.
	 * @return array<int, int>|\WP_Error
	 */
	private static function clean_ids( $raw, string $field ) {
		if ( ! is_array( $raw ) ) {
			return self::bad_field( $field, __( 'must be an array of ids.', 'doublescale' ) );
		}

		$ids = array();
		foreach ( $raw as $value ) {
			if ( ! is_numeric( $value ) || (int) $value < 1 ) {
				return self::bad_field( $field, __( 'must contain positive integer ids.', 'doublescale' ) );
			}
			$ids[] = (int) $value;
		}

		$ids = array_values( array_unique( $ids ) );

		if ( count( $ids ) > self::MAX_AUDIENCE_IDS ) {
			return self::bad_field(
				$field,
				sprintf(
					/* translators: %d: maximum ids. */
					__( 'accepts at most %d ids.', 'doublescale' ),
					self::MAX_AUDIENCE_IDS
				)
			);
		}

		return $ids;
	}

	/**
	 * How many contacts the audience reaches today.
	 *
	 * Computed the way the campaign builder does it, so the number an agent
	 * reports is the number the app shows.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string, mixed>> $filters Audience filters.
	 * @return int
	 */
	public static function audience_count( array $filters ): int {
		return (int) CampaignContactFilter::instance()->get_contact_count(
			CampaignChannel::STR_EMAIL,
			$filters,
			Permissions::campaign_audience_owner()
		);
	}

	/**
	 * The campaign's single template, with the changed fields applied.
	 *
	 * A template from the shared library (not hidden) is left alone and copied
	 * instead: rewriting it in place would change every other campaign that
	 * uses it.
	 *
	 * @since 1.0.0
	 *
	 * @param CampaignModel         $campaign Draft campaign.
	 * @param array<string, string> $content  Cleaned text fields.
	 * @return array<string, mixed>
	 */
	private static function merged_template( CampaignModel $campaign, array $content ): array {
		$ids      = $campaign->get_template_ids();
		$existing = $ids ? TemplateModel::find( (int) reset( $ids ) ) : null;
		$settings = $existing && is_array( $existing->settings ) ? $existing->settings : array();

		$template = array(
			'name'         => $content['name'] ?? ( $existing ? (string) $existing->name : (string) $campaign->name ),
			'subject'      => $content['subject'] ?? (string) ( $settings['subject'] ?? '' ),
			'body'         => $content['body'] ?? ( $existing ? (string) $existing->body : '' ),
			'preview_text' => $content['preview_text'] ?? (string) ( $settings['preview_text'] ?? '' ),
			'settings'     => $settings,
		);

		if ( $existing && ! empty( $existing->hidden ) ) {
			$template['template_id'] = (int) $existing->id;
		}

		return $template;
	}

	/**
	 * A refusal the agent can act on.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private static function refuse( string $code, string $message ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => 409 ) );
	}

	/**
	 * A field-level validation error.
	 *
	 * @since 1.0.0
	 *
	 * @param string $field   Field name.
	 * @param string $problem What is wrong.
	 * @return \WP_Error
	 */
	private static function bad_field( string $field, string $problem ): \WP_Error {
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
