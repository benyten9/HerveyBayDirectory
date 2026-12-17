<?php // phpcs:ignore

namespace SEOPressPro\Actions\Admin;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;

/**
 * Inspect URLs with Google in bulk from the post type lists.
 *
 * The bulk action only queues the selected posts. A WP-Cron event inspects
 * them in small batches and saves each result, which the "Google index
 * (saved)" column then reads. The list view itself never calls Google.
 *
 * Loaded on every request, not only in the admin: the batches run in WP-Cron.
 *
 * @since 10.5.1
 */
class InspectUrlQueue implements ExecuteHooks {
	/**
	 * Option holding the queued posts, as post ID => time queued.
	 */
	const QUEUE_OPTION = 'seopress_pro_inspect_url_queue';

	/**
	 * Option holding the state shown in the lists: quota pause and failures.
	 */
	const STATE_OPTION = 'seopress_pro_inspect_url_queue_state';

	/**
	 * Option row taken by the run inspecting a batch, holding the time it was taken.
	 */
	const LOCK_OPTION = 'seopress_pro_inspect_url_queue_lock';

	/**
	 * Seconds after which a lock left by a run that died is taken over.
	 */
	const LOCK_TIMEOUT = 600;

	/**
	 * Number of URLs in a row Google answers with the same error before the
	 * queue pauses: a wrong property or an outage would fail every URL.
	 */
	const ERROR_STREAK = 3;

	/**
	 * WP-Cron event inspecting the next batch.
	 */
	const CRON_HOOK = 'seopress_pro_process_inspect_url_queue';

	/**
	 * Bulk action name, as sent by the list table.
	 */
	const BULK_ACTION = 'seopress_inspect_url';

	/**
	 * Admin-post action clearing the queue or the failures.
	 */
	const CLEAR_ACTION = 'seopress_pro_inspect_url_queue_clear';

	/**
	 * Query args of the notices shown after a redirect.
	 */
	const QUERY_ARGS = array( 'seopress_inspect_url_queued', 'seopress_inspect_url_no_key', 'seopress_inspect_url_cleared' );

	/**
	 * Inspection service, null to use the registered one.
	 *
	 * @var \SEOPressPro\Services\InspectUrlGoogle|null
	 */
	protected $inspector;

	/**
	 * Post types the bulk action was added to.
	 *
	 * @var string[]
	 */
	protected $post_types = array();

