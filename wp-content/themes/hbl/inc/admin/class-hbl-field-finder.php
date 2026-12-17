<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-hbl-admin-tool.php';

/**
 * Phone Finder and Website Finder — siblings of the Email Finder.
 *
 * One class, two configurations ("phone", "website"). Each lists published
 * listings whose meta field is empty and offers Auto Find (crawl the business
 * website / read Google Maps), a review step, and Save / Apply Selected.
 *
 *  - phone:   tel: links and Australian number patterns on the listing's website
 *             (home, /contact, /contact-us, /about); falls back to the Google Maps
 *             result for the business.
 *  - website: candidates from the listing's email domain and the Google Maps
 *             result; each candidate is opened and checked against the business
 *             name so a wrong match is flagged "unverified".
 */
class HBL_Field_Finder {

	/** @var HBL_Field_Finder[] */
	private static $instances = array();

	public static function boot( string $type ): self {
		if ( ! isset( self::$instances[ $type ] ) ) {
			self::$instances[ $type ] = new self( $type );
		}
		return self::$instances[ $type ];
	}

	private $type;
	private $slug;
	private $option_key;
	private $nonce_action;
	private $page_slug;
	private $label;

	private $http_error = array( 'message' => '', 'code' => '' );
	private $maps_error = array( 'message' => '', 'code' => '' );

