<?php
/**
 * Automatic URL inspection of newly published posts.
 *
 * @package SEOPressPro
 */

namespace SEOPressPro\Actions;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooks;

/**
 * Inspects a post with the Google URL Inspection API a few days after it is
 * first published, so the "Google index (saved)" column of the posts list
 * gets a status without anyone clicking "Inspect URL with Google". A post
 * Google excluded or failed to index is inspected once more, the same delay
 * later.
 *
 * Off by default: SEO > PRO > Google Search Console.
 *
 * @since 10.5.1
 */
class AutoInspectUrl implements ExecuteHooks {

	/**
	 * Event that inspects one post. Arguments: post ID, attempt number,
	 * round (1 for the first inspection, 2 for the re-inspection).
	 *
	 * @var string
	 */
	const HOOK = 'seopress_pro_auto_inspect_url';

	/**
	 * Delays offered by the setting, in days.
	 *
	 * @var int[]
	 */
	const DELAYS = array( 3, 7, 14 );

	/**
	 * Delay used when the setting holds no valid value, in days. Google
	 * mostly answers "URL is unknown to Google" for a post a day or two old.
	 *
	 * @var int
	 */
	const DEFAULT_DELAY = 7;

	/**
	 * Inspections one request may send. Every due event runs in the same
	 * WP-Cron request: past this number, the next ones wait a few minutes,
	 * so publishing hundreds of posts at once does not burst Google's
	 * per-minute quota or the request time limit.
	 *
	 * @var int
	 */
	const PER_REQUEST = 20;

	/**
	 * Seconds one request may spend on inspections. An inspection Google
	 * refuses is tried on up to five property formats, so PER_REQUEST alone
	 * does not bound the time. Below WP_CRON_LOCK_TIMEOUT (60 seconds by
	 * default), so a second WP-Cron request does not start sending too.
	 *
	 * @var int
	 */
	const TIME_BUDGET = 30;

	/**
	 * Oldest post date, in seconds before now, of a post scheduled when it
	 * goes live. Older posts are imported or published again, not new, except
	 * a scheduled post published late and a draft that never had a date.
	 *
	 * @var int
	 */
	const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Date WordPress gives a draft whose date follows its last save.
	 *
	 * @var string
	 */
	const NO_DATE = '0000-00-00 00:00:00';

	/**
	 * Wait before an event postponed by PER_REQUEST runs again, in seconds.
	 *
	 * @var int
	 */
	const POSTPONE_DELAY = 300;

	/**
	 * Wait after Google refused an inspection for quota or could not answer
	 * it (server error), in seconds.
	 *
	 * @var int
	 */
	const RETRY_DELAY = HOUR_IN_SECONDS;

	/**
	 * Attempts per post. With an hour between them, they span more than the
	 * day after which Google resets the daily quota.
	 *
	 * @var int
	 */
	const MAX_ATTEMPTS = 26;

	/**
	 * Verdicts after which a post is inspected once more: Google may index
	 * an excluded post later, or recover from a fetch error.
	 *
	 * @var string[]
	 */
	const RECHECK_VERDICTS = array( 'NEUTRAL', 'FAIL' );

	/**
	 * Last round: the first inspection, then one re-inspection.
	 *
	 * @var int
	 */
	const LAST_ROUND = 2;

	/**
	 * Inspections sent during this request.
	 *
	 * @var int
	 */
	protected $sent = 0;

	/**
	 * Time of the first inspection sent during this request.
	 *
	 * @var float|null
	 */
	protected $started = null;

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public function hooks() {
		// Not transition_post_status: the REST API (block editor) and the
		// metabox save the post meta after it, so the noindex choice made in
		// the same save would not be known yet.
		add_action( 'wp_after_insert_post', array( $this, 'after_insert' ), 10, 4 );
		add_action( self::HOOK, array( $this, 'run' ), 10, 3 );
	}

	/**
	 * Schedule the inspection of a post once it and its meta are saved.
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post.
	 * @param bool          $update      Whether an existing post was updated.
	 * @param \WP_Post|null $post_before Post before the update, null for a new post.
	 *
	 * @return void
	 */
	public function after_insert( $post_id, $post, $update, $post_before ) {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$this->schedule( $post->post_status, $post_before instanceof \WP_Post ? $post_before : null, $post );
	}

	/**
	 * Whether the automatic inspection is on.
	 *
	 * @return bool
	 */
	protected function enabled() {
		if ( ! function_exists( 'seopress_get_toggle_option' ) || '1' !== seopress_get_toggle_option( 'inspect-url' ) ) {
			return false;
		}

		return '1' === (string) seopress_pro_get_service( 'OptionPro' )->getGSCAutoInspect();
	}

	/**
	 * Days to wait after publishing, from the setting.
	 *
	 * @return int
	 */
	protected function delay_days() {
		$days = absint( seopress_pro_get_service( 'OptionPro' )->getGSCAutoInspectDelay() );

		return in_array( $days, self::DELAYS, true ) ? $days : self::DEFAULT_DELAY;
	}

	/**
	 * Seconds to wait before an inspection round.
	 *
	 * @param \WP_Post $post  Post.
	 * @param int      $round 1 for the first inspection, 2 for the re-inspection.
	 *
	 * @return int
	 */
	protected function delay( $post, $round ) {
		/**
		 * Filter the wait before an automatic inspection: after publishing
		 * for the first one, after the first one for the re-inspection.
		 *
		 * @since 10.5.1
		 *
		 * @param int      $delay Seconds.
		 * @param \WP_Post $post  Post.
		 * @param int      $round 1 for the first inspection, 2 for the re-inspection.
		 */
		return max( 0, (int) apply_filters( 'seopress_gsc_auto_inspect_delay', $this->delay_days() * DAY_IN_SECONDS, $post, $round ) );
	}

