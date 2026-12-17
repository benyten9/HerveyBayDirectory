<?php //phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase
/**
 * Cron.
 *
 * @package Cron
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a Google PageSpeed API key is saved.
 *
 * The plugin ships no key, and Google answers a request without one with a
 * 429: its anonymous quota is used up every day. Without a key nothing is
 * sent, and the daily analysis stays off.
 *
 * @since 10.5.0
 *
 * @return bool
 */
function seopress_page_speed_has_api_key() {
	$options = get_option( 'seopress_pro_option_name' );

	return is_array( $options )
		&& isset( $options['seopress_ps_api_key'] )
		&& '' !== trim( (string) $options['seopress_ps_api_key'] );
}

/**
 * Request Google PageSpeed Insights.
 *
 * @param boolean $cron Is a CRON request.
 * @return void
 */
function seopress_request_page_speed_fn( $cron = false ) {
	$options = get_option( 'seopress_pro_option_name' );

	// Save URLs field.
	if ( isset( $_POST['seopress_ps_url'] ) ) {
		$options['seopress_ps_url'] = sanitize_textarea_field( $_POST['seopress_ps_url'] );
		update_option( 'seopress_pro_option_name', $options );
	} elseif ( isset( $options['seopress_ps_url'] ) ) {
		$seopress_get_site_url = $options['seopress_ps_url'];
	} else {
		$seopress_get_site_url = get_home_url();
	}

	$options = get_option( 'seopress_pro_option_name' );

	// Save API key.
	if ( isset( $_POST['seopress_ps_api_key'] ) ) {
		$options['seopress_ps_api_key'] = sanitize_text_field( $_POST['seopress_ps_api_key'] );
		update_option( 'seopress_pro_option_name', $options );
	}

	$options = get_option( 'seopress_pro_option_name' );

	$seopress_google_api_key = seopress_page_speed_has_api_key() ? trim( (string) $options['seopress_ps_api_key'] ) : '';
	$seopress_get_site_url   = ! empty( $options['seopress_ps_url'] ) ? $options['seopress_ps_url'] : get_home_url();

	$args = array(
		'timeout'  => 120,
		'blocking' => true,
	);

	if ( function_exists( 'seopress_normalized_locale' ) ) {
		$language = seopress_normalized_locale( get_locale() );
	} else {
		$language = get_locale();
	}

	$endpoint   = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=' . $seopress_get_site_url . '&key=' . $seopress_google_api_key . '&screenshot=true&locale=' . $language;
	$transients = seopress_page_speed_transients();

	// Google refuses a request without a key: nothing is sent, the earlier
	// results stay, and seopress_page_speed_get_sync_error() says a key is
	// needed for as long as none is saved.
	if ( '' === $seopress_google_api_key ) {
		if ( false === $cron ) {
			wp_send_json_success( array( 'url' => add_query_arg( 'ps', 'done', remove_query_arg( array( 'data_permalink', 'ps' ), admin_url( 'admin.php?page=seopress-pro-page&ps=done#tab=tab_seopress_page_speed' ) ) ) ) );
			exit();
		}

		return;
	}
	$strategies = array(
		'mobile'  => array(
			'transient' => $transients['mobile'],
			'url'       => $endpoint . '&strategy=mobile&category=performance&category=seo&category=best-practices',
		),
		'desktop' => array(
			'transient' => $transients['desktop'],
			'url'       => $endpoint . '&strategy=desktop&category=performance',
		),
	);

	$failures = array();
	foreach ( $strategies as $strategy => $request ) {
		// The daily run keeps a result less than 12 hours old, from a manual
		// analysis made earlier the same day, as long as it is the analysis of
		// the URL to analyse now. A click on "Analyse" always asks Google again.
		if ( $cron ) {
			$stored = get_transient( $request['transient'] );
			if ( seopress_page_speed_result_is_fresh( $stored ) && seopress_page_speed_result_is_for_url( $stored, $seopress_get_site_url ) ) {
				continue;
			}
		}

		$response = wp_remote_get( $request['url'], $args );
		$body     = is_wp_error( $response ) ? '' : wp_remote_retrieve_body( $response );

		if ( seopress_page_speed_result_is_valid( $body ) ) {
			// Kept for a week, not a day: the cron runs daily, so a result
			// stored for a day has often expired by the time the next run
			// fails, and there is nothing left to keep. Not without
			// expiration either: the report carries screenshots, and a
			// transient without expiration is autoloaded.
			set_transient( $request['transient'], $body, WEEK_IN_SECONDS );
			continue;
		}

		// The previous result stays until a run brings a usable one: a timeout
		// or a quota error used to replace it with nothing for a whole day.
		// A leftover failure is removed, so it does not read as a result, and
		// so is the report of a URL that is no longer the one to analyse.
		$kept = get_transient( $request['transient'] );
		if ( ! seopress_page_speed_result_is_valid( $kept ) || ! seopress_page_speed_result_is_for_url( $kept, $seopress_get_site_url ) ) {
			delete_transient( $request['transient'] );
		}

		$failures[ $strategy ] = seopress_page_speed_failure( $response );
	}

	if ( empty( $failures ) ) {
		seopress_page_speed_clear_sync_error();
	} else {
		seopress_page_speed_record_sync_error( $failures );
	}

	$data = array( 'url' => add_query_arg( 'ps', 'done', remove_query_arg( array( 'data_permalink', 'ps' ), admin_url( 'admin.php?page=seopress-pro-page&ps=done#tab=tab_seopress_page_speed' ) ) ) );

	if ( false === $cron ) {
		wp_send_json_success( $data );
		exit();
	}
}

/**
 * Whether a cached PageSpeed Insights result is recent enough to skip a request.
 *
 * Read from `lighthouseResult.fetchTime`, the capture time the Site overview
 * shows. An error payload (quota exceeded, unreachable URL) has no Lighthouse
 * report, so it is never fresh and the next run tries again.
 *
 * @since 10.5.0
 *
 * @param mixed $result The cached response body, as stored in the transient.
 * @return bool
 */
function seopress_page_speed_result_is_fresh( $result ) {
	if ( ! is_string( $result ) || '' === $result ) {
		return false;
	}

	$decoded = json_decode( $result, true );
	if ( ! is_array( $decoded ) || empty( $decoded['lighthouseResult']['fetchTime'] ) || ! is_string( $decoded['lighthouseResult']['fetchTime'] ) ) {
		return false;
	}

	$analysed_at = strtotime( $decoded['lighthouseResult']['fetchTime'] );

	return false !== $analysed_at && time() - $analysed_at < 12 * HOUR_IN_SECONDS;
}

/**
 * Whether the daily PageSpeed Insights refresh is on.
 *
 * A site updated from 10.4 or older has no saved value yet: it is set here,
 * on the first request that needs it, rather than by the upgrader, which only
 * runs on the first site of a network.
 *
 * @since 10.5.0
 *
 * @return bool
 */
function seopress_page_speed_cron_is_enabled() {
	$options = get_option( 'seopress_pro_option_name' );

	if ( is_array( $options ) && array_key_exists( 'seopress_ps_cron_enable', $options ) ) {
		$enabled = '1' === $options['seopress_ps_cron_enable'];
	} else {
		$enabled = seopress_page_speed_migrate_cron_toggle();
	}

	// Without a key a run could only fail: the toggle is kept, and takes
	// effect again once a key is saved.
	return $enabled && seopress_page_speed_has_api_key();
}

/**
 * Set the daily PageSpeed Insights refresh for a site updated from 10.4 or older.
 *
 * Until 10.5 the refresh ran every day on every site, with no setting. It is
 * now off by default, and stays on for a site where someone typed an API key
 * in the PageSpeed tab. Without a key it could only fail: the plugin no longer
 * ships one, and Google refuses a request without one.
 *
 * The key of the option alone proves nothing: until 9.7 the PRO settings were
 * one form holding every tab, so saving any of them stored an empty API key.
 * Running an analysis without filling the field saves it empty.
 *
 * A value already saved is left alone. Nothing is written while the PRO
 * option does not exist: on a new install, `pro_set_default_values()` seeds it
 * with add_option() later on admin_init, and would do nothing if it existed.
 *
 * Only a wp-admin page writes the value. The PRO option is one row holding
 * every setting, read when the request starts: rewriting it from a visitor's
 * request, a REST call or WP-Cron can bring back what a settings save stored
 * in the meantime. Until an admin page is loaded the value is worked out again
 * on each request, from the same fields, so the result does not change.
 *
 * A site turned off here that still has the event had the daily run until now:
 * `seopress_page_speed_stopped_notification()` tells it. A new install has no
 * event. That flag is a row of its own, so it can be written on any request.
 *
 * @since 10.5.0
 *
 * @return bool Whether the refresh is on.
 */
function seopress_page_speed_migrate_cron_toggle() {
	$options = get_option( 'seopress_pro_option_name' );

	if ( ! is_array( $options ) ) {
		return false;
	}

	if ( array_key_exists( 'seopress_ps_cron_enable', $options ) ) {
		return '1' === $options['seopress_ps_cron_enable'];
	}

	$enabled = seopress_page_speed_has_api_key();

	if ( ! $enabled && wp_next_scheduled( 'seopress_page_speed_insights_cron' ) ) {
		add_option( 'seopress_page_speed_daily_stopped', time(), '', false );
	}

	if ( is_admin() && ! wp_doing_ajax() ) {
		$options['seopress_ps_cron_enable'] = $enabled ? '1' : '';
		update_option( 'seopress_pro_option_name', $options );
	}

	return $enabled;
}

/**
 * The notification for a site whose daily PageSpeed Insights run stopped with
 * the update to 10.5, because it has no API key: it says one is now needed.
 *
 * Goes away when it is dismissed, or when the daily analysis is turned on:
 * `seopress_page_speed_sync_cron()` then removes the flag.
 *
 * @since 10.5.0
 *
 * @return array|null Item for the notification center, null when there is nothing to say.
 */
function seopress_page_speed_stopped_notification() {
	$notices = get_option( 'seopress_notices' );

	if ( ! get_option( 'seopress_page_speed_daily_stopped' ) || ( is_array( $notices ) && ! empty( $notices['notice-page-speed-daily-stopped'] ) ) ) {
		return null;
	}

	// The guide comes from SEOPress, which may be older than PRO.
	$docs  = function_exists( 'seopress_get_docs_links' ) ? seopress_get_docs_links() : array();
	$guide = isset( $docs['page_speed']['api'] ) && is_string( $docs['page_speed']['api'] ) ? $docs['page_speed']['api'] : '';

	return array(
		'id'         => 'notice-page-speed-daily-stopped',
		'title'      => __( 'PageSpeed Insights now needs a Google API key', 'wp-seopress-pro' ),
		'desc'       => __( 'Google refuses PageSpeed Insights requests made without an API key, and none is saved on this site: the daily analysis was turned off, and your scores are no longer updated. Create a free Google PageSpeed API key, add it in SEO > PRO > PageSpeed, then turn on "Daily analysis".', 'wp-seopress-pro' ),
		'impact'     => array(
			'info' => __( 'Information', 'wp-seopress-pro' ),
		),
		'link'       => '' !== $guide ? array(
			'en'       => $guide,
			'title'    => __( 'How to create a free Google PageSpeed API key', 'wp-seopress-pro' ),
			'external' => true,
		) : array(
			'en'       => admin_url( 'admin.php?page=seopress-pro-page#tab=tab_seopress_page_speed' ),
			'title'    => __( 'Open PageSpeed settings', 'wp-seopress-pro' ),
			'external' => false,
		),
		'deleteable' => true,
		'status'     => true,
	);
}

/**
 * Add the notification of seopress_page_speed_stopped_notification() to the
 * notification center.
 *
 * Priority 20: `seopress_pro_notifications_list()` overwrites the counters at 10.
 *
 * @since 10.5.0
 *
 * @param array $args Notifications, and their count by impact under `impact`.
 * @return array
 */
function seopress_page_speed_add_stopped_notification( $args ) {
	$item = seopress_page_speed_stopped_notification();

	if ( null !== $item ) {
		$args[]                 = $item;
		$args['impact']['info'] = ( isset( $args['impact']['info'] ) ? (int) $args['impact']['info'] : 0 ) + 1;
	}

	return $args;
}
add_filter( 'seopress_notifications_center_item', 'seopress_page_speed_add_stopped_notification', 20 );

/**
 * Schedule the daily PageSpeed Insights refresh, or remove it, to match the setting.
 *
 * @since 10.5.0
 *
 * @return void
 */
function seopress_page_speed_sync_cron() {
	$scheduled = wp_next_scheduled( 'seopress_page_speed_insights_cron' );

	if ( seopress_page_speed_cron_is_enabled() ) {
		if ( ! $scheduled ) {
			wp_schedule_event( time(), 'daily', 'seopress_page_speed_insights_cron' );
			delete_option( 'seopress_page_speed_daily_stopped' );
		}
	} elseif ( $scheduled ) {
		wp_clear_scheduled_hook( 'seopress_page_speed_insights_cron' );
	}
}
add_action( 'seopress_pro_settings_updated', 'seopress_page_speed_sync_cron' );

/**
 * Request Page Speed Insights by CRON.
 *
 * @return void
 */
function seopress_request_page_speed_insights_cron() {
	// An event left over from before the setting was turned off.
	if ( ! seopress_page_speed_cron_is_enabled() ) {
		return;
	}

	seopress_request_page_speed_fn( true );
}
add_action( 'seopress_page_speed_insights_cron', 'seopress_request_page_speed_insights_cron' );

/**
 * Request Page Speed Insights.
 *
 * @return void
 */
function seopress_request_page_speed() {
	check_ajax_referer( 'seopress_request_page_speed_nonce' );

	if ( current_user_can( seopress_capability( 'manage_options', 'cron' ) ) && is_admin() ) {
		seopress_request_page_speed_fn();
	}
}
add_action( 'wp_ajax_seopress_request_page_speed', 'seopress_request_page_speed' );

/**
 * The transient holding the PageSpeed Insights result of each strategy.
 *
 * @since 10.5.0
 *
 * @return array Transient names, keyed by strategy (mobile, desktop).
 */
function seopress_page_speed_transients() {
	return array(
		'mobile'  => 'seopress_results_page_speed',
		'desktop' => 'seopress_results_page_speed_desktop',
	);
}

/**
 * Whether a stored PageSpeed Insights report is the analysis of a URL.
 *
 * Compared with lighthouseResult.requestedUrl, the URL as it was asked for.
 * The top-level id is the URL after redirects, so a site redirecting to www
 * or https would never match its own setting. Lighthouse lowercases the host
 * and adds a slash after a bare domain, so the comparison ignores both.
 *
 * @since 10.5.0
 *
 * @param mixed  $result A stored PageSpeed transient.
 * @param string $url    The URL to analyse.
 *
 * @return bool True as well when the report does not say which URL it is for.
 */
function seopress_page_speed_result_is_for_url( $result, $url ) {
	$decoded   = is_string( $result ) ? json_decode( $result, true ) : null;
	$requested = isset( $decoded['lighthouseResult']['requestedUrl'] ) ? $decoded['lighthouseResult']['requestedUrl'] : '';

	if ( ! is_string( $requested ) || '' === $requested ) {
		return true;
	}

	return untrailingslashit( strtolower( trim( $requested ) ) ) === untrailingslashit( strtolower( trim( (string) $url ) ) );
}

/**
 * Whether a PageSpeed Insights answer holds a report.
 *
 * Google answers a refused request (quota, invalid key, URL it cannot reach)
 * with an error object, and a failed request leaves an empty body. Neither
 * holds a Lighthouse report.
 *
 * @since 10.5.0
 *
 * @param mixed $result A response body, or a stored PageSpeed transient.
 *
 * @return bool
 */
function seopress_page_speed_result_is_valid( $result ) {
	if ( ! is_string( $result ) || '' === $result ) {
		return false;
	}

	$decoded = json_decode( $result, true );

	return is_array( $decoded )
		&& empty( $decoded['error'] )
		&& isset( $decoded['lighthouseResult'] )
		&& is_array( $decoded['lighthouseResult'] );
}

/**
 * What went wrong with one PageSpeed Insights request.
 *
 * @since 10.5.0
 *
 * @param array|WP_Error $response The wp_remote_get() result.
 *
 * @return array HTTP code (0 when Google never answered), status name and message.
 */
function seopress_page_speed_failure( $response ) {
	if ( is_wp_error( $response ) ) {
		return array(
			'code'    => 0,
			'status'  => '',
			'message' => mb_substr( trim( wp_strip_all_tags( (string) $response->get_error_message() ) ), 0, 500 ),
		);
	}

	$body    = (string) wp_remote_retrieve_body( $response );
	$decoded = json_decode( $body, true );
	$error   = is_array( $decoded ) && isset( $decoded['error'] ) && is_array( $decoded['error'] ) ? $decoded['error'] : array();
	$code    = (int) wp_remote_retrieve_response_code( $response );

	if ( 0 === $code && ! empty( $error['code'] ) ) {
		$code = (int) $error['code'];
	}

	return array(
		'code'    => $code,
		'status'  => isset( $error['status'] ) && is_string( $error['status'] ) ? $error['status'] : '',
		'message' => mb_substr( trim( wp_strip_all_tags( isset( $error['message'] ) && is_string( $error['message'] ) ? $error['message'] : $body ) ), 0, 500 ),
	);
}

/**
 * Keep the reason of a failed PageSpeed Insights run until a run succeeds.
 *
 * @since 10.5.0
 *
 * @param array $failures What seopress_page_speed_failure() returned, keyed by strategy (mobile, desktop).
 *
 * @return void
 */
function seopress_page_speed_record_sync_error( $failures ) {
	update_option(
		'seopress_page_speed_sync_error',
		array(
			'failures' => $failures,
			'time'     => time(),
		),
		false
	);
}

/**
 * Forget the last PageSpeed Insights failure.
 *
 * @since 10.5.0
 *
 * @return void
 */
function seopress_page_speed_clear_sync_error() {
	delete_option( 'seopress_page_speed_sync_error' );
}

/**
 * The last PageSpeed Insights failure, ready to display.
 *
 * Translated when read, not when recorded: the cron runs in the site
 * language, the person reading may use another one.
 *
 * @since 10.5.0
 *
 * @return array|null Null when the last run succeeded.
 */
function seopress_page_speed_get_sync_error() {
	$error   = get_option( 'seopress_page_speed_sync_error' );
	$has_key = seopress_page_speed_has_api_key();

	if ( $has_key ) {
		if ( ! is_array( $error ) || empty( $error['failures'] ) || ! is_array( $error['failures'] ) ) {
			return null;
		}

		$strategies = array_keys( $error['failures'] );
		$failure    = reset( $error['failures'] );
		$failure    = is_array( $failure ) ? $failure : array();
		$code       = isset( $failure['code'] ) ? (int) $failure['code'] : 0;
		$status     = isset( $failure['status'] ) ? (string) $failure['status'] : '';
		$message    = isset( $failure['message'] ) ? (string) $failure['message'] : '';
		$time       = isset( $error['time'] ) ? (int) $error['time'] : 0;
	} else {
		// Said whether a run was attempted or not: a site updated from 10.4
		// without a key has no daily run and a disabled "Analyse" button, so
		// it would never record anything. Nothing was sent, so there is no
		// answer from Google and no time of a last attempt.
		$strategies = array_keys( seopress_page_speed_transients() );
		$code       = 0;
		$status     = '';
		$message    = '';
		$time       = 0;
	}

	// With the daily analysis off, nothing tries again until someone clicks
	// "Analyse".
	$daily = seopress_page_speed_cron_is_enabled();

	if ( ! $has_key ) {
		$reason  = 'missing_key';
		$summary = __( 'A Google PageSpeed API key is required.', 'wp-seopress-pro' );
		$hint    = __( 'Google refuses PageSpeed Insights requests made without an API key. Create a free key in Google Cloud, then add it in SEO > PRO > PageSpeed.', 'wp-seopress-pro' );
	} elseif ( 0 === $code ) {
		$reason  = 'unreachable';
		$summary = __( 'Google PageSpeed Insights did not answer.', 'wp-seopress-pro' );
		$hint    = $daily
			? __( 'The request failed or timed out before Google answered. Analysing a slow page can take more than a minute. The next analysis tries again.', 'wp-seopress-pro' )
			: __( 'The request failed or timed out before Google answered. Analysing a slow page can take more than a minute. The daily analysis is turned off: run the analysis again from SEO > PRO > PageSpeed.', 'wp-seopress-pro' );
	} elseif ( 429 === $code ) {
		$reason  = 'quota';
		$summary = __( 'Google PageSpeed Insights refused the request: the quota is used up.', 'wp-seopress-pro' );
		$hint    = __( 'The quota of your API key is used up. Wait for it to reset, or raise it in the Google Cloud project of the key.', 'wp-seopress-pro' );
	} elseif ( $code >= 400 && $code < 500 ) {
		$reason  = 'rejected';
		$summary = __( 'Google PageSpeed Insights rejected the request.', 'wp-seopress-pro' );
		$hint    = __( 'Check the API key, that the PageSpeed Insights API is enabled in its Google Cloud project, and that the URL to analyse is public.', 'wp-seopress-pro' );
	} else {
		$reason  = 'other';
		$summary = __( 'The last PageSpeed Insights analysis failed.', 'wp-seopress-pro' );
		$hint    = $daily
			? __( 'Google could not analyse the page this time. The next analysis tries again.', 'wp-seopress-pro' )
			: __( 'Google could not analyse the page this time. The daily analysis is turned off: run the analysis again from SEO > PRO > PageSpeed.', 'wp-seopress-pro' );
	}

	$prefix = trim( ( $code > 0 ? 'HTTP ' . $code : '' ) . ' ' . $status );

	// Only the strategies that failed and still have an earlier result are
	// out of date. The others come from the last run, or show nothing.
	$transients = seopress_page_speed_transients();
	$kept       = array();
	foreach ( $strategies as $strategy ) {
		if ( isset( $transients[ $strategy ] ) && seopress_page_speed_result_is_valid( get_transient( $transients[ $strategy ] ) ) ) {
			$kept[] = $strategy;
		}
	}

	if ( 2 === count( $kept ) ) {
		$stale = __( 'The results below come from an earlier analysis.', 'wp-seopress-pro' );
	} elseif ( array( 'mobile' ) === $kept ) {
		$stale = __( 'The mobile results below come from an earlier analysis.', 'wp-seopress-pro' );
	} elseif ( array( 'desktop' ) === $kept ) {
		$stale = __( 'The desktop results below come from an earlier analysis.', 'wp-seopress-pro' );
	} else {
		$stale = '';
	}

	return array(
		'reason'     => $reason,
		'summary'    => $summary,
		'stale'      => $stale,
		'hint'       => $hint,
		'code'       => $code,
		'status'     => $status,
		'response'   => '' !== $prefix && '' !== $message ? $prefix . ': ' . $message : $prefix . $message,
		'strategies' => $strategies,
		'time'       => $time,
		'date'       => $time > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '',
	);
}

