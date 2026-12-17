<?php // phpcs:ignore

namespace SEOPressPro\Actions\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SEOPress\Core\Hooks\ExecuteHooksBackend;

/**
 * Manage column
 */
class ManageColumn implements ExecuteHooksBackend {
	/**
	 * Hooks
	 *
	 * @return void
	 */
	public function hooks() {
		if ( ! function_exists( 'seopress_get_toggle_option' ) ) {
			return;
		}

		if ( '1' == seopress_get_toggle_option( 'advanced' ) ) {
			add_action( 'init', array( $this, 'setup' ), 20 ); // Priority is important for plugins compatibility like Toolset.
		}
	}

	/**
	 * Setup
	 *
	 * @return void
	 */
	public function setup() {
		$list_post_types = seopress_get_service( 'WordPressData' )->getPostTypes();

		if ( empty( $list_post_types ) ) {
			return;
		}

		foreach ( $list_post_types as $key => $value ) {
			// Skip only when "Disable SEO metabox" is on: the value is '' once the settings form has been saved with it off.
			if ( method_exists( seopress_get_service( 'TitleOption' ), 'getSingleCptEnable' ) && '1' !== seopress_get_service( 'TitleOption' )->getSingleCptEnable( $key ) && '' !== $key ) {
				add_filter( 'manage_' . $key . '_posts_columns', array( $this, 'addColumn' ) );
				add_action( 'manage_' . $key . '_posts_custom_column', array( $this, 'displayColumn' ), 10, 2 );
				add_filter( 'manage_edit-' . $key . '_sortable_columns', array( $this, 'sortableColumn' ) );
				add_filter( 'pre_get_posts', array( $this, 'sortColumnsBy' ) );
			}
		}

		add_filter( 'manage_edit-download_columns', array( $this, 'addColumn' ), 10, 2 );
	}

	/**
	 * Add columns to the post type list table
	 *
	 * @param array $columns Columns array.
	 *
	 * @return array Columns array.
	 */
	public function addColumn( $columns ) {
		if ( ! empty( seopress_get_service( 'AdvancedOption' )->getAppearanceSearchConsole() ) ) {
			$columns['seopress_search_console_clicks'] = __( 'Clicks', 'wp-seopress-pro' );
		}
		if ( ! empty( seopress_get_service( 'AdvancedOption' )->getAppearanceSearchConsole() ) ) {
			$columns['seopress_search_console_impressions'] = __( 'Impressions', 'wp-seopress-pro' );
		}
		if ( ! empty( seopress_get_service( 'AdvancedOption' )->getAppearanceSearchConsole() ) ) {
			$columns['seopress_search_console_ctr'] = __( 'CTR', 'wp-seopress-pro' );
		}
		if ( ! empty( seopress_get_service( 'AdvancedOption' )->getAppearanceSearchConsole() ) ) {
			$columns['seopress_search_console_position'] = __( 'Position', 'wp-seopress-pro' );
			$columns['seopress_search_console_index_status'] = __( 'Google index (saved)', 'wp-seopress-pro' );
		}

		return $columns;
	}

