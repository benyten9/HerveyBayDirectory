<?php
/**
 * IMAP Client
 * Thin wrapper around php-imap2 (javanile/php-imap2) for email polling.
 * Supports both basic login and OAuth (XOAUTH2) authentication.
 * No ext-imap required — php-imap2 is pure PHP, but falls back to native
 * ext-imap automatically for non-OAuth connections when the extension is present.
 *
 * @since 1.0.0
 * @package DoubleScale\Pro
 */

namespace DoubleScale\Modules\Tracking;

defined( 'ABSPATH' ) || exit;

/**
 * ImapClient class
 *
 * Connects to an IMAP mailbox, fetches unseen emails, and marks them as seen.
 * Used by EmailIncoming for polling-based email ingestion.
 */
class ImapClient {

	/**
	 * IMAP host
	 *
	 * @var string
	 */
	private $host;

	/**
	 * IMAP port
	 *
	 * @var int
	 */
	private $port;

	/**
	 * IMAP username
	 *
	 * @var string
	 */
	private $username;

	/**
	 * IMAP password (or OAuth access token when authentication is 'oauth')
	 *
	 * @var string
	 */
	private $password;

	/**
	 * Encryption type (ssl, tls, none)
	 *
	 * @var string
	 */
	private $encryption;

	/**
	 * Authentication type ('login' for basic auth, 'oauth' for XOAUTH2)
	 *
	 * @var string
	 */
	private $authentication;

	/**
	 * Whether to skip SSL certificate validation.
	 *
	 * Defaults to true for backward compatibility (many self-signed certs in use).
	 * Can be disabled via set_novalidate_cert(false) for stricter security.
	 *
	 * @var bool
	 */
	private $novalidate_cert = true;

	/**
	 * IMAP connection (php-imap2 Connection, native ext-imap resource, or IMAP\Connection)
	 *
	 * @var \Javanile\Imap2\Connection|\IMAP\Connection|resource|false
	 */
	private $connection = false;

	/**
	 * Folder currently selected on the connection (INBOX after connect()).
	 *
	 * @var string
	 */
	private $current_folder = 'INBOX';

	/**
	 * Constructor
	 *
	 * @param string $host           IMAP server hostname.
	 * @param int    $port           IMAP port (default 993).
	 * @param string $username       IMAP username/email.
	 * @param string $password       IMAP password or OAuth access token.
	 * @param string $encryption     Encryption type: ssl, tls, or none.
	 * @param string $authentication Authentication type: 'login' or 'oauth'.
	 */
	public function __construct( $host, $port = 993, $username = '', $password = '', $encryption = 'ssl', $authentication = 'login' ) {
		$this->host           = $host;
		$this->port           = $port;
		$this->username       = $username;
		$this->password       = $password;
		$this->encryption     = $encryption;
		$this->authentication = $authentication;
	}

	/**
	 * Set whether to skip SSL certificate validation.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $novalidate True to skip validation (less secure), false to enforce.
	 * @return $this
	 */
	public function set_novalidate_cert( $novalidate ) {
		$this->novalidate_cert = (bool) $novalidate;
		return $this;
	}

	/**
	 * Connect to the IMAP server
	 *
	 * @throws \RuntimeException If connection fails.
	 */
	public function connect() {
		$mailbox = $this->build_mailbox_string();
		$flags   = ( 'oauth' === $this->authentication ) ? OP_XOAUTH2 : 0;

		// Capture PHP warnings emitted by imap2_open (php-imap2 delegates to
		// native ext-imap when available, which reports errors as warnings).
		$captured_warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler(
			function ( $errno, $errstr ) use ( &$captured_warnings ) {
				$captured_warnings[] = $errstr;
				return true;
			}
		);

		// The bundled client resolves its connect/read timeout from PHP's
		// default_socket_timeout (usually 60s). A firewalled or dead host then
		// pins a PHP worker for a full minute on every scheduled poll. Cap it
		// for the duration of the open; 15s is generous for a healthy server.
		$timeout          = (int) apply_filters( 'doublescale_imap_connect_timeout', 15 );
		$previous_timeout = ini_get( 'default_socket_timeout' );
		if ( $timeout > 0 ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- scoped to the IMAP open below and restored.
			ini_set( 'default_socket_timeout', (string) $timeout );
		}

		try {
			$this->connection = $this->open_mailbox( $mailbox, $flags );
		} finally {
			if ( $timeout > 0 && false !== $previous_timeout ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky
				ini_set( 'default_socket_timeout', (string) $previous_timeout );
			}
			restore_error_handler();
		}

		if ( ! $this->connection ) {
			// Try imap2_errors() first, then fall back to captured PHP warnings.
			$errors = imap2_errors();

			if ( $errors && is_array( $errors ) ) {
				$error_message = implode( '; ', $errors );
			} elseif ( ! empty( $captured_warnings ) ) {
				// Clean up warning messages (remove function prefix for readability).
				$error_message = implode(
					'; ',
					array_map(
						function ( $w ) {
							// Strip "imap_open(): " or "imap2_open(): " prefix.
							return preg_replace( '/^imap2?_open\(\):\s*/i', '', $w );
						},
						$captured_warnings
					)
				);
			} else {
				$error_message = __( 'Unknown error — check server hostname, port, and encryption settings.', 'doublescale' );
			}

			throw new \RuntimeException(
				esc_html(
					sprintf(
					/* translators: %s: IMAP error message */
						__( 'Failed to connect to IMAP server: %s', 'doublescale' ),
						$error_message
					)
				)
			);
		}
	}