/**
 * Request Google Analytics.
 *
 * @param boolean $clear Is clear cache.
 * @return void
 */
use SEOPressPro\Vendor\Google\Service\AnalyticsData\DateRange;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\Dimension;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\DimensionOrderBy;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\Filter;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\FilterExpression;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\Metric;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\OrderBy;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\RunReportRequest;
use SEOPressPro\Vendor\Google\Service\AnalyticsData\StringFilter;

/**
 * Whether the GA stats cache currently holds a valid (non-error) result.
 *
 * Used by the fetch error handlers so a transient failure (an expired token
 * refreshed mid-request, a conflicting Google SDK throwing a \Throwable, a
 * PHP 8 TypeError in the Google client…) does not overwrite previously-good data
 * and blank both the WP dashboard widget and the SEOPress Site overview.
 *
 * @return bool
 */
function seopress_ga_stats_cache_is_valid() {
	$cache = get_transient( 'seopress_results_google_analytics' );
	if ( is_string( $cache ) ) {
		$decoded = json_decode( $cache, true );
		$cache   = is_array( $decoded ) ? $decoded : null;
	}

	return is_array( $cache )
		&& empty( $cache['error'] )
		&& ( isset( $cache['sessions'] ) || isset( $cache['users'] ) || isset( $cache['pageviews'] ) );
}

/**
 * The stored Google Analytics token, in the shape the Google client expects.
 *
 * The tokens live in their own keys of the option. Since 10.2.0 the 'debug'
 * key only keeps the rest of the payload (expiry, scope, creation time), so
 * handing it to the client on its own made setAccessToken() throw "Invalid
 * token format" for every connection made since, before any request was sent.
 *
 * @since 10.3.0
 *
 * @return array
 */
function seopress_ga_get_stored_token() {
	$service = seopress_pro_get_service( 'GoogleAnalyticsOptionPro' );
	$token   = $service->getDebug();
	$token   = is_array( $token ) ? $token : array();

	$token['access_token']  = $service->getAccessToken();
	$token['refresh_token'] = $service->getRefreshToken();

	return $token;
}

/**
 * The part of a token payload kept in the 'debug' key: everything but the tokens.
 *
 * @since 10.3.0
 *
 * @param array $token Token payload returned by Google.
 *
 * @return array
 */
function seopress_ga_token_debug( $token ) {
	return array_diff_key( (array) $token, array_flip( array( 'access_token', 'refresh_token', 'id_token' ) ) );
}

/**
 * Refresh the Google Analytics access token when it has expired, and store it.
 *
 * Google answers a refresh token it no longer accepts (revoked, or expired
 * after seven days because the OAuth consent screen is in Testing) with an
 * error payload rather than an exception: that payload is returned so the
 * caller can record why the connection stopped working.
 *
 * @since 10.3.0
 *
 * @param object $client The Google API client, loaded with seopress_ga_get_stored_token().
 *
 * @return true|array True when the access token is usable, Google's error payload otherwise.
 */
function seopress_ga_refresh_access_token( $client ) {
	if ( ! $client->isAccessTokenExpired() ) {
		return true;
	}

	$refresh_token = seopress_pro_get_service( 'GoogleAnalyticsOptionPro' )->getRefreshToken();

	if ( empty( $refresh_token ) ) {
		return array(
			'error'             => 'invalid_grant',
			'error_description' => 'No refresh token is stored for this connection.',
		);
	}

	$token = $client->fetchAccessTokenWithRefreshToken( $refresh_token );

	if ( ! is_array( $token ) || empty( $token['access_token'] ) ) {
		return is_array( $token ) && ! empty( $token ) ? $token : array( 'error' => 'Empty response from the Google token endpoint.' );
	}

	$options = get_option( 'seopress_google_analytics_option_name1', array() );
	$options = is_array( $options ) ? $options : array();

	$options['access_token']  = $token['access_token'];
	$options['refresh_token'] = ! empty( $token['refresh_token'] ) ? $token['refresh_token'] : $refresh_token;
	$options['debug']         = seopress_ga_token_debug( $token );
	update_option( 'seopress_google_analytics_option_name1', $options, 'yes' );

	return true;
}

/**
 * Keep the reason of a failed Google Analytics sync until a sync succeeds.
 *
 * The stats transient only holds an error for five minutes, and not at all
 * while older data is still valid, so it cannot tell the settings screen or
 * the widgets why the data stopped. This option does, until the next
 * successful sync, a reconnection or a logout clears it.
 *
 * @since 10.3.0
 *
 * @param mixed $error What Google answered: a decoded error payload, or a message.
 *
 * @return void
 */
function seopress_ga_record_sync_error( $error ) {
	update_option(
		'seopress_ga_sync_error',
		array(
			'reason'   => seopress_ga_sync_error_reason( $error ),
			'response' => seopress_ga_sync_error_text( $error ),
			'time'     => time(),
		),
		false
	);
}

/**
 * Forget the last Google Analytics sync failure.
 *
 * @since 10.3.0
 *
 * @return void
 */
function seopress_ga_clear_sync_error() {
	delete_option( 'seopress_ga_sync_error' );
}

/**
 * Classify what Google answered, so the interface can say what to do about it.
 *
 * @since 10.3.0
 *
 * @param mixed $error A decoded error payload, or a message.
 *
 * @return string One of token_rejected, client_rejected, api_disabled, permission_denied, other.
 */
function seopress_ga_sync_error_reason( $error ) {
	$haystack = is_string( $error ) ? $error : (string) wp_json_encode( $error );

	if ( preg_match( '/invalid_client|unauthorized_client|deleted_client/', $haystack ) ) {
		return 'client_rejected';
	}

	if ( preg_match( '/invalid_grant|UNAUTHENTICATED/', $haystack ) ) {
		return 'token_rejected';
	}

	if ( preg_match( '/SERVICE_DISABLED|has not been used in project/', $haystack ) ) {
		return 'api_disabled';
	}

	if ( preg_match( '/PERMISSION_DENIED|sufficient permissions/', $haystack ) ) {
		return 'permission_denied';
	}

	return 'other';
}

/**
 * The readable part of what Google answered.
 *
 * @since 10.3.0
 *
 * @param mixed $error A decoded error payload, or a message.
 *
 * @return string
 */
function seopress_ga_sync_error_text( $error ) {
	// Google REST errors nest the details under an "error" object.
	if ( is_array( $error ) && isset( $error['error'] ) && is_array( $error['error'] ) ) {
		$error = $error['error'];
	}

	if ( is_array( $error ) && ! empty( $error['error_description'] ) ) {
		// The OAuth token endpoint answers with an error code and a description.
		$text = ! empty( $error['error'] ) && is_string( $error['error'] )
			? $error['error'] . ': ' . $error['error_description']
			: $error['error_description'];
	} elseif ( is_array( $error ) && ! empty( $error['message'] ) ) {
		// The Analytics Data API answers with a message, a numeric code and a status name.
		$text = ! empty( $error['status'] ) && is_string( $error['status'] )
			? $error['status'] . ': ' . $error['message']
			: $error['message'];
	} elseif ( is_array( $error ) && ! empty( $error['error'] ) && is_string( $error['error'] ) ) {
		$text = $error['error'];
	} elseif ( is_scalar( $error ) ) {
		$text = (string) $error;
	} else {
		$text = (string) wp_json_encode( $error );
	}

	return mb_substr( trim( wp_strip_all_tags( (string) $text ) ), 0, 500 );
}

/**
 * The last Google Analytics sync failure, ready to display.
 *
 * @since 10.3.0
 *
 * @return array|null Null when the last sync succeeded.
 */
function seopress_ga_get_sync_error() {
	$error = get_option( 'seopress_ga_sync_error' );

	if ( ! is_array( $error ) || empty( $error['reason'] ) ) {
		return null;
	}

	$reason = (string) $error['reason'];
	$time   = isset( $error['time'] ) ? (int) $error['time'] : 0;

	switch ( $reason ) {
		case 'token_rejected':
			$summary = __( 'Google no longer accepts this connection.', 'wp-seopress-pro' );
			$hint    = __( 'When the OAuth consent screen of your Google Cloud project is in "Testing", Google ends the connection 7 days after it was made. Publish the app (Google Auth Platform > Audience > Publish app), then reconnect. If it is already published, the access was revoked from the Google account: reconnect.', 'wp-seopress-pro' );
			break;
		case 'client_rejected':
			$summary = __( 'Google rejected the Client ID or the Secret ID.', 'wp-seopress-pro' );
			$hint    = __( 'The OAuth client may have been deleted, or its secret reset, in Google Cloud. Log out, enter the current Client ID and Secret ID, then connect again.', 'wp-seopress-pro' );
			break;
		case 'api_disabled':
			$summary = __( 'The Google Analytics Data API is not enabled.', 'wp-seopress-pro' );
			$hint    = __( 'Enable it in the Google Cloud project that owns your Client ID, wait a few minutes, then sync again.', 'wp-seopress-pro' );
			break;
		case 'permission_denied':
			$summary = __( 'The connected Google account cannot read this GA4 property.', 'wp-seopress-pro' );
			$hint    = __( 'Check the property ID, and that this Google account has at least Viewer access to the property.', 'wp-seopress-pro' );
			break;
		default:
			$reason  = 'other';
			$summary = __( 'The last sync with Google Analytics failed.', 'wp-seopress-pro' );
			$hint    = '';
	}

	return array(
		'reason'          => $reason,
		// The stored connection is unusable: it must not read as connected.
		'rejected'        => in_array( $reason, array( 'token_rejected', 'client_rejected' ), true ),
		// A new consent flow fixes it (not with a rejected client: new credentials do).
		'needs_reconnect' => 'token_rejected' === $reason,
		'summary'         => $summary,
		'hint'            => $hint,
		'response'        => isset( $error['response'] ) ? (string) $error['response'] : '',
		'time'            => $time,
		'date'            => $time > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '',
	);
}

/**
 * URL of the Google Analytics settings, scrolled to the connection state.
 *
 * @since 10.3.0
 *
 * @return string
 */
function seopress_ga_connection_settings_url() {
	return admin_url( 'admin.php?page=seopress-google-analytics&seopress_ga_focus=connection#tab=tab_seopress_analytics_google' );
}

/**
 * Record a failed sync, then end the request the way its context expects.
 *
 * @since 10.3.0
 *
 * @param mixed $error A decoded error payload, or a message.
 *
 * @return void
 */
function seopress_ga_sync_failed( $error ) {
	seopress_ga_record_sync_error( $error );

	// Don't clobber a previously-good result; cache briefly so the next cron
	// retries instead of latching the failure.
	if ( ! seopress_ga_stats_cache_is_valid() ) {
		set_transient( 'seopress_results_google_analytics', wp_json_encode( array( 'error' => $error ) ), 5 * MINUTE_IN_SECONDS );
	}

	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return;
	}

	$sync_error = seopress_ga_get_sync_error();

	wp_send_json_error(
		array(
			'message' => $sync_error['summary'],
			'error'   => $sync_error,
		)
	);
}

/**
 * Run one GA4 Data API report: the given metrics per day, from a start date to today.
 *
 * Goes through the REST endpoint of the Data API, with the same \Google\Client
 * as the rest of the Google integration, rather than google/analytics-data.
 * That package needs gax and the protobuf runtime, and no protobuf release
 * fixing GHSA-p2gh-cfq4-4wjc runs on PHP 7.4 (wp-seopress-pro#1324).
 *
 * @since 10.4.0
 *
 * @param object $analytics_data The \Google\Service\AnalyticsData service, built on an authorized client.
 * @param string $property_id    GA4 property ID.
 * @param string $start_date     Start of the range, in a format the Data API accepts (e.g. '30daysAgo').
 * @param array  $metrics        GA4 metric names, in the order Google returns their values.
 *
 * @throws \Google\Service\Exception When Google answers with an error. Its message is Google's JSON error body.
 *
 * @return array Metric values keyed by metric name, then by date (YYYYMMDD), oldest first.
 */
function seopress_ga_run_report( $analytics_data, $property_id, $start_date, $metrics ) {
	$metrics = array_values( $metrics );

	$date_range = new DateRange();
	$date_range->setStartDate( $start_date );
	$date_range->setEndDate( 'today' );

	$date_dimension = new Dimension();
	$date_dimension->setName( 'date' );

	$metric_objects = array();
	foreach ( $metrics as $metric_name ) {
		$metric = new Metric();
		$metric->setName( $metric_name );
		$metric_objects[] = $metric;
	}

	$by_date = new DimensionOrderBy();
	$by_date->setDimensionName( 'date' );
	$by_date->setOrderType( 'ALPHANUMERIC' );

	$order_by = new OrderBy();
	$order_by->setDimension( $by_date );
	$order_by->setDesc( false );

	$request = new RunReportRequest();
	$request->setDateRanges( array( $date_range ) );
	$request->setDimensions( array( $date_dimension ) );
	$request->setMetrics( $metric_objects );
	$request->setOrderBys( array( $order_by ) );

	$report = $analytics_data->properties->runReport( 'properties/' . $property_id, $request );

	// Google leaves "rows" out of the answer entirely when the range has no data.
	$rows      = $report->getRows();
	$by_metric = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		$dimension_values = $row->getDimensionValues();
		$metric_values    = $row->getMetricValues();
		if ( empty( $dimension_values[0] ) || ! is_array( $metric_values ) ) {
			continue;
		}

		$date = $dimension_values[0]->getValue();
		foreach ( $metrics as $i => $metric_name ) {
			if ( isset( $metric_values[ $i ] ) ) {
				$by_metric[ $metric_name ][ $date ] = $metric_values[ $i ]->getValue();
			}
		}
	}

	return $by_metric;
}

/**
 * Hosts of the AI assistants whose visits the Analytics widget counts apart.
 *
 * Matched against the GA4 session source, with or without "www.". ChatGPT
 * also tags its links with utm_source=chatgpt.com, which GA4 reads as the same
 * source. Google's AI Overviews and AI Mode are not listed: their clicks come
 * from google.com like any search click, and the Search Console widget counts
 * them instead.
 *
 * @since 10.5.1
 *
 * @return array Lowercase host names.
 */
function seopress_ga_ai_sources() {
	$defaults = array(
		'chatgpt.com',
		'chat.openai.com',
		'perplexity.ai',
		'gemini.google.com',
		'copilot.microsoft.com',
		'claude.ai',
		'chat.deepseek.com',
		'grok.com',
		'meta.ai',
		'you.com',
	);

	/**
	 * Filter the hosts of the AI assistants counted in the Analytics widget.
	 *
	 * @since 10.5.1
	 *
	 * @param array $sources Host names, such as "chatgpt.com".
	 */
	$sources = apply_filters( 'seopress_ga_ai_sources', $defaults );

	$hosts = array();
	foreach ( is_array( $sources ) ? $sources : array() as $source ) {
		if ( ! is_string( $source ) ) {
			continue;
		}
		$host = seopress_ga_ai_source_host( $source );
		if ( '' !== $host && preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host ) ) {
			$hosts[ $host ] = $host;
		}
	}

	return array_values( $hosts );
}

/**
 * A session source or a URL reduced to its host name: lowercase, without scheme, path or "www.".
 *
 * @since 10.5.1
 *
 * @param string $source Session source as GA4 reports it, or a host or URL.
 *
 * @return string
 */
function seopress_ga_ai_source_host( $source ) {
	$host = strtolower( trim( (string) $source ) );
	$host = preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
	$host = preg_replace( '#[/?\#:].*$#', '', $host );

	return preg_replace( '/^www\./', '', $host );
}

/**
 * Run the GA4 report of the visits sent by AI assistants: sessions and key events per day and per source.
 *
 * One report covers the longest period of the widget; each period then keeps
 * its own days (see seopress_ga_ai_period()).
 *
 * @since 10.5.1
 *
 * @param object $analytics_data The \Google\Service\AnalyticsData service, built on an authorized client.
 * @param string $property_id    GA4 property ID.
 * @param array  $sources        Host names from seopress_ga_ai_sources().
 *
 * @throws \Google\Service\Exception When Google answers with an error.
 *
 * @return array Sessions and key events keyed by date (YYYYMMDD), then by host name.
 */
function seopress_ga_run_ai_report( $analytics_data, $property_id, $sources ) {
	if ( empty( $sources ) ) {
		return array();
	}

	$date_range = new DateRange();
	$date_range->setStartDate( '365daysAgo' );
	$date_range->setEndDate( 'today' );

	$dimensions = array();
	foreach ( array( 'date', 'sessionSource' ) as $dimension_name ) {
		$dimension = new Dimension();
		$dimension->setName( $dimension_name );
		$dimensions[] = $dimension;
	}

	$metrics = array();
	foreach ( array( 'sessions', 'keyEvents' ) as $metric_name ) {
		$metric = new Metric();
		$metric->setName( $metric_name );
		$metrics[] = $metric;
	}

	$escaped = array_map(
		function ( $host ) {
			return str_replace( '.', '\.', $host );
		},
		$sources
	);

	$string_filter = new StringFilter();
	$string_filter->setMatchType( 'FULL_REGEXP' );
	$string_filter->setValue( '(www\.)?(' . implode( '|', $escaped ) . ')' );
	$string_filter->setCaseSensitive( false );

	$filter = new Filter();
	$filter->setFieldName( 'sessionSource' );
	$filter->setStringFilter( $string_filter );

	$filter_expression = new FilterExpression();
	$filter_expression->setFilter( $filter );

	// A stable order, so the pages neither skip nor repeat a row.
	$order_bys = array();
	foreach ( array( 'date', 'sessionSource' ) as $dimension_name ) {
		$by_dimension = new DimensionOrderBy();
		$by_dimension->setDimensionName( $dimension_name );
		$by_dimension->setOrderType( 'ALPHANUMERIC' );

		$order_by = new OrderBy();
		$order_by->setDimension( $by_dimension );
		$order_by->setDesc( false );
		$order_bys[] = $order_by;
	}

	$request = new RunReportRequest();
	$request->setDateRanges( array( $date_range ) );
	$request->setDimensions( $dimensions );
	$request->setMetrics( $metrics );
	$request->setDimensionFilter( $filter_expression );
	$request->setOrderBys( $order_bys );
	$request->setLimit( 10000 );

	// One row per day and source as GA4 spells it: many hosts, or case variants
	// of a utm_source, can go over one page. rowCount is the total of the report.
	$by_date = array();
	$offset  = 0;
	for ( $page = 0; $page < 25; ++$page ) {
		$request->setOffset( $offset );
		$report = $analytics_data->properties->runReport( 'properties/' . $property_id, $request );
		$rows   = $report->getRows();
		$rows   = is_array( $rows ) ? $rows : array();

		foreach ( $rows as $row ) {
			$dimension_values = $row->getDimensionValues();
			$metric_values    = $row->getMetricValues();
			if ( empty( $dimension_values[0] ) || empty( $dimension_values[1] ) || ! is_array( $metric_values ) ) {
				continue;
			}

			$date = (string) $dimension_values[0]->getValue();
			$host = seopress_ga_ai_source_host( $dimension_values[1]->getValue() );
			if ( '' === $host ) {
				continue;
			}

			if ( ! isset( $by_date[ $date ][ $host ] ) ) {
				$by_date[ $date ][ $host ] = array(
					'sessions'  => 0,
					'keyEvents' => 0,
				);
			}
			$by_date[ $date ][ $host ]['sessions']  += isset( $metric_values[0] ) ? (int) round( (float) $metric_values[0]->getValue() ) : 0;
			$by_date[ $date ][ $host ]['keyEvents'] += isset( $metric_values[1] ) ? (int) round( (float) $metric_values[1]->getValue() ) : 0;
		}

		$offset += count( $rows );
		if ( empty( $rows ) || $offset >= (int) $report->getRowCount() ) {
			return $by_date;
		}
	}

	// Totals cut at the last page would pass for the real ones.
	throw new \LengthException( 'The AI assistants report has more rows than SEOPress reads.' );
}

/**
 * Run the AI assistants report for a new stats cache, without letting a failure reach the other figures.
 *
 * @since 10.5.1
 *
 * @param object $analytics_data The \Google\Service\AnalyticsData service, built on an authorized client.
 * @param string $property_id    GA4 property ID.
 *
 * @return array {
 *     @type array|null $by_date Result of seopress_ga_run_ai_report(), null when it failed or no host is listed.
 *     @type array      $sources The hosts the report asked for.
 *     @type bool       $failed  Whether Google could not answer, so the widget can say it.
 * }
 */
function seopress_ga_fetch_ai_report( $analytics_data, $property_id ) {
	$sources = seopress_ga_ai_sources();

	// Nothing measured: zero visits would read as "no AI visit".
	if ( empty( $sources ) ) {
		return array(
			'by_date' => null,
			'sources' => $sources,
			'failed'  => false,
		);
	}

	try {
		return array(
			'by_date' => seopress_ga_run_ai_report( $analytics_data, $property_id, $sources ),
			'sources' => $sources,
			'failed'  => false,
		);
	} catch ( \Throwable $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			seopress_pro_log( 'SEOPress: Google Analytics AI assistants report failed: ' . get_class( $error ) . ' - ' . $error->getMessage(), 'google-analytics' );
		}

		return array(
			'by_date' => null,
			'sources' => $sources,
			'failed'  => true,
		);
	}
}

/**
 * The AI assistants' share of one period of the widget.
 *
 * The period keeps the days of its own sessions report: every AI session is
 * also a session, so no AI day can be missing from it.
 *
 * @since 10.5.1
 *
 * @param array $ai_by_date     Result of seopress_ga_run_ai_report().
 * @param array $dates          Days of the period (YYYYMMDD), in chart order.
 * @param float $total_sessions All the sessions of the period.
 *
 * @return array {
 *     @type array $daily   AI sessions per day, aligned with $dates.
 *     @type array $totals  Sessions, key events and share of all the sessions (percent, null without sessions).
 *     @type array $sources Sessions and key events per host, most sessions first.
 * }
 */
