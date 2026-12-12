<?php
/**
 * Sms Individual Message Sender
 * Handles sending individual Sms messages to contacts
 *
 * @since 1.0.0
 * @package DoubleScale\Pro\Pro
 */

namespace DoubleScale\Pro\Modules\Inbox\IndividualMessaging;

use WP_Error;
use DoubleScale\Pro\Modules\Inbox\Abstracts\AbstractIndividualMessageSender;
use DoubleScale\Modules\Tracking\Models\CommunicationTrackingModel;
use DoubleScale\Modules\Tracking\Sms;
use DoubleScale\Core\Constants\CampaignChannel;
use DoubleScale\Core\Validators\PhoneValidator;
use DoubleScale\Modules\Contacts\Models\ContactModel;

/**
 * SmsIndividualSender class
 *
 * Concrete implementation for Sms individual message sending.
 * Extends abstract base class with Sms-specific validation and configuration.
 *
 * @since 1.0.0
 */
class SmsIndividualSender extends AbstractIndividualMessageSender {

	/**
	 * Words that already tell the reader how to opt out (same list as campaigns).
	 */
	const OPT_OUT_KEYWORDS = array( 'STOP', 'UNSUBSCRIBE', 'OPT OUT', 'OPTOUT' );

	/**
	 * Add the "Reply STOP to unsubscribe" line to the sent text, the way SMS
	 * campaigns do, unless the message already mentions how to opt out. The
	 * activity keeps the text as typed.
	 *
	 * @param string                     $message        Processed message.
	 * @param ContactModel               $contact        Contact.
	 * @param CommunicationTrackingModel $tracking_entry Tracking record.
	 * @return string
	 */
	protected function add_tracking_elements( $message, $contact, $tracking_entry ) {
		$message = parent::add_tracking_elements( $message, $contact, $tracking_entry );

		/**
		 * Whether a one-to-one SMS gets the opt-out line.
		 *
		 * @param bool         $add     Default true.
		 * @param ContactModel $contact Contact.
		 */
		if ( ! apply_filters( 'doublescale_individual_sms_opt_out_footer', true, $contact ) ) {
			return $message;
		}

		return self::with_opt_out_footer( (string) $message );
	}

	/**
	 * Append the opt-out line unless the text already has an opt-out keyword.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function with_opt_out_footer( $message ) {
		$upper = strtoupper( $message );
		foreach ( self::OPT_OUT_KEYWORDS as $keyword ) {
			if ( false !== strpos( $upper, $keyword ) ) {
				return $message;
			}
		}

		/** This filter is documented in Free AbstractCampaignProcessing::add_opt_out_footer(). */
		$footer = apply_filters( 'doublescale_message_opt_out_footer', __( 'Reply STOP to unsubscribe', 'doublescale' ), CampaignChannel::STR_SMS );

		return '' === (string) $footer ? $message : $message . "\n\n" . $footer;
	}

	/**
	 * Get channel type
	 *
	 * @since 1.0.0
	 *
	 * @return string Channel type
	 */
	protected function get_channel_type() {
		return CampaignChannel::STR_SMS;
	}

	/**
	 * Get activity type
	 *
	 * @since 1.0.0
	 *
	 * @return string Activity type
	 */
	protected function get_activity_type() {
		return 'sms_sent';
	}

	/**
	 * Get tracking mode
	 *
	 * @since 1.0.0
	 *
	 * @return int Tracking mode constant
	 */
	protected function get_tracking_mode() {
		return CommunicationTrackingModel::MODE_SMS;
	}

	/**
	 * Get tracking class
	 *
	 * @since 1.0.0
	 *
	 * @return string Tracking class name
	 */
	protected function get_tracking_class() {
		return Sms::class;
	}

	/**
	 * Validate recipient phone number
	 *
	 * @since 1.0.0
	 *
	 * @param string $recipient Phone number to validate
	 * @return true|WP_Error True if valid, WP_Error if invalid
	 */
	protected function validate_recipient( $recipient ) {
		// Validate using centralized utility
		$validation = PhoneValidator::validate( $recipient, 'individual_sms' );

		if ( ! $validation['valid'] ) {
			return new WP_Error(
				'invalid_phone',
				$validation['error'],
				array( 'status' => 400 )
			);
		}

		return true;
	}
}