	/**
	 * Open an IMAP mailbox.
	 *
	 * php-imap2's imap2_open() delegates to ext-imap when it is installed.
	 * On PHP 8.1+ that returns an IMAP\Connection object, which imap2_check()
	 * and imap2_search() still treat as invalid (they test is_resource()).
	 * imap2_check() then fatals: invalidImapConnection() requires 3 arguments
	 * but Mailbox::check() only passes 2. Use the pure-PHP client instead.
	 *
	 * @param string $mailbox Mailbox string.
	 * @param int    $flags   imap2_open flags.
	 * @return \Javanile\Imap2\Connection|\IMAP\Connection|resource|false
	 */
	private function open_mailbox( $mailbox, $flags ) {
		if ( class_exists( '\Javanile\Imap2\Connection' ) ) {
			return \Javanile\Imap2\Connection::open( $mailbox, $this->username, $this->password, $flags );
		}

		return imap2_open( $mailbox, $this->username, $this->password, $flags );
	}

	/**
	 * Whether the handle is native ext-imap (resource or PHP 8 IMAP\Connection).
	 *
	 * @return bool
	 */
	private function is_native_imap_connection() {
		if ( ! $this->connection ) {
			return false;
		}

		if ( is_resource( $this->connection ) ) {
			return 'imap' === get_resource_type( $this->connection );
		}

		return is_object( $this->connection ) && 'IMAP\Connection' === get_class( $this->connection );
	}

	/**
	 * Build the IMAP server reference string (without folder).
	 *
	 * @return string Server string like {imap.gmail.com:993/imap/ssl}
	 */
	private function build_server_string() {
		$flags = '/imap';

		switch ( $this->encryption ) {
			case 'ssl':
				$flags .= '/ssl';
				break;
			case 'tls':
				$flags .= '/tls';
				break;
			case 'none':
			default:
				$flags .= '/notls';
				break;
		}

		if ( $this->novalidate_cert ) {
			$flags .= '/novalidate-cert';
		}

		return '{' . $this->host . ':' . $this->port . $flags . '}';
	}

	/**
	 * Build the IMAP mailbox connection string
	 *
	 * @return string Mailbox string like {imap.gmail.com:993/imap/ssl}INBOX
	 */
	private function build_mailbox_string() {
		return $this->build_server_string() . 'INBOX';
	}

	/**
	 * Switch to a different mailbox folder on the existing connection.
	 *
	 * @since 1.0.0
	 *
	 * @param string $folder Folder name (e.g. '[Gmail]/Sent Mail', 'Sent Items').
	 * @return bool True on success, false on failure.
	 */
	public function open_folder( $folder ) {
		if ( ! $this->connection ) {
			return false;
		}

		$mailbox = $this->build_server_string() . $folder;

		// Suppress warnings — imap2_reopen emits them on invalid folder names.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler( '__return_true' );
		$result = imap2_reopen( $this->connection, $mailbox );
		restore_error_handler();

		if ( $result ) {
			$this->current_folder = (string) $folder;
		}

		return (bool) $result;
	}

	/**
	 * List available mailbox folders.
	 *
	 * @since 1.0.0
	 *
	 * @return array Array of folder name strings, or empty array on failure.
	 */
	public function list_folders() {
		if ( ! $this->connection ) {
			return array();
		}

		$server  = $this->build_server_string();
		$folders = imap2_list( $this->connection, $server, '*' );

		if ( ! $folders || ! is_array( $folders ) ) {
			return array();
		}

		// Strip the server prefix to return clean folder names.
		return array_map(
			function ( $folder ) use ( $server ) {
				return str_replace( $server, '', $folder );
			},
			$folders
		);
	}