function seopress_ga_ai_period( $ai_by_date, $dates, $total_sessions ) {
	$daily   = array();
	$sources = array();
	$totals  = array(
		'sessions'  => 0,
		'keyEvents' => 0,
		'share'     => null,
	);

	foreach ( $dates as $date ) {
		$day_sessions = 0;
		$day_sources  = isset( $ai_by_date[ (string) $date ] ) && is_array( $ai_by_date[ (string) $date ] ) ? $ai_by_date[ (string) $date ] : array();
		foreach ( $day_sources as $host => $values ) {
			if ( ! isset( $sources[ $host ] ) ) {
				$sources[ $host ] = array(
					'source'    => (string) $host,
					'sessions'  => 0,
					'keyEvents' => 0,
				);
			}
			$sources[ $host ]['sessions']  += (int) $values['sessions'];
			$sources[ $host ]['keyEvents'] += (int) $values['keyEvents'];
			$totals['keyEvents']           += (int) $values['keyEvents'];
			$day_sessions                  += (int) $values['sessions'];
		}
		$totals['sessions'] += $day_sessions;
		$daily[]             = $day_sessions;
	}

	if ( $total_sessions > 0 ) {
		$totals['share'] = round( 100 * $totals['sessions'] / $total_sessions, 2 );
	}

	$sources = array_values( $sources );
	usort(
		$sources,
		function ( $a, $b ) {
			if ( $a['sessions'] === $b['sessions'] ) {
				return strcmp( $a['source'], $b['source'] );
			}
			return $b['sessions'] - $a['sessions'];
		}
	);

	return array(
		'daily'   => $daily,
		'totals'  => $totals,
		'sources' => $sources,
	);
}

/**
 * Add the AI assistants' figures to the cached payload of one period.
 *
 * The daily AI sessions become one more chart metric, "ga_aiSessions".
 *
 * @since 10.5.1
 *
 * @param array      $period         Cached period: labels, metrics and totals.
 * @param array|null $ai_by_date     Result of seopress_ga_run_ai_report(), null when it failed.
 * @param array      $dates          Days of the period (YYYYMMDD), in chart order.
 * @param float      $total_sessions All the sessions of the period.
 *
 * @return array The period, unchanged when there is no AI report.
 */
function seopress_ga_with_ai_period( $period, $ai_by_date, $dates, $total_sessions ) {
	if ( ! is_array( $ai_by_date ) ) {
		return $period;
	}

	$ai_period = seopress_ga_ai_period( $ai_by_date, $dates, $total_sessions );

	$period['metrics']['ga_aiSessions'] = $ai_period['daily'];
	$period['ai']                       = array(
		'totals'  => $ai_period['totals'],
		'sources' => $ai_period['sources'],
	);

	return $period;
}

/**
 * Request Google Analytics.
 *
 * @param boolean     $clear          Is clear cache.
 * @param object|null $analytics_data The \Google\Service\AnalyticsData service to read from; null builds it on the stored connection.
 * @return void
 */
function seopress_request_google_analytics_fn( $clear = false, $analytics_data = null ) {
	if ( seopress_pro_get_service( 'GoogleAnalyticsWidgetsOptionPro' )->getGA4DashboardWidget() === '1' ) {
		return;
	}

	$authOption = seopress_get_service( 'GoogleAnalyticsOption' )->getAuth();
	if ( ( ! empty( $authOption ) || ! empty( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId() ) ) && ! empty( seopress_pro_get_service( 'GoogleAnalyticsOptionPro' )->getAccessToken() ) ) {
		try {
			// get saved data.
			if ( ! $widget_options = get_option( 'seopress_ga_dashboard_widget_options' ) ) {
				$widget_options = array();
			}

			// check if saved data contains content.
			$seopress_ga_dashboard_widget_options_period = isset( $widget_options['period'] ) ? $widget_options['period'] : false;

			$seopress_ga_dashboard_widget_options_type = isset( $widget_options['type'] ) ? $widget_options['type'] : 'ga_sessions';

			// custom content saved by control callback, modify output.
			if ( $seopress_ga_dashboard_widget_options_period ) {
				$period = $seopress_ga_dashboard_widget_options_period;
			} else {
				$period = '30daysAgo';
			}

			$client_id     = seopress_get_service( 'GoogleAnalyticsOption' )->getAuthClientId();
			$client_secret = seopress_get_service( 'GoogleAnalyticsOption' )->getAuthSecretId();

			if ( empty( $client_id ) || empty( $client_secret ) ) {
				return;
			}

			$ga_account   = 'ga:' . $authOption;
			$redirect_uri = admin_url( 'admin.php?page=seopress-google-analytics' );

			require_once SEOPRESS_PRO_PLUGIN_DIR_PATH . '/vendor/autoload.php';

			$client = new \SEOPressPro\Vendor\Google\Client();
			$client->setApplicationName( 'Client_Library_Examples' );
			$client->setClientId( $client_id );
			$client->setClientSecret( $client_secret );
			$client->setRedirectUri( $redirect_uri );
			$client->setScopes( array( 'https://www.googleapis.com/auth/analytics.readonly' ) );
			$client->setApprovalPrompt( 'force' );   // mandatory to get this fucking refreshtoken.
			$client->setAccessType( 'offline' ); // mandatory to get this fucking refreshtoken.
			$client->setIncludeGrantedScopes( true ); // mandatory to get this fucking refreshtoken.
			$client->setPrompt( 'consent' ); // mandatory to get this fucking refreshtoken.

			$client->setAccessToken( seopress_ga_get_stored_token() );

			try {
				$refreshed = seopress_ga_refresh_access_token( $client );
			} catch ( \Throwable $refresh_error ) {
				$refreshed = $refresh_error->getMessage();
			}

			if ( true !== $refreshed ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					seopress_pro_log( 'SEOPress: Google Analytics token refresh failed: ' . seopress_ga_sync_error_text( $refreshed ), 'google-analytics' );
				}

				// Keeps serving the last good result instead of blanking both
				// dashboards on a one-off refresh failure, and records why.
				seopress_ga_sync_failed( $refreshed );
				return;
			}

			$service = new \SEOPressPro\Vendor\Google\Service\AnalyticsReporting( $client );

			// GA4 Stats.
			$all = array();

			/**
			 * Periods exposed by the React Site overview filter.
			 * The currently-selected period feeds the legacy WP widget fields.
			 */
			$ga_periods_to_fetch = array(
				'last1'   => '1daysAgo',
				'last2'   => '2daysAgo',
				'last7'   => '7daysAgo',
				'last30'  => '30daysAgo',
				'last90'  => '90daysAgo',
				'last365' => '365daysAgo',
			);
			$ga_metric_map       = array(
				'ga_sessions'           => 'sessions',
				'ga_users'              => 'newUsers',
				'ga_pageviews'          => 'screenPageViews',
				'ga_avgSessionDuration' => 'averageSessionDuration',
			);
			$ga_periods_data     = array();
			$last_report_error   = null;

			// Get GA4 property ID.
			$property_id = '';
			if ( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId() ) {
				$property_id = seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId();

				// Get GA4 data — one multi-metric report per period. The client
				// carries the token refreshed above.
				$ga4_data = null !== $analytics_data ? $analytics_data : new \SEOPressPro\Vendor\Google\Service\AnalyticsData( $client );

				foreach ( $ga_periods_to_fetch as $period_key => $period_value ) {
					try {
						$by_metric = seopress_ga_run_report( $ga4_data, $property_id, $period_value, $ga_metric_map );
					} catch ( \Throwable $report_error ) {
						// Skip this period on transient failure; keep what we already have.
						$last_report_error = $report_error;
						if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
							seopress_pro_log( 'SEOPress: Google Analytics runReport failed for period ' . $period_value . ': ' . get_class( $report_error ) . ' - ' . $report_error->getMessage(), 'google-analytics' );
						}
						continue;
					}

					$ga_periods_data[ $period_key ] = $by_metric;

					// Feed the legacy `$all[0]` slot for the user-selected period so the
					// WP dashboard widget keeps reading the same shape.
					if ( $period_value === $period ) {
						$all[0] = array(
							'sessions'           => isset( $by_metric['sessions'] ) ? $by_metric['sessions'] : array(),
							'users'              => isset( $by_metric['newUsers'] ) ? $by_metric['newUsers'] : array(),
							'pageviews'          => isset( $by_metric['screenPageViews'] ) ? $by_metric['screenPageViews'] : array(),
							'avgSessionDuration' => isset( $by_metric['averageSessionDuration'] ) ? $by_metric['averageSessionDuration'] : array(),
						);
					}
				}

				// If the saved period didn't match any of our preset values, fall back to last30.
				if ( empty( $all ) && isset( $ga_periods_data['last30'] ) ) {
					$by_metric = $ga_periods_data['last30'];
					$all[0]    = array(
						'sessions'           => isset( $by_metric['sessions'] ) ? $by_metric['sessions'] : array(),
						'users'              => isset( $by_metric['newUsers'] ) ? $by_metric['newUsers'] : array(),
						'pageviews'          => isset( $by_metric['screenPageViews'] ) ? $by_metric['screenPageViews'] : array(),
						'avgSessionDuration' => isset( $by_metric['averageSessionDuration'] ) ? $by_metric['averageSessionDuration'] : array(),
					);
				}
			}

			// Every period failed (e.g. an auth/transport error returned by the
			// GA4 Data API on each runReport call): surface the real error
			// instead of caching a misleading empty success, so the dashboards
			// show the error state and the cause is logged. The per-period catch
			// above already logged the underlying exception under WP_DEBUG.
			if ( empty( $ga_periods_data ) && null !== $last_report_error ) {
				$error_message = $last_report_error->getMessage();
				$decoded_error = json_decode( $error_message, true );

				seopress_ga_sync_failed( null !== $decoded_error ? $decoded_error : $error_message );
				return;
			}

			if ( ! empty( $ga_periods_data ) ) {
				seopress_ga_clear_sync_error();

				// A cached error would otherwise keep the fresh data out until it expires.
				if ( ! seopress_ga_stats_cache_is_valid() ) {
					delete_transient( 'seopress_results_google_analytics' );
				}
			}

			// A forced sync builds the cache again without deleting it first: the
			// AI report below is one more call to Google, and if the process stops
			// there, the last figures must still be served.
			$seopress_results_google_analytics_cache = true === $clear ? false : get_transient( 'seopress_results_google_analytics' );

			if ( false === $seopress_results_google_analytics_cache ) {
				$seopress_results_google_analytics_cache = array();

				// GA4.
				if ( seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId() ) {
					$seopress_results_google_analytics_cache['sessions']  = isset( $all[0]['sessions'] ) && is_array( $all[0]['sessions'] ) ? array_sum( $all[0]['sessions'] ) : 0;
					$seopress_results_google_analytics_cache['users']     = isset( $all[0]['users'] ) && is_array( $all[0]['users'] ) ? array_sum( $all[0]['users'] ) : 0;
					$seopress_results_google_analytics_cache['pageviews'] = isset( $all[0]['pageviews'] ) && is_array( $all[0]['pageviews'] ) ? array_sum( $all[0]['pageviews'] ) : 0;

					$seopress_results_google_analytics_cache['avgSessionDuration'] = 0;
					if ( isset( $all[0]['avgSessionDuration'] ) && is_array( $all[0]['avgSessionDuration'] ) ) {
						$sum     = array_sum( array_map( 'floatval', $all[0]['avgSessionDuration'] ) );
						$divided = count( $all[0]['avgSessionDuration'] );
						if ( 0 === $divided ) {
							$divided = 1;
						}

						$seopress_results_google_analytics_cache['avgSessionDuration'] = gmdate( 'i:s', round( $sum / $divided ) );
					}

					switch ( $seopress_ga_dashboard_widget_options_type ) {
						case 'ga_sessions':
							$ga_sessions_rows                           = $all[0]['sessions'] ?? array();
							$seopress_ga_dashboard_widget_options_title = __( 'Sessions', 'wp-seopress-pro' );
							break;
						case 'ga_users':
							$ga_sessions_rows                           = $all[0]['users'] ?? array();
							$seopress_ga_dashboard_widget_options_title = __( 'Users', 'wp-seopress-pro' );
							break;
						case 'ga_pageviews':
							$ga_sessions_rows                           = $all[0]['pageviews'] ?? array();
							$seopress_ga_dashboard_widget_options_title = __( 'Page Views', 'wp-seopress-pro' );
							break;
						case 'ga_avgSessionDuration':
							$ga_sessions_rows                           = $all[0]['avgSessionDuration'] ?? array();
							$seopress_ga_dashboard_widget_options_title = __( 'Session Duration', 'wp-seopress-pro' );
							break;
						default:
							$ga_sessions_rows                           = $all[0]['sessions'] ?? array();
							$seopress_ga_dashboard_widget_options_title = __( 'Sessions', 'wp-seopress-pro' );
					}

					// Declared on demand: a second sync in the same request must not redeclare it.
					if ( ! function_exists( 'seopress_ga_dashboard_4_get_sessions_labels' ) ) {
						/**
						 * Get sessions labels.
						 *
						 * @param array $ga_date The GA date.
						 * @return array
						 */
						function seopress_ga_dashboard_4_get_sessions_labels( $ga_date ) {
							$labels = array();
							foreach ( $ga_date as $key => $value ) {
								array_push( $labels, date_i18n( get_option( 'date_format' ), strtotime( $key ) ) );
							}

							return $labels;
						}
					}

					// Declared on demand: a second sync in the same request must not redeclare it.
					if ( ! function_exists( 'seopress_ga_dashboard_4_get_sessions_data' ) ) {
						/**
						 * Get sessions data.
						 *
						 * @param array $ga_sessions_rows The GA sessions rows.
						 * @return array
						 */
						function seopress_ga_dashboard_4_get_sessions_data( $ga_sessions_rows ) {
							$data = array();
							foreach ( $ga_sessions_rows as $key => $value ) {
								array_push( $data, $value );
							}

							return $data;
						}
					}
					$seopress_results_google_analytics_cache['sessions_graph_labels'] = seopress_ga_dashboard_4_get_sessions_labels( $ga_sessions_rows );
					$seopress_results_google_analytics_cache['sessions_graph_data']   = seopress_ga_dashboard_4_get_sessions_data( $ga_sessions_rows );
					$seopress_results_google_analytics_cache['sessions_graph_title']  = $seopress_ga_dashboard_widget_options_title;

					// Visits sent by AI assistants, read only when the cache is built
					// again. A failure here leaves the other figures alone, and is
					// kept so the Site overview can tell it from no AI visit.
					$ga_ai_by_date = null;
					if ( ! empty( $ga_periods_data ) ) {
						$ga_ai_report                                  = seopress_ga_fetch_ai_report( $ga4_data, $property_id );
						$ga_ai_by_date                                 = $ga_ai_report['by_date'];
						$seopress_results_google_analytics_cache['ai'] = array(
							'sources' => $ga_ai_report['sources'],
							'failed'  => $ga_ai_report['failed'],
						);
					}

					// Per-period payload consumed by the React Site overview tab.
					$seopress_results_google_analytics_cache['periods'] = array();
					foreach ( $ga_periods_data as $period_key => $by_metric ) {
						$sessions_per_day  = isset( $by_metric['sessions'] ) ? $by_metric['sessions'] : array();
						$users_per_day     = isset( $by_metric['newUsers'] ) ? $by_metric['newUsers'] : array();
						$pageviews_per_day = isset( $by_metric['screenPageViews'] ) ? $by_metric['screenPageViews'] : array();
						$avg_per_day       = isset( $by_metric['averageSessionDuration'] ) ? $by_metric['averageSessionDuration'] : array();

						$labels = array_map(
							function ( $date ) {
								return date_i18n( get_option( 'date_format' ), strtotime( $date ) );
							},
							array_keys( $sessions_per_day )
						);

						$total_sessions   = array_sum( array_map( 'floatval', $sessions_per_day ) );
						$total_users      = array_sum( array_map( 'floatval', $users_per_day ) );
						$total_pageviews  = array_sum( array_map( 'floatval', $pageviews_per_day ) );
						$avg_count        = count( $avg_per_day );
						$avg_duration_sec = 0;
						if ( $avg_count > 0 ) {
							$avg_duration_sec = array_sum( array_map( 'floatval', $avg_per_day ) ) / $avg_count;
						}

						$seopress_results_google_analytics_cache['periods'][ $period_key ] = array(
							'labels'  => $labels,
							'metrics' => array(
								'ga_sessions'           => array_values( array_map( 'floatval', $sessions_per_day ) ),
								'ga_users'              => array_values( array_map( 'floatval', $users_per_day ) ),
								'ga_pageviews'          => array_values( array_map( 'floatval', $pageviews_per_day ) ),
								'ga_avgSessionDuration' => array_values( array_map( 'floatval', $avg_per_day ) ),
							),
							'totals'  => array(
								'sessions'           => (int) $total_sessions,
								'users'              => (int) $total_users,
								'pageviews'          => (int) $total_pageviews,
								'avgSessionDuration' => gmdate( 'i:s', (int) round( $avg_duration_sec ) ),
							),
						);

						$seopress_results_google_analytics_cache['periods'][ $period_key ] = seopress_ga_with_ai_period(
							$seopress_results_google_analytics_cache['periods'][ $period_key ],
							$ga_ai_by_date,
							array_keys( $sessions_per_day ),
							$total_sessions
						);
					}
				}

				// Transient.
				set_transient( 'seopress_results_google_analytics', $seopress_results_google_analytics_cache, 2 * HOUR_IN_SECONDS );
			}

			// Return.
			$seopress_results_google_analytics_transient = get_transient( 'seopress_results_google_analytics' );

			if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
				return;
			}

			wp_send_json_success( $seopress_results_google_analytics_transient );
		} catch ( \Throwable $e ) {
			// Catch \Throwable, not just \Exception: when another active plugin
			// ships its own (prefixed) copy of the Google SDK — e.g. WooCommerce
			// Google Listings & Ads — class resolution across the two copies can
			// surface a \Error/\TypeError (or a foreign exception) from the
			// Google client. Degrading gracefully here keeps the request alive instead
			// of white-screening the admin. See issue #1405; the complete fix is
			// to prefix our bundled Google vendor libraries.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				seopress_pro_log( 'SEOPress: Google Analytics stats fetch failed: ' . $e->getMessage(), 'google-analytics' );
			}

			$error_message = $e->getMessage();
			// Try to decode if it's JSON, otherwise use the message as-is
			$decoded_error = json_decode( $error_message, true );

			// Do not overwrite a previously-good result with an error for two
			// hours: a one-off \Throwable (PHP 8 TypeError, a conflicting Google
			// SDK from another plugin, a token expiring mid-request) would
			// otherwise blank both the WP dashboard widget and the SEOPress Site
			// overview until the cache expires. The error is cached only when
			// there is nothing valid to show, and briefly so the next hourly
			// cron retries instead of latching the failure.
			seopress_ga_sync_failed( null !== $decoded_error ? $decoded_error : $error_message );
		}
	}
}
/**
 * Request GA stats by CRON.
 *
 * @return void
 */
function seopress_request_google_analytics_cron() {
	if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'google-analytics' ) ) {
		seopress_request_google_analytics_fn( true );
	}
}
add_action( 'seopress_google_analytics_cron', 'seopress_request_google_analytics_cron' );

/**
 * Request Google Analytics.
 *
 * @return void
 */
function seopress_request_google_analytics() {
	check_ajax_referer( 'seopress_request_google_analytics_nonce' );
	if ( ( current_user_can( seopress_capability( 'manage_options', 'cron' ) ) || seopress_advanced_security_ga_widget_check() === true ) && is_admin() ) {
		if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'google-analytics' ) ) {
			// Tell the user why a sync produces nothing instead of silently
			// returning zeros: the underlying fetch needs the OAuth token, the
			// API credentials and a property to be in place.
			$has_token = ! empty( seopress_pro_get_service( 'GoogleAnalyticsOptionPro' )->getAccessToken() );
			$has_creds = '' !== (string) seopress_get_service( 'GoogleAnalyticsOption' )->getAuthClientId()
				&& '' !== (string) seopress_get_service( 'GoogleAnalyticsOption' )->getAuthSecretId();
			$has_prop  = '' !== (string) seopress_get_service( 'GoogleAnalyticsOption' )->getGA4PropertId();

			if ( ! $has_creds || ! $has_token || ! $has_prop ) {
				wp_send_json_error( array(
					'message' => __( 'Google Analytics is not fully connected yet. Add your Client ID and Secret ID, connect your Google account, then choose your property.', 'wp-seopress-pro' ),
				) );
			}

			$force = isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
			seopress_request_google_analytics_fn( $force );
		}
	}
}
add_action( 'wp_ajax_seopress_request_google_analytics', 'seopress_request_google_analytics' );

/**
 * The readable part of what Matomo answered.
 *
 * Matomo does not use HTTP status codes for API errors: a refused token comes
 * back as 200 with `{"result":"error","message":"..."}` in the body.
 *
 * @since 10.4.0
 *
 * @param mixed $error A decoded body, a WP_Error, a message, or one of our own codes.
 *
 * @return string Empty for our own codes: Matomo never said them.
 */
function seopress_matomo_sync_error_text( $error ) {
	if ( is_wp_error( $error ) ) {
		return (string) $error->get_error_message();
	}

	if ( is_array( $error ) && ! empty( $error['message'] ) && is_string( $error['message'] ) ) {
		return $error['message'];
	}

	if ( is_string( $error ) && in_array( $error, array( 'unreadable', 'other' ), true ) ) {
		return '';
	}

	if ( is_scalar( $error ) ) {
		return (string) $error;
	}

	return '';
}

/**
 * Classify what went wrong, so the interface can say what to do about it.
 *
 * @since 10.4.0
 *
 * @param mixed $error A decoded body, a WP_Error, or a message.
 *
 * @return string One of token_rejected, unreachable, unreadable, other.
 */
function seopress_matomo_sync_error_reason( $error ) {
	if ( is_wp_error( $error ) ) {
		return 'unreachable';
	}

	if ( 'unreadable' === $error ) {
		return 'unreadable';
	}

	$text = strtolower( seopress_matomo_sync_error_text( $error ) );

	if ( '' === $text ) {
		return 'other';
	}

	// The request asks for English messages. A token Matomo does not know, or
	// one that expired, fails at login ("Unable to authenticate with the
	// provided token. It is either invalid or expired"). A valid token whose
	// user lacks `view` on the site id fails later, on the access level it
	// wanted ("You can't access this resource as it requires 'view' access
	// for the website id = 1").
	if ( false !== strpos( $text, 'authenticate' ) || false !== strpos( $text, 'requires a' ) || false !== strpos( $text, 'access' ) || false !== strpos( $text, 'token_auth' ) ) {
		return 'token_rejected';
	}

	return 'other';
}

/**
 * Record a failed Matomo sync.
 *
 * @since 10.4.0
 *
 * @param mixed       $error    A decoded body, a WP_Error, or one of our own codes.
 * @param string|null $response What to show as Matomo's answer when $error does
 *                              not carry it, such as the HTTP status of a body
 *                              that could not be read.
 *
 * @return void
 */
