<?php
/**
 * Saved email template abilities.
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
use DoubleScale\Modules\Campaigns\Models\TemplateModel;
use DoubleScale\Modules\Campaigns\Services\TemplateUsage;

/**
 * The email templates a team has saved (the ones that show in the template
 * picker), with listing, reading and creating.
 *
 * There is no delete. A template that a campaign, an automation or a sent
 * message uses cannot be changed either, since that would change every one of
 * them; for a variation an agent creates a new template. Only one that nothing
 * uses can be updated.
 *
 * Templates here are only a library entry: creating one sends nothing and
 * attaches to nothing.
 */
final class EmailTemplateAbilities {

	/**
	 * Longest template body accepted, in characters.
	 *
	 * @var int
	 */
	private const MAX_BODY_CHARS = 200000;

	/**
	 * Longest message text returned when reading a template, in characters.
	 *
	 * @var int
	 */
	private const MAX_TEXT_CHARS = 20000;

	/**
	 * Ability definitions.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( Permissions::class, 'can_manage_campaigns' );

		return array(
			'doublescale/list-email-templates'  => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'List email templates', 'doublescale' ),
				'description'      => __( 'The email templates saved in the template picker, newest first, with subject and who made them. Use an id with get-email-template, or as template_id in create-campaign. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'search' => array(
							'type'        => 'string',
							'description' => 'Match on template name.',
						),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'offset' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
				'execute_callback' => array( self::class, 'list_templates' ),
			),

			'doublescale/get-email-template'    => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Get email template', 'doublescale' ),
				'description'      => __( 'One saved email template: its subject, preview text and the text of its message. The text is the HTML of its text blocks; other blocks (images, buttons) are named in block_types. Read-only.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => 'Template id.',
						),
					),
					'required'   => array( 'id' ),
				),
				'execute_callback' => array( self::class, 'get_template' ),
			),

			'doublescale/create-email-template' => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Create an email template', 'doublescale' ),
				'description'      => __( 'Save a new email template in the template picker. It sends nothing and is not attached to any campaign; a person picks it in DoubleScale or you can start a campaign from it with create-campaign and template_id. A template with the same name already saved is refused with its id. Saved templates cannot be deleted from here; update-email-template changes only one that nothing uses. The body is a simple HTML fragment (paragraphs, headings, lists, links, images, bold and italic, inline styles) and may use merge tags such as {{contact:first_name}}, and should include an unsubscribe link written exactly as <a href="{{contact:unsubscribe_link}}">Unsubscribe</a>; it is saved as one text block that can be edited in the email builder.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'name'         => array(
							'type'        => 'string',
							'description' => 'Template name shown in the picker.',
						),
						'subject'      => array(
							'type'        => 'string',
							'description' => 'Default subject line.',
						),
						'preview_text' => array(
							'type'        => 'string',
							'description' => 'Default inbox preview text.',
						),
						'body'         => array(
							'type'        => 'string',
							'description' => 'Message as HTML. Scripts and style blocks are removed.',
						),
					),
					'required'   => array( 'name', 'body' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => false,
						'idempotent'    => false,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'create_template' ),
			),

			'doublescale/update-email-template' => array(
				'module_slug'      => 'campaigns',
				'label'            => __( 'Update an email template', 'doublescale' ),
				'description'      => __( 'Change the name, subject, preview text or body of a saved email template that NOTHING uses yet (no campaign, automation or sent message). Pass only what changes. A new body replaces the whole message, so it is refused for a template designed with several blocks. It sends nothing.', 'doublescale' ),
				'category'         => AbilityCategories::MARKETING,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array( 'type' => 'integer' ),
						'name'         => array( 'type' => 'string' ),
						'subject'      => array( 'type' => 'string' ),
						'preview_text' => array( 'type' => 'string' ),
						'body'         => array(
							'type'        => 'string',
							'description' => 'The whole new message as HTML.',
						),
					),
					'required'   => array( 'id' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => false,
						'destructive'   => true,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'update_template' ),
			),
		);
	}

	/**
	 * Change a saved template nothing uses yet.
	 *
	 * @since 1.11.2
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_template( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'id' ) ),
				AbilityInput::id( $input['id'] ?? null, 'id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$template = self::library()->where( 'id', (int) $input['id'] )->first();
		if ( ! $template ) {
			return AbilityResult::not_found( __( 'Template not found.', 'doublescale' ) );
		}

		if ( null !== TemplateUsage::find( (int) $template->id ) ) {
			return new \WP_Error(
				'doublescale_template_in_use',
				__( 'A campaign, an automation or a sent message uses this template, so changing it here is not allowed. Create a new template instead.', 'doublescale' ),
				array( 'status' => 409 )
			);
		}

		$data     = array();
		$settings = is_array( $template->settings ) ? $template->settings : array();

		if ( isset( $input['name'] ) ) {
			$name = trim( sanitize_text_field( (string) $input['name'] ) );
			if ( '' === $name || mb_strlen( $name ) > 190 ) {
				return self::bad( 'name', __( 'must be between 1 and 190 characters.', 'doublescale' ) );
			}
			$same = self::same_name( $name, (int) $template->id );
			if ( $same ) {
				return $same;
			}
			if ( $name !== (string) $template->name ) {
				$data['name'] = $name;
			}
		}

		foreach ( array( 'subject', 'preview_text' ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $input[ $key ] ) );
			if ( mb_strlen( $value ) > 255 ) {
				return self::bad( $key, __( 'is too long (maximum 255 characters).', 'doublescale' ) );
			}
			if ( $value !== (string) ( $settings[ $key ] ?? '' ) ) {
				$settings[ $key ] = $value;
				$data['settings'] = $settings;
			}
		}

		if ( isset( $input['body'] ) ) {
			// A new body replaces the whole design with one text block.
			if ( count( self::summarise_body( (string) $template->body )['block_types'] ) > 1
				|| array_diff( self::summarise_body( (string) $template->body )['block_types'], array( 'text' ) ) ) {
				return new \WP_Error(
					'doublescale_template_designed',
					__( 'This template has a design with several blocks, which a new body would erase. Change its text in the email builder, or create a new template.', 'doublescale' ),
					array( 'status' => 409 )
				);
			}
			if ( mb_strlen( (string) $input['body'] ) > self::MAX_BODY_CHARS ) {
				return self::bad( 'body', __( 'is too long.', 'doublescale' ) );
			}
			$html = trim( SafeHtml::clean( (string) $input['body'] ) );
			if ( '' === $html ) {
				return self::bad( 'body', __( 'must not be empty.', 'doublescale' ) );
			}
			$data['body'] = BuilderDocument::from_html( $html );
		}

		if ( array() !== $data ) {
			// The picker's picture no longer shows what the template says.
			if ( isset( $data['body'] ) ) {
				$data['thumbnail'] = '';
			}
			$template->update( $data );
		}

		$out            = self::shape( $template );
		$out['updated'] = array() !== $data;

		return $out;
	}

	/**
	 * The refusal for a name another saved template already has.
	 *
	 * @since 1.11.2
	 *
	 * @param string $name      Name.
	 * @param int    $except_id Template being renamed.
	 * @return \WP_Error|null
	 */
	private static function same_name( string $name, int $except_id = 0 ): ?\WP_Error {
		foreach ( self::library()->where( 'name', $name )->where( 'id', '!=', $except_id )->get() as $same ) {
			if ( mb_strtolower( (string) $same->name ) === mb_strtolower( $name ) ) {
				return new \WP_Error(
					'doublescale_template_exists',
					sprintf(
						/* translators: %d: template id. */
						__( 'A template with this name is already saved (id %d). Choose another name.', 'doublescale' ),
						(int) $same->id
					),
					array(
						'status'      => 409,
						'existing_id' => (int) $same->id,
					)
				);
			}
		}

		return null;
	}