	/**
	 * Decode a MIME-encoded header string
	 *
	 * Falls back to mb_decode_mimeheader() when the native imap_utf8() is unavailable.
	 *
	 * @param string $str MIME-encoded string.
	 * @return string Decoded string.
	 */
	private function decode_mime_header( $str ) {
		if ( function_exists( 'imap_utf8' ) ) {
			return imap_utf8( $str );
		}
		if ( function_exists( 'mb_decode_mimeheader' ) ) {
			return mb_decode_mimeheader( $str );
		}

		return $str;
	}

	/**
	 * Fetch unseen (unread) emails
	 *
	 * Processes up to $limit emails per call to avoid PHP timeouts
	 * when the mailbox contains many unread messages.
	 *
	 * When $since_date is given, the IMAP search is narrowed to unseen messages
	 * whose arrival date is on/after that date (`UNSEEN SINCE "d-M-Y"`). This
	 * lets a caller ignore the backlog of old unread mail that predates a
	 * mailbox's connection. NOTE: IMAP SINCE is date-only (one-day granularity)
	 * and filters on the server's internal/arrival date — for an exact
	 * timestamp boundary the caller should additionally compare each message's
	 * `date` to its cutoff.
	 *
	 * @param int         $limit      Maximum number of emails to fetch per batch. Default 20.
	 * @param string|null $since_date Optional date string parseable by strtotime
	 *                                (e.g. a mailbox `created_at`). Null = no date floor.
	 * @return array Array of normalized email data arrays.
	 */
	public function fetch_unseen( $limit = 20, $since_date = null, $with_body = true ) {
		if ( ! $this->connection ) {
			return array();
		}

		$msgnos = array();
		if ( null !== $since_date && '' !== (string) $since_date ) {
			$timestamp = strtotime( (string) $since_date );
			if ( false !== $timestamp ) {
				$msgnos = $this->search_since( 'UNSEEN', $timestamp );
			}
		}

		// Some IMAP servers (including Rackspace) return no hits for SINCE even
		// when unread mail exists. Fall back to a plain UNSEEN search; the caller
		// still applies the connect-time anchor in PHP.
		if ( empty( $msgnos ) ) {
			$msgnos = $this->search_msgnos( 'UNSEEN' );
		}

		if ( empty( $msgnos ) ) {
			return array();
		}

		rsort( $msgnos );
		$msgnos = array_slice( $msgnos, 0, $limit );

		$emails = array();
		foreach ( $msgnos as $msgno ) {
			$email = $this->parse_email( $msgno, $with_body );
			if ( $email ) {
				$emails[] = $email;
			}
		}

		return $emails;
	}

	/**
	 * Fetch recent emails regardless of seen/unseen status
	 *
	 * Searches for ALL emails since the given date. This catches emails
	 * that were marked as read by another client (e.g., Gmail web UI)
	 * before the poll could process them.
	 *
	 * Uses message numbers throughout due to php-imap2 UID bugs.
	 *
	 * @param string $since_date Date string parseable by strtotime (e.g., '-1 day').
	 * @param int    $limit      Maximum number of emails to fetch. Default 20.
	 * @return array Array of normalized email data arrays.
	 */
	public function fetch_recent( $since_date, $limit = 20, $with_body = true ) {
		if ( ! $this->connection ) {
			return array();
		}

		$msgnos    = array();
		$timestamp = strtotime( (string) $since_date );
		if ( false !== $timestamp ) {
			$msgnos = $this->search_since( '', $timestamp );
		}

		// If SINCE is unsupported, take the newest sequence numbers instead.
		if ( empty( $msgnos ) ) {
			$msgnos = $this->newest_msgnos( $limit );
		}

		if ( empty( $msgnos ) ) {
			return array();
		}

		rsort( $msgnos );
		$msgnos = array_slice( $msgnos, 0, $limit );

		$emails = array();
		foreach ( $msgnos as $msgno ) {
			$email = $this->parse_email( $msgno, $with_body );
			if ( $email ) {
				$emails[] = $email;
			}
		}

		return $emails;
	}

	/**
	 * IMAP SEARCH that tries quoted and unquoted SINCE dates.
	 *
	 * @param string $prefix    Optional prefix such as UNSEEN (empty = date only).
	 * @param int    $timestamp Unix timestamp for the date floor.
	 * @return int[] Message numbers.
	 */
	private function search_since( $prefix, $timestamp ) {
		$imap_date = gmdate( 'd-M-Y', (int) $timestamp );
		$base      = trim( $prefix . ' SINCE' );
		$msgnos    = $this->search_msgnos( $base . ' "' . $imap_date . '"' );
		if ( empty( $msgnos ) ) {
			$msgnos = $this->search_msgnos( $base . ' ' . $imap_date );
		}
		return $msgnos;
	}