function seopress_matomo_record_sync_error( $error, $response = null ) {
	update_option(
		'seopress_matomo_sync_error',
		array(
			'reason'   => seopress_matomo_sync_error_reason( $error ),
			'response' => null !== $response ? (string) $response : seopress_matomo_sync_error_text( $error ),
			'time'     => time(),
		),
		false
	);
}

/**
 * Forget the last Matomo sync failure.
 *
 * @since 10.4.0
 *
 * @return void
 */
function seopress_matomo_clear_sync_error() {
	delete_option( 'seopress_matomo_sync_error' );
}

/**
 * The last Matomo sync failure, ready to display.
 *
 * Translated when read, not when recorded: the cron runs in the site
 * language, the person reading may use another one.
 *
 * @since 10.4.0
 *
 * @return array|null
 */
function seopress_matomo_get_sync_error() {
	$error = get_option( 'seopress_matomo_sync_error' );

	if ( ! is_array( $error ) || empty( $error['reason'] ) ) {
		return null;
	}

	$reason = (string) $error['reason'];
	$time   = isset( $error['time'] ) ? (int) $error['time'] : 0;

	switch ( $reason ) {
		case 'token_rejected':
			$summary = __( 'Matomo refused the API token.', 'wp-seopress-pro' );
			$hint    = __( 'Check that the token still exists in Matomo under Administration > Personal > Security, and that the user it belongs to has at least "view" access to the site ID set here.', 'wp-seopress-pro' );
			break;
		case 'unreachable':
			$summary = __( 'Your Matomo instance could not be reached.', 'wp-seopress-pro' );
			$hint    = __( 'Check the Matomo URL, that the instance is up, and that its TLS certificate is valid.', 'wp-seopress-pro' );
			break;
		case 'unreadable':
			$summary = __( 'Matomo answered something we could not read.', 'wp-seopress-pro' );
			$hint    = __( 'The URL may point at a page rather than at the Matomo API endpoint, or a security layer may be intercepting the request.', 'wp-seopress-pro' );
			break;
		default:
			$reason  = 'other';
			$summary = __( 'The last sync with Matomo failed.', 'wp-seopress-pro' );
			$hint    = '';
	}

	return array(
		'reason'   => $reason,
		'summary'  => $summary,
		'hint'     => $hint,
		'response' => isset( $error['response'] ) ? (string) $error['response'] : '',
		'time'     => $time,
		'date'     => $time > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : '',
	);
}

/**
 * Whether the cached Matomo stats are the marker of a failed sync.
 *
 * @since 10.4.0
 *
 * @param mixed $cached The seopress_results_matomo transient.
 *
 * @return bool
 */
function seopress_matomo_cache_is_failure( $cached ) {
	return is_array( $cached ) && isset( $cached['error'] );
}

/**
 * End a manual sync that failed with a JSON error, the way the Google
 * Analytics sync does. The cron has nobody to answer.
 *
 * @since 10.4.0
 *
 * @return void
 */
function seopress_matomo_sync_failed() {
	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return;
	}

	$sync_error = seopress_matomo_get_sync_error();

	wp_send_json_error(
		array(
			'message' => null !== $sync_error ? $sync_error['summary'] : __( 'The last sync with Matomo failed.', 'wp-seopress-pro' ),
			'error'   => $sync_error,
		)
	);
}

/**
 * Whether a decoded Matomo body is an error rather than a report.
 *
 * @since 10.4.0
 *
 * @param array $decoded A decoded response body.
 *
 * @return bool
 */
function seopress_matomo_body_is_error( $decoded ) {
	return is_array( $decoded ) && isset( $decoded['result'] ) && 'error' === $decoded['result'];
}

/**
 * Request Matomo stats.
 *
 * @param boolean $clear Is clear cache.
 * @return void|string
 */
function seopress_request_matomo_analytics_fn( $clear = false ) {
	if ( seopress_pro_get_service( 'GoogleAnalyticsWidgetsOptionPro' )->getMatomoDashboardWidget() === '1' ) {
		return;
	}

	// Clear cache if CRON.
	if ( true === $clear ) {
		delete_transient( 'seopress_results_matomo' );
	}

	if ( false === ( $seopress_results_matomo_cache = get_transient( 'seopress_results_matomo' ) ) ) {
		$seopress_results_matomo_cache = array();

		$matomo_id = seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoId() ? seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoId() : null;

		if ( empty( $matomo_id ) ) {
			return;
		}

		$site_id = seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoSiteId() ? seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoSiteId() : null;

		if ( empty( $site_id ) ) {
			return;
		}

		$auth_token = seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoAuthToken() ? seopress_get_service( 'GoogleAnalyticsOption' )->getMatomoAuthToken() : null;

		// No token is not a failed sync: a site that uses Matomo for tracking
		// only never sets one. The dashboard asks for it instead.
		if ( empty( $auth_token ) ) {
			return;
		}

		// get saved data.
		if ( ! $widget_options = get_option( 'seopress_matomo_dashboard_widget_options' ) ) {
			$widget_options = array();
		}

		// check if saved data contains content.
		$seopress_matomo_dashboard_widget_options_period = isset( $widget_options['period'] ) ? $widget_options['period'] : false;

		$seopress_matomo_dashboard_widget_options_type = isset( $widget_options['type'] ) ? $widget_options['type'] : 'nb_visits';

		// custom content saved by control callback, modify output.
		if ( $seopress_matomo_dashboard_widget_options_period ) {
			$period = $seopress_matomo_dashboard_widget_options_period;
		} else {
			$period = 'last30';
		}

		$url = 'https://' . $matomo_id;

		/**
		 * Periods exposed by the React Site overview filter.
		 * The legacy WP dashboard widget always reads whichever one matches `$period`.
		 */
		$periods_to_fetch = array( 'last1', 'last2', 'last7', 'last30', 'last90', 'last365' );
		if ( ! in_array( $period, $periods_to_fetch, true ) ) {
			$periods_to_fetch[] = $period;
		}

		$fetched_periods = array();
		$response        = null;
		$request_error   = null;
		$request_detail  = null;

		foreach ( $periods_to_fetch as $period_key ) {
			$body = array(
				'module'          => 'API',
				'method'          => 'API.getProcessedReport',
				'idSite'          => $site_id,
				'date'            => $period_key,
				'period'          => 'day',
				'apiModule'       => 'VisitsSummary',
				'apiAction'       => 'get',
				'format'          => 'json',
				'token_auth'      => $auth_token,
				'filter_truncate' => 5,
				'language'        => 'en',
			);

			$args = array(
				'blocking'  => true,
				'timeout'   => 10,
				'body'      => $body,
			);

			/**
			 * Filter whether the Matomo request validates the TLS certificate.
			 *
			 * The request carries the Matomo `token_auth`, so verification is on
			 * by default. Self-hosted instances behind a self-signed certificate
			 * can opt out, accepting that the token then travels over a
			 * connection an active network attacker can read.
			 *
			 * @since 10.2.0
			 *
			 * @param bool   $sslverify Whether to verify the certificate. Default true.
			 * @param string $url       The Matomo endpoint being called.
			 */
			$args['sslverify'] = (bool) apply_filters( 'seopress_matomo_request_sslverify', true, $url );

			$raw = wp_remote_post( $url, $args );
			if ( is_wp_error( $raw ) ) {
				$request_error  = $raw;
				$request_detail = null;

				// Each request waits up to its timeout: an instance that did not
				// answer the first one is not asked six more times.
				if ( empty( $fetched_periods ) ) {
					break;
				}

				continue;
			}
			$single = json_decode( wp_remote_retrieve_body( $raw ), true );
			if ( ! is_array( $single ) ) {
				$request_error  = 'unreadable';
				$request_detail = sprintf( 'HTTP %d', (int) wp_remote_retrieve_response_code( $raw ) );
				continue;
			}

			// Matomo answers 200 with an error body rather than a status code, so
			// this shape passes every type check above and used to travel on as if
			// it were a report.
			if ( seopress_matomo_body_is_error( $single ) ) {
				$request_error  = $single;
				$request_detail = null;

				// The same token is refused for every period, and Matomo counts
				// each refusal against its brute force protection.
				if ( 'token_rejected' === seopress_matomo_sync_error_reason( $single ) ) {
					break;
				}

				continue;
			}

			$fetched_periods[ $period_key ] = $single;

			// Keep the user-selected period as the base response so legacy fields
			// (`all`, `sessions_graph_*`) target the period the WP widget expects.
			if ( $period_key === $period ) {
				$response = $single;
			}
		}

		if ( null === $response && ! empty( $fetched_periods ) ) {
			$response = reset( $fetched_periods );
		}

		if ( ! is_array( $response ) ) {
			// Nothing usable came back. Recording why is the whole point: an empty
			// widget is otherwise indistinguishable from a site with no visitors,
			// which is how a broken token went unnoticed for a year.
			seopress_matomo_record_sync_error( null !== $request_error ? $request_error : 'other', $request_detail );

			// Cache the failure briefly rather than for the full two hours, so a
			// corrected token is picked up on the next run instead of tomorrow.
			// Only a marker: the message is translated when it is read.
			set_transient( 'seopress_results_matomo', array( 'error' => true ), 5 * MINUTE_IN_SECONDS );

			seopress_matomo_sync_failed();

			return;
		}

		switch ( $seopress_matomo_dashboard_widget_options_type ) {
			case 'nb_uniq_visitors':
				$widget_title = __( 'Unique visitors', 'wp-seopress-pro' );
				break;
			case 'nb_visits':
				$widget_title = __( 'Visits', 'wp-seopress-pro' );
				break;
			case 'max_actions':
				$widget_title = __( 'Maximum actions in one visit', 'wp-seopress-pro' );
				break;
			case 'nb_actions_per_visit':
				$widget_title = __( 'Average actions per visit', 'wp-seopress-pro' );
				break;
			case 'bounce_rate':
				$widget_title = __( 'Bounce Rate', 'wp-seopress-pro' );
				break;
			case 'avg_time_on_site':
				$widget_title = __( 'Avg. Visit Duration (in seconds)', 'wp-seopress-pro' );
				break;
			default:
				$widget_title = __( 'Unique visitors', 'wp-seopress-pro' );
		}

		/**
		 * Get sessions labels.
		 *
		 * @param array $rows The rows.
		 * @return array
		 */
		function seopress_matomo_get_sessions_labels( $rows ) {
			$labels = array();

			if ( is_array( $rows ) && isset( $rows['reportMetadata'] ) ) {
				$rows = $rows['reportMetadata'];
				foreach ( $rows as $key => $value ) {
					if ( isset( $key ) ) {
						$labels[] = date_i18n( get_option( 'date_format' ), strtotime( $key ) );
					} else {
						$labels[] = 0;
					}
				}
			}
			return $labels;
		}

		/**
		 * Get sessions data.
		 *
		 * @param array  $rows The rows.
		 * @param string $seopress_matomo_dashboard_widget_options_type The options type.
		 * @return array
		 */
		function seopress_matomo_get_sessions_data( $rows, $seopress_matomo_dashboard_widget_options_type ) {
			$data = array();
			if ( is_array( $rows ) && isset( $rows['reportData'] ) ) {
				$rows = array_values( $rows['reportData'] );
				foreach ( $rows as $key => $value ) {
					if ( isset( $value[ $seopress_matomo_dashboard_widget_options_type ] ) ) {
						// Bounce rate: remove %.
						if ( 'bounce_rate' === $seopress_matomo_dashboard_widget_options_type ) {
							$value[ $seopress_matomo_dashboard_widget_options_type ] = rtrim( $value[ $seopress_matomo_dashboard_widget_options_type ], '%' );
						}

						// Average time: convert to seconds.
						if ( 'avg_time_on_site' === $seopress_matomo_dashboard_widget_options_type ) {
							$value[ $seopress_matomo_dashboard_widget_options_type ] = strtotime( "1970-01-01 $value[$seopress_matomo_dashboard_widget_options_type] UTC" );
						}

						$data[] = $value[ $seopress_matomo_dashboard_widget_options_type ] ? $value[ $seopress_matomo_dashboard_widget_options_type ] : 0;
					} else {
						$data[] = 0;
					}
				}
			}
			return $data;
		}

		/**
		 * Convert timestamp to seconds.
		 *
		 * @param string $n The timestamp.
		 * @return int
		 */
		function seopress_timestamp_to_seconds( $n ) {
			return strtotime( "1970-01-01 $n UTC" );
		}

		/**
		 * Remove percentage.
		 *
		 * @param string $n The value.
		 * @return string
		 */
		function seopress_remove_pourcentage( $n ) {
			return rtrim( $n, '%' );
		}

		/**
		 * Get all data.
		 *
		 * @param array $rows The rows.
		 * @return array
		 */
		function seopress_matomo_get_all_data( $rows ) {
			$data = array();

			// Guarded like its sibling above: an unexpected payload reaching here
			// used to emit "Undefined array key reportData" on PHP 8.
			if ( ! is_array( $rows ) || ! isset( $rows['reportData'] ) ) {
				return $data;
			}

			$rows = $rows['reportData'];

			if ( ! is_array( $rows ) ) {
				return $data;
			}

			if ( empty( $rows ) ) {
				return $data;
			}

			// Unique Visitors.
			$data['nb_uniq_visitors'] = array_sum( array_column( $rows, 'nb_uniq_visitors' ) );

			// Visits.
			$data['nb_visits'] = array_sum( array_column( $rows, 'nb_visits' ) );

			// Max actions.
			$max_actions         = array_column( $rows, 'max_actions' );
			$data['max_actions'] = ! empty( $max_actions ) ? max( $max_actions ) : null;

			// Actions per visit.
			$data['nb_actions_per_visit'] = array_column( $rows, 'nb_actions_per_visit' );
			$count                        = count( $data['nb_actions_per_visit'] );
			if ( $count > 1 ) {
				$data['nb_actions_per_visit'] = round( array_sum( $data['nb_actions_per_visit'] ) / $count, 2 );
			} else {
				// Guard the single/empty case: an empty column (a partial Matomo
				// report) has no index 0, which warns on PHP 8.
				$data['nb_actions_per_visit'] = 1 === $count ? $data['nb_actions_per_visit'][0] : 0;
			}

			// Bounce rate.
			$data['bounce_rate'] = array_map( 'seopress_remove_pourcentage', array_column( $rows, 'bounce_rate' ) );
			$count               = count( $data['bounce_rate'] );
			if ( $count > 1 ) {
				$data['bounce_rate'] = round( array_sum( $data['bounce_rate'] ) / $count, 2 );
			} else {
				$data['bounce_rate'] = 1 === $count ? $data['bounce_rate'][0] : 0;
			}

			// Avg. Visit Duration.
			$data['avg_time_on_site'] = array_map( 'seopress_timestamp_to_seconds', array_column( $rows, 'avg_time_on_site' ) );
			$count                    = count( $data['avg_time_on_site'] );
			if ( $count > 1 ) {
				$data['avg_time_on_site'] = round( array_sum( $data['avg_time_on_site'] ) / $count, 2 );
			} else {
				$data['avg_time_on_site'] = 1 === $count ? $data['avg_time_on_site'][0] : 0;
			}

			return $data;
		}

		if ( ! is_wp_error( $response ) ) {
			$response['sessions_graph_labels'] = seopress_matomo_get_sessions_labels( $response );
			$response['sessions_graph_data']   = seopress_matomo_get_sessions_data( $response, $seopress_matomo_dashboard_widget_options_type );
			$response['sessions_graph_title']  = $widget_title;
			$response['all']                   = seopress_matomo_get_all_data( $response );

			// Per-period payload consumed by the React Site overview tab.
			// One Matomo VisitsSummary call returns every metric per day, so we
			// reuse each fetched response to build labels + all 6 metric series
			// + period totals without extra HTTP traffic.
			$metric_keys         = array( 'nb_visits', 'nb_uniq_visitors', 'max_actions', 'nb_actions_per_visit', 'bounce_rate', 'avg_time_on_site' );
			$response['periods'] = array();
			foreach ( $fetched_periods as $period_key => $period_response ) {
				$labels  = seopress_matomo_get_sessions_labels( $period_response );
				$metrics = array();
				foreach ( $metric_keys as $metric_key ) {
					$metrics[ $metric_key ] = seopress_matomo_get_sessions_data( $period_response, $metric_key );
				}
				$response['periods'][ $period_key ] = array(
					'labels'  => $labels,
					'metrics' => $metrics,
					'totals'  => seopress_matomo_get_all_data( $period_response ),
				);
			}

			// Transient.
			seopress_matomo_clear_sync_error();
			set_transient( 'seopress_results_matomo', $response, 2 * HOUR_IN_SECONDS );
		}
	}
	// Return.
	$seopress_results_matomo_transient = get_transient( 'seopress_results_matomo' );

	// A failure cached by an earlier run in the last five minutes.
	if ( seopress_matomo_cache_is_failure( $seopress_results_matomo_transient ) ) {
		seopress_matomo_sync_failed();

		return;
	}

	if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
		return;
	}

	wp_send_json_success( $seopress_results_matomo_transient );
}
/**
 * Request Matomo Analytics by CRON.
 *
 * @return void
 */
function seopress_request_matomo_analytics_cron() {
	if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'google-analytics' ) ) {
		seopress_request_matomo_analytics_fn( true );
	}
}
add_action( 'seopress_matomo_analytics_cron', 'seopress_request_matomo_analytics_cron' );

/**
 * Request Matomo Analytics.
 *
 * @return void
 */
function seopress_request_matomo_analytics() {
	check_ajax_referer( 'seopress_request_matomo_analytics_nonce' );

	if ( ( current_user_can( seopress_capability( 'manage_options', 'cron' ) ) || seopress_advanced_security_matomo_widget_check() === true ) && is_admin() ) {
		if ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( 'google-analytics' ) ) {
			$force = isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
			seopress_request_matomo_analytics_fn( $force );
		}
	}
}
add_action( 'wp_ajax_seopress_request_matomo_analytics', 'seopress_request_matomo_analytics' );

/**
 * Send 404 weekly email notifications.
 *
 * @return void
 */
function seopress_404_send_alert() {
	$to      = seopress_pro_get_service( 'OptionPro' )->get404RedirectEnableMailsFrom();
	$subject = /* translators: %s name of the site from General settings */ sprintf( __( '404 alert - %s', 'wp-seopress-pro' ), get_bloginfo( 'name' ) );
	$content = '';

	// Get the Latest 404 errors.
	$args = array(
		'date_query'     => array(
			array(
				'column' => 'post_date_gmt',
				'after'  => '1 week ago',
			),
		),
		'posts_per_page' => 10,
		'post_type'      => 'seopress_404',
		'meta_key'       => '_seopress_redirections_type',
		'meta_compare'   => 'NOT EXISTS',
	);

	$args = apply_filters( 'seopress_404_email_alerts_latest_query', $args );

	$latest_404_query = new WP_Query( $args );

	if ( $latest_404_query->have_posts() ) {
		$errors['latest'] = array();
		while ( $latest_404_query->have_posts() ) {
			$latest_404_query->the_post();

			$errors['latest'][] = array(
				'url'   => get_the_title(),
				'count' => get_post_meta( get_the_ID(), 'seopress_404_count', true ),
			);
		}
		wp_reset_postdata();
	}

	if ( ! empty( $errors['latest'] ) ) {
		$content .= '<h2>' . __( 'Latest 404 errors since 1 week', 'wp-seopress-pro' ) . '</h2>';
		$content .= '<ul>';
		foreach ( $errors['latest'] as $error ) {
			$hits     = ! empty( $error['count'] ) ? ' - ' . $error['count'] . __( ' Hits', 'wp-seopress-pro' ) : '';
			$content .= '<li>' . get_home_url() . '/' . $error['url'] . $hits . '</li>';
		}
		$content .= '</ul>';
	}

	// Get the top 404 errors.
	$args = array(
		'posts_per_page' => 10,
		'post_type'      => 'seopress_404',
		'meta_key'       => 'seopress_404_count',
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'     => 'seopress_404_count',
				'compare' => 'EXISTS',
				'type'    => 'NUMERIC',
			),
			array(
				'key'     => '_seopress_redirections_type',
				'compare' => 'NOT EXISTS',
			),
		),
		'order'          => 'DESC',
		'orderby'        => 'meta_value_num',
	);

	$args = apply_filters( 'seopress_404_email_alerts_top_query', $args );

	$top_404_query = new WP_Query( $args );

	if ( $top_404_query->have_posts() ) {
		$errors['top'] = array();
		while ( $top_404_query->have_posts() ) {
			$top_404_query->the_post();

			$errors['top'][] = array(
				'url'   => get_the_title(),
				'count' => get_post_meta( get_the_ID(), 'seopress_404_count', true ),
			);
		}
		wp_reset_postdata();
	}

	if ( ! empty( $errors['top'] ) ) {
		$content .= '<h2>' . __( 'Top 404 errors', 'wp-seopress-pro' ) . '</h2>';
		$content .= '<ul>';
		foreach ( $errors['top'] as $error ) {
			$hits     = ! empty( $error['count'] ) ? ' - ' . $error['count'] . __( ' Hits', 'wp-seopress-pro' ) : '';
			$content .= '<li>' . get_home_url() . '/' . $error['url'] . $hits . '</li>';
		}
		$content .= '</ul>';
	}

	if ( ! empty( $content ) ) {
		// Use the new EmailService.
		$email_service       = \SEOPress\Services\Email\EmailService::get_instance();
		$unsubscribe_service = new \SEOPressPro\Services\Email\UnsubscribeService();

		// Add the view all 404 errors button.
		$content .= '<p style="text-align: center;"><a class="button" href="' . esc_url( admin_url( 'admin.php?page=seopress-redirections&view=404' ) ) . '">' . __( 'View all 404 errors', 'wp-seopress-pro' ) . '</a></p>';

		// Send individual emails so each recipient gets their own unsubscribe link.
		$recipients = array_filter( array_map( 'trim', explode( ',', $to ) ) );

		foreach ( $recipients as $recipient ) {
			$email_args = array(
				'header_subject'  => $subject,
				'footer_text'     => sprintf(
					/* translators: %s site name */
					esc_html__( 'Sent from %s', 'wp-seopress-pro' ),
					get_bloginfo( 'name' )
				),
				'text_color'      => '#505050',
				'bg_color'        => '#F9F9F9',
				'unsubscribe_url' => $unsubscribe_service->get_unsubscribe_url( $recipient, '404_alerts' ),
			);

			$email_service->send( $recipient, $subject, $content, $email_args );
		}
	}
}

/**
 * Send 404 email alerts by CRON.
 *
 * @return void
 */
