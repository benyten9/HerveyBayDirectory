<?php

namespace SEOPressPro\Services\GoogleSearchConsole;

defined( 'ABSPATH' ) || exit;

/** Read-only, property-wide performance for the latest twelve calendar months. */
class SearchConsolePerformance {
	/**
	 * First day of the generative AI performance data (AI Overviews, AI Mode).
	 *
	 * Search Analytics returns it with `scope` set to `generativeAi`, from this day on.
	 *
	 * @see https://developers.google.com/webmaster-tools/v1/searchanalytics/query
	 */
	const AI_DATA_START = '2026-05-18';

	public function get_data() {
		$options = get_option( 'seopress_instant_indexing_option_name', array() );
		$key     = isset( $options['seopress_instant_indexing_google_api_key'] ) ? $options['seopress_instant_indexing_google_api_key'] : '';
		if ( empty( $key ) ) {
			return new \WP_Error( 'seopress_gsc_not_configured', __( 'Configure your Google Search Console connection first.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
		}

		$property = apply_filters( 'seopress_search_console_base_url', seopress_pro_get_service( 'OptionPro' )->getGSCResolvedUrl() );
		$today    = new \DateTimeImmutable( 'today', new \DateTimeZone( 'America/Los_Angeles' ) );
		$start    = $today->modify( 'first day of this month' )->modify( '-11 months' )->format( 'Y-m-d' );
		$end      = $today->format( 'Y-m-d' );
		// A changed property or credential must never reuse another property's data.
		// "ai" keeps a payload cached before the AI split from being served.
		$cache_key = 'seopress_gsc_performance_' . md5( 'ai|' . $property . '|' . $key . '|' . $start . '|' . $end );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		try {
			$client  = seopress_pro_get_service( 'GoogleClient' )->getClient();
			if ( null === $client ) {
				return new \WP_Error( 'seopress_gsc_missing_credentials', __( 'No valid Google service account key found. Check the key pasted in SEO, Instant Indexing.', 'wp-seopress-pro' ), array( 'status' => 400 ) );
			}
			$rows = $this->query_rows( $client, $property, $start, $end, null );
			$data = array(
				'property'   => $property,
				'startDate'  => $start,
				'endDate'    => $end,
				'updatedAt'  => gmdate( 'c' ),
				'months'     => $this->aggregate_months( $rows, $start, $end ),
				'ai'         => null,
			);
		} catch ( \Throwable $error ) {
			// Do not expose upstream exception details or service-account credentials.
			return new \WP_Error( 'seopress_gsc_performance_failed', __( 'Search Console performance could not be loaded. Check the property, access permissions and API quota, then try again.', 'wp-seopress-pro' ), array( 'status' => 502 ) );
		}

		$ai_start = max( $start, self::AI_DATA_START );
		$lifetime = 6 * HOUR_IN_SECONDS;
		if ( $ai_start <= $end ) {
			try {
				$ai_rows        = $this->query_rows( $client, $property, $ai_start, $end, 'generativeAi' );
				$data['months'] = $this->merge_ai_months(
					$data['months'],
					$this->aggregate_months( $ai_rows, $start, $end ),
					$ai_start,
					$this->aggregate_months( $rows, $ai_start, $end )
				);
				$data['ai']     = $this->summarize_ai( $rows, $ai_rows, $ai_start, $end );
			} catch ( \Throwable $error ) {
				// The overall figures stay useful without the AI split; retry sooner.
				$lifetime = HOUR_IN_SECONDS;
			}
		}

		set_transient( $cache_key, $data, $lifetime );
		return $data;
	}

	/**
	 * Daily web search rows for the property, overall or for one scope.
	 *
	 * @param object      $client   The Search Console service.
	 * @param string      $property Property URL.
	 * @param string      $start    First day, Y-m-d.
	 * @param string      $end      Last day, Y-m-d.
	 * @param string|null $scope    `generativeAi` for the AI features only, null for everything.
	 *
	 * @throws \UnexpectedValueException When Google answers with something else than rows.
	 *
	 * @return array
	 */
	private function query_rows( $client, $property, $start, $end, $scope ) {
		$request = new \SEOPressPro\Vendor\Google\Service\SearchConsole\SearchAnalyticsQueryRequest();
		$request->setStartDate( $start );
		$request->setEndDate( $end );
		$request->setDimensions( array( 'date' ) );
		$request->setType( 'web' );
		$request->setDataState( 'final' );
		$request->setAggregationType( 'byProperty' );
		$request->setRowLimit( 400 );
		if ( null !== $scope ) {
			// The bundled google/apiclient-services has no setter for "scope" yet. A
			// public property is sent as it is (Google\Model allows dynamic ones);
			// array access would add it to the "dimensions" list instead.
			$request->scope = $scope;
		}
		$response = $client->searchanalytics->query( $property, $request );
		$rows     = $response->getRows();
		if ( null !== $rows && ! is_array( $rows ) ) {
			throw new \UnexpectedValueException( 'Invalid performance response' );
		}
		return $rows ?: array();
	}

	/** Missing months stay unknown; CTR and position are weighted by impressions. */
	public function aggregate_months( $rows, $start, $end ) {
		$months = array();
		$date   = new \DateTimeImmutable( $start );
		for ( $index = 0; $index < 12; ++$index ) {
			$month = $date->modify( '+' . $index . ' months' )->format( 'Y-m' );
			$months[ $month ] = array( 'month' => $month, 'clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null );
		}
		$weighted_positions = array();
		foreach ( $rows as $row ) {
			$day = $this->row_day( $row, $start, $end );
			if ( null === $day ) {
				continue;
			}
			$month = substr( $day, 0, 7 );
			if ( ! isset( $months[ $month ] ) ) {
				continue;
			}
			$clicks      = (float) $row->getClicks();
			$impressions = (float) $row->getImpressions();
			$position    = (float) $row->getPosition();
			$months[ $month ]['clicks']      += $clicks;
			$months[ $month ]['impressions'] += $impressions;
			$weighted_positions[ $month ]   = ( $weighted_positions[ $month ] ?? 0 ) + $position * $impressions;
		}
		foreach ( $months as $month => &$values ) {
			if ( $values['impressions'] > 0 ) {
				$values['ctr']      = round( 100 * $values['clicks'] / $values['impressions'], 2 );
				$values['position'] = round( $weighted_positions[ $month ] / $values['impressions'], 2 );
			}
		}
		unset( $values );
		return array_values( $months );
	}

	/**
	 * Add the AI features figures to each month: clicks, impressions, CTR and share of the clicks.
	 *
	 * Months before the AI data starts stay unknown. From then on, a month with
	 * finalized search data but no AI row had no AI impression: it counts as zero.
	 * Google sends no position for the AI features.
	 *
	 * The share divides by the clicks of the days the AI figures cover: in the
	 * month the AI data starts, the days before it are left out.
	 *
	 * @param array  $months       Months from aggregate_months(), all of search.
	 * @param array  $ai_months    Months from aggregate_months(), AI features only.
	 * @param string $ai_start     First day the AI figures cover, Y-m-d.
	 * @param array  $share_months Months from aggregate_months() over all of search, from $ai_start on.
	 *
	 * @return array
	 */
	public function merge_ai_months( $months, $ai_months, $ai_start, $share_months ) {
		$ai_by_month = array();
		foreach ( $ai_months as $ai_month ) {
			$ai_by_month[ $ai_month['month'] ] = $ai_month;
		}
		$clicks_by_month = array();
		foreach ( $share_months as $share_month ) {
			$clicks_by_month[ $share_month['month'] ] = $share_month['clicks'];
		}
		foreach ( $months as &$month ) {
			$ai      = isset( $ai_by_month[ $month['month'] ] ) ? $ai_by_month[ $month['month'] ] : null;
			$covered = $month['month'] >= substr( $ai_start, 0, 7 ) && ( null !== $month['clicks'] || ( null !== $ai && null !== $ai['clicks'] ) );
			$clicks  = isset( $clicks_by_month[ $month['month'] ] ) ? $clicks_by_month[ $month['month'] ] : null;

			$month['ai_clicks']      = $covered ? (float) ( $ai['clicks'] ?? 0 ) : null;
			$month['ai_impressions'] = $covered ? (float) ( $ai['impressions'] ?? 0 ) : null;
			$month['ai_ctr']         = $covered && $month['ai_impressions'] > 0 ? round( 100 * $month['ai_clicks'] / $month['ai_impressions'], 2 ) : null;
			$month['ai_share']       = $covered && $clicks > 0 ? round( 100 * $month['ai_clicks'] / $clicks, 2 ) : null;
		}
		unset( $month );
		return $months;
	}

	/**
	 * Totals since the AI data starts, so the share compares the same days.
	 *
	 * @param array  $rows     Daily rows, all of search.
	 * @param array  $ai_rows  Daily rows, AI features only.
	 * @param string $ai_start First day, Y-m-d.
	 * @param string $end      Last day, Y-m-d.
	 *
	 * @return array
	 */
	public function summarize_ai( $rows, $ai_rows, $ai_start, $end ) {
		$summary = array(
			'startDate'        => $ai_start,
			'clicks'           => 0.0,
			'impressions'      => 0.0,
			'aiClicks'         => 0.0,
			'aiImpressions'    => 0.0,
			'clicksShare'      => null,
			'impressionsShare' => null,
		);
		foreach ( array( '' => $rows, 'ai' => $ai_rows ) as $prefix => $source ) {
			foreach ( $source as $row ) {
				if ( null === $this->row_day( $row, $ai_start, $end ) ) {
					continue;
				}
				$summary[ '' === $prefix ? 'clicks' : 'aiClicks' ]           += (float) $row->getClicks();
				$summary[ '' === $prefix ? 'impressions' : 'aiImpressions' ] += (float) $row->getImpressions();
			}
		}
		if ( $summary['clicks'] > 0 ) {
			$summary['clicksShare'] = round( 100 * $summary['aiClicks'] / $summary['clicks'], 2 );
		}
		if ( $summary['impressions'] > 0 ) {
			$summary['impressionsShare'] = round( 100 * $summary['aiImpressions'] / $summary['impressions'], 2 );
		}
		return $summary;
	}

	/**
	 * The day of a row, or null when it is malformed or out of the range.
	 *
	 * @param object $row   A Search Analytics row with the date dimension.
	 * @param string $start First day, Y-m-d.
	 * @param string $end   Last day, Y-m-d.
	 *
	 * @return string|null
	 */
	private function row_day( $row, $start, $end ) {
		$keys = $row->getKeys();
		$day  = isset( $keys[0] ) ? $keys[0] : '';
		if ( ! is_string( $day ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || $day < $start || $day > $end ) {
			return null;
		}
		return $day;
	}
}