	/**
	 * Run IMAP SEARCH and return message numbers (never false).
	 *
	 * @param string $criteria IMAP search criteria.
	 * @return int[]
	 */
	private function search_msgnos( $criteria ) {
		if ( ! $this->connection || '' === trim( (string) $criteria ) ) {
			return array();
		}

		if ( $this->is_native_imap_connection() && function_exists( 'imap_search' ) ) {
			$msgnos = imap_search( $this->connection, $criteria );
		} else {
			$msgnos = imap2_search( $this->connection, $criteria );
		}

		if ( ! $msgnos || ! is_array( $msgnos ) ) {
			return array();
		}

		return array_map( 'intval', $msgnos );
	}

	/**
	 * Newest message numbers in the open mailbox (sequence numbers, not UIDs).
	 *
	 * @param int $limit Max messages.
	 * @return int[]
	 */
	private function newest_msgnos( $limit ) {
		$n = $this->mailbox_message_count();
		if ( $n <= 0 ) {
			return array();
		}

		$limit = max( 1, (int) $limit );
		$start = max( 1, $n - $limit + 1 );
		$out   = array();
		for ( $i = $n; $i >= $start; $i-- ) {
			$out[] = $i;
		}
		return $out;
	}

	/**
	 * Total messages in the currently selected mailbox.
	 *
	 * @return int
	 */
	public function mailbox_message_count() {
		if ( ! $this->connection ) {
			return 0;
		}

		if ( $this->is_native_imap_connection() && function_exists( 'imap_num_msg' ) ) {
			$n = imap_num_msg( $this->connection );
			return false !== $n && null !== $n ? (int) $n : 0;
		}

		if ( function_exists( 'imap2_num_msg' ) ) {
			$n = imap2_num_msg( $this->connection );
			if ( false !== $n && null !== $n ) {
				return (int) $n;
			}
		}

		// Do not call imap2_check(): php-imap2 0.1.10 Mailbox::check() fatals on
		// an invalid handle (invalidImapConnection() called with 2 args, needs 3).

		return 0;
	}

	/**
	 * Lightweight INBOX stats for poll diagnostics.
	 *
	 * @return array{nmsgs:int,unseen:int}
	 */
	public function get_mailbox_status() {
		$unseen = $this->search_msgnos( 'UNSEEN' );
		return array(
			'nmsgs'  => $this->mailbox_message_count(),
			'unseen' => count( $unseen ),
		);
	}

	/**
	 * Cheap change detector for the selected folder.
	 *
	 * One IMAP STATUS round-trip (no SEARCH, no FETCH). UIDVALIDITY changes
	 * when the folder is rebuilt, UIDNEXT increments on every arrival, and
	 * MESSAGES catches deletions — so an identical fingerprint between two
	 * polls means nothing arrived and the poller can stop right there
	 * instead of re-downloading the newest N messages every minute.
	 *
	 * @return string|null Opaque fingerprint, or null when the server or the
	 *                     library cannot answer STATUS (caller must then poll
	 *                     the slow way).
	 */
	public function get_mailbox_fingerprint() {
		if ( ! $this->connection ) {
			return null;
		}

		$mailbox = $this->build_server_string() . $this->current_folder;
		// ext-imap values; php-imap2 defines the same. Fallback keeps this file
		// loadable when neither is present (the call below then returns false).
		$flags = ( defined( 'SA_MESSAGES' ) ? SA_MESSAGES : 1 )
			| ( defined( 'SA_UIDNEXT' ) ? SA_UIDNEXT : 8 )
			| ( defined( 'SA_UIDVALIDITY' ) ? SA_UIDVALIDITY : 16 );

		// Both implementations warn on servers that reject STATUS; that is a
		// "fingerprint unavailable" answer, not an error worth surfacing.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler( '__return_true' );
		try {
			if ( $this->is_native_imap_connection() && function_exists( 'imap_status' ) ) {
				$status = imap_status( $this->connection, $mailbox, $flags );
			} elseif ( function_exists( 'imap2_status' ) ) {
				$status = imap2_status( $this->connection, $mailbox, $flags );
			} else {
				$status = false;
			}
		} catch ( \Throwable $e ) {
			$status = false;
		} finally {
			restore_error_handler();
		}

		if ( ! is_object( $status ) || ! isset( $status->uidnext ) || (int) $status->uidnext <= 0 ) {
			return null;
		}

		return sprintf(
			'%s:%d:%d',
			isset( $status->uidvalidity ) ? (string) $status->uidvalidity : '0',
			(int) $status->uidnext,
			isset( $status->messages ) ? (int) $status->messages : -1
		);
	}