function seopress_404_send_alert_cron() {
	if ( ( function_exists( 'seopress_get_toggle_option' ) && '1' === seopress_get_toggle_option( '404' ) ) && '1' === seopress_pro_get_service( 'OptionPro' )->get404RedirectEnableMails() && '' !== seopress_pro_get_service( 'OptionPro' )->get404RedirectEnableMailsFrom() ) {
		seopress_404_send_alert();
	}
}
add_action( 'seopress_404_email_alerts_cron', 'seopress_404_send_alert_cron' );

/**
 * 404 Cleaning CRON.
 *
 * @param boolean $force Is force.
 * @return void
 */
function seopress_404_cron_cleaning_action( $force = false ) {
	if ( '1' === seopress_pro_get_service( 'OptionPro' )->get404Cleaning() || true === $force ) {
		$args = array(
			'date_query'     => array(
				array(
					'column' => 'post_date_gmt',
					'before' => '1 month ago',
				),
			),
			'posts_per_page' => -1,
			'post_type'      => 'seopress_404',
			'meta_key'       => '_seopress_redirections_type',
			'meta_compare'   => 'NOT EXISTS',
		);

		$args = apply_filters( 'seopress_404_cleaning_query', $args );

		// The Query.
		$old_404_query = new WP_Query( $args );

		// The Loop.
		if ( $old_404_query->have_posts() ) {
			while ( $old_404_query->have_posts() ) {
				$old_404_query->the_post();
				wp_delete_post( get_the_ID(), true );
			}
			/* Restore original Post Data */
			wp_reset_postdata();
		}
	}
}
add_action( 'seopress_404_cron_cleaning', 'seopress_404_cron_cleaning_action', 10, 1 );

/**
 * Remove the files a CSV import wizard left behind.
 *
 * The wizard deletes its file the moment the import finishes, so this only ever
 * finds one that was uploaded and then abandoned at the mapping step.
 *
 * @since 10.3.0
 *
 * @return void
 */
function seopress_cleanup_import_files_cron_action() {
	if ( ! function_exists( 'seopress_cleanup_import_files' ) ) {
		return;
	}

	seopress_cleanup_import_files();
}
add_action( 'seopress_cleanup_import_files_cron', 'seopress_cleanup_import_files_cron_action' );

/**
 * Get Insights from Google Search Console.
 *
 * @return void
 */
function seopress_get_insights_gsc_cron() {
	// Check if GSC toggle is ON.
	if ( seopress_get_service( 'ToggleOption' )->getToggleInspectUrl() !== '1' ) {
		return;
	}

	// Get Google API Key.
	$options        = get_option( 'seopress_instant_indexing_option_name' );
	$google_api_key = isset( $options['seopress_instant_indexing_google_api_key'] ) ? $options['seopress_instant_indexing_google_api_key'] : '';

	if ( empty( $google_api_key ) ) {
		return;
	}

	try {
		$service = seopress_pro_get_service( 'SearchConsole' );

		$response = $service->handle();
		if ( 'error' === $response['status'] ) {
			return;
		}

		foreach ( $response['data'] as $row ) {
			$result = $service->saveDataFromRowResult( $row );
		}
	} catch ( \Throwable $e ) {
		// Catch \Throwable so a bundled-Google-SDK collision with another
		// plugin (see issue #1405) degrades gracefully instead of fataling.
	}
}
add_action( 'seopress_insights_gsc_cron', 'seopress_get_insights_gsc_cron' );

/**
 * Send emails / Slack SEO alerts.
 *
 * @return void
 */
function seopress_send_alerts_cron() {
	// Check if SEO Alerts toggle is ON.
	if ( seopress_get_service( 'ToggleOption' )->getToggleAlerts() !== '1' ) {
		return;
	}

	// Check if email/slack webhook are set.
	if ( empty( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsRecipients() ) && empty( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsSlackWebhookUrl() ) ) {
		return;
	}

	// Init.
	$alerts                 = array();
	$alerts['noindex']      = false;
	$alerts['robots']       = false;
	$alerts['xml_sitemaps'] = false;
	$sitemap_errors         = array();

	// Check noindex on homepage.
	if ( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsNoIndex() === '1' ) {
		$alerts['noindex'] = false;

		$args = array(
			'blocking'    => true,
			'timeout'     => 10,
			'redirection' => 1,
		);

		$args = apply_filters( 'seopress_seo_alerts_homepage_args', $args );

		$response = wp_remote_get( get_home_url(), $args );

		if ( ! is_wp_error( $response ) ) {
			$body = wp_remote_retrieve_body( $response );

			// Load HTML into DOMDocument.
			$dom = new DOMDocument();
			libxml_use_internal_errors( true ); // Suppress errors for malformed HTML.
			if ( $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $body ) ) {
				$xpath = new DOMXPath( $dom );

				// Find meta robots tag.
				$meta_robots = $xpath->query( '//meta[@name="robots"]' );

				if ( $meta_robots->length > 0 ) {
					$content = $meta_robots->item( 0 )->getAttribute( 'content' );
					if ( strpos( $content, 'noindex' ) !== false ) {
						// "noindex" found.
						$alerts['noindex'] = true;
					}
				}
			}
			libxml_clear_errors(); // Clear libxml errors.
		}
	}

	// Check robots.txt file.
	if ( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsRobotsTxt() === '1' ) {
		$alerts['robots'] = false;

		$args = array(
			'blocking'    => true,
			'timeout'     => 10,
			'redirection' => 1,
		);

		$args = apply_filters( 'seopress_seo_alerts_robots_args', $args );

		$test = wp_remote_retrieve_response_code( wp_remote_get( seopress_pro_get_robots_txt_alert_url(), $args ) );

		if ( is_wp_error( $test ) || 200 !== $test ) {
			$alerts['robots'] = true;
		}
	}

	// Check XML sitemaps using the comprehensive diagnostic from the free plugin.
	// Only error-severity issues raise an alert; a disabled sitemap is skipped.
	if ( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsXMLSitemaps() === '1' ) {
		$sitemap_result         = seopress_pro_get_service( 'SitemapAlert' )->evaluate();
		$alerts['xml_sitemaps'] = (bool) $sitemap_result['has_error'];
		$sitemap_errors         = $sitemap_result['errors'];
	}

	// Only notify on a new failure (transition from ok to error) so the same
	// problem is not re-sent on every run.
	$last_state = get_option( 'seopress_seo_alerts_last_state', array() );
	if ( ! is_array( $last_state ) ) {
		$last_state = array();
	}

	$has_new_failure = false;
	foreach ( $alerts as $alert_key => $is_failing ) {
		if ( $is_failing && empty( $last_state[ $alert_key ] ) ) {
			$has_new_failure = true;
		}
	}

	update_option( 'seopress_seo_alerts_last_state', $alerts, false );

	// Email alerts.
	if ( ! empty( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsRecipients() ) ) {
		if ( $has_new_failure ) {
			$to      = seopress_pro_get_service( 'OptionPro' )->getSEOAlertsRecipients();
			$subject = /* translators: %s name of the site from General settings */ sprintf( __( 'SEO Alerts - %s', 'wp-seopress-pro' ), get_bloginfo( 'name' ) );
			$content = '';

			if ( ! empty( $alerts ) ) {
				$content .= '<ul>';

				if ( true === $alerts['noindex'] ) {
					$content .= '<li>' . sprintf(
						/* translators: %1$s homepage URL, %2$s homepage URL */
						wp_kses_post( __( '⚠️ Your <strong>homepage</strong> has a <code>noindex</code> meta robots. Please check it at <a href="%1$s" target="_blank">%2$s</a>', 'wp-seopress-pro' ) ),
						esc_url( get_home_url() ),
						esc_url( get_home_url() )
					) . '</li>';
				}
				if ( true === $alerts['robots'] ) {
					$robots_txt_url = seopress_pro_get_robots_txt_alert_url();
					$content       .= '<li>' . sprintf(
						/* translators: %1$s robots.txt URL, %2$s robots.txt URL */
						wp_kses_post( __( '⚠️ Your <code>robots.txt</code> file returns an error. Please check it at <a href="%1$s" target="_blank">%2$s</a>', 'wp-seopress-pro' ) ),
						esc_url( $robots_txt_url ),
						esc_url( $robots_txt_url )
					) . '</li>';
				}
				if ( true === $alerts['xml_sitemaps'] ) {
					$content .= '<li>' . sprintf(
						/* translators: %1$s XML sitemap URL, %2$s XML sitemap URL */
						wp_kses_post( __( '⚠️ Your <strong>XML sitemap</strong> has errors. Index sitemap: <a href="%1$s" target="_blank">%2$s</a>', 'wp-seopress-pro' ) ),
						esc_url( get_home_url() . '/sitemaps.xml' ),
						esc_url( get_home_url() . '/sitemaps.xml' )
					);

					if ( ! empty( $sitemap_errors ) ) {
						$content .= '<ul>';
						foreach ( $sitemap_errors as $sitemap_error ) {
							$content .= '<li>' . esc_html( $sitemap_error['label'] ) . ': ' . esc_html( $sitemap_error['message'] ) . '</li>';
						}
						$content .= '</ul>';
					}

					$content .= '</li>';
				}

				$content .= '</ul>';
			}

			// Add notification management link.
			$content .= '<p>' . sprintf(
				/* translators: %s manage notifications URL */
				wp_kses_post( __( 'You are receiving this email because SEO alerts are enabled on your WordPress site. <a href="%s">Manage notifications</a>', 'wp-seopress-pro' ) ),
				esc_url( admin_url( 'admin.php?page=seopress-pro-page#tab=tab_seopress_alerts' ) )
			) . '</p>';

			// Use the new EmailService.
			$email_service       = \SEOPress\Services\Email\EmailService::get_instance();
			$unsubscribe_service = new \SEOPressPro\Services\Email\UnsubscribeService();

			// Send individual emails so each recipient gets their own unsubscribe link.
			$recipients = array_filter( array_map( 'trim', explode( ',', $to ) ) );

			foreach ( $recipients as $recipient ) {
				$email_args = array(
					'header_subject'  => $subject,
					'footer_text'     => sprintf(
						/* translators: %s site name */
						esc_html__( 'Sent from %s', 'wp-seopress-pro' ),
						get_bloginfo( 'name' )
					),
					'text_color'      => '#505050',
					'bg_color'        => '#F9F9F9',
					'unsubscribe_url' => $unsubscribe_service->get_unsubscribe_url( $recipient, 'seo_alerts' ),
				);

				if ( ! empty( $content ) ) {
					$email_service->send( $recipient, $subject, $content, $email_args );
				}
			}
		}
	}

	// Slack alerts.
	if ( ! empty( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsSlackWebhookUrl() ) ) {
		if ( $has_new_failure ) {
			$title = '🔔 ' . __( 'SEO Alerts', 'wp-seopress-pro' );

			$body = array(
				'blocks' => array(
					array(
						'type' => 'header',
						'text' => array(
							'type'  => 'plain_text',
							'text'  => $title,
							'emoji' => true,
						),
					),
				),
			);
			if ( true === $alerts['noindex'] ) {
				$body['blocks'][] =
				array(
					'type' => 'section',
					'text' => array(
						'type' => 'mrkdwn',
						'text' => '⚠️ Your *homepage* has a `noindex` meta robots. Please check it at ' . get_home_url(),
					),
				);
			}
			if ( true === $alerts['robots'] ) {
				$body['blocks'][] =
				array(
					'type' => 'section',
					'text' => array(
						'type' => 'mrkdwn',
						'text' => '⚠️ Your `robots.txt` file returns an error. Please check it at ' . seopress_pro_get_robots_txt_alert_url(),
					),
				);
			}
			if ( true === $alerts['xml_sitemaps'] ) {
				$sitemap_text = '⚠️ Your *XML sitemap* has errors. Index sitemap: ' . get_home_url() . '/sitemaps.xml';
				foreach ( $sitemap_errors as $sitemap_error ) {
					$sitemap_text .= "\n• " . $sitemap_error['label'] . ': ' . $sitemap_error['message'];
				}
				$body['blocks'][] = array(
					'type' => 'section',
					'text' => array(
						'type' => 'mrkdwn',
						'text' => $sitemap_text,
					),
				);
			}

			$args = array(
				'method'     => 'POST',
				'headers'    => array(
					'Content-type' => 'application/json',
				),
				'user-agent' => 'WordPress/' . get_bloginfo( 'version' ),
				'timeout'    => 15,
				'body'       => wp_json_encode( $body ),
			);

			wp_remote_post( seopress_pro_get_service( 'OptionPro' )->getSEOAlertsSlackWebhookUrl(), $args );
		}
	}
}
add_action( 'seopress_alerts_cron', 'seopress_send_alerts_cron' );

/**
 * Site Audit - Run Task.
 *
 * @param int     $offset The offset.
 * @param boolean $new Is new.
 * @return void
 */
/**
 * Where the next batch resumes, skipping a post that keeps killing the worker.
 *
 * A post that fatally ends the request (memory exhaustion, a hard timeout in
 * the DOM analysis, a fatal in a third-party filter) leaves the worker no
 * chance to record anything: the watchdog relaunches from the saved offset,
 * reaches the same post and dies again. The audit never completes and burns a
 * cron slot every five minutes, indefinitely.
 *
 * A fatal cannot be caught, so the only thing that can break that cycle is
 * noticing it from the outside: when a run starts at the same point it started
 * at last time, and the time before that, the post sitting there is the one
 * ending the request. It is skipped and recorded, so one toxic page costs one
 * skipped page rather than the whole audit.
 *
 * @since 10.2.0
 *
 * @param int $offset Offset this run was asked to start from.
 *
 * @return int Offset to actually start from.
 */
function seopress_site_audit_resolve_resume_offset( $offset ) {
	$offset      = max( 0, (int) $offset );
	$stuck_at    = get_option( 'seopress_pro_site_audit_stuck_offset', null );
	$stuck_count = (int) get_option( 'seopress_pro_site_audit_stuck_count', 0 );

	// Moved since last time: the previous run made progress.
	if ( null === $stuck_at || (int) $stuck_at !== $offset ) {
		update_option( 'seopress_pro_site_audit_stuck_offset', $offset, false );
		update_option( 'seopress_pro_site_audit_stuck_count', 1, false );

		return $offset;
	}

	++$stuck_count;

	/**
	 * How many runs may start from the same point before the post sitting
	 * there is treated as the one ending the request.
	 *
	 * Two is not enough: a host-wide timeout can legitimately cost one retry.
	 *
	 * @since 10.2.0
	 *
	 * @param int $threshold Number of runs.
	 */
	$threshold = (int) apply_filters( 'seopress_site_audit_stuck_threshold', 3 );

	if ( $stuck_count < $threshold ) {
		update_option( 'seopress_pro_site_audit_stuck_count', $stuck_count, false );

		return $offset;
	}

	// The worker records the post it is about to analyse, so the one that ended
	// the request can be named even though it left no other trace.
	$skipped = (int) get_option( 'seopress_pro_site_audit_current_post', 0 );

	update_option(
		'seopress_pro_site_audit_last_error',
		array(
			'post_id'   => $skipped,
			'url'       => $skipped ? get_permalink( $skipped ) : '',
			'offset'    => $offset,
			'timestamp' => time(),
		),
		false
	);

	// Zero, not one: the post now sitting at that offset has not been seen yet,
	// and it deserves the same number of chances as any other. Recording it as
	// already sighted would condemn it a run early.
	update_option( 'seopress_pro_site_audit_stuck_offset', $offset + 1, false );
	update_option( 'seopress_pro_site_audit_stuck_count', 0, false );
	update_option( 'seopress_pro_site_audit_offset', $offset + 1, false );

	return $offset + 1;
}

/**
 * Site Audit - Record a page whose HTML could not be fetched.
 *
 * The worker analyses the HTML it gets back from a request to the page's own
 * URL. When a host firewall answers that request with a challenge (SiteGround
 * returns a 202 with an `sg-captcha` header), the page is skipped. Skipped
 * pages used to leave no trace: the scan ended with 0 pages processed and
 * nothing saying why. The count and the last failure are kept for the scan
 * status, and the failure also goes to `last_error` like the other errors of
 * the run.
 *
 * The transport error and the local retries returned with an `unreachable`
 * code are kept too (10.5.0): the code alone does not say which error the
 * request got, and the host logs often show no timeout at all.
 *
 * @since 10.4.0
 *
 * @param int        $post_id The post that could not be fetched.
 * @param int        $offset  Its offset in the audit query.
 * @param string|int $code    The failure code returned by RequestPreview::getDomById().
 * @param array      $result  Optional. The whole getDomById() result.
 *
 * @return void
 */
function seopress_site_audit_record_fetch_failure( $post_id, $offset, $code, $result = array() ) {
	$failures = get_option( 'seopress_pro_site_audit_fetch_failures', array() );
	$count    = is_array( $failures ) && isset( $failures['count'] ) ? (int) $failures['count'] : 0;

	$last = array_merge(
		array(
			'post_id'   => (int) $post_id,
			'url'       => (string) get_permalink( $post_id ),
			'offset'    => (int) $offset,
			'code'      => (string) $code,
			'timestamp' => time(),
		),
		seopress_site_audit_fetch_failure_detail( $result )
	);

	update_option(
		'seopress_pro_site_audit_fetch_failures',
		array(
			'count' => $count + 1,
			'last'  => $last,
		),
		false
	);
	update_option( 'seopress_pro_site_audit_last_error', $last, false );
}

/**
 * Site Audit - The detail of a failed fetch, ready to be stored.
 *
 * Reads the `error_code`, `error` and `loopback` keys SEOPress Free 10.5.0
 * adds to an `unreachable` getDomById() result. An older Free returns none of
 * them, and the detail is then empty.
 *
 * @since 10.5.0
 *
 * @param array $result The getDomById() result.
 *
 * @return array{error_code?:string,error?:string,loopback?:array}
 */
function seopress_site_audit_fetch_failure_detail( $result ) {
	$detail = array();

	if ( ! is_array( $result ) ) {
		return $detail;
	}

	if ( isset( $result['error'] ) && is_scalar( $result['error'] ) && '' !== (string) $result['error'] ) {
		$detail['error_code'] = isset( $result['error_code'] ) && is_scalar( $result['error_code'] ) ? sanitize_key( (string) $result['error_code'] ) : '';
		$detail['error']      = mb_substr( sanitize_text_field( (string) $result['error'] ), 0, 500 );
	}

	if ( isset( $result['loopback'] ) && is_array( $result['loopback'] ) ) {
		$attempts = array();
		$tried    = isset( $result['loopback']['attempts'] ) && is_array( $result['loopback']['attempts'] ) ? $result['loopback']['attempts'] : array();

		// A filter can add any number of local IPs: keep the first few.
		foreach ( array_slice( $tried, 0, 5 ) as $attempt ) {
			if ( ! is_array( $attempt ) ) {
				continue;
			}

			$attempts[] = array(
				'ip'     => isset( $attempt['ip'] ) && is_scalar( $attempt['ip'] ) ? preg_replace( '/[^0-9A-Fa-f:.]/', '', sanitize_text_field( (string) $attempt['ip'] ) ) : '',
				'reason' => isset( $attempt['reason'] ) && is_scalar( $attempt['reason'] ) ? sanitize_key( (string) $attempt['reason'] ) : '',
				'status' => isset( $attempt['status'] ) ? (int) $attempt['status'] : 0,
				'error'  => isset( $attempt['error'] ) && is_scalar( $attempt['error'] ) ? mb_substr( sanitize_text_field( (string) $attempt['error'] ), 0, 300 ) : '',
			);
		}

		$detail['loopback'] = array(
			'attempts' => $attempts,
			'skipped'  => ! empty( $result['loopback']['skipped'] ),
		);
	}

	return $detail;
}

/**
 * Site Audit - Totals of the scan that just completed.
 *
 * Shared by the history row and the webhook so both describe the scan the
 * same way.
 *
 * A scan that analysed no page has no score. The issues table still holds the
 * results of earlier scans (or nothing at all), so computing a score from it
 * reported either an old score or 100/100 for a scan where every page failed
 * to load. Such a scan is recorded with zero URLs and a null score.
 *
 * @since 10.4.0
 *
 * @return array{total_crawled:int,total_issues:int,total_ignored:int,high:int,medium:int,low:int,good:int,health_score:int|null,failed:int}
 */
function seopress_site_audit_completed_scan_totals() {
	global $wpdb;

	$failures = get_option( 'seopress_pro_site_audit_fetch_failures', array() );

	$totals = array(
		'total_crawled' => 0,
		'total_issues'  => 0,
		'total_ignored' => 0,
		'high'          => 0,
		'medium'        => 0,
		'low'           => 0,
		'good'          => 0,
		'health_score'  => null,
		'failed'        => is_array( $failures ) && isset( $failures['count'] ) ? (int) $failures['count'] : 0,
	);

	// The worker only counts pages it fetched and analysed.
	if ( (int) get_option( 'seopress_pro_site_audit_post_count', 0 ) < 1 ) {
		return $totals;
	}

	$table_issues = $wpdb->prefix . 'seopress_seo_issues';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
	$totals['total_crawled'] = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM {$table_issues}" );
	$totals['total_issues']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_issues} WHERE issue_ignore = 0" );
	$totals['total_ignored'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_issues} WHERE issue_ignore = 1" );

	$priority_counts = $wpdb->get_results(
		"SELECT issue_priority, COUNT(*) AS count FROM {$table_issues} WHERE issue_ignore = 0 GROUP BY issue_priority",
		OBJECT_K
	);
	// phpcs:enable

	foreach ( array( 'high', 'medium', 'low', 'good' ) as $priority ) {
		$totals[ $priority ] = isset( $priority_counts[ $priority ] ) ? (int) $priority_counts[ $priority ]->count : 0;
	}

	if ( $totals['total_crawled'] < 1 ) {
		return $totals;
	}

	// Severity-weighted health score (0-100). Each URL starts at 100; one
	// High issue costs 3 pts, Medium 2, Low 1, averaged across crawled URLs.
	// Must stay in sync with SiteAudit::processOverview.
	$penalty                = ( $totals['high'] * 3 + $totals['medium'] * 2 + $totals['low'] * 1 ) / $totals['total_crawled'];
	$totals['health_score'] = (int) max( 0, min( 100, round( 100 - $penalty ) ) );

	return $totals;
}

/**
 * Site Audit - Post types the audit covers.
 *
 * The ones picked in the audit settings, or every public post type when none
 * is picked.
 *
 * @since 10.5.1
 *
 * @return string[] Post type keys, empty when there is none.
 */
function seopress_site_audit_post_types() {
	$selected = seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsAuditCPT();

	if ( ! empty( $selected ) && is_array( $selected ) ) {
		return array_map( 'strval', array_keys( $selected ) );
	}

	$post_types = seopress_get_service( 'WordPressData' )->getPostTypes();

	return empty( $post_types ) ? array() : array_map( 'strval', array_keys( $post_types ) );
}

