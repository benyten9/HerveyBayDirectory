<?php
/**
 * Matomo Ecommerce: orders of WooCommerce and Easy Digital Downloads.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Actions\Analytics;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;
use SEOPressPro\Helpers\Ecommerce\OrderData;

/**
 * Sends orders to the Matomo Ecommerce reports.
 *
 * On the purchase confirmation page, the order is pushed into the `_paq`
 * queue in the footer. The queue is only sent by the Matomo tracker that
 * SEOPress prints: while the visitor has not accepted the cookie banner, the
 * tracker is not loaded and the queue stays in the page. If they accept on
 * that page, the tracker starts and sends the order with it. Matomo records an
 * order ID only once, so a replay cannot count it twice.
 *
 * Subscription renewals of EDD Recurring have no confirmation page: they are
 * sent from the server with the Matomo HTTP Tracking API.
 */
class MatomoEcommerce implements ExecuteHooks {

	/**
	 * Action that sends a renewal, run in the background.
	 */
	const RENEWAL_ACTION = 'seopress_matomo_ecommerce_track_renewal';

	/**
	 * Attempts before a renewal is given up.
	 */
	const MAX_ATTEMPTS = 5;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		if ( ! function_exists( 'seopress_get_service' ) || ! function_exists( 'seopress_get_toggle_option' ) ) {
			return;
		}

		if ( '1' !== seopress_get_toggle_option( 'google-analytics' ) || ! $this->is_matomo_configured() ) {
			return;
		}

		if ( '1' === $this->option( 'seopress_google_analytics_matomo_purchases' ) && ! is_admin() ) {
			add_action( 'wp_footer', array( $this, 'print_order' ), 20 );
		}