	/**
	 * Parse a single email by message number
	 *
	 * Uses message numbers throughout because php-imap2's FT_UID flag is
	 * broken for fetchbody/fetchstructure. Resolves the UID via imap2_uid()
	 * for the return value (needed by mark_as_seen).
	 *
	 * @param int $msgno IMAP message number.
	 * @return array|null Normalized email data or null on failure.
	 */
	private function parse_email( $msgno, $with_body = true ) {
		$header_info = imap2_headerinfo( $this->connection, $msgno );
		if ( ! $header_info ) {
			return null;
		}

		// Parse From.
		$from_email = '';
		$from_name  = '';
		if ( ! empty( $header_info->from ) ) {
			$from       = $header_info->from[0];
			$from_email = $from->mailbox . '@' . $from->host;
			$from_name  = isset( $from->personal ) ? $this->decode_mime_header( $from->personal ) : '';
		}

		if ( empty( $from_email ) ) {
			return null;
		}

		// Parse To (primary recipient).
		$to_email = '';
		if ( ! empty( $header_info->to ) ) {
			$to       = $header_info->to[0];
			$to_email = $to->mailbox . '@' . $to->host;
		}

		// Parse all To + CC recipients for sent-folder sync (catches CC'd contacts).
		$all_recipients = array();
		if ( ! empty( $header_info->to ) ) {
			foreach ( $header_info->to as $recipient ) {
				if ( ! empty( $recipient->mailbox ) && ! empty( $recipient->host ) ) {
					$all_recipients[] = $recipient->mailbox . '@' . $recipient->host;
				}
			}
		}
		if ( ! empty( $header_info->cc ) ) {
			foreach ( $header_info->cc as $recipient ) {
				if ( ! empty( $recipient->mailbox ) && ! empty( $recipient->host ) ) {
					$all_recipients[] = $recipient->mailbox . '@' . $recipient->host;
				}
			}
		}

		// Parse Subject.
		$subject = isset( $header_info->subject ) ? $this->decode_mime_header( $header_info->subject ) : '';

		// Parse Message-ID and In-Reply-To from raw headers, read without
		// marking the message as read ({@see fetch_raw_header()}).
		$raw_header  = $this->fetch_raw_header( $msgno );
		$message_id  = '';
		$in_reply_to = '';

		if ( preg_match( '/^Message-ID:\s*(.+)$/mi', $raw_header, $m ) ) {
			$message_id = trim( $m[1] );
		}
		if ( preg_match( '/^In-Reply-To:\s*(.+)$/mi', $raw_header, $m ) ) {
			$in_reply_to = trim( $m[1] );
		}

		// Detect CRM-originated emails via the X-Plugin-Sent stamp.
		$crm_sent = (bool) preg_match( '/^X-Plugin-Sent:\s*/mi', $raw_header );

		// Resolve UID from message number (for mark_as_seen and deduplication).
		$uid = imap2_uid( $this->connection, $msgno );

		// Fallback: generate Message-ID if not present.
		// Use extra entropy (msgno + date) when imap2_uid returns false to
		// avoid collisions for same-sender, same-subject emails.
		if ( empty( $message_id ) ) {
			$header_date = isset( $header_info->date ) ? $header_info->date : '';
			$entropy     = ( false !== $uid ) ? $uid : ( $msgno . $header_date );
			$message_id  = '<imap-' . md5( $entropy . $from_email . $subject ) . '@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>';
		}

		// Parse date.
		$date = isset( $header_info->date ) ? $header_info->date : '';

		// Body and attachments are the expensive part (full MIME download and
		// decode). Callers that first check whether the message is already
		// ingested pass $with_body = false and call load_body() only for the
		// few that are new.
		$body        = '';
		$attachments = array();
		if ( $with_body ) {
			// Use message number — php-imap2's fetchbody does not work with FT_UID.
			$body = $this->get_email_body( $msgno );
			// Separate structure walk so the body extraction stays single-purpose.
			$attachments = $this->get_email_attachments( $msgno );
		}

		return array(
			'msgno'          => (int) $msgno,
			'body_loaded'    => (bool) $with_body,
			'uid'            => $uid,
			'from_email'     => $from_email,
			'from_name'      => $from_name,
			'to_email'       => $to_email,
			'all_recipients' => $all_recipients,
			'subject'        => $subject,
			'body'           => $body,
			'message_id'     => $message_id,
			'in_reply_to'    => $in_reply_to,
			'date'           => $date,
			'crm_sent'       => $crm_sent,
			'attachments'    => $attachments,
		);
	}

	/**
	 * Fill in body and attachments for an email returned with $with_body = false.
	 *
	 * Idempotent: an email that already carries its body is returned as-is.
	 *
	 * @param array $email Normalized email from fetch_unseen()/fetch_recent().
	 * @return array Same email with 'body' and 'attachments' populated.
	 */
	public function load_body( array $email ) {
		if ( ! empty( $email['body_loaded'] ) || empty( $email['msgno'] ) || ! $this->connection ) {
			return $email;
		}

		$msgno                = (int) $email['msgno'];
		$email['body']        = $this->get_email_body( $msgno );
		$email['attachments'] = $this->get_email_attachments( $msgno );
		$email['body_loaded'] = true;

		return $email;
	}