/**
 * Site Audit - Posts with at least one open issue.
 *
 * An open issue is a high, medium or low one that is not ignored. Only the
 * published posts of the audited post types are returned: a full audit
 * would not visit the others either.
 *
 * @since 10.5.1
 *
 * @param string $issue_type Optional. Only the posts with an open issue of this type.
 * @param bool   $count      Optional. Return the number of posts instead of their IDs.
 *
 * @return int[]|int Post IDs, lowest first, or their number.
 */
function seopress_site_audit_posts_with_issues( $issue_type = '', $count = false ) {
	global $wpdb;

	$post_types = seopress_site_audit_post_types();

	if ( empty( $post_types ) ) {
		return $count ? 0 : array();
	}

	$table = $wpdb->prefix . 'seopress_seo_issues';
	$where = array(
		'issues.issue_ignore = 0',
		"issues.issue_priority IN ('high','medium','low')",
		"posts.post_status = 'publish'",
		'posts.post_type IN (' . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ')',
	);
	$args  = $post_types;

	if ( '' !== (string) $issue_type ) {
		$where[] = 'issues.issue_type = %s';
		$args[]  = (string) $issue_type;
	}

	$select = $count ? 'COUNT(DISTINCT issues.post_id)' : 'DISTINCT issues.post_id';
	$order  = $count ? '' : ' ORDER BY issues.post_id ASC';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The table name comes from $wpdb->prefix; every value is bound.
	$sql = $wpdb->prepare(
		"SELECT {$select} FROM {$table} AS issues INNER JOIN {$wpdb->posts} AS posts ON posts.ID = issues.post_id WHERE " . implode( ' AND ', $where ) . $order,
		$args
	);

	if ( $count ) {
		return (int) $wpdb->get_var( $sql );
	}

	return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	// phpcs:enable
}

/**
 * Site Audit - The posts a partial re-scan covers.
 *
 * A re-scan of some posts runs through the same batches, progress and
 * cancel as the full audit. What tells them apart is this option, written
 * when the re-scan starts and deleted when it ends or when a full audit
 * starts. The list is a snapshot: the posts with issues change while they
 * are re-scanned, and the batch offsets must keep pointing at the same ones.
 *
 * @since 10.5.1
 *
 * @return array{post_ids:int[],started:int}|null Null during a full audit.
 */
function seopress_site_audit_partial_scope() {
	$scope = get_option( 'seopress_pro_site_audit_scope', null );

	if ( ! is_array( $scope ) || empty( $scope['post_ids'] ) || ! is_array( $scope['post_ids'] ) ) {
		return null;
	}

	return array(
		'post_ids' => array_values( array_map( 'intval', $scope['post_ids'] ) ),
		'started'  => isset( $scope['started'] ) ? (int) $scope['started'] : time(),
	);
}

/**
 * Site Audit - Read an option of the scan as stored, not as cached.
 *
 * A cancel or a new start is written by another request. Without a
 * persistent object cache, get_option() returns the copy this request read
 * first, so a worker never saw a cancel made while it ran.
 *
 * @since 10.5.1
 *
 * @param string $name Option name.
 *
 * @return string|null The stored value, null when the option does not exist.
 */
function seopress_site_audit_stored_option( $name ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The point is to skip the cache.
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );

	return null === $value ? null : (string) $value;
}

/**
 * Site Audit - Give a new scan its run identifier.
 *
 * Each batch event carries the identifier of the scan that queued it. A batch
 * queued by a scan that was cancelled since (the worker queues the next batch
 * after the cancel has cleared the queue) then cannot run inside the next
 * scan, with its offset.
 *
 * @since 10.5.1
 *
 * @return string The identifier.
 */
function seopress_site_audit_new_run() {
	$run_id = wp_generate_uuid4();

	update_option( 'seopress_pro_site_audit_run_id', $run_id, false );

	return $run_id;
}

/**
 * Site Audit - The identifier of the scan that runs, or last ran.
 *
 * @since 10.5.1
 *
 * @return string Empty for a scan started before identifiers existed.
 */
function seopress_site_audit_run_id() {
	return (string) seopress_site_audit_stored_option( 'seopress_pro_site_audit_run_id' );
}

/**
 * Site Audit - Whether a scan is still running and is the given one.
 *
 * False once the scan is cancelled, and once another scan has started in its
 * place.
 *
 * @since 10.5.1
 *
 * @param string $run_id Identifier of the scan.
 *
 * @return bool
 */
function seopress_site_audit_is_current_run( $run_id ) {
	return '1' === seopress_site_audit_stored_option( 'seopress_pro_site_audit_running' )
		&& seopress_site_audit_run_id() === (string) $run_id;
}

function seopress_site_audit_run_task_fn( $offset = 0, $new = false ) {
	// Check if GSC toggle is ON.
	if ( seopress_get_service( 'ToggleOption' )->getToggleBot() !== '1' ) {
		return;
	}

	// Post types for the query: the ones of the Audit settings, else all.
	$cpt = seopress_site_audit_post_types();
	if ( empty( $cpt ) ) {
		return;
	}

	// Get current offset and batch size.
	$batch_size = seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsAuditBatchSize() ? seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsAuditBatchSize() : 10;

	// CPT status.
	$cpt_status = array( 'publish' );

	// Update last scan date.
	if ( true === $new ) {
		delete_option( 'seopress_pro_site_audit_offset' );
		delete_option( 'seopress_pro_site_audit_count_posts' );
		delete_option( 'seopress_pro_site_audit_post_count' );
		delete_option( 'seopress_pro_site_audit_stuck_offset' );
		delete_option( 'seopress_pro_site_audit_stuck_count' );
		delete_option( 'seopress_pro_site_audit_current_post' );
		delete_option( 'seopress_pro_site_audit_last_error' );
		delete_option( 'seopress_pro_site_audit_fetch_failures' );
		delete_option( 'seopress_pro_site_audit_scope' );
		update_option( 'seopress_pro_site_audit_last_scan', time(), false );
	}

	// The scan this batch belongs to. The batch stops as soon as it is no
	// longer the one running, cancelled or replaced by a new start.
	$run_id = seopress_site_audit_run_id();

	// Null for a full audit, the posts to visit for a partial re-scan.
	$scope = seopress_site_audit_partial_scope();

	// If no offset was passed, fetch the saved one.
	if ( 0 === (int) $offset ) {
		$offset = get_option( 'seopress_pro_site_audit_offset', 0 );
	}

	// A run that keeps starting where the last one started is stuck on the post
	// sitting there. Step over it rather than dying on it forever.
	$offset = seopress_site_audit_resolve_resume_offset( $offset );

	// Query the posts.
	$args = array(
		'posts_per_page' => $batch_size,
		'offset'         => (int) $offset,
		'post_type'      => $cpt,
		'post_status'    => $cpt_status,
		'fields'         => 'ids',
	);

	// A partial re-scan walks its own list, in the order it was taken. The
	// batch is cut from the list here and only its posts are queried: the
	// whole list in post__in made MySQL sort all of it on every batch, and an
	// offset counted on the posts still published made the next batch skip
	// one when a post of the list was unpublished during the re-scan.
	$slice = array();
	if ( null !== $scope ) {
		$slice = array_slice( $scope['post_ids'], (int) $offset, (int) $batch_size );

		$args['post__in']       = $slice;
		$args['orderby']        = 'post__in';
		$args['posts_per_page'] = count( $slice );
		$args['offset']         = 0;
	}

	// Apply filters if needed.
	$args = apply_filters( 'seopress_site_audit_query', $args, $batch_size, $offset, $cpt, $cpt_status );

	// Fetch posts. An empty post__in would fetch every post: the end of a
	// re-scan's list needs no query.
	$postslist = null !== $scope && empty( $slice ) ? array() : get_posts( $args );

	// A re-scan goes on until its list is used up, even past a batch whose
	// posts are no longer published.
	$has_posts = null !== $scope ? ! empty( $slice ) : ! empty( $postslist );

	// Check if there are posts to process.
	if ( $has_posts ) {
		// Update total post count once (if needed).
		if ( null !== $scope ) {
			if ( empty( get_option( 'seopress_pro_site_audit_count_posts' ) ) ) {
				update_option( 'seopress_pro_site_audit_count_posts', count( $scope['post_ids'] ), false );
			}
		} elseif ( 0 === $offset || empty( get_option( 'seopress_pro_site_audit_count_posts' ) ) ) {
			global $wpdb;

			$cpt = array_map(
				function ( $item ) {
					return "'" . esc_sql( $item ) . "'";
				},
				$cpt
			);

			$cpt_string = implode( ',', $cpt );

			$cpt_status = array_map(
				function ( $item ) {
					return "'" . esc_sql( $item ) . "'";
				},
				$cpt_status
			);

			$cpt_status_string = implode( ',', $cpt_status );

			$sql               = "SELECT count(*) FROM {$wpdb->posts} WHERE post_status IN ($cpt_status_string) AND post_type IN ($cpt_string)";
			$total_count_posts = (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The IN() list holds post type keys escaped with esc_sql() and quoted above; a values list cannot be bound.

			update_option( 'seopress_pro_site_audit_count_posts', $total_count_posts, false );
		}

		$post_count = get_option( 'seopress_pro_site_audit_post_count' ) ? (int) get_option( 'seopress_pro_site_audit_post_count' ) : 1;

		foreach ( $postslist as $batch_index => $post_id ) {
			// In a re-scan, the place of the post in the list: a post of the
			// slice that is no longer published is not in $postslist.
			if ( null !== $scope ) {
				$position    = array_search( (int) $post_id, $slice, true );
				$batch_index = false === $position ? $batch_index : $position;
			}

			// Cancelled, or another scan started: its counters and offset are
			// no longer this batch's to write.
			if ( ! seopress_site_audit_is_current_run( $run_id ) ) {
				break;
			}

			// Save the resume point for this post, not the batch's starting
			// offset. Pinning it to the start meant a worker that died mid-batch
			// re-audited and re-counted everything already done in it, which is
			// how post_count climbed past the total ("410 / 67 posts").
			update_option( 'seopress_pro_site_audit_offset', $offset + $batch_index, false );

			// Heartbeat: record that a batch is actively making progress. The
			// watchdog uses this to tell a live audit from a stalled one, so it
			// must be refreshed per post (a batch can be long) and not only per
			// batch.
			update_option( 'seopress_pro_site_audit_heartbeat', time(), false );

			// Skip if noindex is enabled for this post. Its issues from earlier
			// scans are purged, not just skipped: a page audited before being
			// noindexed would otherwise keep showing up in the results forever,
			// since only visited posts get their rows rewritten.
			if ( get_post_meta( $post_id, '_seopress_robots_index', true ) === 'yes' && seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsAuditNoindex() !== '1' ) {
				seopress_pro_get_service( 'SEOIssuesRepository' )->deleteAllForPost( $post_id );
				continue;
			}

			// Skip if redirections are enabled for this post. Same purge, same
			// reason: a redirected page is out of the audit's scope.
			if ( 'yes' == get_post_meta( $post_id, '_seopress_redirections_enabled', true ) ) {
				seopress_pro_get_service( 'SEOIssuesRepository' )->deleteAllForPost( $post_id );
				continue;
			}

			// Name the post about to be analysed. A fatal leaves no trace of
			// itself, so this is the only record of which post ended the run.
			update_option( 'seopress_pro_site_audit_current_post', $post_id, false );

			// Process post audit logic.
			//
			// A fatal cannot be caught and is handled by the stuck detection at
			// the top of this function. A Throwable can, and one page throwing
			// should cost that page rather than the rest of the batch.
			try {
				$dom_result = seopress_get_service( 'RequestPreview' )->getDomById( $post_id, null );

				if ( ! $dom_result['success'] ) {
					seopress_site_audit_record_fetch_failure( $post_id, $offset + $batch_index, isset( $dom_result['code'] ) ? $dom_result['code'] : '', $dom_result );
					continue;
				}

				$str = $dom_result['body'];

				$data = seopress_get_service( 'DomFilterContent' )->getData( $str, $post_id );
				$data = seopress_get_service( 'DomAnalysis' )->getDataAnalyze( $data, array( 'id' => $post_id ) );

				// Scoring reads the saved analysis, so persist this page before
				// calculating its score (including on the very first scan).
				$post     = get_post( $post_id );
				$keywords = seopress_get_service( 'DomAnalysis' )->getKeywords( array( 'id' => $post_id ) );
				seopress_get_service( 'ContentAnalysisDatabase' )->saveData( $post_id, $data, $keywords );
				$data['score'] = seopress_get_service( 'DomAnalysis' )->getScore( $post );
				seopress_get_service( 'ContentAnalysisDatabase' )->saveData( $post_id, $data, $keywords );
			} catch ( \Throwable $e ) {
				update_option(
					'seopress_pro_site_audit_last_error',
					array(
						'post_id'   => $post_id,
						'url'       => get_permalink( $post_id ),
						'offset'    => $offset + $batch_index,
						'message'   => $e->getMessage(),
						'timestamp' => time(),
					),
					false
				);

				continue;
			}

			// Re-enable QM if disabled.
			remove_filter( 'user_has_cap', 'seopress_disable_qm', 10, 3 );

			// The analysis of a page takes seconds: a scan started meanwhile
			// must not count this page in its progress.
			if ( ! seopress_site_audit_is_current_run( $run_id ) ) {
				break;
			}

			// Log post title.
			update_option( 'seopress_pro_site_audit_log', $post->post_title . ' - ' . get_permalink( $post_id ), false );

			// Increment current post count. Capped at the total: a counter that
			// reports more posts than exist is never right, and reading past
			// 100% is what the reporter saw first.
			$total_posts = (int) get_option( 'seopress_pro_site_audit_count_posts', 0 );
			$next_count  = $post_count++;

			if ( $total_posts > 0 ) {
				$next_count = min( $next_count, $total_posts );
			}

			update_option( 'seopress_pro_site_audit_post_count', $next_count, false );
		}

		$new_offset = $offset + $batch_size;

		if ( seopress_site_audit_is_current_run( $run_id ) ) {
			// Update offset for the next batch.
			update_option( 'seopress_pro_site_audit_offset', $new_offset, false );

			// Schedule the next batch with a slight delay (e.g., 5 seconds).
			$scheduled = wp_schedule_single_event( time() + 5, 'seopress_site_audit_run_task_cron', array( $new_offset, $run_id ) );

			// If scheduling fails (a cron-table write error, a short-circuiting
			// pre_schedule_event filter, or an identical event already queued),
			// the audit would stall silently. Record the failure and log it when
			// debugging is on; the watchdog below re-drives the batch either way.
			if ( false === $scheduled ) {
				update_option( 'seopress_pro_site_audit_last_error', sprintf( 'Failed to schedule next batch at offset %1$d on %2$s', $new_offset, gmdate( 'c' ) ), false );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					seopress_pro_log( 'SEOPress Site Audit: failed to schedule next batch at offset ' . $new_offset, 'site-audit' );
				}
			}

			// Keep the self-heal watchdog alive while the audit is running.
			seopress_site_audit_schedule_watchdog();
		} else {
			if ( ! defined( 'DOING_CRON' ) || ! DOING_CRON ) {
				wp_send_json_success( 'Site audit task canceled.' );
			}
		}
	} else {
		// A cancelled scan has nothing to finish, and a scan started since
		// is not this one: neither gets a history row, an email or a webhook.
		if ( ! seopress_site_audit_is_current_run( $run_id ) ) {
			return;
		}

		$start_time = null !== $scope ? $scope['started'] : (int) get_option( 'seopress_pro_site_audit_last_scan' );
		update_option( 'seopress_pro_site_audit_scan_duration', time() - $start_time, false );

		// A partial re-scan is not an audit of the site: it does not send the
		// "audit completed" email and webhook, and its history row says it
		// covered some posts only.
		if ( null !== $scope ) {
			// The scan reads as finished only once its history row is written:
			// the screen reloads the history as soon as a poll sees the end.
			// The watchdog stays until then: a listener that dies leaves
			// `running` at 1, and the watchdog drives the end again.
			try {
				/**
				 * Fires once a re-scan of some posts has finished.
				 *
				 * @since 10.5.1
				 *
				 * @param int[] $post_ids The posts the re-scan covered.
				 */
				do_action( 'seopress_site_audit_after_partial_process', $scope['post_ids'] );
			} finally {
				update_option( 'seopress_pro_site_audit_running', 0, false );
				delete_option( 'seopress_pro_site_audit_scope' );
				seopress_site_audit_unschedule_watchdog();
			}

			if ( ! defined( 'DOING_CRON' ) || ! DOING_CRON ) {
				wp_send_json_success( 'Site audit re-scan completed.' );
			}

			return;
		}

		// The audit is complete; stop the self-heal watchdog.
		seopress_site_audit_unschedule_watchdog();

		// No more posts to process, mark the task as finished.
		update_option( 'seopress_pro_site_audit_running', 0, false );

		/**
		 * Fires once the site audit has finished processing every post.
		 *
		 * @since 10.4.0
		 */
		do_action( 'seopress_site_audit_after_process' );

		/**
		 * Fires once the site audit has finished processing every post.
		 *
		 * @deprecated 10.4.0 Use 'seopress_site_audit_after_process' instead.
		 */
		do_action_deprecated( 'seopress_site_audit_after_processs', array(), '10.4.0', 'seopress_site_audit_after_process' );

		if ( ! defined( 'DOING_CRON' ) || ! DOING_CRON ) {
			wp_send_json_success( 'Site audit task completed.' );
		}
	}
}

/**
 * Site Audit - Run a batch from its cron event, unless another process already
 * runs it.
 *
 * A batch queued by an earlier scan (cancelled while the batch was being
 * queued) does not run: its offset belongs to that scan, and it must not
 * claim offsets of the one running now.
 *
 * @param int         $offset Offset the batch event was scheduled with.
 * @param string|null $run_id Identifier of the scan that queued the batch. Null
 *                            for an event queued before identifiers existed.
 *
 * @return void
 */
function seopress_site_audit_run_scheduled_batch( $offset = 0, $run_id = null ) {
	if ( null !== $run_id && ! seopress_site_audit_is_current_run( $run_id ) ) {
		return;
	}

	if ( ! seopress_pro_claim_scan_batch( 'site_audit', $offset ) ) {
		return;
	}

	seopress_site_audit_run_task_fn( $offset );
}

// Hook the cron event.
add_action( 'seopress_site_audit_run_task_cron', 'seopress_site_audit_run_scheduled_batch', 10, 2 );

/**
 * Site Audit - Register the watchdog recurring interval (every 5 minutes).
 *
 * @param array $schedules Existing cron schedules.
 * @return array
 */
function seopress_site_audit_watchdog_interval( $schedules ) {
	if ( ! isset( $schedules['seopress_site_audit_watchdog_interval'] ) ) {
		$schedules['seopress_site_audit_watchdog_interval'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'SEOPress Site Audit watchdog (every 5 minutes)', 'wp-seopress-pro' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'seopress_site_audit_watchdog_interval' );

/**
 * Site Audit - Ensure the self-heal watchdog is scheduled.
 *
 * @return void
 */
function seopress_site_audit_schedule_watchdog() {
	if ( ! wp_next_scheduled( 'seopress_site_audit_watchdog_cron' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'seopress_site_audit_watchdog_interval', 'seopress_site_audit_watchdog_cron' );
	}
}

/**
 * Site Audit - Remove the self-heal watchdog and its heartbeat.
 *
 * @return void
 */
function seopress_site_audit_unschedule_watchdog() {
	wp_clear_scheduled_hook( 'seopress_site_audit_watchdog_cron' );
	delete_option( 'seopress_pro_site_audit_heartbeat' );
}

/**
 * Site Audit - Self-heal watchdog.
 *
 * A no-argument recurring event that re-drives a stalled audit. Because it takes
 * no arguments it also runs under `wp cron event run --due-now`, unlike the
 * offset-carrying batch event, which that command skips.
 *
 * The audit is treated as stalled when it is flagged as running but no batch has
 * refreshed the heartbeat within the staleness window. That single condition
 * covers every known failure mode: a request that died mid-batch before it could
 * reschedule, a failed wp_schedule_single_event(), and setups where the
 * offset-carrying batch event is queued but never executed. In each case the
 * next batch is driven directly from the saved offset. A healthy audit keeps its
 * heartbeat fresh, so the watchdog leaves it alone and never runs a batch
 * concurrently with a live one.
 *
 * @return void
 */
function seopress_site_audit_watchdog_fn() {
	// Only guard an audit that is supposed to be running.
	if ( 1 !== (int) get_option( 'seopress_pro_site_audit_running', 0 ) ) {
		seopress_site_audit_unschedule_watchdog();
		return;
	}

	// Leave a healthy audit alone: a live batch refreshes the heartbeat on every
	// processed post.
	$heartbeat   = (int) get_option( 'seopress_pro_site_audit_heartbeat', 0 );
	$stale_after = (int) apply_filters( 'seopress_site_audit_watchdog_stale_seconds', 3 * MINUTE_IN_SECONDS );
	if ( $heartbeat > 0 && ( time() - $heartbeat ) < $stale_after ) {
		return;
	}

	// Stalled: drop any leftover (possibly never-running) batch event and drive
	// the next batch directly from the saved offset. wp_unschedule_hook() is used
	// rather than wp_clear_scheduled_hook() because the batch events carry the
	// offset as an argument, which the latter would not match.
	wp_unschedule_hook( 'seopress_site_audit_run_task_cron' );
	seopress_site_audit_run_task_fn( (int) get_option( 'seopress_pro_site_audit_offset', 0 ) );
}
add_action( 'seopress_site_audit_watchdog_cron', 'seopress_site_audit_watchdog_fn' );

/**
 * Start WP-Cron when an event of one of the given hooks is due.
 *
 * Called by the scan-status endpoints, which the scan screens poll every 2
 * seconds while a scan runs. Each batch of a scan schedules the next one as a
 * cron event. With DISABLE_WP_CRON, page loads no longer start WP-Cron, so
 * without a server cron job the scan stopped after its first batch.
 *
 * DISABLE_WP_CRON is not checked here: without it, WordPress calls
 * spawn_cron() for the same request anyway (on `shutdown`), and whichever call
 * comes first sets the `doing_cron` lock, so the other one returns early.
 *
 * The `doing_cron` lock does not last for the whole batch: spawn_cron() only
 * respects it for WP_CRON_LOCK_TIMEOUT (60 seconds), and a batch can run
 * longer. A poll made after that starts a second wp-cron.php, which finds
 * nothing of the scan to run:
 * - wp-cron.php removes an event from the cron array before running it, and a
 *   batch schedules the next one only when it ends, so no batch event is
 *   queued while a batch runs;
 * - the watchdog leaves the scan alone while the running batch keeps the
 *   heartbeat fresh (it is refreshed on every post).
 * A second process that runs the same batch event anyway (a server cron job
 * running `wp cron event run --due-now`, which ignores the lock) is stopped by
 * seopress_pro_claim_scan_batch().
 *
 * @param string[] $hooks Cron hooks of the scan.
 *
 * @return bool Whether wp-cron.php was requested.
 */
function seopress_pro_spawn_cron_for_due_hooks( $hooks ) {
	$ready = wp_get_ready_cron_jobs();

	foreach ( $ready as $events ) {
		if ( array_intersect_key( $events, array_flip( $hooks ) ) ) {
			return spawn_cron();
		}
	}

	return false;
}

/**
 * Claim a scheduled scan batch, so that only one process runs it.
 *
 * wp-cron.php and `wp cron event run` both remove an event from the cron array
 * before running it, but a process that read the array before the other one
 * removed the event runs it too. `wp cron event run --due-now` does not wait
 * for the `doing_cron` lock, so on a site whose server cron job runs it, the
 * job and a wp-cron.php started by the scan screen could run the same batch:
 * its posts were checked twice and the processed count went up twice.
 *
 * The option holds the highest batch offset claimed by the current scan. The
 * offsets of scheduled batches only go up within a scan (the watchdog resumes
 * from the saved offset, which is past the start of the last claimed batch,
 * and runs the batch without going through the cron event), and starting a
 * scan deletes the option. The UPDATE runs in a single statement, so of two
 * processes claiming the same offset, only one changes the row.
 *
 * @param string $scan   Scan name: 'site_audit' or 'broken_links'.
 * @param int    $offset Offset the batch event was scheduled with.
 *
 * @return bool Whether this process may run the batch.
 */
function seopress_pro_claim_scan_batch( $scan, $offset ) {
	global $wpdb;

	$option = 'seopress_pro_' . $scan . '_claimed_batch';
	$offset = (int) $offset;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim must be a single statement on the row; the options API reads and writes in two steps.
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '-1', 'no')", $option ) );
	$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS SIGNED) < %d", $offset, $option, $offset ) );
	// phpcs:enable

	return 1 === $claimed;
}