	/**
	 * Saved templates, newest first.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_templates( $input ) {
		$input  = (array) $input;
		$limit  = AbilityResult::limit( $input );
		$offset = AbilityResult::offset( $input );

		$query = self::library();

		$search = isset( $input['search'] ) ? trim( sanitize_text_field( (string) $input['search'] ) ) : '';
		if ( '' !== $search ) {
			$query->where( 'name', 'LIKE', '%' . $GLOBALS['wpdb']->esc_like( $search ) . '%' );
		}

		$total = (int) ( clone $query )->count();
		$rows  = $query->orderBy( 'created_at', 'desc' )->skip( $offset )->take( $limit )->get();

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::shape( $row );
		}

		return AbilityResult::collection( $items, $total, $limit, $offset );
	}

	/**
	 * One saved template with the text of its message.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_template( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$template = self::library()->where( 'id', (int) $input['id'] )->first();
		if ( ! $template ) {
			return AbilityResult::not_found( __( 'Template not found.', 'doublescale' ) );
		}

		$out     = self::shape( $template );
		$summary = self::summarise_body( (string) $template->body );

		// Cut by length, not run through the plain-text helper: the point is to
		// give back the HTML with its links and merge tags intact.
		$out['text_html']      = mb_substr( $summary['text'], 0, self::MAX_TEXT_CHARS );
		$out['text_truncated'] = mb_strlen( $summary['text'] ) > self::MAX_TEXT_CHARS;
		$out['block_types']    = $summary['block_types'];

		return $out;
	}

	/**
	 * Save a new template.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_template( $input ) {
		$input = (array) $input;

		$missing = AbilityInput::required( $input, array( 'name', 'body' ) );
		if ( $missing ) {
			return $missing;
		}

		$name = trim( sanitize_text_field( (string) $input['name'] ) );
		if ( '' === $name || mb_strlen( $name ) > 190 ) {
			return self::bad( 'name', __( 'must be between 1 and 190 characters.', 'doublescale' ) );
		}

		$subject = trim( sanitize_text_field( (string) ( $input['subject'] ?? '' ) ) );
		if ( mb_strlen( $subject ) > 255 ) {
			return self::bad( 'subject', __( 'is too long (maximum 255 characters).', 'doublescale' ) );
		}

		$preview = trim( sanitize_text_field( (string) ( $input['preview_text'] ?? '' ) ) );
		if ( mb_strlen( $preview ) > 255 ) {
			return self::bad( 'preview_text', __( 'is too long (maximum 255 characters).', 'doublescale' ) );
		}

		// Sized before cleaning, so a huge body is refused without paying to clean it.
		if ( mb_strlen( (string) $input['body'] ) > self::MAX_BODY_CHARS ) {
			return self::bad( 'body', __( 'is too long.', 'doublescale' ) );
		}

		$html = trim( SafeHtml::clean( (string) $input['body'] ) );
		if ( '' === $html ) {
			return self::bad( 'body', __( 'must not be empty.', 'doublescale' ) );
		}

		$same = self::same_name( $name );
		if ( $same ) {
			return $same;
		}

		$throttled = DraftThrottle::take();
		if ( $throttled ) {
			return $throttled;
		}

		$template = TemplateModel::create(
			array(
				'name'     => $name,
				'type'     => CampaignChannel::STR_EMAIL,
				'body'     => BuilderDocument::from_html( $html ),
				'settings' => array(
					'subject'      => $subject,
					'preview_text' => $preview,
				),
				// Visible in the picker: that is what makes it a saved template.
				'hidden'   => 0,
			)
		);

		if ( ! $template || (int) $template->id < 1 ) {
			return new \WP_Error( 'doublescale_template_not_saved', __( 'The template could not be saved.', 'doublescale' ), array( 'status' => 500 ) );
		}

		$out            = self::shape( $template );
		$out['created'] = true;

		return $out;
	}

	/**
	 * Templates in the picker: email, not hidden.
	 *
	 * @since 1.0.0
	 *
	 * @return \DoubleScale\Vendor\Illuminate\Database\Eloquent\Builder
	 */
	private static function library() {
		return TemplateModel::query()
			->where( 'type', CampaignChannel::CHANNEL_EMAIL )
			->where( 'hidden', 0 );
	}