	/**
	 * Get email body content
	 *
	 * Recursively walks the MIME structure to find text/html or text/plain parts.
	 * Prefers HTML, falls back to plain text.
	 *
	 * Uses message number (not UID) because php-imap2's fetchbody does not
	 * work correctly with FT_UID flag. Read with {@see self::fetch_part()},
	 * which never marks the message as read.
	 *
	 * @param int $msgno IMAP message number.
	 * @return string Email body content.
	 */
	private function get_email_body( $msgno ) {
		$structure = imap2_fetchstructure( $this->connection, $msgno );

		if ( ! $structure ) {
			return '';
		}

		// Simple (non-multipart) message.
		if ( empty( $structure->parts ) ) {
			$body = $this->fetch_part( $msgno, '1' );
			return $this->decode_body( $body, $structure->encoding ?? 0 );
		}

		// Multipart message — recursively find HTML or plain text part.
		$html_body  = '';
		$plain_body = '';

		$this->walk_parts( $msgno, $structure->parts, '', $html_body, $plain_body );

		// Prefer HTML body, fall back to plain text.
		return ! empty( $html_body ) ? $html_body : nl2br( esc_html( $plain_body ) );
	}

	/**
	 * A message's raw header block, read without marking the message as read.
	 *
	 * The php-imap2 imap2_fetchheader() sends a plain `BODY[HEADER]`, which sets
	 * the \Seen flag: every message the inbox sync looked at showed as read in
	 * the customer's own Gmail. ext-imap's imap_fetchheader() peeks; php-imap2
	 * goes through {@see fetch_part()}, which asks for `BODY.PEEK[HEADER]`.
	 *
	 * @param int $msgno IMAP message number.
	 * @return string The raw headers, or '' when they can't be peeked.
	 */
	private function fetch_raw_header( $msgno ) {
		if ( ! $this->connection ) {
			return '';
		}

		if ( $this->is_native_imap_connection() && function_exists( 'imap_fetchheader' ) ) {
			$header = imap_fetchheader( $this->connection, (int) $msgno );
			return is_string( $header ) ? $header : '';
		}

		$header = $this->fetch_part( $msgno, 'HEADER' );
		return is_string( $header ) ? $header : '';
	}

	/**
	 * One part of a message, read without marking the message as read.
	 *
	 * Downloading a body with a plain IMAP `BODY[...]` sets the message's
	 * \Seen flag on the server: a customer's own Gmail or Outlook inbox would
	 * show mail as read before they opened it. ext-imap honours FT_PEEK;
	 * php-imap2 ignores it (its fetchBody() always sends `BODY[...]`), so its
	 * client is asked for `BODY.PEEK[...]` directly. The server's answer is
	 * keyed `BODY[...]` as usual, so the part is read from `bodypart`.
	 *
	 * Never falls back to a fetch that marks the message read: a part that
	 * can't be peeked comes back empty.
	 *
	 * @param int    $msgno   IMAP message number.
	 * @param string $section MIME section, e.g. "1" or "1.2".
	 * @return string|false The part's raw content, or false.
	 */
	private function fetch_part( $msgno, $section ) {
		if ( ! $this->connection ) {
			return false;
		}

		if ( $this->is_native_imap_connection() && function_exists( 'imap_fetchbody' ) ) {
			return imap_fetchbody( $this->connection, (int) $msgno, (string) $section, FT_PEEK );
		}

		if ( is_object( $this->connection ) && method_exists( $this->connection, 'getClient' ) && method_exists( $this->connection, 'getMailboxName' ) ) {
			$client = $this->connection->getClient();
			if ( ! is_object( $client ) || ! method_exists( $client, 'fetch' ) ) {
				return false;
			}
			$messages = $client->fetch( $this->connection->getMailboxName(), (int) $msgno, false, array( 'BODY.PEEK[' . $section . ']' ) );
			if ( is_array( $messages ) && isset( $messages[ $msgno ] ) && is_object( $messages[ $msgno ] ) ) {
				$parts = isset( $messages[ $msgno ]->bodypart ) && is_array( $messages[ $msgno ]->bodypart ) ? $messages[ $msgno ]->bodypart : array();
				if ( isset( $parts[ $section ] ) ) {
					return (string) $parts[ $section ];
				}
			}
			return false;
		}

		return false;
	}

