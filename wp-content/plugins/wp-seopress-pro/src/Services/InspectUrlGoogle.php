<?php

namespace SEOPressPro\Services;

defined( 'ABSPATH' ) || exit;


class InspectUrlGoogle {
	protected $service = null;

	/**
	 * Whether the last request stopped on a Google quota error.
	 *
	 * @var bool
	 */
	protected $quota_exceeded = false;

	/**
	 * Whether the last request stopped on a Google server error (5xx).
	 *
	 * @var bool
	 */
	protected $server_error = false;

	/**
	 * Error Google answered the last inspection with, '' when it succeeded.
	 *
	 * @var string
	 */
	protected $last_error = '';

	/**
	 * Error reasons Google returns when a quota of the URL Inspection API is used up.
	 *
	 * @var string[]
	 */
	const QUOTA_REASONS = array( 'rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded' );

	/**
	 * Whether the last inspection stopped on a Google quota error.
	 *
	 * @since 10.5.1
	 *
	 * @return bool
	 */
	public function isQuotaExceeded() {
		return $this->quota_exceeded;
	}

	/**
	 * Whether the last inspection stopped on a Google server error (5xx):
	 * Google could not answer, which says nothing about the URL.
	 *
	 * @since 10.5.1
	 *
	 * @return bool
	 */
	public function isServerError() {
		return $this->server_error;
	}

	/**
	 * Error Google answered the last inspection with, as the client threw it.
	 *
	 * @since 10.5.1
	 *
	 * @return string '' when the last inspection succeeded.
	 */
	public function getLastError() {
		return $this->last_error;
	}