	/**
	 * A template as the caller sees it, without its body.
	 *
	 * @since 1.0.0
	 *
	 * @param object $template Template.
	 * @return array<string, mixed>
	 */
	private static function shape( $template ): array {
		$settings = is_array( $template->settings ) ? $template->settings : array();

		return array(
			'id'           => (int) $template->id,
			'name'         => (string) $template->name,
			'subject'      => (string) ( $settings['subject'] ?? '' ),
			'preview_text' => (string) ( $settings['preview_text'] ?? '' ),
			'created_by'   => $template->created_by ? (int) $template->created_by : null,
			'created_at'   => $template->created_at ? (string) $template->created_at : null,
		);
	}

	/**
	 * The readable text of a template body, and the kinds of block it holds.
	 *
	 * A body saved by the builder is a document of sections, columns and
	 * blocks; one saved as plain HTML is returned as it is.
	 *
	 * @since 1.0.0
	 *
	 * @param string $body Stored body.
	 * @return array{text: string, block_types: array<int, string>}
	 */
	public static function summarise_body( string $body ): array {
		$document = json_decode( $body, true );

		if ( ! is_array( $document ) || 'builder' !== ( $document['type'] ?? '' ) ) {
			return array(
				'text'        => $body,
				'block_types' => array(),
			);
		}

		$text  = array();
		$types = array();

		$sections = isset( $document['value']['sections'] ) && is_array( $document['value']['sections'] ) ? $document['value']['sections'] : array();

		foreach ( $sections as $section ) {
			$columns = isset( $section['columns'] ) && is_array( $section['columns'] ) ? $section['columns'] : array();

			foreach ( $columns as $column ) {
				$blocks = isset( $column['blocks'] ) && is_array( $column['blocks'] ) ? $column['blocks'] : array();

				foreach ( $blocks as $block ) {
					$type    = (string) ( $block['type'] ?? '' );
					$types[] = $type;

					if ( 'text' === $type && isset( $block['props']['content'] ) ) {
						$text[] = (string) $block['props']['content'];
					}
				}
			}
		}

		return array(
			'text'        => implode( "\n", $text ),
			'block_types' => $types,
		);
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
