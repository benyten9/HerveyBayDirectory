<?php
/**
 * Process class.
 *
 * @since 1.0.0
 *
 * @package smtp
 * @subpackage mailer
 */

namespace DoubleScale\Modules\Smtp\Mailer\Provider;

defined( 'ABSPATH' ) || exit;

/**
 * Process class.
 *
 * @since 1.0.0
 */
abstract class Process {

	const SUCCEEDED = 'succeeded';
	const FAILED    = 'failed';

	/**
	 * Provider
	 *
	 * @since 1.0.0
	 *
	 * @var Provider
	 */
	protected $provider;

	/**
	 * PHPMailer.
	 *
	 * @since 1.0.0
	 *
	 * @var \PHPMailer\PHPMailer\PHPMailer
	 */
	protected $phpmailer;

	/**
	 * Connection id.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	protected $connection_id;

	/**
	 * connection.
	 *
	 * @since 1.0.0
	 *
	 * @var array
	 */
	protected $connection;

	/**
	 * Wp filesystem.
	 *
	 * @since 1.0.0
	 *
	 * @var \WP_Filesystem_Base
	 */
	protected $filesystem;

	/**
	 * @since 1.0.0
	 *
	 * @var array
	 */
	protected $headers = array();

	/**
	 * @since 1.0.0
	 *
	 * @var array
	 */
	protected $body = array();

	/**
	 * Return path.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	protected $return_path;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Provider                       $provider Provider.
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer.
	 * @param string                         $connection_id Connection id.
	 * @param array                          $connection Connection.
	 *
	 * @param array                          $connection Connection.
	 */
	public function __construct( $provider, $phpmailer, $connection_id, $connection ) {
		$this->provider      = $provider;
		$this->phpmailer     = $phpmailer;
		$this->connection    = $connection;
		$this->connection_id = $connection_id;

		// Set the filesystem.
		require_once ABSPATH . 'wp-admin/includes/file.php'; // We will probably need to load this file.
		global $wp_filesystem;
		WP_Filesystem(); // Initial WP file system.
		$this->filesystem = $wp_filesystem;

		$this->set_phpmailer();
	}

	/**
	 * Send email.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	abstract public function send();

	/**
	 * Set mail from phpmailer.
	 *
	 * @since 1.0.0
	 */
	public function set_phpmailer() {
		$this->phpmailer->XMailer = 'DoubleScale Pro SMTP ' . $this->provider->name;
		$this->set_headers( $this->phpmailer->getCustomHeaders() );
		// API providers build their own message from these headers, and the
		// Message-ID lives on its own PHPMailer property.
		if ( ! empty( $this->phpmailer->MessageID ) ) {
			$this->set_header( 'Message-ID', $this->phpmailer->MessageID );
		}
		$this->set_from( $this->get_from_email(), $this->get_from_name() );
		$this->set_recipients(
			array(
				'to'  => $this->phpmailer->getToAddresses(),
				'cc'  => $this->phpmailer->getCcAddresses(),
				'bcc' => $this->phpmailer->getBccAddresses(),
			)
		);
		$this->set_subject( $this->phpmailer->Subject );
		if ( $this->phpmailer->ContentType === 'text/plain' ) {
			$this->set_content( $this->phpmailer->Body );
		} else {
			$this->set_content(
				array(
					'text' => $this->phpmailer->AltBody,
					'html' => $this->phpmailer->Body,
				)
			);
		}
		$this->set_return_path( $this->phpmailer->From );
		$this->set_reply_to( $this->phpmailer->getReplyToAddresses() );
		$this->set_attachments( $this->phpmailer->getAttachments() );
	}

	/**
	 * Set the email custom headers.
	 *
	 * @since 1.0.0
	 *
	 * @param array $headers Custom headers.
	 */
	public function set_headers( $headers ) {
		foreach ( $headers as $header ) {
			$name  = isset( $header[0] ) ? $header[0] : false;
			$value = isset( $header[1] ) ? $header[1] : false;

			if ( empty( $name ) || empty( $value ) ) {
				continue;
			}

			$this->set_header( $name, $value );
		}
	}

	/**
	 * Set custom email header.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name
	 * @param string $value
	 */
	public function set_header( $name, $value ) {
		if ( 'Return-Path' === $name ) {
			$this->set_return_path( $value );
			return;
		}

		$name = sanitize_text_field( $name );

		$this->headers[ $name ] = $value;
	}

	/**
	 * Set the email from address.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email
	 * @param string $name
	 */
	abstract function set_from( $email, $name );

	/**
	 * Set the email recipients.
	 *
	 * @since 1.0.0
	 *
	 * @param array $recipients
	 */
	abstract function set_recipients( $recipients );

	/**
	 * Set the email subject.
	 *
	 * @since 1.0.0
	 *
	 * @param string $subject
	 */
	abstract function set_subject( $subject );