/**
 * Forget the batches claimed by the previous scan, when a scan starts.
 *
 * @param string $scan Scan name: 'site_audit' or 'broken_links'.
 *
 * @return void
 */
function seopress_pro_reset_scan_batch_claim( $scan ) {
	delete_option( 'seopress_pro_' . $scan . '_claimed_batch' );
}

/**
 * Site Audit - Email notification.
 *
 * @return void
 */
function seopress_site_audit_send_email() {
	$to            = seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsEmail() ? seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsEmail() : null;
	$subject       = /* translators: %s name of the site from General settings */ sprintf( __( 'Site audit completed - %s', 'wp-seopress-pro' ), get_bloginfo( 'name' ) );
	$scan_duration = (int) get_option( 'seopress_pro_site_audit_scan_duration', 0 );

	$scan_duration_minutes = floor( $scan_duration / 60 );
	$scan_duration_seconds = $scan_duration % 60;

	$content  = '<p>' . esc_html__( 'We have finished auditing your site\'s SEO.', 'wp-seopress-pro' ) . '</p>';
	$content .= '<p>' . sprintf(
		wp_kses_post( /* translators: %1$s duration in minutes, %2$s duration in seconds */ __( '<strong>Scan duration:</strong> %1$s minutes %2$s seconds', 'wp-seopress-pro' ) ),
		esc_html( $scan_duration_minutes ),
		esc_html( $scan_duration_seconds )
	) . '</p>';
	$content .= '<p>' . esc_html__( 'Find all the details of the analysis by clicking on the following link:', 'wp-seopress-pro' ) . '</p>';
	$content .= '<p><a href="' . esc_url( admin_url( 'admin.php?page=seopress-bot-batch#tab=tab_seopress_audit' ) ) . '" title="' . esc_html__( 'Read the audit', 'wp-seopress-pro' ) . '">' . esc_html__( 'Read the site audit', 'wp-seopress-pro' ) . '</a></p>';

	// Use the new EmailService.
	$email_service       = \SEOPress\Services\Email\EmailService::get_instance();
	$unsubscribe_service = new \SEOPressPro\Services\Email\UnsubscribeService();

	if ( ! empty( $content ) && null !== $to ) {
		// Send individual emails so each recipient gets their own unsubscribe link.
		$recipients = array_filter( array_map( 'trim', explode( ',', $to ) ) );

		foreach ( $recipients as $recipient ) {
			$email_args = array(
				'header_subject'  => $subject,
				'footer_text'     => sprintf(
					/* translators: %s site name */
					esc_html__( 'Sent from %s', 'wp-seopress-pro' ),
					get_bloginfo( 'name' )
				),
				'text_color'      => '#505050',
				'bg_color'        => '#F9F9F9',
				'unsubscribe_url' => $unsubscribe_service->get_unsubscribe_url( $recipient, 'site_audit' ),
			);

			$email_service->send( $recipient, $subject, $content, $email_args );
		}
	}
}
add_action( 'seopress_site_audit_after_process', 'seopress_site_audit_send_email' );

/**
 * Site Audit - Historise the completed scan.
 *
 * Persists an aggregated snapshot in {prefix}seopress_site_audit_history so
 * the Overview screen can chart trends over time. One row per successful
 * scan, inserted once the worker hits the "no more posts" branch.
 *
 * Hooked first: `seopress_pro_site_audit_running` is already 0 when the
 * action fires, so a screen polling the scan status reads the date of the
 * last scan from this table as soon as the scan ends. Run after the webhook
 * (an HTTP request) and the email, it left a window where the poll saw a
 * finished scan with the date of the one before, and stopped polling.
 *
 * A full audit leaves `scan_scope` to its default, 'all': a site updated
 * while an audit runs from WP-Cron may not have the column yet, and the row
 * must still be written.
 *
 * @param bool $partial Optional. Whether the scan was a re-scan of some posts.
 *
 * @return void
 */
