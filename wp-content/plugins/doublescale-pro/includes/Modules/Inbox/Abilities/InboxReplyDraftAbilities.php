<?php
/**
 * Reply drafts for AI assistants.
 *
 * @package DoubleScale\Pro\Modules\Inbox
 */

namespace DoubleScale\Pro\Modules\Inbox\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Pro\Modules\Inbox\Rest\Controllers\RestInboxController;

/**
 * Writes a reply to a message that came in, as TEXT for a person to review.
 *
 * Nothing is saved and nothing is sent: the product has no store for reply
 * drafts, so the text is returned to the assistant, which shows it to the user.
 * The user sends it from the inbox. The same visibility rule as the inbox
 * applies: a message the caller cannot see answers like a missing one.
 */
final class InboxReplyDraftAbilities {

	private const MAX_SMS      = 1600;
	private const MAX_EMAIL    = 20000;
	private const MAX_SUBJECT  = 255;

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'doublescale/draft-conversation-reply' => array(
				'module_slug'      => 'inbox',
				'label'            => __( 'Draft a reply to a message', 'doublescale' ),
				'description'      => __( 'Check a reply to a message that came in and return its text as a DRAFT for the user to review. Nothing is saved and nothing is sent: the user copies or sends it from the inbox. Give the text and, for email, an optional subject. Plain text for SMS and WhatsApp; email may carry simple HTML. Tell the user it is a draft that was not sent.', 'doublescale' ),
				'category'         => AbilityCategories::CONTACTS,
				'permission'       => array( RestInboxController::class, 'can_read_inbox' ),
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array(
							'type'        => 'integer',
							'description' => 'Message id from list-inbox-conversations.',
						),
						'text'    => array(
							'type'        => 'string',
							'description' => 'The reply text.',
						),
						'subject' => array(
							'type'        => 'string',
							'description' => 'Email subject. Ignored for SMS and WhatsApp.',
						),
					),
					'required'   => array( 'id', 'text' ),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'      => true,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
				'execute_callback' => array( self::class, 'draft_reply' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function draft_reply( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::first_error(
			array(
				AbilityInput::required( $input, array( 'id', 'text' ) ),
				AbilityInput::id( $input['id'] ?? null, 'id' ),
			)
		);
		if ( $invalid ) {
			return $invalid;
		}

		$message = RestInboxController::scoped_query( get_current_user_id() )->with( 'contact' )->where( 'id', (int) $input['id'] )->first();
		$contact = $message ? InboxAbilities::contact_of( $message ) : null;
		if ( ! $message || ( ! $contact && ! InboxAbilities::reads_unmatched() ) ) {
			return AbilityResult::not_found( AbilityResult::HIDDEN_RECORD );
		}

		$channel = 'email_received' === (string) $message->activity_type ? 'email' : ( str_starts_with( (string) $message->activity_type, 'sms_' ) ? 'sms' : ( str_starts_with( (string) $message->activity_type, 'whatsapp_' ) ? 'whatsapp' : '' ) );
		if ( '' === $channel ) {
			return new \WP_Error( 'doublescale_reply_not_supported', __( 'Replies can be drafted only to email, SMS and WhatsApp messages.', 'doublescale' ), array( 'status' => 400 ) );
		}

		$text = (string) $input['text'];
		if ( 'email' === $channel ) {
			$text = trim( wp_kses_post( $text ) );
			$max  = self::MAX_EMAIL;
		} else {
			$text = trim( wp_strip_all_tags( $text ) );
			$max  = self::MAX_SMS;
		}

		if ( '' === $text ) {
			return new \WP_Error( 'doublescale_invalid_field', __( 'text must not be empty.', 'doublescale' ), array( 'status' => 400, 'field' => 'text' ) );
		}
		if ( mb_strlen( $text ) > $max ) {
			return new \WP_Error( 'doublescale_invalid_field', sprintf( /* translators: %d: maximum characters. */ __( 'text is too long (maximum %d characters).', 'doublescale' ), $max ), array( 'status' => 400, 'field' => 'text' ) );
		}

		$subject = '';
		if ( 'email' === $channel ) {
			$subject = trim( sanitize_text_field( (string) ( $input['subject'] ?? '' ) ) );
			if ( mb_strlen( $subject ) > self::MAX_SUBJECT ) {
				return new \WP_Error( 'doublescale_invalid_field', __( 'subject is too long (maximum 255 characters).', 'doublescale' ), array( 'status' => 400, 'field' => 'subject' ) );
			}
		}


		return array(
			'draft'      => true,
			'sent'       => false,
			'saved'      => false,
			'message_id' => (int) $message->id,
			'channel'    => $channel,
			'to'         => self::recipient( $message, $contact ),
			'subject'    => $subject,
			'text'       => $text,
			'note'       => __( 'This is a draft only. Nothing was saved or sent. Show the text to the user and let them send it from the inbox.', 'doublescale' ),
		);
	}

	/**
	 * Who the reply is for: the contact's name, else the address or number the
	 * message came from.
	 *
	 * @since 1.11.2
	 *
	 * @param \DoubleScale\Modules\Activities\Models\ActivityModel   $message Message.
	 * @param \DoubleScale\Modules\Contacts\Models\ContactModel|null $contact Contact, when there is one.
	 * @return string
	 */
	private static function recipient( $message, $contact ): string {
		$name = $contact ? trim( (string) $contact->first_name . ' ' . (string) $contact->last_name ) : '';
		if ( '' !== $name ) {
			return $name;
		}

		$data = is_array( $message->data ) ? $message->data : array();

		return (string) ( $data['from_email'] ?? $data['from'] ?? ( $contact->email ?? '' ) );
	}
}