	/**
	 * Recursively walk MIME parts to extract text content
	 *
	 * Handles arbitrarily nested multipart structures (e.g.,
	 * multipart/mixed → multipart/alternative → text/html).
	 *
	 * @param int    $msgno       IMAP message number.
	 * @param array  $parts       Array of MIME part objects.
	 * @param string $prefix      Section prefix for nested parts (e.g., "1" for sub-parts of part 1).
	 * @param string &$html_body  Collected HTML body (by reference).
	 * @param string &$plain_body Collected plain text body (by reference).
	 */
	private function walk_parts( $msgno, $parts, $prefix, &$html_body, &$plain_body ) {
		foreach ( $parts as $index => $part ) {
			$section = $prefix ? $prefix . '.' . ( $index + 1 ) : (string) ( $index + 1 );
			$type    = $part->type ?? 0; // 0 = TEXT, 1 = MULTIPART
			$subtype = strtoupper( $part->subtype ?? '' );

			if ( 1 === $type && ! empty( $part->parts ) ) {
				// Multipart container — recurse into sub-parts.
				$this->walk_parts( $msgno, $part->parts, $section, $html_body, $plain_body );
				continue;
			}

			// Only interested in text parts.
			if ( 0 !== $type ) {
				continue;
			}

			$body    = $this->fetch_part( $msgno, $section );
			$decoded = $this->decode_body( $body, $part->encoding ?? 0 );

			if ( 'HTML' === $subtype && empty( $html_body ) ) {
				$html_body = $decoded;
			} elseif ( 'PLAIN' === $subtype && empty( $plain_body ) ) {
				$plain_body = $decoded;
			}
		}
	}