function seopress_site_audit_historize( $partial = false ) {
	global $wpdb;

	$table_history = $wpdb->prefix . 'seopress_site_audit_history';

	$totals   = seopress_site_audit_completed_scan_totals();
	$duration = (int) get_option( 'seopress_pro_site_audit_scan_duration', 0 );

	// A scan without score is stored with total_crawled = 0, which the history
	// endpoint reads as "no score" (the column cannot hold NULL).
	$row     = array(
		'scan_date'        => current_time( 'mysql' ),
		'duration_seconds' => $duration,
		'total_crawled'    => $totals['total_crawled'],
		'total_issues'     => $totals['total_issues'],
		'total_ignored'    => $totals['total_ignored'],
		'priority_high'    => $totals['high'],
		'priority_medium'  => $totals['medium'],
		'priority_low'     => $totals['low'],
		'priority_good'    => $totals['good'],
		'health_score'     => (int) $totals['health_score'],
	);
	$formats = array( '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d' );

	if ( true === $partial ) {
		$row['scan_scope'] = 'partial';
		$formats[]         = '%s';
	}

	$wpdb->insert( $table_history, $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
add_action( 'seopress_site_audit_after_process', 'seopress_site_audit_historize', 1 );

/**
 * Site Audit - Historise a re-scan of some posts, as a partial scan.
 *
 * The scores come from the whole issues table, like those of a full audit,
 * so the chart stays continuous. A re-scan that analysed no page changed
 * nothing and leaves no row.
 *
 * @since 10.5.1
 *
 * @return void
 */
function seopress_site_audit_historize_partial() {
	if ( (int) get_option( 'seopress_pro_site_audit_post_count', 0 ) < 1 ) {
		return;
	}

	seopress_site_audit_historize( true );
}
add_action( 'seopress_site_audit_after_partial_process', 'seopress_site_audit_historize_partial', 1 );

/**
 * Site Audit - Webhook notification.
 *
 * Posts a JSON summary to a user-configured endpoint once a scan
 * completes, so external tools (CI pipelines, dashboards, automation)
 * can react without polling the REST status endpoint. No-op unless a
 * webhook URL is configured. The URL can be set via the
 * `seopress_bot_scan_settings_webhook_url` Bot option or overridden with
 * the `seopress_site_audit_webhook_url` filter (handy for headless setups
 * that have no settings UI access).
 *
 * @since 9.9.0
 *
 * @return void
 */
function seopress_site_audit_send_webhook() {
	$option_bot = seopress_pro_get_service( 'OptionBot' );
	$url        = $option_bot->getBotScanSettingsWebhookUrl();

	/**
	 * Filter the site-audit webhook URL.
	 *
	 * @since 9.9.0
	 *
	 * @param string $url Configured webhook URL.
	 */
	$url = apply_filters( 'seopress_site_audit_webhook_url', $url );

	if ( empty( $url ) || ! wp_http_validate_url( $url ) ) {
		return;
	}

	$totals = seopress_site_audit_completed_scan_totals();

	$payload = array(
		'event'        => 'site_audit.completed',
		'event_id'     => wp_generate_uuid4(),
		'site_url'     => home_url(),
		// UTC ISO-8601 so consumers (CI, dashboards, log pipelines) don't have to know the site timezone.
		'completed_at' => current_time( 'c', true ),
		'duration'     => (int) get_option( 'seopress_pro_site_audit_scan_duration', 0 ),
		// Null when the scan analysed no page.
		'health_score' => $totals['health_score'],
		'totals'       => array(
			'crawled' => $totals['total_crawled'],
			'issues'  => $totals['total_issues'],
			'high'    => $totals['high'],
			'medium'  => $totals['medium'],
			'low'     => $totals['low'],
			// Pages skipped because their HTML could not be fetched.
			'failed'  => $totals['failed'],
		),
		'report_url'   => admin_url( 'admin.php?page=seopress-bot-batch#tab=tab_seopress_audit' ),
	);

	/**
	 * Filter the site-audit webhook payload before it is dispatched.
	 *
	 * @since 9.9.0
	 *
	 * @param array $payload The webhook payload.
	 */
	$payload = apply_filters( 'seopress_site_audit_webhook_payload', $payload );

	$body = wp_json_encode( $payload );

	$headers = array(
		'Content-Type' => 'application/json',
	);

	// Signed bytes are the raw wp_json_encode($payload) output - the same
	// $body posted below. Receivers MUST verify the HMAC against the raw
	// request body, not against a re-encoded version, otherwise key
	// reordering / whitespace changes will break the signature.
	$secret = $option_bot->getBotScanSettingsWebhookSecret();
	if ( ! empty( $secret ) ) {
		$headers['X-SEOPress-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
	}

	// When WP_DEBUG is on, wait for the response so we can surface
	// transport / HTTP errors in the PHP error log - otherwise the user
	// has nothing to debug "the webhook isn't firing" support tickets with.
	$debug    = defined( 'WP_DEBUG' ) && WP_DEBUG;
	$blocking = $debug;

	$args = array(
		'method'      => 'POST',
		'timeout'     => 15,
		'redirection' => 0,
		'blocking'    => $blocking,
		'headers'     => $headers,
		'body'        => $body,
	);

	/**
	 * Filter the wp_safe_remote_post() arguments for the site-audit
	 * webhook (e.g. to add custom auth headers).
	 *
	 * @since 9.9.0
	 *
	 * @param array $args wp_safe_remote_post() arguments.
	 */
	$args = apply_filters( 'seopress_site_audit_webhook_args', $args );

	$response = wp_safe_remote_post( $url, $args );

	if ( $debug ) {
		if ( is_wp_error( $response ) ) {
			seopress_pro_log( sprintf( '[SEOPress] site-audit webhook transport error: %s', $response->get_error_message() ), 'site-audit' );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				seopress_pro_log( sprintf( '[SEOPress] site-audit webhook returned HTTP %d', $code ), 'site-audit' );
			}
		}
	}
}
// Priority 5 so the webhook payload is computed from a stable snapshot of
// wp_seopress_seo_issues, before sibling handlers get a chance to mutate /
// prune the table. Historize (priority 1) only writes the history table,
// which the payload does not read.
add_action( 'seopress_site_audit_after_process', 'seopress_site_audit_send_webhook', 5 );

///////////////////////////////////////////////////////////////////////////////////////////////////
// Broken Links CRON Batch Scan
///////////////////////////////////////////////////////////////////////////////////////////////////

/**
 * Broken Links - Run batch scan task.
 *
 * Processes posts in batches, parsing links and checking HTTP status.
 * Schedules itself for the next batch via wp_schedule_single_event().
 *
 * @since 9.8.0
 *
 * @param int     $offset The current offset.
 * @param boolean $is_new Whether this is a new scan.
 *
 * @return void
 */
function seopress_broken_links_run_task_fn( $offset = 0, $is_new = false ) {
	// Check if bot toggle is ON.
	if ( '1' !== seopress_get_toggle_option( 'bot' ) ) {
		return;
	}

	$option_bot = seopress_pro_get_service( 'OptionBot' );

	// Get post types.
	$cpt = array();
	if ( ! empty( $option_bot->getBotScanSettingsPostTypes() ) ) {
		foreach ( $option_bot->getBotScanSettingsPostTypes() as $cpt_key => $cpt_value ) {
			foreach ( $cpt_value as $_cpt_key => $_cpt_value ) {
				if ( '1' === $_cpt_value ) {
					$cpt[] = $cpt_key;
				}
			}
		}
	}

	if ( empty( $cpt ) ) {
		$post_types = seopress_get_service( 'WordPressData' )->getPostTypes();
		if ( empty( $post_types ) ) {
			return;
		}
		$cpt = array_keys( $post_types );
	}

	// Get settings.
	$batch_size = $option_bot->getBotScanSettingsNumber();
	$batch_size = ( ! empty( $batch_size ) && $batch_size >= 10 ) ? (int) $batch_size : 100;

	$timeout = $option_bot->getBotScanSettingsTimeout();
	$timeout = ! empty( $timeout ) ? (int) $timeout : 5;

	$where     = $option_bot->getBotScanSettingsWhere();
	$only_404  = '1' === $option_bot->getBotScanSettings404();
	$scan_type = '1' === $option_bot->getBotScanSettingsType();

	// Initialize new scan.
	if ( true === $is_new ) {
		delete_option( 'seopress_pro_broken_links_offset' );
		delete_option( 'seopress_pro_broken_links_count_posts' );
		delete_option( 'seopress_pro_broken_links_post_count' );
		delete_option( 'seopress_pro_broken_links_stuck_offset' );
		delete_option( 'seopress_pro_broken_links_stuck_count' );
		update_option( 'seopress_pro_broken_links_last_scan', time(), false );

		// Clean old entries if setting is enabled.
		if ( '1' === $option_bot->getBotScanSettingsCleaning() ) {
			global $wpdb;
			$wpdb->query(
				"DELETE posts, pm
				FROM {$wpdb->posts} AS posts
				LEFT JOIN {$wpdb->postmeta} AS pm ON pm.post_id = posts.ID
				WHERE posts.post_type = 'seopress_bot'"
			);
		}
	}

	// Resume from saved offset if none was passed.
	if ( 0 === (int) $offset ) {
		$offset = (int) get_option( 'seopress_pro_broken_links_offset', 0 );
	}

	// How many posts per CRON batch (smaller than total limit for performance).
	$cron_batch = min( 5, $batch_size );

	// Query posts.
	$args = array(
		'posts_per_page' => $cron_batch,
		'offset'         => $offset,
		'post_type'      => $cpt,
		'post_status'    => 'publish',
		'orderby'        => 'date',
		'order'          => 'DESC',
		'fields'         => 'ids',
		'cache_results'  => false,
	);

	$args      = apply_filters( 'seopress_bot_query', $args, $offset, $cpt );
	$postslist = get_posts( $args );

	if ( ! empty( $postslist ) ) {
		// Count total posts once.
		if ( 0 === $offset || empty( get_option( 'seopress_pro_broken_links_count_posts' ) ) ) {
			global $wpdb;

			$cpt_escaped = array_map(
				function ( $item ) {
					return "'" . esc_sql( $item ) . "'";
				},
				$cpt
			);
			$cpt_string  = implode( ',', $cpt_escaped );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total_count_posts = (int) $wpdb->get_var( "SELECT count(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($cpt_string)" );

			// Limit to configured number.
			$total_count_posts = min( $total_count_posts, $batch_size );
			update_option( 'seopress_pro_broken_links_count_posts', $total_count_posts, false );
		}

		$post_count = (int) get_option( 'seopress_pro_broken_links_post_count', 0 );

		// Check if we've reached the limit.
		if ( $post_count >= $batch_size ) {
			seopress_broken_links_finish_scan();
			return;
		}

		foreach ( array_values( $postslist ) as $position => $post_id ) {
			$is_running = (int) get_option( 'seopress_pro_broken_links_running', 0 );
			if ( 0 === $is_running ) {
				break;
			}

			// Check batch limit.
			if ( $post_count >= $batch_size ) {
				break;
			}

			// Save progress: the post about to be checked, so a re-drive starts
			// from it rather than from the start of the batch.
			update_option( 'seopress_pro_broken_links_offset', $offset + $position, false );

			// Heartbeat: record that a batch is actively making progress, so the
			// watchdog can tell a live scan from a stalled one. Refreshed per post
			// because a batch (each post triggers HTTP link checks) can be long.
			update_option( 'seopress_pro_broken_links_heartbeat', time(), false );

			update_option( 'seopress_pro_broken_links_log', get_the_title( $post_id ) . ' - ' . get_permalink( $post_id ), false );

			// Parse and check links for this post.
			seopress_broken_links_process_post( $post_id, $timeout, $where, $only_404, $scan_type );

			++$post_count;
			update_option( 'seopress_pro_broken_links_post_count', $post_count, false );
		}

		// Update offset for next batch.
		$new_offset = $offset + $cron_batch;
		update_option( 'seopress_pro_broken_links_offset', $new_offset, false );

		if ( 1 === (int) get_option( 'seopress_pro_broken_links_running', 1 ) && $post_count < $batch_size ) {
			$scheduled = wp_schedule_single_event( time() + 5, 'seopress_broken_links_run_task_cron', array( $new_offset ) );

			// If scheduling fails (a cron-table write error, a short-circuiting
			// pre_schedule_event filter, or an identical event already queued),
			// the scan would stall silently. Record the failure and log it when
			// debugging is on; the watchdog below re-drives the batch either way.
			if ( false === $scheduled ) {
				update_option( 'seopress_pro_broken_links_last_error', sprintf( 'Failed to schedule next batch at offset %1$d on %2$s', $new_offset, gmdate( 'c' ) ), false );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					seopress_pro_log( 'SEOPress Broken Links: failed to schedule next batch at offset ' . $new_offset, 'broken-links' );
				}
			}

			// Keep the self-heal watchdog alive while the scan is running.
			seopress_broken_links_schedule_watchdog();
		} else {
			seopress_broken_links_finish_scan();
		}
	} else {
		seopress_broken_links_finish_scan();
	}
}

/**
 * Broken Links - Run a batch from its cron event, unless another process
 * already runs it.
 *
 * @param int $offset Offset the batch event was scheduled with.
 *
 * @return void
 */
function seopress_broken_links_run_scheduled_batch( $offset = 0 ) {
	if ( ! seopress_pro_claim_scan_batch( 'broken_links', $offset ) ) {
		return;
	}

	seopress_broken_links_run_task_fn( $offset );
}
add_action( 'seopress_broken_links_run_task_cron', 'seopress_broken_links_run_scheduled_batch', 10, 1 );

/**
 * Broken Links - Register the watchdog recurring interval (every 5 minutes).
 *
 * @param array $schedules Existing cron schedules.
 * @return array
 */
function seopress_broken_links_watchdog_interval( $schedules ) {
	if ( ! isset( $schedules['seopress_broken_links_watchdog_interval'] ) ) {
		$schedules['seopress_broken_links_watchdog_interval'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'SEOPress Broken Links watchdog (every 5 minutes)', 'wp-seopress-pro' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'seopress_broken_links_watchdog_interval' );

/**
 * Broken Links - Ensure the self-heal watchdog is scheduled.
 *
 * @return void
 */
function seopress_broken_links_schedule_watchdog() {
	if ( ! wp_next_scheduled( 'seopress_broken_links_watchdog_cron' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'seopress_broken_links_watchdog_interval', 'seopress_broken_links_watchdog_cron' );
	}
}

/**
 * Broken Links - Remove the self-heal watchdog and its heartbeat.
 *
 * @return void
 */
function seopress_broken_links_unschedule_watchdog() {
	wp_clear_scheduled_hook( 'seopress_broken_links_watchdog_cron' );
	delete_option( 'seopress_pro_broken_links_heartbeat' );
}

/**
 * Broken Links - Self-heal watchdog.
 *
 * A no-argument recurring event that re-drives a stalled scan. Because it takes
 * no arguments it also runs under `wp cron event run --due-now`, unlike the
 * offset-carrying batch event, which that command skips.
 *
 * The scan is treated as stalled when it is flagged as running but no batch has
 * refreshed the heartbeat within the staleness window. That single condition
 * covers every known failure mode: a request that died mid-batch before it could
 * reschedule (a hanging link check, a timeout, memory exhaustion), a failed
 * wp_schedule_single_event(), and setups where the offset-carrying batch event is
 * queued but never executed. In each case the next batch is driven directly from
 * the saved offset. A healthy scan keeps its heartbeat fresh, so the watchdog
 * leaves it alone and never runs a batch concurrently with a live one.
 *
 * @return void
 */
function seopress_broken_links_watchdog_fn() {
	// Only guard a scan that is supposed to be running.
	if ( 1 !== (int) get_option( 'seopress_pro_broken_links_running', 0 ) ) {
		seopress_broken_links_unschedule_watchdog();
		return;
	}

	// Leave a healthy scan alone: a live batch refreshes the heartbeat on every
	// processed post.
	$heartbeat   = (int) get_option( 'seopress_pro_broken_links_heartbeat', 0 );
	$stale_after = (int) apply_filters( 'seopress_broken_links_watchdog_stale_seconds', 3 * MINUTE_IN_SECONDS );
	if ( $heartbeat > 0 && ( time() - $heartbeat ) < $stale_after ) {
		return;
	}

	// Stalled: drop any leftover (possibly never-running) batch event and drive
	// the next batch directly from the saved offset. wp_unschedule_hook() is used
	// rather than wp_clear_scheduled_hook() because the batch events carry the
	// offset as an argument, which the latter would not match.
	wp_unschedule_hook( 'seopress_broken_links_run_task_cron' );
	seopress_broken_links_run_task_fn(
		seopress_broken_links_resolve_resume_offset( (int) get_option( 'seopress_pro_broken_links_offset', 0 ) )
	);
}
add_action( 'seopress_broken_links_watchdog_cron', 'seopress_broken_links_watchdog_fn' );

/**
 * Broken Links - Where the watchdog resumes a stalled scan.
 *
 * A post whose checks end the request every time (the host kills the
 * worker) left no progress, and the watchdog re-drove the same offset every
 * five minutes, forever. After a few re-drives from the same post, it is
 * stepped over, as the site audit does.
 *
 * @since 10.5.0
 *
 * @param int $offset Saved offset.
 *
 * @return int Offset to resume from.
 */
function seopress_broken_links_resolve_resume_offset( $offset ) {
	$offset      = max( 0, (int) $offset );
	$stuck_at    = get_option( 'seopress_pro_broken_links_stuck_offset', null );
	$stuck_count = (int) get_option( 'seopress_pro_broken_links_stuck_count', 0 );

	if ( null === $stuck_at || (int) $stuck_at !== $offset ) {
		update_option( 'seopress_pro_broken_links_stuck_offset', $offset, false );
		update_option( 'seopress_pro_broken_links_stuck_count', 1, false );

		return $offset;
	}

	++$stuck_count;

	/**
	 * How many watchdog re-drives may start from the same post before it is
	 * stepped over.
	 *
	 * @since 10.5.0
	 *
	 * @param int $threshold Number of re-drives.
	 */
	$threshold = (int) apply_filters( 'seopress_broken_links_stuck_threshold', 3 );

	if ( $stuck_count < $threshold ) {
		update_option( 'seopress_pro_broken_links_stuck_count', $stuck_count, false );

		return $offset;
	}

	// Zero, not one, as in the site audit: the run started by this step-over
	// is already the next post's first attempt, so counting it here as well
	// would step that post over a re-drive early.
	update_option( 'seopress_pro_broken_links_stuck_offset', $offset + 1, false );
	update_option( 'seopress_pro_broken_links_stuck_count', 0, false );
	update_option( 'seopress_pro_broken_links_post_count', (int) get_option( 'seopress_pro_broken_links_post_count', 0 ) + 1, false );

	return $offset + 1;
}

/**
 * Broken Links - Whether the scan was cancelled since the worker started.
 *
 * The cancel is written by another request, so the stored value is read,
 * not this request's copy of it.
 *
 * @since 10.5.0
 *
 * @return bool
 */
function seopress_broken_links_was_cancelled() {
	wp_cache_delete( 'seopress_pro_broken_links_running', 'options' );

	return '0' === (string) get_option( 'seopress_pro_broken_links_running', '' );
}

/**
 * Broken Links - Whether a host name resolves at all.
 *
 * @since 10.2.1
 *
 * @param string $host Host name to look up.
 *
 * @return bool
 */
function seopress_broken_links_host_resolves( $host ) {
	if ( gethostbyname( $host ) !== $host ) {
		return true;
	}

	// gethostbyname() only knows about A records, so an IPv6-only host answers
	// nothing here while being perfectly reachable. Reporting it as dead would
	// be a false positive, and this second lookup only ever runs on the handful
	// of links that failed the first one.
	if ( function_exists( 'checkdnsrr' ) ) {
		return (bool) checkdnsrr( $host, 'AAAA' );
	}

	return false;
}

/**
 * Broken Links - Decide what to do with a link before probing it.
 *
 * wp_http_validate_url() answers one question — may WordPress fetch this? — and
 * returns the same refusal for a host that resolves into a private range and
 * for a host that does not resolve at all. The scan needs those two apart: the
 * first must never be requested, the second is the single most common broken
 * link there is and is exactly what the report exists to show.
 *
 * @since 10.2.1
 *
 * @param string $href The link found in the content.
 *
 * @return string 'safe' to probe it, 'unresolved' for a host that does not
 *                exist, 'blocked' for a target WordPress refuses to fetch, or
 *                'invalid' for anything that is not an absolute HTTP(S) URL.
 */
function seopress_broken_links_classify_target( $href ) {
	if ( ! is_string( $href ) || '' === $href ) {
		return 'invalid';
	}

	$parsed = wp_parse_url( $href );

	if ( empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
		return 'invalid';
	}

	if ( ! in_array( strtolower( $parsed['scheme'] ), array( 'http', 'https' ), true ) ) {
		return 'invalid';
	}

	if ( wp_http_validate_url( $href ) ) {
		return 'safe';
	}

	// Core refused it. The only reason worth telling apart is a host that does
	// not resolve, and only for a host that is not the site's own: core lets
	// that one through whatever it resolves to, so a refusal there is about the
	// port or the credentials, never about DNS.
	$host        = trim( $parsed['host'], '.' );
	$parsed_home = wp_parse_url( home_url() );
	$same_host   = ! empty( $parsed_home['host'] ) && strtolower( $parsed_home['host'] ) === strtolower( $host );

	if ( ! $same_host && ! filter_var( $host, FILTER_VALIDATE_IP ) && ! seopress_broken_links_host_resolves( $host ) ) {
		return 'unresolved';
	}

	return 'blocked';
}

/**
 * Record a broken link, keeping its URL intact.
 *
 * The URL is stored as the post title, and wp_insert_post() hands that to KSES
 * for anyone without `unfiltered_html`. This scan runs on WP-Cron, so it has no
 * user at all and never has that capability: a bare `&` in a query string was
 * stored as `&amp;`, on every install and not only on a network.
 *
 * Two consequences, both measured. The reported URL is not followable, and the
 * de-duplication that guards this insert looks the row up by its title, so it
 * stopped matching and a duplicate row was added on every scan.
 *
 * The title is a URL, not HTML, so it is stored as found and escaped where it
 * is output. It can carry markup an author planted in an href, which is why
 * every sink has to escape it. Only the title filter is lifted, and only if it
 * was attached: the content filters stay in place for the `save_post` hooks
 * that run during the insert, and a process that had no KSES (WP-CLI) does not
 * get it switched on.
 *
 * wp_insert_post() unslashes what it gets, so the post array is slashed first:
 * without that, a backslash in the URL was dropped and the lookup by title
 * missed the row in the same way.
 *
 * Declared separately from the scan so it can be exercised directly: the scan
 * itself needs a crawl to reach, which is why this went unnoticed.
 *
 * @since 10.5.0
 *
 * @param string $href The URL found on the page.
 * @param array  $meta Meta recorded alongside it.
 *
 * @return int|\WP_Error The new post ID.
 */
function seopress_broken_links_record( $href, $meta = array() ) {
	$kses_priority = has_filter( 'title_save_pre', 'wp_filter_kses' );

	if ( false !== $kses_priority ) {
		remove_filter( 'title_save_pre', 'wp_filter_kses', $kses_priority );
	}

	$result = wp_insert_post(
		wp_slash(
			array(
				'post_title'  => $href,
				'post_type'   => 'seopress_bot',
				'post_status' => 'publish',
				'meta_input'  => $meta,
			)
		)
	);

	if ( false !== $kses_priority ) {
		add_filter( 'title_save_pre', 'wp_filter_kses', $kses_priority );
	}

	return $result;
}

/**
 * Broken Links - Process a single post for broken links.
 *
 * @since 9.8.0
 *
 * @param int    $post_id   The post ID.
 * @param int    $timeout   HTTP request timeout.
 * @param string $where     Content source: 'post_content' or 'body_page'.
 * @param bool   $only_404  Only record 404 errors.
 * @param bool   $scan_type Whether to capture Content-Type header.
 *
 * @return void
 */
function seopress_broken_links_process_post( $post_id, $timeout, $where, $only_404, $scan_type ) {
	$dom                     = new \DOMDocument();
	$internal_errors         = libxml_use_internal_errors( true );
	$dom->preserveWhiteSpace = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

	$http_args = array(
		'blocking'    => true,
		'timeout'     => $timeout,
		'sslverify'   => false,
		'compress'    => true,
		'redirection' => 4,
	);

	$http_args = apply_filters( 'seopress_bot_query_dom_args', $http_args );

	// Get content.
	if ( empty( $where ) || 'post_content' === $where ) {
		$content = get_post_field( 'post_content', $post_id );
	} else {
		$response = wp_remote_get( get_permalink( $post_id ), $http_args );
		if ( is_wp_error( $response ) || 404 === (int) wp_remote_retrieve_response_code( $response ) ) {
			libxml_use_internal_errors( $internal_errors );
			return;
		}
		$content = wp_remote_retrieve_body( $response );
	}

	if ( empty( $content ) || ! is_string( $content ) ) {
		libxml_use_internal_errors( $internal_errors );
		return;
	}

	if ( ! $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $content ) ) {
		libxml_use_internal_errors( $internal_errors );
		return;
	}

	$xpath = new \DOMXPath( $dom );
	$links = $xpath->query( '//a' );

	if ( empty( $links ) || 0 === $links->length ) {
		libxml_use_internal_errors( $internal_errors );
		return;
	}

	$checked_urls = array();

	/**
	 * Filter how many distinct links of one post the scan checks.
	 *
	 * Each one is a request of up to the configured timeout, so a post is
	 * bounded in time as well as in requests.
	 *
	 * @since 10.5.0
	 *
	 * @param int $max_links Maximum number of links. Default 200.
	 * @param int $post_id   The post being scanned.
	 */
	$max_links = max( 1, (int) apply_filters( 'seopress_broken_links_max_links_per_post', 200, $post_id ) );

	foreach ( $links as $link ) {
		$href = $link->getAttribute( 'href' );
		$text = esc_attr( $link->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		// Skip anchors, empty, javascript, mailto.
		if ( empty( $href ) || '#' === $href[0] || 0 === strpos( $href, 'javascript:' ) || 0 === strpos( $href, 'mailto:' ) || 0 === strpos( $href, 'tel:' ) ) {
			continue;
		}

		// Skip already checked URLs in this post.
		if ( isset( $checked_urls[ $href ] ) ) {
			continue;
		}

		// A post with many slow links used to keep one worker busy past the
		// watchdog's stale delay, which then started a second one on the same
		// post, and a cancel was only seen between posts.
		if ( count( $checked_urls ) >= $max_links || seopress_broken_links_was_cancelled() ) {
			break;
		}
		$checked_urls[ $href ] = true;

		update_option( 'seopress_pro_broken_links_heartbeat', time(), false );

		/**
		 * Filter the largest response body the link scan keeps, in bytes.
		 *
		 * The scan reads the status code and the content type, which arrive
		 * with the headers, and headers do not count against this limit. So
		 * the body is not needed at all, and the limit is kept small for two
		 * reasons.
		 *
		 * It bounds what is held in memory, not what is transferred: once
		 * the limit is reached the transport still reads the rest of the
		 * response, so the request takes as long as it would have. And
		 * Requests decompresses the kept bytes afterwards whenever a
		 * Content-Encoding header is present, whatever its value: at 128 KB
		 * a gzip bomb inflated to around 130 MB and killed the scan worker,
		 * and the watchdog restarted it on the same post every five minutes.
		 * At 1 KB the same response stays around 1 MB.
		 *
		 * A value under 1 is raised to 1. Zero means "no limit" to the
		 * transport, so a filter returning 0, false or an empty string would
		 * otherwise switch the protection off.
		 *
		 * @since 10.4.0
		 *
		 * @param int    $bytes Maximum size. Default 1 KB.
		 * @param string $href  The link being checked.
		 */
		$max_body = max( 1, (int) apply_filters( 'seopress_broken_links_max_body_bytes', KB_IN_BYTES, $href ) );

		// Check link status.
		//
		// The href comes from post content, so anyone who can publish decides
		// what the server connects to: reject_unsafe_urls makes WordPress
		// validate the target (and every hop of the redirect chain) against
		// private and reserved ranges, so a link cannot turn the scan into a
		// probe of the internal network or of a cloud metadata endpoint.
		//
		// Certificate verification stays off: this only reads a status code,
		// sends no credential, and an expired certificate on a third-party site
		// is not what the broken links report is meant to flag.
		//
		// The body is never read, so only a sliver of it is kept. See the
		// filter above and OBS-02.
		$link_args = array(
			'timeout'             => $timeout,
			'blocking'            => true,
			'sslverify'           => false,
			'compress'            => true,
			'redirection'         => 4,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => $max_body,
		);

		/**
		 * Filter the arguments used to probe a link found in the content.
		 *
		 * Set reject_unsafe_urls to false to let the scan reach hosts on a
		 * private range — needed on a staging site that links to internal
		 * hosts, at the cost of the protection described above.
		 *
		 * @since 10.2.0
		 *
		 * @param array  $link_args The wp_remote_get() arguments.
		 * @param string $href      The link being checked.
		 */
		$link_args = apply_filters( 'seopress_broken_links_request_args', $link_args, $href );

		// A host that no longer resolves is the most common broken link there
		// is, and reject_unsafe_urls refuses it exactly the way it refuses a
		// link into the internal network: the request never leaves, and the
		// WP_Error that comes back says nothing more than "A valid URL was not
		// provided". Classifying the target here keeps the two apart, so the
		// dead domain lands in the report and the internal host still does not.
		$link_response = null;
		$unreachable   = false;

		if ( ! empty( $link_args['reject_unsafe_urls'] ) ) {
			$target = seopress_broken_links_classify_target( $href );

			if ( 'blocked' === $target ) {
				continue;
			}

			$unreachable = 'unresolved' === $target;
		}

		if ( ! $unreachable ) {
			$link_response = wp_remote_get( $href, $link_args );

			// The cURL transport is the only one to phrase an unresolved host
			// this way; the streams one says "getaddrinfo failed". Both are only
			// reached when the pre-flight above was skipped through the filter.
			$unreachable = is_wp_error( $link_response )
				&& false !== strpos( $link_response->get_error_message(), 'cURL error 6' );
		}

		$bot_status_code = wp_remote_retrieve_response_code( $link_response );
		$bot_status_type = '';

		if ( ! $bot_status_code ) {
			$bot_status_code = __( 'domain not found', 'wp-seopress-pro' );
		}

		if ( $scan_type ) {
			$bot_status_type = wp_remote_retrieve_header( $link_response, 'content-type' );
		}

		// Filter 404 only if setting is enabled.
		//
		// The status code comes back from the HTTP API as an integer, so the
		// comparison has to be one too: '404' === $bot_status_code never matched
		// a real response, which left unreachable hosts as the only thing this
		// option ever let through.
		if ( $only_404 && 404 !== (int) $bot_status_code && ! $unreachable ) {
			continue;
		}

		// Check if link already exists.
		$check_page_id = seopress_pro_get_service( 'Redirection' )->getPageByTitle( $href, '', 'seopress_bot' );

		if ( is_bool( $check_page_id ) ) {
			seopress_broken_links_record(
				$href,
				array(
					'seopress_bot_type'         => $bot_status_type,
					'seopress_bot_status'       => $bot_status_code,
					'seopress_bot_source_url'   => get_permalink( $post_id ),
					'seopress_bot_source_id'    => $post_id,
					'seopress_bot_cpt'          => get_post_type( $post_id ),
					'seopress_bot_source_title' => get_the_title( $post_id ),
					'seopress_bot_a_title'      => $text,
				)
			);
		} elseif ( ! is_bool( $check_page_id ) && $check_page_id->post_title === $href ) {
			$seopress_bot_count = (int) get_post_meta( $check_page_id->ID, 'seopress_bot_count', true );
			update_post_meta( $check_page_id->ID, 'seopress_bot_count', ++$seopress_bot_count );
		}
	}

	libxml_use_internal_errors( $internal_errors );
}

/**
 * Broken Links - Finish scan and trigger email.
 *
 * @since 9.8.0
 *
 * @return void
 */
function seopress_broken_links_finish_scan() {
	update_option( 'seopress_pro_broken_links_running', 0, false );

	// The scan is complete; stop the self-heal watchdog.
	seopress_broken_links_unschedule_watchdog();

	$start_time = get_option( 'seopress_pro_broken_links_last_scan' );
	if ( $start_time ) {
		update_option( 'seopress_pro_broken_links_scan_duration', time() - $start_time, false );
	}

	update_option( 'seopress_bot_log', current_time( 'Y-m-d H:i' ), false );

	do_action( 'seopress_broken_links_after_scan' );
}

/**
 * Broken Links - Email notification after scan completes.
 *
 * @since 9.8.0
 *
 * @return void
 */
function seopress_broken_links_send_email() {
	$to = seopress_pro_get_service( 'OptionBot' )->getBotScanSettingsEmail();
	if ( empty( $to ) ) {
		return;
	}

	/* translators: %s site name from General settings */
	$subject       = sprintf( __( 'Broken links scan completed - %s', 'wp-seopress-pro' ), get_bloginfo( 'name' ) );
	$scan_duration = (int) get_option( 'seopress_pro_broken_links_scan_duration', 0 );

	$scan_duration_minutes = floor( $scan_duration / 60 );
	$scan_duration_seconds = $scan_duration % 60;

	// Count broken links found.
	$broken_count = wp_count_posts( 'seopress_bot' );
	$total_links  = isset( $broken_count->publish ) ? (int) $broken_count->publish : 0;

	$content  = '<p>' . esc_html__( 'We have finished scanning your site for broken links.', 'wp-seopress-pro' ) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %1$s duration in minutes, %2$s duration in seconds */
		wp_kses_post( __( '<strong>Scan duration:</strong> %1$s minutes %2$s seconds', 'wp-seopress-pro' ) ),
		esc_html( $scan_duration_minutes ),
		esc_html( $scan_duration_seconds )
	) . '</p>';
	$content .= '<p>' . sprintf(
		/* translators: %d number of broken links found */
		wp_kses_post( __( '<strong>Broken links found:</strong> %d', 'wp-seopress-pro' ) ),
		$total_links
	) . '</p>';
	$content .= '<p>' . esc_html__( 'Find all the details by clicking on the following link:', 'wp-seopress-pro' ) . '</p>';
	$content .= '<p><a href="' . esc_url( admin_url( 'admin.php?page=seopress-broken-links' ) ) . '">' . esc_html__( 'View broken links', 'wp-seopress-pro' ) . '</a></p>';

	$email_service = \SEOPress\Services\Email\EmailService::get_instance();

	$email_args = array(
		'header_subject' => $subject,
		'footer_text'    => sprintf(
			/* translators: %s site name */
			esc_html__( 'Sent from %s', 'wp-seopress-pro' ),
			get_bloginfo( 'name' )
		),
		'text_color'     => '#505050',
		'bg_color'       => '#F9F9F9',
	);

	$email_service->send( $to, $subject, $content, $email_args );
}
add_action( 'seopress_broken_links_after_scan', 'seopress_broken_links_send_email' );

/**
 * Broken Links - Cancel scan task.
 *
 * @since 9.8.0
 *
 * @return void
 */
function seopress_broken_links_cancel_task() {
	update_option( 'seopress_pro_broken_links_running', 0, false );

	// wp_unschedule_hook() (not wp_clear_scheduled_hook()) so the offset-carrying
	// batch events are actually removed; otherwise a leftover event would fire
	// after the cancel. Also stop the self-heal watchdog.
	wp_unschedule_hook( 'seopress_broken_links_run_task_cron' );
	seopress_broken_links_unschedule_watchdog();
}

///////////////////////////////////////////////////////////////////////////////////////////////////
// Weekly License Validation CRON
///////////////////////////////////////////////////////////////////////////////////////////////////
/**
 * Validate PRO license with remote EDD API.
 *
 * This cron runs weekly to ensure license status stays up-to-date,
 * particularly to detect expired licenses that wouldn't be caught otherwise.
 *
 * @since 9.6.0
 *
 * @return void
 */
function seopress_license_validation_cron() {
	// Get the license key.
	$license = defined( 'SEOPRESS_LICENSE_KEY' ) && ! empty( SEOPRESS_LICENSE_KEY ) && is_string( SEOPRESS_LICENSE_KEY )
		? SEOPRESS_LICENSE_KEY
		: trim( (string) get_option( 'seopress_pro_license_key' ) );

	if ( empty( $license ) ) {
		return;
	}

	// Data to send to the API.
	$api_params = array(
		'edd_action'  => 'check_license',
		'license'     => $license,
		'item_id'     => ITEM_ID_SEOPRESS,
		'url'         => get_option( 'home' ),
		'environment' => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
	);

	// Call the EDD API.
	$response = wp_remote_post(
		STORE_URL_SEOPRESS,
		array(
			'user-agent' => 'WordPress/' . get_bloginfo( 'version' ),
			'timeout'    => 15,
			'body'       => $api_params,
		)
	);

	// Make sure the response is valid.
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return; // Fail silently, try again next week.
	}

	$license_data = json_decode( wp_remote_retrieve_body( $response ) );

	if ( ! $license_data || ! isset( $license_data->license ) ) {
		return;
	}

	// Update license status if it has changed.
	$current_status = get_option( 'seopress_pro_license_status' );
	if ( $current_status !== $license_data->license ) {
		update_option( 'seopress_pro_license_status', $license_data->license );
	}

	// Store the expiry timestamp for condition evaluation.
	if ( isset( $license_data->expires ) && 'lifetime' !== $license_data->expires ) {
		$expiry_timestamp = strtotime( $license_data->expires );
		update_option( 'seopress_pro_license_expiry', $expiry_timestamp, false );
	} elseif ( isset( $license_data->expires ) && 'lifetime' === $license_data->expires ) {
		// Lifetime license - set expiry far in the future.
		update_option( 'seopress_pro_license_expiry', strtotime( '+100 years' ), false );
	}

	// Store last check timestamp.
	update_option( 'seopress_pro_license_last_check', time(), false );
}
add_action( 'seopress_license_validation_cron', 'seopress_license_validation_cron' );

/**
 * Schedule the weekly license validation cron on plugin activation.
 *
 * @since 9.6.0
 *
 * @return void
 */
function seopress_schedule_license_validation_cron() {
	if ( ! wp_next_scheduled( 'seopress_license_validation_cron' ) ) {
		wp_schedule_event( time(), 'weekly', 'seopress_license_validation_cron' );
	}
}
add_action( 'admin_init', 'seopress_schedule_license_validation_cron' );

/**
 * One-time license check for existing users without stored expiry.
 *
 * For users who activated their license before this feature was added,
 * we need to fetch and store the expiry date on first admin load.
 *
 * @since 9.6.0
 *
 * @return void
 */
function seopress_migrate_license_expiry() {
	// Only run if license is "valid" but no expiry is stored.
	$license_status = get_option( 'seopress_pro_license_status' );
	$license_expiry = get_option( 'seopress_pro_license_expiry' );

	if ( 'valid' !== $license_status || ! empty( $license_expiry ) ) {
		return;
	}

	// Run the validation to populate expiry.
	seopress_license_validation_cron();
}
add_action( 'admin_init', 'seopress_migrate_license_expiry' );