	/**
	 * Whether a post has a saved inspection with an index status.
	 *
	 * @since 10.5.1
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function hasSavedInspection( $post_id ) {
		$data = get_post_meta( $post_id, '_seopress_gsc_inspect_url_data', true );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		} elseif ( is_object( $data ) ) {
			$data = json_decode( wp_json_encode( $data ), true );
		}

		return is_array( $data ) && ! empty( $data['inspectionResult']['indexStatusResult'] );
	}

	/**
	 * Whether an error thrown by the Google client means a quota is used up.
	 *
	 * Google answers 429 for the per-minute and per-day quotas of the URL
	 * Inspection API, and some APIs still answer 403 with a quota reason.
	 *
	 * @since 10.5.1
	 *
	 * @param \Exception $e Error thrown by the Google client.
	 * @return bool
	 */
	protected function is_quota_error( $e ) {
		if ( 429 === (int) $e->getCode() ) {
			return true;
		}

		if ( ! method_exists( $e, 'getErrors' ) || ! is_array( $e->getErrors() ) ) {
			return false;
		}

		foreach ( $e->getErrors() as $error ) {
			if ( is_array( $error ) && isset( $error['reason'] ) && in_array( $error['reason'], self::QUOTA_REASONS, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an error thrown by the Google client is a server error (5xx).
	 *
	 * @since 10.5.1
	 *
	 * @param \Exception $e Error thrown by the Google client.
	 * @return bool
	 */
	protected function is_server_error( $e ) {
		$code = (int) $e->getCode();

		return $code >= 500 && $code < 600;
	}

	public function getService() {
		return $this->service;
	}

	public function setupService( $postId = null ) {
		require_once SEOPRESS_PRO_PLUGIN_DIR_PATH . 'vendor/autoload.php';

		$client = new \SEOPressPro\Vendor\Google\Client();

		// Get Google API Key
		$options        = get_option( 'seopress_instant_indexing_option_name' );
		$google_api_key = isset( $options['seopress_instant_indexing_google_api_key'] ) ? $options['seopress_instant_indexing_google_api_key'] : '';

		// Check we have setup at least one API key
		if ( empty( $google_api_key ) ) {
			$this->last_error = __( 'No API key defined from the settings tab', 'wp-seopress-pro' );

			if ( ! empty( $postId ) ) {
				$this->saveMissingKey( $postId );
			}
			return false;
		}

		$client->setAuthConfig( json_decode( $google_api_key, true ) );
		$client->setScopes( 'https://www.googleapis.com/auth/webmasters.readonly' );

		$this->service = new \SEOPressPro\Vendor\Google\Service\SearchConsole( $client );

		return true;
	}

	/**
	 * Tell in a post that no Google API key is set, unless it has a saved
	 * index status.
	 *
	 * @since 10.5.1
	 *
	 * @param int $postId Post ID.
	 *
	 * @return void
	 */
	protected function saveMissingKey( $postId ) {
		// The editor reads the missing key from the settings: keep a valid saved inspection.
		if ( self::hasSavedInspection( $postId ) ) {
			return;
		}

		$data = array(
			'inspect_url' => array(
				'status' => __( 'No API key defined from the settings tab', 'wp-seopress-pro' ),
			),
		);
		update_post_meta( $postId, '_seopress_gsc_inspect_url_data', $data );
	}

	protected function getNextType( $type ) {
		switch ( $type ) {
			case 'normal': // First
				return 'with-slash';
			case 'with-slash': // Second
				return 'www';
			case 'www': // Third
				return 'www-with-or-without-slash';
			case 'www-with-or-without-slash':// Four
				return 'sc-domain';
			default:
				return null;
		}
	}

	protected function getUrlRetryRequest( $baseUrl, $type ) {
		if ( $type === 'with-slash' ) {
			return sprintf( '%s/', $baseUrl );
		}

		if ( $type === 'www' ) {
			$parseUrl = wp_parse_url( $baseUrl );
			if ( ! isset( $parseUrl['host'] ) && ! isset( $parseUrl['scheme'] ) ) {
				return null;
			}

			if ( isset( $parseUrl['host'] ) && str_starts_with( $parseUrl['host'], 'www.' ) ) {
				return sprintf( '%s://%s', $parseUrl['scheme'], \str_replace( 'www.', '', $parseUrl['host'] ) );
			} else {
				return sprintf( '%s://www.%s', $parseUrl['scheme'], $parseUrl['host'] );
			}
		}

		if ( $type === 'www-with-or-without-slash' ) {
			$fullStrEnd = substr( $baseUrl, strlen( $baseUrl ) - strlen( '/' ) );
			if ( $fullStrEnd == '/' ) {
				return rtrim( $baseUrl, '/' );
			} else {
				return $baseUrl . '/';
			}
		}

		if ( $type === 'sc-domain' ) {
			return sprintf( 'sc-domain:%s', $baseUrl );
		}

		return null;
	}

	public function request( $siteUrl, $url, $type = 'normal' ) {
		// Fix encoding URL (e.g. cyrillic alphabet)
		$url = htmlspecialchars( rawurldecode( $url ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );

		$service  = $this->getService();
		$postBody = new \SEOPressPro\Vendor\Google\Service\SearchConsole\InspectUrlIndexRequest();
		$postBody->setInspectionUrl( $url );
		$postBody->setSiteUrl( $siteUrl );

		// Language
		if ( function_exists( 'seopress_normalized_locale' ) ) {
			$language = seopress_normalized_locale( get_locale() );
		} else {
			$language = get_locale();
		}

		$postBody->setLanguageCode( $language );

		try {
			$response = $service->urlInspection_index->inspect( $postBody );
			$response = json_decode( wp_json_encode( $response ) );
			return $response;
		} catch ( \Exception $e ) {
			// The other property formats would hit the same quota: stop here.
			if ( $this->is_quota_error( $e ) ) {
				$this->quota_exceeded = true;
				return $e->getMessage();
			}

			// Same for a server error: it is not about the property format,
			// and the error of the last format would hide it.
			if ( $this->is_server_error( $e ) ) {
				$this->server_error = true;
				return $e->getMessage();
			}

			$type = $this->getNextType( $type );
			if ( $type === null ) {
				return $e->getMessage();
			}

			$siteUrl = $this->getUrlRetryRequest( $siteUrl, $type );
			if ( $siteUrl !== null ) {
				$response = $this->request( $siteUrl, $url, $type );
				return $response;
			} else {
				return $e->getMessage();
			}
		}
	}

	/**
	 * Ask Google about a post without saving anything, not even the missing
	 * API key. After an error, getLastError() holds it, and isQuotaExceeded()
	 * or isServerError() tell whether it was a quota or a server error.
	 *
	 * @since 10.5.1
	 *
	 * @param int $postId Post ID.
	 *
	 * @return object|string|null The inspection, the error message of Google,
	 *                            or null when no API key is set.
	 */
	public function inspect( $postId ) {
		require_once SEOPRESS_PRO_PLUGIN_DIR_PATH . 'vendor/autoload.php';

		$this->quota_exceeded = false;
		$this->server_error   = false;
		$this->last_error     = '';

		if ( ! $this->setupService() ) {
			return null;
		}

		// URL to inspect
		$url = apply_filters( 'seopress_inspect_url_permalink', get_permalink( $postId ) );

		// Site URL.
		$site_url = seopress_pro_get_service( 'OptionPro' )->getGSCResolvedUrl();
		$site_url = apply_filters( 'seopress_inspect_url_home_url', $site_url );

		$response = $this->request( $site_url, $url );

		// request() answers an error with the message the Google client threw.
		if ( is_string( $response ) ) {
			$this->last_error = '' !== $response ? $response : __( 'Unknown error', 'wp-seopress-pro' );
		}

		return $response;
	}

	/**
	 * Save the answer of inspect() in a post, unless it would replace a saved
	 * index status with an error.
	 *
	 * @since 10.5.1
	 *
	 * @param int                $postId   Post ID.
	 * @param object|string|null $response Answer of inspect().
	 *
	 * @return bool Whether the answer was saved.
	 */
	public function save( $postId, $response ) {
		// Keep the last saved inspection: the quota error says nothing about the URL.
		if ( $this->quota_exceeded ) {
			return false;
		}

		// Same for any other error (Google outage, property the service account
		// cannot read): it would replace a valid index status with "No saved
		// inspection". The caller still gets the error to show.
		if ( '' !== $this->last_error && self::hasSavedInspection( $postId ) ) {
			return false;
		}

		update_post_meta( $postId, '_seopress_gsc_inspect_url_data', $response );

		return true;
	}

	/**
	 * Inspect a post and save the answer.
	 *
	 * @param int $postId Post ID.
	 *
	 * @return object|string|array
	 */
	public function handle( $postId ) {
		$response = $this->inspect( $postId );

		if ( null === $response ) {
			$this->saveMissingKey( $postId );
			return array();
		}

		$this->save( $postId, $response );

		return $response;
	}
}