	private function __construct( string $type ) {
		$this->type         = $type;
		$this->slug         = $type;
		$this->option_key   = "hbl_{$type}_finder_settings";
		$this->nonce_action = "hbl_{$type}_finder_nonce";
		$this->page_slug    = "hbl-{$type}-finder";
		$this->label        = 'phone' === $type ? 'Phone Finder' : 'Website Finder';

		add_action( 'admin_menu',            array( $this, 'add_admin_menu' ), 'phone' === $type ? 37 : 38 );
		add_action( 'admin_init',            array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		foreach ( array( 'count_missing', 'load_page', 'save_selected', 'auto_find' ) as $a ) {
			add_action( "wp_ajax_hbl_{$type}_{$a}", array( $this, "ajax_{$a}" ) );
		}
	}


	/* ── Menu / settings ─────────────────────────────────────────────── */

	public function add_admin_menu() {
		add_submenu_page( 'hbl-directorist-tools', $this->label, $this->label, 'manage_options', $this->page_slug, array( $this, 'render_page' ) );
	}

	public function enqueue_scripts( $hook ) {
		if ( 'directorist-tools_page_' . $this->page_slug !== $hook ) {
			return;
		}
		HBL_Admin_Tool::enqueue_assets();
		wp_enqueue_style( 'hbl-admin-font-poppins', 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap', array(), null );
		wp_enqueue_style( 'hbl-bulk-reassign', HBL_THEME_URI . '/inc/admin/css/bulk-reassign.css', array( 'hbl-admin-font-poppins' ), HBL_VERSION );
		wp_enqueue_style( 'hbl-place-id',      HBL_THEME_URI . '/inc/admin/css/place-id.css',      array( 'hbl-bulk-reassign' ), HBL_VERSION );
	}

	public function register_settings() {
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return;
		}
		register_setting( "hbl_{$this->type}_finder", $this->option_key, array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) ) );
	}

	private function defaults(): array {
		return 'phone' === $this->type
			? array( 'meta_key' => '_phone', 'website_key' => '_website', 'per_page' => 25 )
			: array( 'meta_key' => '_website', 'email_key' => '_email', 'per_page' => 25 );
	}

	private function get_settings(): array {
		return array_merge( $this->defaults(), (array) get_option( $this->option_key, array() ) );
	}

	public function sanitize_settings( $input ): array {
		$d   = $this->defaults();
		$out = array( 'per_page' => max( 10, min( 100, (int) ( $input['per_page'] ?? 25 ) ) ) );
		foreach ( $d as $k => $default ) {
			if ( 'per_page' !== $k ) {
				$out[ $k ] = sanitize_key( $input[ $k ] ?? $default ) ?: $default;
				// sanitize_key lowercases; meta keys here are lowercase, and it keeps leading underscores.
			}
		}
		return $out;
	}

	/** Settings fields shown on the page: key => label. */
	private function setting_fields(): array {
		return 'phone' === $this->type
			? array( 'meta_key' => 'Phone meta key', 'website_key' => 'Website meta key (read)' )
			: array( 'meta_key' => 'Website meta key', 'email_key' => 'Email meta key (read)' );
	}


	/* ── Queries ─────────────────────────────────────────────────────── */

	private function where_missing( string $search, string $meta_key ): array {
		global $wpdb;
		$sql  = "FROM {$wpdb->posts} p
		         LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
		         WHERE p.post_type = 'at_biz_dir' AND p.post_status = 'publish'
		           AND (pm.meta_value IS NULL OR TRIM(pm.meta_value) = '')";
		$args = array( $meta_key );
		if ( $search ) {
			$sql   .= ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		return array( $sql, $args );
	}

	private function count_page( string $search ): int {
		global $wpdb;
		$s = $this->get_settings();
		list( $sql, $args ) = $this->where_missing( $search, $s['meta_key'] );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(p.ID) $sql", $args ) );
	}

	private function get_page( int $page, int $per_page, string $search ): array {
		global $wpdb;
		$s = $this->get_settings();
		list( $sql, $args ) = $this->where_missing( $search, $s['meta_key'] );
		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title $sql ORDER BY p.post_title ASC LIMIT %d OFFSET %d", $args ) );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row->ID;
			if ( 'phone' === $this->type ) {
				$ctx = (string) get_post_meta( $id, $s['website_key'], true );
				$url = $ctx;
			} else {
				$ctx = (string) get_post_meta( $id, $s['email_key'], true );
				if ( '' === $ctx ) {
					$ctx = trim( implode( ', ', array_filter( array( get_post_meta( $id, '_city', true ), get_post_meta( $id, '_state', true ) ) ) ) );
				}
				$url = '';
			}
			$items[] = array(
				'id'          => $id,
				'title'       => $row->post_title,
				'context'     => $ctx,
				'context_url' => $url,
				'edit_url'    => get_edit_post_link( $id, 'raw' ) ?: '',
			);
		}
		return $items;
	}


	/* ── Normalisers ─────────────────────────────────────────────────── */

	/** Australian number → "04xx xxx xxx", "(0x) xxxx xxxx" or "1300 xxx xxx"; '' if not valid. */
	private function normalise_phone( string $raw ): string {
		$d = preg_replace( '/\D+/', '', $raw );
		if ( 0 === strpos( $d, '61' ) && strlen( $d ) === 11 ) {
			$d = '0' . substr( $d, 2 );
		}
		if ( preg_match( '/^(1300|1800)(\d{3})(\d{3})$/', $d, $m ) ) {
			return $m[1] . ' ' . $m[2] . ' ' . $m[3];
		}
		if ( preg_match( '/^(04\d{2})(\d{3})(\d{3})$/', $d, $m ) ) {
			return $m[1] . ' ' . $m[2] . ' ' . $m[3];
		}
		if ( preg_match( '/^(0[2378])(\d{4})(\d{4})$/', $d, $m ) ) {
			return '(' . $m[1] . ') ' . $m[2] . ' ' . $m[3];
		}
		return '';
	}

	private function normalise_website( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $raw ) ) {
			$raw = 'https://' . $raw;
		}
		$url = esc_url_raw( $raw );
		$p   = wp_parse_url( $url );
		if ( empty( $p['host'] ) || false === strpos( $p['host'], '.' ) ) {
			return '';
		}
		return $url;
	}


	/* ── AJAX ────────────────────────────────────────────────────────── */

	private function guard(): void {
		HBL_Admin_Tool::guard( $this->nonce_action );
	}

	public function ajax_count_missing(): void {
		$this->guard();
		HBL_Admin_Tool::run( function () {
			HBL_Admin_Tool::ok( array( 'count' => $this->count_page( '' ) ) );
		}, $this->label . ': count' );
	}

	public function ajax_load_page(): void {
		$this->guard();
		HBL_Admin_Tool::run( function () {
			$s        = $this->get_settings();
			$page     = max( 1, (int) ( $_POST['page'] ?? 1 ) );
			$search   = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );
			$per_page = (int) $s['per_page'];
			$total    = $this->count_page( $search );

			global $wpdb;
			if ( '' !== (string) $wpdb->last_error ) {
				error_log( '[HBL ' . $this->label . '] DB error: ' . $wpdb->last_error );
				HBL_Admin_Tool::fail( 'The database returned an error while loading listings. Details were written to the PHP error log.', 'db_error', 500 );
			}

			HBL_Admin_Tool::ok( array(
				'items'     => $this->get_page( $page, $per_page, $search ),
				'total'     => $total,
				'page'      => $page,
				'max_pages' => $total > 0 ? (int) ceil( $total / $per_page ) : 1,
				'per_page'  => $per_page,
			) );
		}, $this->label . ': load page' );
	}

	public function ajax_save_selected(): void {
		$this->guard();
		HBL_Admin_Tool::run( function () {
			$s     = $this->get_settings();
			$items = json_decode( wp_unslash( $_POST['items'] ?? '' ), true );

			if ( ! is_array( $items ) || empty( $items ) ) {
				HBL_Admin_Tool::fail( 'Nothing to save: no valid items were sent.', 'no_items' );
			}
			if ( count( $items ) > 500 ) {
				HBL_Admin_Tool::fail( 'Too many items in one save (max 500). Save in smaller batches.', 'too_many' );
			}

			$saved = 0; $saved_ids = array(); $failed_items = array();
			foreach ( $items as $item ) {
				$id  = (int) ( $item['listing_id'] ?? 0 );
				$raw = (string) ( $item['value'] ?? '' );
				if ( ! $id ) {
					$failed_items[] = array( 'listing_id' => 0, 'reason' => 'Missing listing ID.' );
					continue;
				}
				$value = 'phone' === $this->type ? $this->normalise_phone( $raw ) : $this->normalise_website( $raw );
				if ( '' === $value ) {
					$failed_items[] = array( 'listing_id' => $id, 'reason' => 'phone' === $this->type ? 'Not a valid Australian phone number.' : 'Not a valid website address.' );
					continue;
				}
				$post = get_post( $id );
				if ( ! $post || 'at_biz_dir' !== $post->post_type ) {
					$failed_items[] = array( 'listing_id' => $id, 'reason' => 'Listing no longer exists.' );
					continue;
				}
				$previous = (string) get_post_meta( $id, $s['meta_key'], true );
				$ok       = update_post_meta( $id, $s['meta_key'], $value );
				if ( false === $ok && $previous !== $value ) {
					$failed_items[] = array( 'listing_id' => $id, 'reason' => 'WordPress could not write the value.' );
					continue;
				}
				$saved++;
				$saved_ids[] = $id;
			}

			HBL_Admin_Tool::ok( array(
				'saved'        => $saved,
				'failed'       => count( $failed_items ),
				'failed_items' => $failed_items,
				'saved_ids'    => $saved_ids,
			) );
		}, $this->label . ': save' );
	}

	public function ajax_auto_find(): void {
		$this->guard();
		HBL_Admin_Tool::run( function () {
			$listing_id = (int) ( $_POST['listing_id'] ?? 0 );
			$post       = $listing_id ? get_post( $listing_id ) : null;
			if ( ! $post || 'at_biz_dir' !== $post->post_type ) {
				HBL_Admin_Tool::fail( 'That listing no longer exists. Reload the list.', 'not_found', 404 );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}

			$title   = get_the_title( $post );
			$address = implode( ', ', array_filter( array(
				get_post_meta( $listing_id, '_address', true ),
				get_post_meta( $listing_id, '_city',    true ),
				get_post_meta( $listing_id, '_state',   true ),
			) ) );

			if ( 'phone' === $this->type ) {
				$this->find_phone( $listing_id, $title, $address );
			} else {
				$this->find_website( $listing_id, $title, $address );
			}
		}, $this->label . ': auto find' );
	}

	private function find_phone( int $listing_id, string $title, string $address ): void {
		$s       = $this->get_settings();
		$website = trim( (string) get_post_meta( $listing_id, $s['website_key'], true ) );
		$tried   = '';

		if ( '' !== $website ) {
			$res = $this->crawl( $website, array( '', '/contact', '/contact-us', '/about', '/about-us' ), array( $this, 'extract_phones' ) );
			if ( ! empty( $res['items'] ) ) {
				$list = array_keys( $res['items'] );
				HBL_Admin_Tool::ok( array( 'value' => $list[0], 'candidates' => $list, 'source' => 'website', 'note' => 'Found on the business website.' ) );
			}
			$tried = $res['error'];
		}

		$body = $this->maps_body( $title, $address );
		if ( '' !== $body ) {
			$phones = $this->extract_phones( $body );
			if ( $phones ) {
				$list = array_keys( $phones );
				HBL_Admin_Tool::ok( array( 'value' => $list[0], 'candidates' => $list, 'source' => 'maps', 'note' => 'From a Google Maps result — check it is the right business before saving.' ) );
			}
			$this->maps_error = array( 'message' => 'Google Maps showed no phone number for this business.', 'code' => 'no_phone' );
		}

		$code = $this->maps_error['code'] ?: 'no_phone';
		$msg  = ( $tried ? $tried . ' ' : ( '' === $website ? 'This listing has no website saved. ' : '' ) ) . ( $this->maps_error['message'] ?: 'No phone number was found.' );
		HBL_Admin_Tool::fail( $msg, $code, 200, array( 'listing_id' => $listing_id ) );
	}

	private function find_website( int $listing_id, string $title, string $address ): void {
		$s          = $this->get_settings();
		$candidates = array(); // url => source

		$email = strtolower( trim( (string) get_post_meta( $listing_id, $s['email_key'], true ) ) );
		if ( is_email( $email ) ) {
			$domain = substr( strrchr( $email, '@' ), 1 );
			if ( ! preg_match( '/^(gmail|googlemail|yahoo|hotmail|outlook|live|msn|icloud|me|bigpond|optusnet|tpg|iinet|internode|westnet)\./', $domain ) ) {
				$candidates[ 'https://' . $domain ] = 'email';
			}
		}

		$body = $this->maps_body( $title, $address );
		if ( '' !== $body ) {
			$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$skip = '/(google|gstatic|googleapis|googleusercontent|ggpht|goo\.gl|schema\.org|w3\.org|youtube|facebook|instagram|linkedin|twitter|x\.com|tiktok|pinterest|tripadvisor|yelp|wikipedia|apple\.com|yellowpages|truelocal|hotfrog|localsearch|whitepages|startlocal|cylex|bing\.com|' . preg_quote( $own, '/' ) . ')/i';
			if ( preg_match_all( '#https?://[A-Za-z0-9.\-]+\.[a-z]{2,}#i', html_entity_decode( $body ), $m ) ) {
				foreach ( $m[0] as $u ) {
					if ( ! preg_match( $skip, $u ) && count( $candidates ) < 5 ) {
						$candidates[ strtolower( $u ) ] = isset( $candidates[ strtolower( $u ) ] ) ? $candidates[ strtolower( $u ) ] : 'maps';
					}
				}
			}
		}

		if ( ! $candidates ) {
			$msg = $this->maps_error['message'] ?: 'No website candidates were found for this business.';
			HBL_Admin_Tool::fail( $msg, $this->maps_error['code'] ?: 'no_website', 200, array( 'listing_id' => $listing_id ) );
		}

		$tokens     = $this->name_tokens( $title );
		$unverified = null;
		$last_error = '';
		foreach ( array_slice( $candidates, 0, 4, true ) as $url => $source ) {
			$html = $this->http_get( $url );
			if ( '' === $html ) {
				$last_error = $this->http_error['message'];
				continue;
			}
			$hits = $this->token_hits( $html, $tokens );
			$ok   = $tokens ? ( $hits >= max( 1, (int) ceil( count( $tokens ) / 2 ) ) ) : false;
			if ( $ok ) {
				HBL_Admin_Tool::ok( array(
					'value'    => $url,
					'verified' => true,
					'source'   => $source,
					'note'     => 'Verified: the page mentions the business name.',
				) );
			}
			if ( null === $unverified ) {
				$unverified = array( 'url' => $url, 'source' => $source );
			}
		}

		if ( $unverified ) {
			HBL_Admin_Tool::ok( array(
				'value'    => $unverified['url'],
				'verified' => false,
				'source'   => $unverified['source'],
				'note'     => 'Unverified: the site loads but does not clearly mention the business name. Check it before saving.',
			) );
		}

		HBL_Admin_Tool::fail( 'None of the candidate websites could be opened' . ( $last_error ? ': ' . $last_error : '.' ), 'unreachable', 200, array( 'listing_id' => $listing_id ) );
	}

	/** Significant words of a business name (lowercase, no stop-words). */
	private function name_tokens( string $title ): array {
		$t = strtolower( preg_replace( '/[^a-z0-9\s]/i', ' ', $title ) );
		$stop = array( 'the', 'and', 'pty', 'ltd', 'hervey', 'bay', 'queensland', 'qld', 'australia', 'services', 'service', 'group', 'co' );
		$out = array();
		foreach ( preg_split( '/\s+/', $t, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( strlen( $w ) >= 3 && ! in_array( $w, $stop, true ) ) {
				$out[ $w ] = true;
			}
		}
		return array_keys( $out );
	}

	private function token_hits( string $html, array $tokens ): int {
		$text = strtolower( wp_strip_all_tags( preg_replace( '#<(script|style)\b.*?</\1>#is', ' ', $html ) ) );
		$hits = 0;
		foreach ( $tokens as $tok ) {
			if ( false !== strpos( $text, $tok ) ) {
				$hits++;
			}
		}
		return $hits;
	}


	/* ── Fetching / scraping ─────────────────────────────────────────── */

	private function http_get( string $url ): string {
		$this->http_error = array( 'message' => '', 'code' => '' );

		$response = wp_remote_get( $url, array(
			'timeout'     => 12,
			'redirection' => 4,
			'headers'     => array(
				'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
				'Accept-Language' => 'en-AU,en;q=0.9',
				'Accept'          => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
				'Cookie'          => 'CONSENT=YES+cb.20210720-07-p0.en+FX+410; SOCS=CAI',
			),
		) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$this->http_error = HBL_Admin_Tool::describe_http_failure( $response );
			return '';
		}
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		if ( '' !== $type && false === stripos( $type, 'html' ) && false === stripos( $type, 'text' ) ) {
			$this->http_error = array( 'message' => 'The address does not serve a web page.', 'code' => 'not_html' );
			return '';
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	/** Google Maps search page for the business ('' on failure; reason in $this->maps_error). */
	private function maps_body( string $title, string $address ): string {
		$this->maps_error = array( 'message' => '', 'code' => '' );

		$body = $this->http_get( 'https://www.google.com/maps/search/' . rawurlencode( trim( $title . ' ' . $address ) ) . '?hl=en&gl=au' );
		if ( '' === $body ) {
			$this->maps_error = $this->http_error;
			if ( 'blocked' === $this->maps_error['code'] ) {
				$this->maps_error['code'] = 'rate_limited';
			}
			return '';
		}
		if ( false !== stripos( $body, 'unusual traffic' ) || false !== stripos( $body, 'recaptcha' ) ) {
			$this->maps_error = array( 'message' => 'Google is showing a CAPTCHA to this server. Wait a while, or enter the value by hand.', 'code' => 'rate_limited' );
			return '';
		}
		return $body;
	}

	/**
	 * Opens the site (and the given paths on it) and runs $extract on each page,
	 * stopping at the first page that yields something.
	 *
	 * @return array{items:array,website:string,error:string,code:string}
	 */
	private function crawl( string $website, array $paths, callable $extract ): array {
		if ( ! preg_match( '#^https?://#i', $website ) ) {
			$website = 'https://' . $website;
		}
		$parts = wp_parse_url( $website );
		if ( empty( $parts['host'] ) ) {
			return array( 'items' => array(), 'website' => $website, 'error' => 'The saved website address is not a valid URL: ' . $website . '.', 'code' => 'bad_url' );
		}
		$base = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'];

		$urls = array( $website );
		foreach ( $paths as $p ) {
			$urls[] = $base . $p;
		}
		$urls = array_values( array_unique( $urls ) );

		$items = array(); $reached = false; $first_error = array( 'message' => '', 'code' => '' );
		foreach ( $urls as $url ) {
			$body = $this->http_get( $url );
			if ( '' === $body ) {
				if ( '' === $first_error['message'] ) {
					$first_error = $this->http_error;
				}
				if ( in_array( $this->http_error['code'], array( 'dns', 'ssl', 'timeout', 'connect' ), true ) ) {
					break;
				}
				continue;
			}
			$reached = true;
			foreach ( $extract( $body ) as $k => $score ) {
				$items[ $k ] = max( $items[ $k ] ?? 0, $score );
			}
			if ( $items ) {
				break;
			}
		}

		if ( ! $reached ) {
			return array( 'items' => array(), 'website' => $website, 'error' => 'Could not open ' . $parts['host'] . ': ' . ( $first_error['message'] ?: 'no response.' ), 'code' => $first_error['code'] ?: 'unreachable' );
		}
		arsort( $items );
		return array( 'items' => $items, 'website' => $website, 'error' => $items ? '' : 'The website loaded, but no phone number was found on its home, contact or about pages.', 'code' => $items ? '' : 'no_phone' );
	}

	/** @return array<string,int> normalised number => score */
	private function extract_phones( string $html ): array {
		$html = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$found = array();

		$add = function ( string $raw, int $bonus ) use ( &$found ) {
			$n = $this->normalise_phone( $raw );
			if ( '' === $n ) {
				return;
			}
			$score = $bonus + ( 0 === strpos( $n, '(07)' ) ? 2 : 1 );
			$found[ $n ] = max( $found[ $n ] ?? 0, $score );
		};

		if ( preg_match_all( '/href=["\']tel:([^"\']+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $raw ) {
				$add( rawurldecode( $raw ), 10 );
			}
		}

		$text = preg_replace( '#<(script|style)\b.*?</\1>#is', ' ', $html );
		$text = wp_strip_all_tags( $text );
		if ( preg_match_all( '/(?<![\d])(?:\+61[\s\-.]*\(?0?\)?|\(?0)[\s\-.()]*[2-478](?:[\s\-.)]*\d){8}(?![\d])/', $text, $m ) ) {
			foreach ( $m[0] as $raw ) {
				$add( $raw, 0 );
			}
		}
		if ( preg_match_all( '/(?<![\d])1[38]00[\s\-]?\d{3}[\s\-]?\d{3}(?![\d])/', $text, $m ) ) {
			foreach ( $m[0] as $raw ) {
				$add( $raw, 0 );
			}
		}
		return $found;
	}


	/* ── Page ────────────────────────────────────────────────────────── */

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$is_phone = 'phone' === $this->type;
		$settings = $this->get_settings();
		$cfg      = array(
			'type'   => $this->type,
			'noun'   => $is_phone ? 'phone number' : 'website',
			'nouns'  => $is_phone ? 'phone numbers' : 'websites',
			'ph'     => $is_phone ? '(07) 4123 4567' : 'https://example.com.au',
			'ctxCol' => $is_phone ? 'Website' : 'Email / Location',
			'valCol' => $is_phone ? 'Phone' : 'Website',
			'nonce'  => wp_create_nonce( $this->nonce_action ),
			'ajax'   => admin_url( 'admin-ajax.php' ),
		);
		?>
		<div class="wrap hbl-bulk-reassign-wrap hbl-pid-wrap" id="hbl-ff-root">
			<h1 class="wp-heading-inline"><?php echo esc_html( $this->label ); ?></h1>
			<p class="description">
				<?php
				echo esc_html( $is_phone
					? 'Find public phone numbers for listings from the business website (falls back to Google Maps). Review each result before saving.'
					: 'Find business websites for listings from the email domain and Google Maps. Each candidate is opened and checked against the business name; unverified matches are flagged. Review before saving.' );
				?>
			</p>

			<div class="hbl-reassign-stats">
				<div class="hbl-stat-card hbl-stat-card--warning"><div class="hbl-stat-body">
					<span class="hbl-stat-number" id="hbl-ff-stat-missing">–</span>
					<span class="hbl-stat-label"><?php echo esc_html( $is_phone ? 'Missing Phones' : 'Missing Websites' ); ?></span>
				</div></div>
				<div class="hbl-stat-card hbl-stat-card--success"><div class="hbl-stat-body">
					<span class="hbl-stat-number" id="hbl-ff-stat-saved">0</span>
					<span class="hbl-stat-label">Saved this session</span>
				</div></div>
				<div class="hbl-stat-card hbl-stat-card--info"><div class="hbl-stat-body">
					<span class="hbl-stat-number"><code style="font-size:12px;background:#F3F4F6;padding:2px 6px;border-radius:4px"><?php echo esc_html( $settings['meta_key'] ); ?></code></span>
					<span class="hbl-stat-label">Meta key</span>
				</div></div>
			</div>

			<div class="hbl-reassign-container">
				<form method="post" action="options.php">
					<?php settings_fields( "hbl_{$this->type}_finder" ); ?>
					<div class="hbl-reassign-step">
						<div class="hbl-step-header"><span class="hbl-step-number">1</span><h2>Settings</h2></div>
						<div class="hbl-pid-field-inline">
							<?php foreach ( $this->setting_fields() as $key => $label ) : ?>
								<div class="hbl-pid-field">
									<label><?php echo esc_html( $label ); ?></label>
									<input type="text" name="<?php echo esc_attr( $this->option_key ); ?>[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>" class="hbl-input hbl-pid-mono" style="max-width:180px">
								</div>
							<?php endforeach; ?>
							<div class="hbl-pid-field">
								<label>Rows per page</label>
								<input type="number" name="<?php echo esc_attr( $this->option_key ); ?>[per_page]" value="<?php echo esc_attr( (string) $settings['per_page'] ); ?>" class="hbl-input" style="max-width:80px" min="10" max="100">
							</div>
						</div>
						<?php submit_button( 'Save Settings', 'primary', 'submit', false ); ?>
					</div>
				</form>

				<div class="hbl-reassign-step">
					<div class="hbl-step-header" style="justify-content:space-between;flex-wrap:wrap;gap:10px">
						<div style="display:flex;align-items:center;gap:14px">
							<span class="hbl-step-number">2</span>
							<h2><?php echo esc_html( $is_phone ? 'Listings without phone numbers' : 'Listings without websites' ); ?></h2>
						</div>
						<button type="button" id="hbl-ff-apply-btn" class="hbl-pid-btn hbl-pid-btn--apply" style="display:none" disabled>
							<span class="hbl-pid-btn-label">Apply Selected (<span id="hbl-ff-apply-count">0</span>)</span>
						</button>
					</div>

					<div class="hbl-pid-toolbar">
						<div class="hbl-pid-search-wrap">
							<input type="text" id="hbl-ff-search" class="hbl-input" placeholder="Search by name…">
							<button type="button" id="hbl-ff-search-btn" class="hbl-pid-btn">Search</button>
							<button type="button" id="hbl-ff-reset-btn" class="hbl-pid-btn" style="display:none">Clear</button>
							<button type="button" id="hbl-ff-find-all-btn" class="hbl-pid-btn hbl-pid-btn--find-all"><span class="hbl-pid-btn-label">Auto Find All</span></button>
						</div>
						<div id="hbl-ff-pagination"></div>
					</div>

					<div class="hbl-table-card">
						<table class="hbl-pid-log-table">
							<thead><tr>
								<th style="width:36px;text-align:center"><input type="checkbox" id="hbl-ff-select-all"></th>
								<th style="width:36px">#</th>
								<th>Business Name</th>
								<th style="width:200px"><?php echo esc_html( $cfg['ctxCol'] ); ?></th>
								<th style="width:280px"><?php echo esc_html( $cfg['valCol'] ); ?></th>
								<th style="width:200px">Actions</th>
							</tr></thead>
							<tbody id="hbl-ff-tbody"><tr><td colspan="6" style="text-align:center;padding:24px;color:#6B7280">Loading…</td></tr></tbody>
						</table>
					</div>
				</div>
			</div>
		</div>

		<script>
		(function () {
			'use strict';
			var CFG = <?php echo wp_json_encode( $cfg ); ?>;
			var P = 'hbl_' + CFG.type + '_';

			// Safety net: if the shared notify script failed to load, fall back to plain alerts.
			if ( ! window.HBLNotify ) {
				window.HBLNotify = {
					success: function (m) { console.log( m ); }, info: function (m) { console.log( m ); },
					warning: function (m) { alert( m ); }, error: function (m) { alert( m ); },
					fromError: function (e, p) { alert( ( p ? p + ' ' : '' ) + ( ( e && e.message ) || ( e && e.data && ( e.data.message || e.data ) ) || 'Unknown error.' ) ); },
					message: function (r, f) { return ( r && r.data && ( r.data.message || ( typeof r.data === 'string' && r.data ) ) ) || f || 'Unknown error.'; },
					code: function (r) { return ( r && r.data && r.data.code ) || ''; },
					request: function (a, d, o) {
						var fd = new FormData(); Object.keys( d || {} ).forEach( function (k) { fd.append( k, d[k] ); } );
						fd.set( 'action', a ); fd.set( 'nonce', o.nonce );
						return fetch( o.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' } ).then( function (r) { return r.json(); } );
					}
				};
			}
			var N = window.HBLNotify;

			function $( id ) { return document.getElementById( 'hbl-ff-' + id ); }
			var tbody = $( 'tbody' ), applyBtn = $( 'apply-btn' ), applyCount = $( 'apply-count' ), selectAll = $( 'select-all' ),
				pagination = $( 'pagination' ), searchInput = $( 'search' ), searchBtn = $( 'search-btn' ), resetBtn = $( 'reset-btn' ),
				findAllBtn = $( 'find-all-btn' ), statMissing = $( 'stat-missing' ), statSaved = $( 'stat-saved' );
			var state = { page: 1, search: '', saved: 0, finding: false, stop: false };

			function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s || ''; return d.innerHTML; }
			function api( action, data, opts ) { return N.request( P + action, data, Object.assign( { nonce: CFG.nonce, ajaxUrl: CFG.ajax }, opts || {} ) ); }

			function isValid( v ) {
				if ( CFG.type === 'phone' ) {
					var d = v.replace( /\D+/g, '' );
					if ( /^61\d{9}$/.test( d ) ) d = '0' + d.slice( 2 );
					return /^(04\d{8}|0[2378]\d{8}|1[38]00\d{6})$/.test( d );
				}
				return /^(https?:\/\/)?[^\s\/]+\.[^\s\/]{2,}(\/\S*)?$/i.test( v );
			}

			function rowCbs() { return Array.prototype.slice.call( tbody.querySelectorAll( '.hbl-ff-row-cb:not(:disabled)' ) ); }
			function updateApply() {
				var n = rowCbs().filter( function (cb) { return cb.checked; } ).length;
				applyBtn.style.display = n ? '' : 'none';
				applyBtn.disabled = ! n;
				applyCount.textContent = n;
				var all = rowCbs();
				selectAll.checked = all.length > 0 && all.every( function (cb) { return cb.checked; } );
			}

			tbody.addEventListener( 'change', function (e) { if ( e.target.classList.contains( 'hbl-ff-row-cb' ) ) updateApply(); } );
			tbody.addEventListener( 'input', function (e) {
				if ( ! e.target.classList.contains( 'hbl-ff-input' ) ) return;
				var v = e.target.value.trim(), cb = e.target.closest( 'tr' ).querySelector( '.hbl-ff-row-cb' );
				if ( cb ) cb.checked = isValid( v );
				e.target.classList.toggle( 'hbl-pid-input--invalid', v !== '' && ! isValid( v ) );
				updateApply();
			} );
			selectAll.addEventListener( 'change', function () {
				rowCbs().forEach( function (cb) {
					var inp = cb.closest( 'tr' ).querySelector( '.hbl-ff-input' );
					cb.checked = selectAll.checked && inp && isValid( inp.value.trim() );
				} );
				updateApply();
			} );

			function refreshMissing() {
				api( 'count_missing', {}, { retries: 1 } ).then( function (res) {
					if ( res.success ) { statMissing.textContent = res.data.count; }
					else { statMissing.textContent = '?'; N.warning( 'Could not update the missing count: ' + N.message( res ), { key: 'ff-count' } ); }
				} ).catch( function (e) { statMissing.textContent = '?'; N.fromError( e, 'Could not update the missing count.', { key: 'ff-count' } ); } );
			}

			function showLoadError( msg ) {
				tbody.innerHTML = '<tr class="hbl-tool-error-row"><td colspan="6">' + esc( msg ) + ' <button type="button" class="hbl-tool-retry">Try again</button></td></tr>';
				pagination.innerHTML = '';
			}

			function load( page ) {
				state.page = page;
				tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:#6B7280">Loading…</td></tr>';
				api( 'load_page', { page: page, search: state.search }, { retries: 1 } ).then( function (res) {
					if ( ! res.success ) { showLoadError( N.message( res, 'Could not load listings.' ) ); N.fromError( res, 'Could not load listings.' ); return; }
					render( res.data );
				} ).catch( function (e) { showLoadError( e.message ); N.fromError( e, 'Could not load listings.' ); } );
			}

			function render( d ) {
				if ( ! d.items.length ) {
					tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:#6B7280">' + ( state.search ? 'No listings match that search.' : 'No listings missing a ' + CFG.noun + '.' ) + '</td></tr>';
				} else {
					tbody.innerHTML = d.items.map( function (it, i) {
						var ctx = it.context_url
							? '<a href="' + esc( it.context_url ) + '" target="_blank" rel="noopener">' + esc( it.context.replace( /^https?:\/\/(www\.)?/, '' ) ) + '</a>'
							: ( it.context ? esc( it.context ) : '—' );
						return '<tr data-listing-id="' + it.id + '">' +
							'<td style="text-align:center"><input type="checkbox" class="hbl-ff-row-cb"></td>' +
							'<td>' + ( ( d.page - 1 ) * d.per_page + i + 1 ) + '</td>' +
							'<td><a href="' + esc( it.edit_url ) + '" target="_blank">' + esc( it.title ) + '</a></td>' +
							'<td>' + ctx + '</td>' +
							'<td><input type="text" class="hbl-pid-input hbl-ff-input" placeholder="' + esc( CFG.ph ) + '"><div class="hbl-ff-note" style="font-size:11px;color:#6B7280;margin-top:3px"></div></td>' +
							'<td><div class="hbl-pid-actions">' +
								'<button type="button" class="hbl-pid-btn hbl-pid-btn--find hbl-ff-find-btn"><span class="hbl-pid-btn-label">Auto Find</span></button>' +
								'<button type="button" class="hbl-pid-btn hbl-pid-btn--save hbl-ff-save-btn"><span class="hbl-pid-btn-label">Save</span></button>' +
							'</div></td></tr>';
					} ).join( '' );
				}
				var h = '<span class="hbl-pid-total">' + d.total + ' listing(s)</span>';
				if ( d.max_pages > 1 ) {
					h += '<div class="hbl-pid-page-btns">';
					if ( d.page > 1 ) h += '<button type="button" class="button hbl-ff-page" data-page="' + ( d.page - 1 ) + '">← Prev</button>';
					h += '<span class="hbl-pid-page-info">Page ' + d.page + ' / ' + d.max_pages + '</span>';
					if ( d.page < d.max_pages ) h += '<button type="button" class="button hbl-ff-page" data-page="' + ( d.page + 1 ) + '">Next →</button>';
					h += '</div>';
				}
				pagination.innerHTML = h;
				updateApply();
			}

			pagination.addEventListener( 'click', function (e) { if ( e.target.classList.contains( 'hbl-ff-page' ) ) load( parseInt( e.target.dataset.page, 10 ) ); } );

			function markSaved( row ) {
				var inp = row.querySelector( '.hbl-ff-input' ), cb = row.querySelector( '.hbl-ff-row-cb' ), btn = row.querySelector( '.hbl-ff-save-btn' );
				inp.disabled = true; inp.classList.add( 'hbl-pid-input--saved' );
				cb.checked = false; cb.disabled = true;
				btn.disabled = true; btn.classList.add( 'is-done' ); btn.querySelector( '.hbl-pid-btn-label' ).textContent = 'Saved';
			}

			function rowTitle( id ) {
				var row = tbody.querySelector( 'tr[data-listing-id="' + id + '"]' ), a = row && row.querySelector( 'td:nth-child(3) a' );
				return a ? a.textContent : ( 'Listing #' + id );
			}

			function save( items ) {
				var busy = applyBtn.disabled;
				applyBtn.disabled = true;
				api( 'save_selected', { items: JSON.stringify( items ) } ).then( function (res) {
					applyBtn.disabled = busy;
					if ( ! res.success ) { N.fromError( res, 'Save failed.' ); updateApply(); return; }
					var d = res.data;
					d.saved_ids.forEach( function (id) { var row = tbody.querySelector( 'tr[data-listing-id="' + id + '"]' ); if ( row ) markSaved( row ); } );
					state.saved += d.saved; statSaved.textContent = state.saved;
					if ( d.saved ) N.success( 'Saved ' + d.saved + ' ' + ( d.saved === 1 ? CFG.noun : CFG.nouns ) + '.' );
					if ( d.failed ) {
						var lines = ( d.failed_items || [] ).slice( 0, 5 ).map( function (f) { return rowTitle( f.listing_id ) + ': ' + f.reason; } );
						N.error( d.failed + ' could not be saved.', { detail: lines.join( '\n' ), key: 'ff-save-failed' } );
					}
					refreshMissing(); updateApply();
				} ).catch( function (e) { applyBtn.disabled = busy; updateApply(); N.fromError( e, 'Save failed.' ); } );
			}

			tbody.addEventListener( 'click', function (e) {
				if ( e.target.closest( '.hbl-tool-retry' ) ) { load( state.page ); return; }
				var row = e.target.closest( 'tr' );
				if ( ! row || ! row.dataset.listingId ) return;
				var inp = row.querySelector( '.hbl-ff-input' );
				if ( e.target.closest( '.hbl-ff-save-btn' ) ) {
					var v = inp.value.trim();
					if ( ! v ) { N.warning( 'Enter a ' + CFG.noun + ' first, or use Auto Find.' ); inp.focus(); return; }
					if ( ! isValid( v ) ) { N.warning( '"' + v + '" is not a valid ' + CFG.noun + '.' ); inp.focus(); return; }
					save( [ { listing_id: parseInt( row.dataset.listingId, 10 ), value: v } ] );
				} else if ( e.target.closest( '.hbl-ff-find-btn' ) ) {
					find( row, e.target.closest( '.hbl-ff-find-btn' ), false );
				}
			} );

			/** Resolves to { status: 'found' | 'unverified' | 'none' | 'rate_limited' | 'error' }. Never rejects. */
			function find( row, btn, quiet ) {
				var inp = row.querySelector( '.hbl-ff-input' ), note = row.querySelector( '.hbl-ff-note' ), lbl = btn.querySelector( '.hbl-pid-btn-label' );
				var name = rowTitle( row.dataset.listingId );
				btn.disabled = true; lbl.textContent = 'Searching…';
				inp.classList.remove( 'hbl-pid-input--invalid' ); note.textContent = '';

				return api( 'auto_find', { listing_id: row.dataset.listingId }, { timeout: 100000 } ).then( function (res) {
					btn.disabled = false; lbl.textContent = 'Auto Find';
					if ( res.success ) {
						var d = res.data, unverified = d.verified === false || d.source === 'maps';
						inp.value = d.value;
						inp.title = d.candidates && d.candidates.length > 1 ? 'Other candidates: ' + d.candidates.slice( 1 ).join( ', ' ) : '';
						inp.dispatchEvent( new Event( 'input', { bubbles: true } ) );
						note.textContent = d.note || '';
						note.style.color = unverified ? '#B45309' : '#065F46';
						return { status: unverified ? 'unverified' : 'found' };
					}
					var msg = N.message( res, 'Auto Find failed.' ), code = N.code( res );
					inp.placeholder = 'Not found'; inp.title = msg;
					if ( code === 'rate_limited' ) { N.warning( msg, { title: 'Google is limiting requests', key: 'ff-rate' } ); return { status: 'rate_limited' }; }
					var expected = [ 'no_phone', 'no_website', 'not_found', 'blocked', 'bad_url', 'dns', 'ssl', 'timeout', 'connect', 'unreachable', 'remote_error', 'bad_status', 'not_html' ].indexOf( code ) !== -1;
					if ( ! quiet ) { N.warning( name + ': ' + msg, { key: 'ff-find-' + row.dataset.listingId } ); }
					return { status: expected ? 'none' : 'error' };
				} ).catch( function (e) {
					btn.disabled = false; lbl.textContent = 'Auto Find';
					inp.placeholder = 'Error'; inp.title = e.message;
					if ( ! quiet ) { N.fromError( e, name + ':' ); }
					return { status: 'error', error: e };
				} );
			}

			findAllBtn.addEventListener( 'click', function () {
				var lbl = findAllBtn.querySelector( '.hbl-pid-btn-label' );
				if ( state.finding ) { state.stop = true; lbl.textContent = 'Stopping…'; findAllBtn.disabled = true; return; }

				var rows = Array.prototype.slice.call( tbody.querySelectorAll( 'tr[data-listing-id]' ) ).filter( function (r) {
					var i = r.querySelector( '.hbl-ff-input' ); return i && ! i.disabled && ! i.value.trim();
				} );
				if ( ! rows.length ) { N.info( 'There are no empty rows to fill on this page.' ); return; }

				var n = 0, found = 0, unverified = 0, none = 0, failed = 0, strikes = 0, reason = '';
				state.finding = true; state.stop = false;

				function finish() {
					state.finding = false; state.stop = false; findAllBtn.disabled = false; lbl.textContent = 'Auto Find All';
					var summary = found + ' found' + ( unverified ? ' (' + unverified + ' need checking)' : '' ) + ', ' + none + ' not found' + ( failed ? ', ' + failed + ' failed' : '' ) + ( n < rows.length ? ' (' + ( rows.length - n ) + ' skipped)' : '' ) + '.';
					var type = failed || reason ? 'warning' : ( found || unverified ? 'success' : 'info' );
					N[ type ]( 'Auto Find finished: ' + summary + ( reason ? ' ' + reason : '' ) + ( found || unverified ? ' Review the results, then press Apply Selected.' : '' ), { duration: 12000 } );
				}

				( function next() {
					if ( state.stop ) { reason = 'Stopped.'; finish(); return; }
					if ( n >= rows.length ) { finish(); return; }
					var row = rows[ n++ ];
					lbl.textContent = 'Stop (' + n + '/' + rows.length + ')';
					find( row, row.querySelector( '.hbl-ff-find-btn' ), true ).then( function (r) {
						if ( r.status === 'found' ) { found++; strikes = 0; }
						else if ( r.status === 'unverified' ) { found++; unverified++; strikes = 0; }
						else if ( r.status === 'none' ) { none++; strikes = 0; }
						else {
							failed++;
							if ( r.status === 'rate_limited' ) { reason = 'Stopped because Google is limiting this server. Try again later.'; finish(); return; }
							strikes++;
							if ( strikes >= 3 ) { reason = 'Stopped after 3 failures in a row' + ( r.error ? ': ' + r.error.message : '.' ); finish(); return; }
						}
						setTimeout( next, 1000 );
					} );
				} )();
			} );

			applyBtn.addEventListener( 'click', function () {
				var items = rowCbs().filter( function (cb) { return cb.checked; } ).map( function (cb) {
					var row = cb.closest( 'tr' );
					return { listing_id: parseInt( row.dataset.listingId, 10 ), value: row.querySelector( '.hbl-ff-input' ).value.trim() };
				} );
				if ( ! items.length || ! confirm( items.length + ' ' + CFG.nouns + ' will be saved. Continue?' ) ) return;
				save( items );
			} );

			searchBtn.addEventListener( 'click', function () { state.search = searchInput.value.trim(); resetBtn.style.display = state.search ? '' : 'none'; load( 1 ); } );
			searchInput.addEventListener( 'keydown', function (e) { if ( e.key === 'Enter' ) { e.preventDefault(); searchBtn.click(); } } );
			resetBtn.addEventListener( 'click', function () { searchInput.value = ''; state.search = ''; resetBtn.style.display = 'none'; load( 1 ); } );

			refreshMissing();
			load( 1 );
		})();
		</script>
		<?php
	}
}

HBL_Field_Finder::boot( 'phone' );
HBL_Field_Finder::boot( 'website' );