		if ( '1' === $this->option( 'seopress_google_analytics_matomo_renewals' ) ) {
			add_action( 'edd_subscription_post_renew', array( $this, 'queue_renewal' ), 10, 4 );
			add_action( self::RENEWAL_ACTION, array( $this, 'track_renewal' ), 10, 2 );
		}
	}

	/**
	 * Read an analytics setting.
	 *
	 * @param string $key The setting.
	 *
	 * @return mixed
	 */
	protected function option( $key ) {
		$options = get_option( 'seopress_google_analytics_option_name' );

		return is_array( $options ) && isset( $options[ $key ] ) ? $options[ $key ] : null;
	}

	/**
	 * Whether Matomo tracking is on, with a tracker URL and a site ID.
	 *
	 * @return bool
	 */
	protected function is_matomo_configured() {
		return '1' === $this->option( 'seopress_google_analytics_matomo_enable' )
			&& '' !== (string) $this->option( 'seopress_google_analytics_matomo_id' )
			&& '' !== (string) $this->option( 'seopress_google_analytics_matomo_site_id' );
	}

	/**
	 * Print the order of the confirmation page into the Matomo queue.
	 *
	 * @return void
	 */
	public function print_order() {
		$current = OrderData::current();

		if ( null === $current ) {
			return;
		}

		$source = $current['source'];
		$order  = $current['order'];

		if ( ! OrderData::is_paid( $source, $order ) || OrderData::is_tracked( $source, $order, OrderData::MATOMO_TRACKED ) ) {
			return;
		}

		$data = $this->order_data( $source, $order );

		if ( null === $data || empty( $data['items'] ) ) {
			return;
		}

		wp_print_inline_script_tag( $this->order_js( $data ), array( 'id' => 'seopress-matomo-ecommerce-order' ) );

		// Mark the order only when the tracker sends the queue on this page.
		// While consent is pending, the order stays unmarked, so it is pushed
		// again if the visitor reloads the page after accepting.
		if ( $this->tracker_sends_queue() ) {
			OrderData::mark_tracked( $source, $order, OrderData::MATOMO_TRACKED );
		}
	}

	/**
	 * Whether the Matomo tracker starts on the current page.
	 *
	 * Without the cookie banner, or with auto-accept, SEOPress prints the
	 * tracker in the head. With the banner, the tracker is held back in the
	 * consent payload and the browser starts it once its consent cookie grants
	 * what Matomo needs, on any page, before or after an answer given earlier.
	 * The cookie is read here only to decide whether to mark the order: the
	 * HTML of the page is the same whatever it holds.
	 *
	 * @return bool
	 */
	protected function tracker_sends_queue() {
		if ( false !== has_action( 'wp_head', 'seopress_matomo_js_arguments' ) ) {
			return true;
		}

		// The payload is only printed for visitors the banner asks for consent.
		if ( false === has_action( 'wp_head', 'seopress_cookies_user_consent_payload_html' ) ) {
			return false;
		}

		if ( ! function_exists( 'seopress_user_consent_cookie_categories' ) || ! function_exists( 'seopress_user_consent_snippet_categories' ) ) {
			return false;
		}

		$granted      = seopress_user_consent_cookie_categories();
		$requirements = seopress_user_consent_snippet_categories();

		if ( null === $granted || empty( $requirements['matomo_js'] ) ) {
			return false;
		}

		// The tracker starts once every category of one alternative is granted.
		foreach ( $requirements['matomo_js'] as $alternative ) {
			if ( ! array_diff( (array) $alternative, $granted ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The order as Matomo expects it, in the currency of the Matomo site.
	 *
	 * @param string $source WOOCOMMERCE or EDD.
	 * @param object $order  The order.
	 *
	 * @return array|null Null when the order cannot be converted to the Matomo currency.
	 */
	public function order_data( $source, $order ) {
		$data = OrderData::describe( $source, $order );

		/**
		 * Filter the rate converting the order amounts to the currency of the Matomo site.
		 *
		 * Matomo has a single currency per site (Administration > Websites > Manage)
		 * and does not convert amounts. A store selling in several currencies
		 * returns the rate from the order currency here. Return 0 or null when the
		 * rate is unknown: the order is not sent, and a renewal is tried again later.
		 *
		 * @since 10.5.0
		 *
		 * @param float  $rate     The rate, 1 by default.
		 * @param string $currency The order currency.
		 * @param object $order    The order.
		 * @param string $source   'woocommerce' or 'edd'.
		 */
		$rate = (float) apply_filters( 'seopress_matomo_ecommerce_exchange_rate', 1.0, $data['currency'], $order, $source );

		if ( $rate <= 0 ) {
			return null;
		}

		if ( 1.0 !== $rate ) {
			foreach ( array( 'revenue', 'subtotal', 'tax', 'shipping', 'discount' ) as $amount ) {
				$data[ $amount ] = round( $data[ $amount ] * $rate, 2 );
			}

			foreach ( $data['items'] as $index => $item ) {
				$data['items'][ $index ]['price'] = round( $item['price'] * $rate, 2 );
			}
		}

		/**
		 * Filter the type of an order sent to Matomo.
		 *
		 * @since 10.5.0
		 *
		 * @param string $type   'new', 'automatic-renewal' or 'manual-renewal'.
		 * @param object $order  The order.
		 * @param string $source 'woocommerce' or 'edd'.
		 */
		$data['type'] = (string) apply_filters( 'seopress_matomo_ecommerce_order_type', $data['type'], $order, $source );

		/**
		 * Filter the order sent to Matomo.
		 *
		 * @since 10.5.0
		 *
		 * @param array  $data   The order: order_id, currency, type, revenue, subtotal, tax, shipping, discount, items.
		 * @param object $order  The order.
		 * @param string $source 'woocommerce' or 'edd'.
		 */
		return apply_filters( 'seopress_matomo_ecommerce_order_data', $data, $order, $source );
	}

	/**
	 * ID of the Matomo custom dimension receiving the order type.
	 *
	 * @return int 0 when disabled.
	 */
	protected function order_type_dimension() {
		/**
		 * Filter the ID of the Matomo custom dimension (visit scope) receiving the order type.
		 *
		 * Create the dimension in Matomo (Administration > Websites > Custom Dimensions)
		 * and return its ID here.
		 *
		 * @since 10.5.0
		 *
		 * @param int $id The dimension ID, 0 to send no order type.
		 */
		return absint( apply_filters( 'seopress_matomo_ecommerce_order_type_dimension', 0 ) );
	}

	/**
	 * JavaScript pushing an order into the Matomo queue.
	 *
	 * @param array $data See order_data().
	 *
	 * @return string
	 */
	public function order_js( $data ) {
		$js = "window._paq = window._paq || [];\n";

		foreach ( $data['items'] as $item ) {
			$js .= $this->push( array( 'addEcommerceItem', $item['sku'], $item['name'], $item['categories'], $item['price'], $item['quantity'] ) ) . "\n";
		}

		$dimension = $this->order_type_dimension();

		if ( $dimension ) {
			$js .= $this->push( array( 'setCustomDimension', $dimension, $data['type'] ) ) . "\n";
		}

		$js .= $this->push( array( 'trackEcommerceOrder', $data['order_id'], $data['revenue'], $data['subtotal'], $data['tax'], $data['shipping'], $data['discount'] ) );

		return $js;
	}

	/**
	 * One `_paq.push()` call.
	 *
	 * Product names and SKUs come from the shop: JSON_HEX_TAG keeps a
	 * "</script>" in one of them from closing the inline script.
	 *
	 * @param array $command The Matomo command and its arguments.
	 *
	 * @return string
	 */
	protected function push( array $command ) {
		return '_paq.push(' . wp_json_encode( $command, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ');';
	}

	/**
	 * Queue the tracking of an EDD Recurring renewal.
	 *
	 * Renewals are processed in a payment gateway webhook, without any visitor.
	 * They are sent later, in the background, to keep the webhook fast.
	 *
	 * @param int    $id           The subscription ID.
	 * @param string $expiration   The new expiration.
	 * @param object $subscription The subscription.
	 * @param int    $order_id     The renewal order ID.
	 *
	 * @return void
	 */
	public function queue_renewal( $id, $expiration, $subscription, $order_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( empty( $order_id ) ) {
			return;
		}

		$this->schedule_renewal( (int) $order_id, 1 );
	}

	/**
	 * Schedule an attempt to send a renewal.
	 *
	 * @param int $order_id The renewal order ID.
	 * @param int $attempt  The attempt number: the first runs right away, the next ones an hour later.
	 *
	 * @return void
	 */
	protected function schedule_renewal( $order_id, $attempt ) {
		$args = array( $order_id, $attempt );
		$time = 1 === $attempt ? time() : time() + HOUR_IN_SECONDS;

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $time, self::RENEWAL_ACTION, $args, 'seopress' );
		} else {
			wp_schedule_single_event( $time, self::RENEWAL_ACTION, $args );
		}
	}

	/**
	 * Log a failed attempt and schedule the next one.
	 *
	 * @param int    $order_id The renewal order ID.
	 * @param int    $attempt  The failed attempt.
	 * @param string $error    The error.
	 *
	 * @return void
	 */
	protected function retry_renewal( $order_id, $attempt, $error ) {
		// Forced: without it EDD only writes the log in debug mode, and a
		// renewal that never reaches Matomo leaves no trace.
		if ( function_exists( 'edd_debug_log' ) ) {
			edd_debug_log( sprintf( 'SEOPress: Matomo renewal tracking failed for order %1$d (attempt %2$d): %3$s', $order_id, $attempt, $error ), true );
		}

		if ( $attempt < self::MAX_ATTEMPTS ) {
			$this->schedule_renewal( $order_id, $attempt + 1 );
		}
	}

	/**
	 * Send an EDD Recurring renewal with the Matomo HTTP Tracking API.
	 *
	 * The visitor ID comes from the EDD customer, so all the renewals of a
	 * customer share one visitor. Renewals are reported in the "edd-renewal"
	 * campaign, apart from the sales made on the site.
	 *
	 * @param int $order_id The renewal order ID.
	 * @param int $attempt  The attempt number.
	 *
	 * @return void
	 */
	public function track_renewal( $order_id, $attempt = 1 ) {
		if ( ! function_exists( 'edd_get_order' ) || ! $this->is_matomo_configured() ) {
			return;
		}

		$order_id = (int) $order_id;
		$attempt  = max( 1, (int) $attempt );
		$order    = edd_get_order( $order_id );

		if ( ! $order || OrderData::is_tracked( OrderData::EDD, $order, OrderData::MATOMO_TRACKED ) ) {
			return;
		}

		$data = $this->order_data( OrderData::EDD, $order );

		if ( null === $data ) {
			$this->retry_renewal( $order_id, $attempt, 'no exchange rate for ' . $order->currency );
			return;
		}

		if ( empty( $data['items'] ) ) {
			return;
		}

		$items = array();

		foreach ( $data['items'] as $item ) {
			$items[] = array( $item['sku'], $item['name'], $item['categories'], $item['price'], $item['quantity'] );
		}

		// Matomo drops requests from bots: the user agent must not look like one.
		$user_agent = 'EDD Recurring renewal';

		$body = array(
			'idsite'     => (string) $this->option( 'seopress_google_analytics_matomo_site_id' ),
			'rec'        => 1,
			'apiv'       => 1,
			'send_image' => 0,
			'rand'       => wp_rand(),
			'url'        => home_url( '/' ),
			'ua'         => $user_agent,
			'_id'        => substr( md5( 'edd-customer-' . $order->customer_id ), 0, 16 ),
			'_rcn'       => 'edd-renewal',
			'idgoal'     => 0,
			'ec_id'      => $data['order_id'],
			'revenue'    => $data['revenue'],
			'ec_st'      => $data['subtotal'],
			'ec_tx'      => $data['tax'],
			'ec_sh'      => $data['shipping'],
			'ec_dt'      => $data['discount'],
			'ec_items'   => wp_json_encode( $items ),
		);

		$dimension = $this->order_type_dimension();

		if ( $dimension ) {
			$body[ 'dimension' . $dimension ] = $data['type'];
		}

		/**
		 * Filter the Matomo Tracking API parameters of a renewal.
		 *
		 * @since 10.5.0
		 *
		 * @param array             $body  The parameters.
		 * @param \EDD\Orders\Order $order The renewal order.
		 */
		$body = apply_filters( 'seopress_matomo_ecommerce_renewal_request', $body, $order );

		$response = wp_remote_post(
			'https://' . untrailingslashit( (string) $this->option( 'seopress_google_analytics_matomo_id' ) ) . '/matomo.php',
			array(
				'timeout'    => 10,
				'user-agent' => $user_agent,
				'body'       => $body,
			)
		);

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400 ) {
			$this->retry_renewal( $order_id, $attempt, is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) );
			return;
		}

		OrderData::mark_tracked( OrderData::EDD, $order, OrderData::MATOMO_TRACKED );
	}
}