	/**
	 * Constructor.
	 *
	 * @param \SEOPressPro\Services\InspectUrlGoogle|null $inspector Inspection service, null to use the registered one.
	 */
	public function __construct( $inspector = null ) {
		$this->inspector = $inspector;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( self::CRON_HOOK, array( $this, 'process' ) );
		add_action( 'seopress_pro_deactivation', array( __CLASS__, 'deactivate' ) );

		// The settings are saved through the REST API too, outside the admin.
		add_action( 'add_option_seopress_instant_indexing_option_name', array( __CLASS__, 'key_added' ), 10, 2 );
		add_action( 'update_option_seopress_instant_indexing_option_name', array( __CLASS__, 'key_saved' ), 10, 2 );

		if ( ! is_admin() || ! function_exists( 'seopress_get_toggle_option' ) ) {
			return;
		}

		add_action( 'admin_post_' . self::CLEAR_ACTION, array( $this, 'handle_clear' ) );

		// Same conditions as the "Google index (saved)" column, see ManageColumn.
		if ( '1' == seopress_get_toggle_option( 'advanced' ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
			add_action( 'init', array( $this, 'setup' ), 20 );
			add_action( 'admin_notices', array( $this, 'notice' ) );
			add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
		}
	}

	/**
	 * Stop the batches when PRO is deactivated. The queue stays: the next
	 * bulk action, or saving the API key, starts it again.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Whether the current user may queue inspections and clear the queue.
	 *
	 * Every inspection spends the daily quota of the Search Console property
	 * set in Instant Indexing, a site-wide setting: the same checks as the
	 * free plugin's "Add to instant indexing queue" bulk action.
	 *
	 * @return bool
	 */
	public static function current_user_can_queue() {
		if ( function_exists( 'seopress_metabox_role_is_blocked' ) && seopress_metabox_role_is_blocked( 'GLOBAL' ) ) {
			return false;
		}

		// The check of seopress_bulk_action_can_queue_instant_indexing(), whose
		// file the free plugin does not load on every admin request.
		$capability = function_exists( 'seopress_capability' ) ? seopress_capability( 'manage_options', 'instant_indexing' ) : 'manage_options';

		return current_user_can( $capability );
	}

	/**
	 * Register the bulk action on the lists showing the "Google index (saved)" column.
	 *
	 * @return void
	 */
	public function setup() {
		if ( empty( seopress_get_service( 'AdvancedOption' )->getAppearanceSearchConsole() ) ) {
			return;
		}

		if ( ! self::current_user_can_queue() ) {
			return;
		}

		$post_types = seopress_get_service( 'WordPressData' )->getPostTypes();

		foreach ( (array) $post_types as $key => $value ) {
			// Skip only when "Disable SEO metabox" is on: the value is '' once the settings form has been saved with it off.
			if ( '' === $key || '1' === seopress_get_service( 'TitleOption' )->getSingleCptEnable( $key ) ) {
				continue;
			}

			/** This filter is documented in wp-seopress/inc/functions/options-advanced-admin.php */
			$actions = apply_filters( 'seopress_bulk_actions', array( 'seopress_bulk_actions_inspect_url' => 'seopress_bulk_action_inspect_url_handler' ), $key );

			if ( ! is_array( $actions ) || ! isset( $actions['seopress_bulk_actions_inspect_url'] ) ) {
				continue;
			}

			$this->post_types[] = $key;
			add_filter( 'bulk_actions-edit-' . $key, array( $this, 'add_bulk_action' ) );
			add_filter( 'handle_bulk_actions-edit-' . $key, array( $this, 'handle_bulk_action' ), 10, 3 );
		}
	}

	/**
	 * Add the bulk action.
	 *
	 * @param array $bulk_actions Bulk actions.
	 * @return array
	 */
	public function add_bulk_action( $bulk_actions ) {
		$bulk_actions[ self::BULK_ACTION ] = __( 'Inspect URL with Google', 'wp-seopress-pro' );

		return $bulk_actions;
	}

	/**
	 * Drop the notice args from the address once the notice is shown.
	 *
	 * @param string[] $args Query args.
	 * @return string[]
	 */
	public function removable_query_args( $args ) {
		return array_merge( (array) $args, self::QUERY_ARGS );
	}

	/**
	 * Queue the selected posts.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $doaction    Bulk action.
	 * @param array  $post_ids    Selected post IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect_to, $doaction, $post_ids ) {
		if ( self::BULK_ACTION !== $doaction ) {
			return $redirect_to;
		}

		$redirect_to = remove_query_arg( self::QUERY_ARGS, $redirect_to );

		// Not offered to them either, see setup().
		if ( ! self::current_user_can_queue() ) {
			return $redirect_to;
		}

		if ( ! self::has_api_key() ) {
			return add_query_arg( 'seopress_inspect_url_no_key', 1, $redirect_to );
		}

		$allowed = array();
		foreach ( (array) $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 && self::is_inspectable( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
				$allowed[] = $post_id;
			}
		}

		self::queue( $allowed );

		return add_query_arg( 'seopress_inspect_url_queued', count( $allowed ), $redirect_to );
	}

	/**
	 * Whether Google can inspect a post: published and without a password,
	 * as for the automatic inspection of new posts.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_inspectable( $post_id ) {
		$post = get_post( $post_id );

		return $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Add posts to the queue and make sure a batch is scheduled.
	 *
	 * A queue left waiting (API key removed in the meantime) starts again
	 * with any bulk action, even one that adds no post.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return void
	 */
	public static function queue( $post_ids ) {
		$queue = self::get_queue();
		$now   = time();
		$added = false;

		// A new queue starts with no failure from the previous one.
		if ( empty( $queue ) && ! empty( $post_ids ) ) {
			delete_option( self::STATE_OPTION );
		}

		foreach ( (array) $post_ids as $post_id ) {
			// A post already waiting keeps its place.
			if ( ! isset( $queue[ (int) $post_id ] ) ) {
				$queue[ (int) $post_id ] = $now;
				$added                   = true;
			}
		}

		if ( $added ) {
			update_option( self::QUEUE_OPTION, $queue, false );
		}

		if ( ! empty( $queue ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( $now, self::CRON_HOOK );
		}
	}

	/**
	 * Start the queue again when the Instant Indexing settings are saved for the first time.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Saved settings.
	 * @return void
	 */
	public static function key_added( $option, $value ) {
		self::key_saved( array(), $value );
	}

	/**
	 * Start the queue again once a Google API key is saved.
	 *
	 * A new key ends a pause too: it may belong to another Google Cloud
	 * project, with its own quota, or have access to the property. Saving
	 * the other Instant Indexing settings leaves a pause as it is.
	 *
	 * @param mixed $old_value Settings before the save.
	 * @param mixed $value     Saved settings.
	 * @return void
	 */
	public static function key_saved( $old_value, $value ) {
		$old_key = self::api_key_in( $old_value );
		$new_key = self::api_key_in( $value );

		if ( '' === $new_key || empty( self::get_queue() ) ) {
			return;
		}

		if ( $old_key !== $new_key ) {
			$state                 = self::get_state();
			$state['paused_until'] = 0;
			$state['streak']       = 0;
			update_option( self::STATE_OPTION, $state, false );
			self::reschedule( time() );
			return;
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	/**
	 * Google API key in the Instant Indexing settings.
	 *
	 * @param mixed $options Instant Indexing settings.
	 * @return string
	 */
	protected static function api_key_in( $options ) {
		return is_array( $options ) && ! empty( $options['seopress_instant_indexing_google_api_key'] ) && is_string( $options['seopress_instant_indexing_google_api_key'] ) ? $options['seopress_instant_indexing_google_api_key'] : '';
	}

	/**
	 * Whether a post waits in the queue.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_queued( $post_id ) {
		// From the options cache: the column asks for every row of the list.
		$queue = self::get_queue( false );

		return isset( $queue[ (int) $post_id ] );
	}

	/**
	 * Queued posts, as post ID => time queued.
	 *
	 * Read from the database by default: a bulk action and a batch may write
	 * it in the same minute, and each must start from the other's changes.
	 *
	 * @param bool $fresh Whether to skip the options cache.
	 * @return array
	 */
	public static function get_queue( $fresh = true ) {
		if ( $fresh ) {
			wp_cache_delete( self::QUEUE_OPTION, 'options' );
		}
		$queue = get_option( self::QUEUE_OPTION, array() );

		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * State shown in the lists.
	 *
	 * Read from the database: a run and a save of the API key may write it
	 * in the same minute.
	 *
	 * @return array{paused_until:int,paused_for:string,failed:int,last_error:string,streak:int,streak_error:string,inspecting:int}
	 */
	public static function get_state() {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			// Time of the next attempt after a pause, 0 when not paused.
			'paused_until' => isset( $state['paused_until'] ) ? (int) $state['paused_until'] : 0,
			// Why: 'quota' or 'errors'.
			'paused_for'   => isset( $state['paused_for'] ) ? (string) $state['paused_for'] : '',
			'failed'       => isset( $state['failed'] ) ? (int) $state['failed'] : 0,
			'last_error'   => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
			// URLs in a row Google answered with the same error, and that error.
			'streak'       => isset( $state['streak'] ) ? (int) $state['streak'] : 0,
			'streak_error' => isset( $state['streak_error'] ) ? (string) $state['streak_error'] : '',
			// Post being inspected, 0 between two inspections.
			'inspecting'   => isset( $state['inspecting'] ) ? (int) $state['inspecting'] : 0,
		);
	}

	/**
	 * Whether a Google API key is saved in the Instant Indexing settings.
	 *
	 * @return bool
	 */
	protected static function has_api_key() {
		return '' !== self::api_key_in( get_option( 'seopress_instant_indexing_option_name' ) );
	}

	/**
	 * Remove a post from the queue, as soon as it is done.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	protected static function dequeue( $post_id ) {
		// Read again: a bulk action may have added posts since.
		$queue = self::get_queue();
		if ( ! isset( $queue[ (int) $post_id ] ) ) {
			return;
		}

		unset( $queue[ (int) $post_id ] );

		if ( empty( $queue ) ) {
			delete_option( self::QUEUE_OPTION );
		} else {
			update_option( self::QUEUE_OPTION, $queue, false );
		}
	}

	/**
	 * Count a post Google could not inspect.
	 *
	 * @param array  $state State, see get_state().
	 * @param string $error Error, as the Google client threw it.
	 * @return array State.
	 */
	protected static function add_failure( $state, $error ) {
		++$state['failed'];
		$state['last_error'] = self::error_message( $error );

		return $state;
	}

	/**
	 * Take the lock of the batch runs.
	 *
	 * The options API reads and writes in two steps, so two runs could both
	 * think they got it: the row is inserted or taken over in one statement.
	 *
	 * @return bool False when another run holds it.
	 */
	protected static function lock() {
		global $wpdb;

		$now = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock must be a single statement on the row.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", self::LOCK_OPTION, $now ) ) ) {
			return true;
		}

		// A run that died keeps the lock until it is this old.
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS SIGNED) < %d", $now, self::LOCK_OPTION, $now - self::LOCK_TIMEOUT ) );
		// phpcs:enable

		return 1 === (int) $taken;
	}

	/**
	 * Tell the other runs this one is still working.
	 *
	 * @return void
	 */
	protected static function refresh_lock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same row as lock().
		$wpdb->update( $wpdb->options, array( 'option_value' => time() ), array( 'option_name' => self::LOCK_OPTION ) );
	}

	/**
	 * Release the lock of the batch runs.
	 *
	 * @return void
	 */
	protected static function unlock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same row as lock().
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION ) );
	}

	/**
	 * Schedule the next run at a given time, replacing the one scheduled.
	 *
	 * @param int $timestamp Time of the next run.
	 * @return void
	 */
	protected static function reschedule( $timestamp ) {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( $timestamp, self::CRON_HOOK );
	}

	/**
	 * Short error message for the notice, from what the Google client threw.
	 *
	 * @param string $error Error, often the JSON body Google answered.
	 * @return string
	 */
	protected static function error_message( $error ) {
		$decoded = json_decode( $error, true );
		if ( is_array( $decoded ) && isset( $decoded['error']['message'] ) && is_string( $decoded['error']['message'] ) ) {
			$error = $decoded['error']['message'];
		} elseif ( is_array( $decoded ) && isset( $decoded['error_description'] ) && is_string( $decoded['error_description'] ) ) {
			$error = $decoded['error_description'];
		}

		return wp_html_excerpt( wp_strip_all_tags( $error ), 300, '...' );
	}

	/**
	 * WP-Cron callback inspecting the next batch of queued posts.
	 *
	 * The next run is scheduled before the batch starts, and each post leaves
	 * the queue as soon as it is inspected, so the queue moves on if PHP dies
	 * in the middle of a batch. The post PHP died on is not inspected again:
	 * it leaves the queue and counts as failed.
	 *
	 * When Google answers with a quota error, the batch stops, the remaining
	 * posts stay in the queue and the next attempt is an hour later. A post
	 * Google answers with another error leaves the queue and counts as failed;
	 * after ERROR_STREAK such posts in a row with the same error (a wrong
	 * property, an outage), the queue pauses for an hour too.
	 *
	 * @return void
	 */
	public function process() {
		$queue = self::get_queue();
		if ( empty( $queue ) ) {
			return;
		}

		// The key was removed since: keep the queue, saving a key starts it again (see resume()).
		if ( ! self::has_api_key() ) {
			return;
		}

		// Another run is inspecting: it schedules the next one when it ends.
		// If it died, the lock expires and a later run takes over.
		if ( ! self::lock() ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
			}
			return;
		}

		self::reschedule( time() + MINUTE_IN_SECONDS );

		/**
		 * Filter how many queued posts one WP-Cron run inspects with Google.
		 * Each post takes one request, up to five when the Search Console
		 * property format has to be guessed.
		 *
		 * @since 10.5.1
		 *
		 * @param int $batch Default 10.
		 */
		$batch = max( 1, (int) apply_filters( 'seopress_pro_inspect_url_queue_batch', 10 ) );

		$state                 = self::get_state();
		$state['paused_until'] = 0;
		$state['paused_for']   = '';

		// The previous run died while inspecting this post (a fatal error,
		// a time limit): inspecting it again could stop every run the same way.
		if ( $state['inspecting'] > 0 ) {
			if ( isset( self::get_queue()[ $state['inspecting'] ] ) ) {
				self::dequeue( $state['inspecting'] );
				$state = self::add_failure( $state, __( 'The inspection stopped before Google answered.', 'wp-seopress-pro' ) );
			}
			$state['inspecting'] = 0;
		}
		update_option( self::STATE_OPTION, $state, false );

		$queue = self::get_queue();
		asort( $queue );
		$post_ids  = array_slice( array_keys( $queue ), 0, $batch );
		$inspector = null !== $this->inspector ? $this->inspector : seopress_pro_get_service( 'InspectUrlGoogle' );

		foreach ( $post_ids as $post_id ) {
			if ( ! self::is_inspectable( $post_id ) ) {
				self::dequeue( $post_id );
				continue;
			}

			$state['inspecting'] = $post_id;
			update_option( self::STATE_OPTION, $state, false );

			$inspector->handle( $post_id );
			self::refresh_lock();
			$state['inspecting'] = 0;

			if ( $inspector->isQuotaExceeded() ) {
				// The post stays in the queue.
				$state['paused_until'] = time() + HOUR_IN_SECONDS;
				$state['paused_for']   = 'quota';
				break;
			}

			$error = $inspector->getLastError();
			self::dequeue( $post_id );

			if ( '' === $error ) {
				$state['streak']       = 0;
				$state['streak_error'] = '';
				update_option( self::STATE_OPTION, $state, false );
				continue;
			}

			$state                 = self::add_failure( $state, $error );
			$state['streak']       = $error === $state['streak_error'] ? $state['streak'] + 1 : 1;
			$state['streak_error'] = $error;

			if ( $state['streak'] >= self::ERROR_STREAK ) {
				// Each pause lets the next ERROR_STREAK posts try again.
				$state['streak']       = 0;
				$state['paused_until'] = time() + HOUR_IN_SECONDS;
				$state['paused_for']   = 'errors';
				break;
			}

			update_option( self::STATE_OPTION, $state, false );
		}

		update_option( self::STATE_OPTION, $state, false );

		if ( empty( self::get_queue() ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		} elseif ( $state['paused_until'] > 0 ) {
			self::reschedule( $state['paused_until'] );
		}

		self::unlock();
	}

	/**
	 * Clear the queue, or only forget the failures.
	 *
	 * @param string $what 'queue' or 'errors'.
	 * @return void
	 */
	public static function clear( $what ) {
		if ( 'queue' === $what ) {
			delete_option( self::QUEUE_OPTION );
			delete_option( self::STATE_OPTION );
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}

		$state               = self::get_state();
		$state['failed']     = 0;
		$state['last_error'] = '';
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Clear the queue or the failures from the link in the notice.
	 *
	 * @return string Address to go back to.
	 */
	public function clear_request() {
		check_admin_referer( self::CLEAR_ACTION );

		if ( ! self::current_user_can_queue() ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'wp-seopress-pro' ), 403 );
		}

		$what = isset( $_GET['what'] ) && 'queue' === sanitize_key( wp_unslash( $_GET['what'] ) ) ? 'queue' : 'errors';
		self::clear( $what );

		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
		$back      = add_query_arg( 'post_type', $post_type, admin_url( 'edit.php' ) );

		return 'queue' === $what ? add_query_arg( 'seopress_inspect_url_cleared', 1, $back ) : $back;
	}

	/**
	 * Admin-post callback of the links in the notice.
	 *
	 * @return void
	 */
	public function handle_clear() {
		wp_safe_redirect( $this->clear_request() );
		exit;
	}

	/**
	 * Link clearing the queue or the failures.
	 *
	 * @param string $what      'queue' or 'errors'.
	 * @param string $post_type List to go back to.
	 * @return string
	 */
	protected static function clear_url( $what, $post_type ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::CLEAR_ACTION,
					'what'      => $what,
					'post_type' => $post_type,
				),
				admin_url( 'admin-post.php' )
			),
			self::CLEAR_ACTION
		);
	}

	/**
	 * Notices: after the bulk action, and on the lists while posts wait or failed.
	 *
	 * @return void
	 */
	public function notice() {
		$this->redirect_notice();

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'edit' === $screen->base && in_array( $screen->post_type, $this->post_types, true ) ) {
			$this->status_notice( $screen->post_type );
		}
	}

	/**
	 * Notice shown after the bulk action or after clearing the queue.
	 *
	 * @return void
	 */
	protected function redirect_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notice after a redirect.
		if ( isset( $_GET['seopress_inspect_url_cleared'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html__( 'The queue of inspections with Google was cleared.', 'wp-seopress-pro' );
			echo '</p></div>';
			return;
		}

		if ( isset( $_GET['seopress_inspect_url_no_key'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo esc_html__( 'No URL was inspected: add your Google API key in SEO > Instant Indexing first.', 'wp-seopress-pro' );
			echo '</p></div>';
			return;
		}

		if ( ! isset( $_GET['seopress_inspect_url_queued'] ) ) {
			return;
		}

		$count = absint( $_GET['seopress_inspect_url_queued'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 0 === $count ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo esc_html__( 'No URL was queued: Google can only inspect published posts without a password, and only the posts you can edit are queued.', 'wp-seopress-pro' );
			echo '</p></div>';
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: number of posts */
				_n(
					'%s URL queued for inspection with Google. The "Google index (saved)" column fills in as the inspections run in the background.',
					'%s URLs queued for inspection with Google. The "Google index (saved)" column fills in as the inspections run in the background.',
					$count,
					'wp-seopress-pro'
				),
				number_format_i18n( $count )
			)
		);
		echo '</p></div>';
	}

	/**
	 * Notice on the lists while posts wait for an inspection, or after some failed.
	 *
	 * @param string $post_type Post type of the list.
	 * @return void
	 */
	protected function status_notice( $post_type ) {
		$count = count( self::get_queue() );
		$state = self::get_state();

		if ( $count > 0 ) {
			if ( ! self::has_api_key() ) {
				$class   = 'notice-warning';
				$message = sprintf(
					/* translators: %s: number of posts */
					_n(
						'%s URL is waiting for an inspection with Google. Add your Google API key in SEO > Instant Indexing to resume.',
						'%s URLs are waiting for an inspection with Google. Add your Google API key in SEO > Instant Indexing to resume.',
						$count,
						'wp-seopress-pro'
					),
					number_format_i18n( $count )
				);
			} elseif ( $state['paused_until'] > time() && 'errors' === $state['paused_for'] ) {
				$class   = 'notice-warning';
				$message = sprintf(
					/* translators: 1: number of posts, 2: date and time */
					_n(
						'%1$s URL is waiting for an inspection with Google. Google answered the same error for several URLs in a row, so the inspections are paused: the next attempt is on %2$s. Saving a new Google API key in SEO > Instant Indexing resumes them now.',
						'%1$s URLs are waiting for an inspection with Google. Google answered the same error for several URLs in a row, so the inspections are paused: the next attempt is on %2$s. Saving a new Google API key in SEO > Instant Indexing resumes them now.',
						$count,
						'wp-seopress-pro'
					),
					number_format_i18n( $count ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['paused_until'] )
				);
			} elseif ( $state['paused_until'] > time() ) {
				$class   = 'notice-warning';
				$message = sprintf(
					/* translators: 1: number of posts, 2: date and time */
					_n(
						'%1$s URL is waiting for an inspection with Google. The URL Inspection quota of your Search Console property is used up: the next attempt is on %2$s.',
						'%1$s URLs are waiting for an inspection with Google. The URL Inspection quota of your Search Console property is used up: the next attempt is on %2$s.',
						$count,
						'wp-seopress-pro'
					),
					number_format_i18n( $count ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['paused_until'] )
				);
			} else {
				$class   = 'notice-info';
				$message = sprintf(
					/* translators: %s: number of posts */
					_n(
						'%s URL is waiting for an inspection with Google, run in the background.',
						'%s URLs are waiting for an inspection with Google, run in the background.',
						$count,
						'wp-seopress-pro'
					),
					number_format_i18n( $count )
				);
			}

			printf(
				'<div class="notice %1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
				esc_attr( $class ),
				esc_html( $message ),
				esc_url( self::clear_url( 'queue', $post_type ) ),
				esc_html__( 'Clear the queue', 'wp-seopress-pro' )
			);
		}

		if ( $state['failed'] > 0 ) {
			$message = sprintf(
				/* translators: %s: number of posts */
				_n(
					'Google could not inspect %s URL; its last saved inspection, if any, was kept.',
					'Google could not inspect %s URLs; their last saved inspections, if any, were kept.',
					$state['failed'],
					'wp-seopress-pro'
				),
				number_format_i18n( $state['failed'] )
			);

			if ( '' !== $state['last_error'] ) {
				$message .= ' ' . sprintf(
					/* translators: %s: error message from Google */
					__( 'Last error: %s', 'wp-seopress-pro' ),
					$state['last_error']
				);
			}

			printf(
				'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html( $message ),
				esc_url( self::clear_url( 'errors', $post_type ) ),
				esc_html__( 'Dismiss', 'wp-seopress-pro' )
			);
		}
	}
}