	/**
	 * Whether a post has a public URL Google may index.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return bool
	 */
	protected function is_inspectable( $post ) {
		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& '' === $post->post_password
			&& is_post_type_viewable( $post->post_type )
			&& ! $this->is_noindex( $post );
	}

	/**
	 * Whether SEOPress tells search engines not to index a post: Google would
	 * only answer "Excluded by noindex".
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return bool
	 */
	protected function is_noindex( $post ) {
		// The helper comes with SEOPress 10.5.0. Older versions: inspect.
		if ( ! method_exists( '\SEOPress\Helpers\Metas\RobotIndex', 'is_noindex' ) ) {
			return false;
		}

		return \SEOPress\Helpers\Metas\RobotIndex::is_noindex( $post->ID );
	}

	/**
	 * Whether a post going live is new. An imported post or a post published
	 * again keeps an older date, so a post is new when its date is recent,
	 * or when it was scheduled (WP-Cron may publish it late), or when it was
	 * a draft that never had a date (wp_publish_post() keeps the date of its
	 * last save).
	 *
	 * @param \WP_Post      $post        Post.
	 * @param \WP_Post|null $post_before Post before it went live, null for a new post.
	 *
	 * @return bool
	 */
	protected function is_new( $post, $post_before ) {
		if ( null !== $post_before && ( 'future' === $post_before->post_status || self::NO_DATE === $post_before->post_date_gmt ) ) {
			return true;
		}

		$date = get_post_timestamp( $post );

		return false === $date || time() - $date <= self::MAX_AGE;
	}

	/**
	 * Whether this request sent as many inspections as it may.
	 *
	 * @return bool
	 */
	protected function request_is_full() {
		return $this->sent >= self::PER_REQUEST
			|| ( null !== $this->started && $this->now() - $this->started >= self::TIME_BUDGET );
	}

	/**
	 * Current time, in seconds.
	 *
	 * @return float
	 */
	protected function now() {
		return microtime( true );
	}

	/**
	 * Schedule the inspection of a post published for the first time.
	 *
	 * @param string        $new_status  New status.
	 * @param \WP_Post|null $post_before Post before it went live, null for a new post.
	 * @param \WP_Post      $post        Post.
	 *
	 * @return void
	 */
	public function schedule( $new_status, $post_before, $post ) {
		if ( 'publish' !== $new_status || ( null !== $post_before && 'publish' === $post_before->post_status ) ) {
			return;
		}

		if ( ! $this->enabled() || ! $this->is_inspectable( $post ) || ! $this->is_new( $post, $post_before ) ) {
			return;
		}

		$args = array( (int) $post->ID, 1, 1 );
		if ( false !== wp_next_scheduled( self::HOOK, $args ) ) {
			return;
		}

		wp_schedule_single_event( time() + $this->delay( $post, 1 ), self::HOOK, $args );
	}

	/**
	 * Inspect a post and save the answer, as the "Inspect URL with Google"
	 * button does.
	 *
	 * @param int $post_id Post ID.
	 * @param int $attempt Attempt number, from 1.
	 * @param int $round   1 for the first inspection, 2 for the re-inspection.
	 *
	 * @return void
	 */
	public function run( $post_id, $attempt = 1, $round = 1 ) {
		$post_id = (int) $post_id;
		$attempt = max( 1, (int) $attempt );
		$round   = min( self::LAST_ROUND, max( 1, (int) $round ) );
		$post    = get_post( $post_id );

		if ( ! $this->enabled() || ! $this->is_inspectable( $post ) ) {
			return;
		}

		if ( $this->request_is_full() ) {
			wp_schedule_single_event( time() + self::POSTPONE_DELAY, self::HOOK, array( $post_id, $attempt, $round ) );
			return;
		}

		if ( null === $this->started ) {
			$this->started = $this->now();
		}

		++$this->sent;
		$inspector = $this->inspector();
		$response  = $inspector->inspect( $post_id );

		if ( null === $response ) {
			// No API key: nothing to save, and nothing will change by retrying.
			return;
		}

		if ( $inspector->isQuotaExceeded() || $inspector->isServerError() ) {
			// Google did not answer about the URL: keep the inspection saved
			// before, if any, and try again later.
			if ( $attempt < self::MAX_ATTEMPTS ) {
				wp_schedule_single_event( time() + self::RETRY_DELAY, self::HOOK, array( $post_id, $attempt + 1, $round ) );
			}
			return;
		}

		// Other errors are saved as the button saves them: never over a
		// saved index status.
		$inspector->save( $post_id, $response );

		if ( $round < self::LAST_ROUND && in_array( $this->verdict( $response ), self::RECHECK_VERDICTS, true ) ) {
			wp_schedule_single_event( time() + $this->delay( $post, $round + 1 ), self::HOOK, array( $post_id, 1, $round + 1 ) );
		}
	}

	/**
	 * Index verdict of an inspection.
	 *
	 * @param mixed $response Answer of InspectUrlGoogle::inspect().
	 *
	 * @return string The verdict, '' for an error or an unreadable answer.
	 */
	protected function verdict( $response ) {
		$data    = is_string( $response ) ? json_decode( $response, true ) : json_decode( (string) wp_json_encode( $response ), true );
		$verdict = is_array( $data ) && isset( $data['inspectionResult']['indexStatusResult']['verdict'] ) ? $data['inspectionResult']['indexStatusResult']['verdict'] : '';

		return is_string( $verdict ) ? $verdict : '';
	}

	/**
	 * Service that asks Google.
	 *
	 * @return \SEOPressPro\Services\InspectUrlGoogle
	 */
	protected function inspector() {
		return seopress_pro_get_service( 'InspectUrlGoogle' );
	}
}