	/**
	 * Display column
	 *
	 * @param string $column Column name.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function displayColumn( $column, $post_id ) {
		switch ( $column ) {
			case 'seopress_search_console_index_status':
				$this->display_index_status( $post_id );
				break;
			case 'seopress_search_console_clicks':
				$clicks = get_post_meta( $post_id, '_seopress_search_console_analysis_clicks', true );
				if ( ! $clicks ) {
					echo '0';
					return;
				}

				echo esc_html( number_format_i18n( floatval( $clicks ), 0 ) );

				break;
			case 'seopress_search_console_impressions':
				$impressions = get_post_meta( $post_id, '_seopress_search_console_analysis_impressions', true );
				if ( ! $impressions ) {
					echo '0';
					return;
				}

				echo esc_html( number_format_i18n( floatval( $impressions ), 0 ) );

				break;
			case 'seopress_search_console_ctr':
				$ctr = get_post_meta( $post_id, '_seopress_search_console_analysis_ctr', true );
				if ( ! $ctr ) {
					echo '0';
					return;
				}

				echo esc_html( number_format_i18n( floatval( $ctr ) * 100, 2 ) . '%' );

				break;
			case 'seopress_search_console_position':
				$position = get_post_meta( $post_id, '_seopress_search_console_analysis_position', true );
				if ( ! $position ) {
					echo '0';
					return;
				}

				echo esc_html( number_format_i18n( floatval( $position ), 0 ) );

				break;
		}
	}

	/** Render an existing inspection only; list views must never call Google. */
	private function display_index_status( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$data = get_post_meta( $post_id, '_seopress_gsc_inspect_url_data', true );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		} elseif ( is_object( $data ) ) {
			$data = json_decode( wp_json_encode( $data ), true );
		}
		$result = is_array( $data ) && isset( $data['inspectionResult'] ) && is_array( $data['inspectionResult'] ) ? $data['inspectionResult'] : array();
		$status = isset( $result['indexStatusResult'] ) && is_array( $result['indexStatusResult'] ) ? $result['indexStatusResult'] : array();
		if ( empty( $status ) ) {
			echo '<span class="seopress-gsc-index seopress-gsc-index--none">' . esc_html__( 'No saved inspection', 'wp-seopress-pro' ) . '</span>';
			$this->display_queued( $post_id );
			return;
		}
		// Verdict => label, modifier class, dashicon. The icons differ in
		// shape, so the colour is not the only thing telling them apart.
		$verdicts = array(
			'PASS'    => array( __( 'Indexed', 'wp-seopress-pro' ), 'pass', 'yes-alt' ),
			'FAIL'    => array( __( 'Indexing error', 'wp-seopress-pro' ), 'fail', 'dismiss' ),
			'NEUTRAL' => array( __( 'Excluded', 'wp-seopress-pro' ), 'neutral', 'warning' ),
		);
		$verdict = isset( $status['verdict'] ) && is_string( $status['verdict'] ) ? $status['verdict'] : '';
		list( $label, $modifier, $icon ) = isset( $verdicts[ $verdict ] ) ? $verdicts[ $verdict ] : array( __( 'Unknown status', 'wp-seopress-pro' ), 'unknown', 'editor-help' );
		$url = isset( $result['inspectionResultLink'] ) && is_string( $result['inspectionResultLink'] ) ? $result['inspectionResultLink'] : '';
		echo '<span class="seopress-gsc-index seopress-gsc-index--' . esc_attr( $modifier ) . '">';
		echo '<span class="dashicons dashicons-' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		if ( '' !== esc_url( $url ) ) {
			echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
		} else {
			echo esc_html( $label );
		}
		echo '</span>';
		if ( ! empty( $status['coverageState'] ) && is_string( $status['coverageState'] ) ) {
			echo '<p class="description">' . esc_html( $status['coverageState'] ) . '</p>';
		}
		$this->display_queued( $post_id );
	}

	/**
	 * Say when a post waits in the bulk inspection queue.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function display_queued( $post_id ) {
		if ( InspectUrlQueue::is_queued( $post_id ) ) {
			echo '<p class="description">' . esc_html__( 'New inspection queued', 'wp-seopress-pro' ) . '</p>';
		}
	}

	/**
	 * Sortable columns
	 *
	 * @param string $columns Columns array.
	 *
	 * @return array Columns array.
	 */
	public function sortableColumn( $columns ) {
		$columns['seopress_search_console_clicks']      = 'seopress_search_console_clicks';
		$columns['seopress_search_console_ctr']         = 'seopress_search_console_ctr';
		$columns['seopress_search_console_impressions'] = 'seopress_search_console_impressions';
		$columns['seopress_search_console_position']    = 'seopress_search_console_position';

		return $columns;
	}

	/**
	 * Sort columns by
	 *
	 * @param string $query Query object.
	 *
	 * @return void
	 */
	public function sortColumnsBy( $query ) {
		if ( ! is_admin() ) {
			return;
		}

		$orderby = $query->get( 'orderby' );
		if ( 'seopress_search_console_clicks' === $orderby ) {
			$query->set( 'meta_key', '_seopress_search_console_analysis_clicks' );
			$query->set( 'orderby', 'meta_value_num' );
		}
		if ( 'seopress_search_console_impressions' === $orderby ) {
			$query->set( 'meta_key', '_seopress_search_console_analysis_impressions' );
			$query->set( 'orderby', 'meta_value_num' );
		}
		if ( 'seopress_search_console_ctr' === $orderby ) {
			$query->set( 'meta_key', '_seopress_search_console_analysis_ctr' );
			$query->set( 'orderby', 'meta_value_num' );
		}
		if ( 'seopress_search_console_position' === $orderby ) {
			$query->set( 'meta_key', '_seopress_search_console_analysis_position' );
			$query->set( 'orderby', 'meta_value_num' );
		}
	}
}