	/**
	 * Clean a subject line for an API body.
	 *
	 * Only line breaks and other control characters go (they would split the
	 * header); everything else is kept. `sanitize_text_field()` was used here
	 * before and deleted anything that looked like a tag or a %-escape, so
	 * "Order <today>" went out as "Order".
	 *
	 * @param string $subject Subject.
	 *
	 * @return string
	 */
	protected static function sanitize_subject( $subject ) {
		$subject = wp_check_invalid_utf8( (string) $subject, true );

		return trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $subject ) );
	}

	/**
	 * Set the email content.
	 *
	 * @since 1.0.0
	 *
	 * @param string|array $content
	 */
	abstract function set_content( $content );

	/**
	 * Set the email return path.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email
	 */
	protected function set_return_path( $email ) {
		$this->return_path = $email;
	}

	/**
	 * Set the email reply to.
	 *
	 * @since 1.0.0
	 *
	 * @param array $emails
	 */
	abstract function set_reply_to( $emails );

	/**
	 * Set the email attachments.
	 *
	 * @since 1.0.0
	 *
	 * @param array $attachments
	 */
	abstract function set_attachments( $attachments );

	/**
	 * Get the email body.
	 *
	 * @since 1.0.0
	 *
	 * @return string|array
	 */
	public function get_body() {

		return apply_filters( 'doublescale_smtp_mailer_get_body', $this->body, $this->provider );
	}

	/**
	 * Get the email headers.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_headers() {

		return apply_filters( 'doublescale_smtp_mailer_get_headers', $this->headers, $this->provider );
	}

	/**
	 * Get From email.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_from_email() {
		$connection_from_email = $this->connection['from_email'] ?? '';
		$from_email            = $this->phpmailer->From ?? $connection_from_email;

		// `force_from_email` is applied earlier in PHPMailer::send(); this
		// accessor just exposes the resolved value so providers can override
		// it via the filter below.

		return apply_filters( 'doublescale_smtp_mailer_get_from_email', $from_email, $this->provider );
	}

	/**
	 * Get From name.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_from_name() {
		$connection_from_name = $this->connection['from_name'] ?? '';
		$force_from_name      = $this->connection['force_from_name'] ?? false;
		$from_name            = $this->phpmailer->FromName ?? $connection_from_name;

		if ( $force_from_name && ! empty( $connection_from_name ) ) {
			$from_name = $connection_from_name;
		}

		return apply_filters( 'doublescale_smtp_mailer_get_from_name', $from_name, $this->provider );
	}

	/**
	 * Get email details.
	 *
	 * @since 1.0.0
	 */
	public function get_email_details() {
		$email_details = array(
			'from'        => $this->phpmailer->addrFormat( array( $this->get_from_email(), $this->get_from_name() ) ),
			'to'          => $this->addrs_format( $this->phpmailer->getToAddresses() ),
			'cc'          => $this->addrs_format( $this->phpmailer->getCcAddresses() ),
			'bcc'         => $this->addrs_format( $this->phpmailer->getBccAddresses() ),
			'reply_to'    => $this->addrs_format( $this->phpmailer->getReplyToAddresses() ),
			'subject'     => $this->phpmailer->Subject,
			'headers'     => $this->get_headers(),
			'plain'       => $this->phpmailer->AltBody,
			'html'        => $this->phpmailer->Body,
			'attachments' => array_map(
				function ( $attachment ) {
					return $attachment[1];
				},
				$this->phpmailer->getAttachments()
			),
		);

		return apply_filters( 'doublescale_smtp_mailer_get_email_details', $email_details, $this->provider );
	}

	/**
	 * Address format.
	 *
	 * @since 1.0.0
	 *
	 * @param array $addresses
	 *
	 * @return string
	 */
	public function addrs_format( $addresses ) {
		$addrs = array();

		foreach ( $addresses as $user ) {
			$email = isset( $user[0] ) ? $user[0] : false;

			if ( empty( $email ) ) {
				continue;
			}

			$addrs[] = $this->phpmailer->addrFormat( $user );
		}

		return implode( ',', $addrs );
	}

	/**
	 * Handle failed email.
	 *
	 * @since 1.0.0
	 *
	 * @param string $error Error message.\
	 * @param array  $email_data Email data.
	 * @return array
	 */
	public function handle_failed_email( $error, $email_data ) {
		do_action( 'doublescale_smtp_mailer_handle_failed_email', $error, $email_data );
	}

	/**
	 * Log connection process result
	 *
	 * @since 1.0.0
	 *
	 * @param array $result includes 'status' and 'details'.
	 * @return void
	 */
	public function log_result( $result ) {
		$email_details = $this->get_email_details();
		$subject       = $email_details['subject'];
		$body          = ! empty( $email_details['html'] ) ? $email_details['html'] : $email_details['plain'];
		$headers       = $email_details['headers'];
		$attachments   = $email_details['attachments'];
		$from          = $email_details['from'];
		$recipients    = array(
			'to'       => $email_details['to'],
			'cc'       => $email_details['cc'],
			'bcc'      => $email_details['bcc'],
			'reply_to' => $email_details['reply_to'],
		);
		$email_data    = array(
			'subject'     => $subject,
			'body'        => $body,
			'headers'     => $headers,
			'attachments' => $attachments,
			'from'        => $from,
			'recipients'  => $recipients,
			'status'      => $result['status'],
			'response'    => $result['response'],
		);

		if ( self::FAILED === $result['status'] ) {
			$this->handle_failed_email(
				$result['response'],
				array(
					'to'      => $email_details['to'],
					'subject' => $subject,
				)
			);
		}

		if ( apply_filters( 'doublescale_smtp_mailer_log_result', true, $email_data ) === false ) {
			return;
		}

		$email_log = doublescale_get_smtp_email_log();
		if ( $email_log ) {
			$email_log->handle( $subject, $body, $headers, $attachments, $from, $recipients, $result['status'], $this->provider->slug, $this->connection_id, $this->connection['account_id'], $result['response'] );
		}
	}
}