	/**
	 * Decode email body based on encoding
	 *
	 * @param string $body     Encoded body content.
	 * @param int    $encoding IMAP encoding constant.
	 * @return string Decoded body.
	 */
	private function decode_body( $body, $encoding ) {
		switch ( $encoding ) {
			case 3: // BASE64
				$decoded = base64_decode( $body ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				return false !== $decoded ? $decoded : $body;
			case 4: // QUOTED-PRINTABLE
				return quoted_printable_decode( $body );
			default:
				return $body;
		}
	}

	/**
	 * Extract file attachments from a message.
	 *
	 * Walks the MIME structure (same section-numbering scheme as
	 * {@see walk_parts()}) and returns every part that is an attachment — either by
	 * Content-Disposition (`attachment`/`inline`) or by carrying a filename in its
	 * (d)parameters. Each part's bytes are fetched and decoded via the existing
	 * {@see decode_body()}. Parts larger than the WordPress max upload size are
	 * skipped so a single oversized message can't exhaust memory during a poll.
	 *
	 * @param int $msgno IMAP message number.
	 * @return array<int, array{filename:string, mime:string, content:string, content_id:string}>
	 */
	private function get_email_attachments( $msgno ) {
		$structure = imap2_fetchstructure( $this->connection, $msgno );
		if ( ! $structure || empty( $structure->parts ) ) {
			return array();
		}

		$attachments = array();
		$max_size    = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0;
		$this->collect_attachment_parts( $msgno, $structure->parts, '', $attachments, $max_size );
		return $attachments;
	}

	/**
	 * Recursively gather attachment parts. Mirrors {@see walk_parts()}'s section
	 * numbering so nested multipart containers resolve to the right fetch section.
	 *
	 * @param int    $msgno        IMAP message number.
	 * @param array  $parts        MIME part objects.
	 * @param string $prefix       Section prefix for nested parts.
	 * @param array  $attachments  Collected attachments (by reference).
	 * @param int    $max_size     Per-file byte cap (0 = no cap).
	 * @return void
	 */
	private function collect_attachment_parts( $msgno, $parts, $prefix, &$attachments, $max_size ) {
		foreach ( $parts as $index => $part ) {
			$section = $prefix ? $prefix . '.' . ( $index + 1 ) : (string) ( $index + 1 );

			// Recurse into multipart containers.
			if ( 1 === ( $part->type ?? 0 ) && ! empty( $part->parts ) ) {
				$this->collect_attachment_parts( $msgno, $part->parts, $section, $attachments, $max_size );
				continue;
			}

			$filename = $this->part_filename( $part );
			if ( '' === $filename && ! $this->part_is_attachment_disposition( $part ) ) {
				continue;
			}

			// Skip parts whose declared size exceeds the cap to protect the poll.
			$bytes = isset( $part->bytes ) ? (int) $part->bytes : 0;
			if ( $max_size > 0 && $bytes > $max_size ) {
				continue;
			}

			$raw     = $this->fetch_part( $msgno, $section );
			$content = $this->decode_body( $raw, $part->encoding ?? 0 );
			if ( '' === $content ) {
				continue;
			}

			$primary = $this->mime_primary_type_word( $part->type ?? 7 );
			$subtype = strtolower( (string) ( $part->subtype ?? 'octet-stream' ) );

			$attachments[] = array(
				'filename'   => '' !== $filename ? $filename : 'attachment',
				'mime'       => $primary . '/' . $subtype,
				'content'    => $content,
				// Content-ID for inline images (`<img src="cid:...">`). Stored so
				// the support pipeline can rewrite cid: refs in the body to the
				// served attachment URL. Empty for ordinary (non-inline) parts.
				'content_id' => $this->part_content_id( $part ),
			);
		}
	}

	/**
	 * Resolve a MIME part's Content-ID (the value an inline `<img src="cid:…">`
	 * references), with the surrounding angle brackets stripped. '' when the part
	 * has no Content-ID.
	 *
	 * @param object $part MIME part object.
	 * @return string
	 */
	private function part_content_id( $part ) {
		if ( empty( $part->ifid ) || empty( $part->id ) ) {
			return '';
		}
		return trim( (string) $part->id, " <>\t\r\n" );
	}

	/**
	 * Resolve a MIME part's filename from its disposition parameters
	 * (`filename`) or content-type parameters (`name`), MIME-decoded. '' if none.
	 *
	 * @param object $part MIME part object.
	 * @return string
	 */
	private function part_filename( $part ) {
		$candidates = array();
		if ( ! empty( $part->ifdparameters ) && ! empty( $part->dparameters ) ) {
			$candidates = array_merge( $candidates, (array) $part->dparameters );
		}
		if ( ! empty( $part->ifparameters ) && ! empty( $part->parameters ) ) {
			$candidates = array_merge( $candidates, (array) $part->parameters );
		}
		foreach ( $candidates as $param ) {
			$attr = isset( $param->attribute ) ? strtolower( (string) $param->attribute ) : '';
			if ( ( 'filename' === $attr || 'name' === $attr ) && ! empty( $param->value ) ) {
				return sanitize_file_name( $this->decode_mime_header( (string) $param->value ) );
			}
		}
		return '';
	}

	/**
	 * Whether a part's Content-Disposition marks it as an attachment/inline file.
	 *
	 * @param object $part MIME part object.
	 * @return bool
	 */
	private function part_is_attachment_disposition( $part ) {
		if ( empty( $part->ifdisposition ) || empty( $part->disposition ) ) {
			return false;
		}
		return in_array( strtoupper( (string) $part->disposition ), array( 'ATTACHMENT', 'INLINE' ), true );
	}

	/**
	 * Map an IMAP primary type integer to its MIME type word.
	 *
	 * @param int $type IMAP type constant (0=text,1=multipart,2=message,3=application,4=audio,5=image,6=video,7=other).
	 * @return string
	 */
	private function mime_primary_type_word( $type ) {
		$map = array(
			0 => 'text',
			1 => 'multipart',
			2 => 'message',
			3 => 'application',
			4 => 'audio',
			5 => 'image',
			6 => 'video',
			7 => 'application',
		);
		return isset( $map[ (int) $type ] ) ? $map[ (int) $type ] : 'application';
	}

	/**
	 * Count unseen (unread) emails in the mailbox
	 *
	 * When $since_date is given, only unseen messages whose arrival date is
	 * on/after that date are counted (`UNSEEN SINCE "d-M-Y"`). This matters for
	 * accounts (e.g. Gmail) whose INBOX carries a large historical backlog of
	 * messages that were read on the web but never had their IMAP `\Seen` flag
	 * set — a raw UNSEEN count there can be thousands and is misleading, since
	 * the poller only ever ingests mail newer than the mailbox's connection
	 * date. Pass that connection date here for a count that reflects what will
	 * actually be processed.
	 *
	 * @param string|null $since_date Optional date string parseable by strtotime.
	 *                                Null = count all unseen (original behaviour).
	 * @return int Number of unseen emails.
	 */
	public function count_unseen( $since_date = null ) {
		if ( ! $this->connection ) {
			return 0;
		}

		if ( null !== $since_date && '' !== (string) $since_date ) {
			$timestamp = strtotime( (string) $since_date );
			if ( false !== $timestamp ) {
				return count( $this->search_since( 'UNSEEN', $timestamp ) );
			}
		}

		return count( $this->search_msgnos( 'UNSEEN' ) );
	}

	/**
	 * Mark an email as seen/read
	 *
	 * @param int $uid IMAP message UID.
	 * @return bool True on success.
	 */
	public function mark_as_seen( $uid ) {
		if ( ! $this->connection ) {
			return false;
		}

		return imap2_setflag_full( $this->connection, (string) $uid, '\\Seen', ST_UID );
	}

	/**
	 * Disconnect from the IMAP server
	 */
	public function disconnect() {
		if ( $this->connection ) {
			imap2_close( $this->connection );
			$this->connection = false;
		}
	}
}
