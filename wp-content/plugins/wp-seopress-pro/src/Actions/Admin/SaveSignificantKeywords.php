<?php

namespace SEOPressPro\Actions\Admin;

defined( 'ABSPATH' ) or exit( 'Cheatin&#8217; uh?' );

use SEOPress\Core\Hooks\ExecuteHooks;

class SaveSignificantKeywords implements ExecuteHooks {

	/**
	 * Posts already indexed in this request, and the content they were indexed
	 * from.
	 *
	 * The indexing now runs on more than one hook, because no single one of
	 * them fires after every way a custom field can be written. Running twice
	 * is correct, the later pass simply overwrites the earlier one, but the
	 * extraction and the two table writes are the expensive half, so a pass
	 * that would store exactly what is already stored stops there.
	 *
	 * @since 10.4.0
	 *
	 * @var array<int,string>
	 */
	protected $indexed = array();

	/**
	 * Posts whose fields were written in this request outside a save, keyed by
	 * ID. Indexed when the request ends.
	 *
	 * @since 10.5.0
	 *
	 * @var array<int,true>
	 */
	protected $pending = array();

	/**
	 * Posts being saved, from their status transition to
	 * `wp_after_insert_post`, keyed by ID.
	 *
	 * Their meta writes queue nothing: `wp_after_insert_post` indexes them
	 * once every field is written, and an admin save of an ACF post writes
	 * dozens of them.
	 *
	 * @since 10.5.0
	 *
	 * @var array<int,true>
	 */
	protected $saving = array();

	/**
	 * The cron event that indexes what one request could not.
	 *
	 * @since 10.5.0
	 */
	const DEFERRED_HOOK = 'seopress_pro_internal_linking_reindex';

	/**
	 * The option holding the IDs left for that event.
	 *
	 * @since 10.5.0
	 */
	const DEFERRED_OPTION = 'seopress_pro_internal_linking_pending';

	/**
	 *
	 * @return void
	 */
	public function hooks() {
		/*
		 * `wp_after_insert_post` rather than `save_post`, which is where this
		 * used to sit.
		 *
		 * The index is built from the post content, and since it also reads
		 * custom fields it now depends on meta that is written after the post
		 * row. On `save_post` it ran before: the REST controller writes
		 * registered meta and the headless `acf` field in
		 * `update_additional_fields_for_object()`, after `wp_update_post()`
		 * returns, and a front-end `acf_form()` calls `acf_save_post()` after
		 * `wp_insert_post()`. A post whose text lives entirely in ACF fields
		 * was therefore not indexed on its first publish, and `shouldClearIndex`
		 * even emptied it, after which the index stayed one save behind for
		 * good.
		 *
		 * `wp_after_insert_post` runs after everything hooked to `save_post`,
		 * so meta written by another plugin there is in place too.
		 */
		// From the status transition to `wp_after_insert_post`, the post's own
		// meta writes queue nothing. See $saving.
		add_action( 'transition_post_status', array( $this, 'markSaving' ), 0, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'afterInsert' ), 20, 2 );

		// And once more after ACF has written its fields, for the flows that
		// write them later still: ACF's own REST integration, acf_form(), and
		// importers that call acf/save_post themselves.
		add_action( 'acf/save_post', array( $this, 'afterAcfSave' ), 20 );

		// And for the fields written with no save at all: a WXR import writes
		// the meta after wp_insert_post(), and update_field() or
		// update_post_meta() from custom code fire neither hook above (#1894).
		// `delete_post_meta` fires before the row goes, while the field can
		// still be recognised.
		add_action( 'added_post_meta', array( $this, 'queueFromMeta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'queueFromMeta' ), 10, 3 );
		add_action( 'delete_post_meta', array( $this, 'queueFromMeta' ), 10, 3 );

		add_action( self::DEFERRED_HOOK, array( $this, 'indexDeferred' ) );

		add_action( 'delete_post', array( $this, 'delete' ) );
	}

	/**
	 * Queue a post when one of the fields it is indexed from is written.
	 *
	 * @since 10.5.0
	 *
	 * @param int|int[] $meta_ids   The meta IDs. Unused.
	 * @param int       $object_id  The post ID.
	 * @param string    $meta_key   The meta key. The value is read from what is
	 *                              stored, see readsMetaKey().
	 *
	 * @return void
	 */
	public function queueFromMeta( $meta_ids, $object_id, $meta_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$id = (int) $object_id;

		if ( $id <= 0 || isset( $this->pending[ $id ] ) || isset( $this->saving[ $id ] ) ) {
			return;
		}

		$post = get_post( $id );

		// The checks of save() that read no meta come first: drafts,
		// revisions and post types the index ignores stop here.
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		if ( ! array_key_exists( $post->post_type, seopress_get_service( 'WordPressData' )->getPostTypes() ) ) {
			return;
		}

		if ( seopress_get_service( 'AdvancedOption' )->getAppearanceCaMetaboxe() ) {
			return;
		}

		if ( ! seopress_pro_get_service( 'SignificantKeywords' )->readsMetaKey( $post, $meta_key ) ) {
			return;
		}

		$this->queue( $id );
	}

	/**
	 * Index a post when the request ends.
	 *
	 * The end of the request rather than right away: update_field() writes the
	 * value and its reference one after the other, and an import writes every
	 * field of the post in turn. A save later in the request takes the post
	 * off the queue, see save().
	 *
	 * @since 10.5.0
	 *
	 * @param int $id The post ID.
	 *
	 * @return void
	 */
	public function queue( $id ) {
		$this->pending[ (int) $id ] = true;

		if ( ! has_action( 'shutdown', array( $this, 'indexPending' ) ) ) {
			add_action( 'shutdown', array( $this, 'indexPending' ) );
		}
	}

	/**
	 * The number of posts indexed in one go, at the end of a request or per
	 * cron run.
	 *
	 * @since 10.5.0
	 *
	 * @return int
	 */
	protected function getPendingBatchSize() {
		/**
		 * Filter how many posts are indexed in one go after their fields were
		 * written outside a save. The rest is left to WP-Cron.
		 *
		 * @since 10.5.0
		 *
		 * @param int $size Default 50.
		 */
		return max( 1, (int) apply_filters( 'seopress_pro_internal_linking_pending_batch_size', 50 ) );
	}

	/**
	 * Index the posts queued in this request.
	 *
	 * One batch is indexed now. A sync plugin or an import can write the fields
	 * of thousands of posts in one request, so the rest goes to WP-Cron rather
	 * than past the time limit.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function indexPending() {
		$ids           = array_keys( $this->pending );
		$this->pending = array();

		if ( empty( $ids ) ) {
			return;
		}

		$size = $this->getPendingBatchSize();
		$now  = array_slice( $ids, 0, $size );
		$rest = array_slice( $ids, $size );

		// Indexed now, so no longer waiting for cron if an earlier request left
		// them there.
		$this->updateDeferred( $rest, $now );

		foreach ( $now as $id ) {
			$this->save( $id, get_post( $id ) );
		}
	}

	/**
	 * Index the next batch left for WP-Cron.
	 *
	 * @since 10.5.0
	 *
	 * @return void
	 */
	public function indexDeferred() {
		$ids = $this->getDeferred();

		if ( empty( $ids ) ) {
			return;
		}

		$batch = array_slice( $ids, 0, $this->getPendingBatchSize() );

		// Taken off the list before indexing: a post that breaks the
		// extraction must not stop every later run on the same batch.
		$this->updateDeferred( array(), $batch );

		foreach ( $batch as $id ) {
			$this->save( $id, get_post( $id ) );
		}
	}

	/**
	 * The IDs left for WP-Cron.
	 *
	 * @since 10.5.0
	 *
	 * @return int[]
	 */
	protected function getDeferred() {
		$ids = get_option( self::DEFERRED_OPTION, array() );

		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * Add IDs to the list left for WP-Cron, and take others off it.
	 *
	 * The list is read again right before it is written, to lose as little as
	 * possible to a request writing it at the same time.
	 *
	 * @since 10.5.0
	 *
	 * @param int[] $add    The IDs to add.
	 * @param int[] $remove The IDs to take off.
	 *
	 * @return void
	 */
	protected function updateDeferred( $add, $remove ) {
		$stored = $this->getDeferred();

		if ( empty( $add ) && empty( $stored ) ) {
			return;
		}

		$ids = array_values( array_diff( array_unique( array_merge( $stored, array_map( 'intval', $add ) ) ), array_map( 'intval', $remove ) ) );

		if ( $ids === $stored ) {
			return;
		}

		if ( empty( $ids ) ) {
			delete_option( self::DEFERRED_OPTION );
			wp_clear_scheduled_hook( self::DEFERRED_HOOK );

			return;
		}

		update_option( self::DEFERRED_OPTION, $ids, false );

		if ( ! wp_next_scheduled( self::DEFERRED_HOOK ) ) {
			wp_schedule_single_event( time(), self::DEFERRED_HOOK );
		}
	}

	/**
	 * The published posts the reindex walks, as a count.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $post_types The post types to walk. Those the index
	 *                             ignores are left out.
	 *
	 * @return int
	 */
	public function countReindexable( $post_types ) {
		global $wpdb;

		$types = $this->getReindexableTypes( $post_types );

		if ( empty( $types ) ) {
			return 0;
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in only holds placeholders, one per post type.
	}

	/**
	 * Index one batch of published posts, in ID order.
	 *
	 * For the posts published before the index read custom fields, which
	 * nothing else reindexes. `wp seopress internal-linking reindex` calls it
	 * until a batch comes back empty.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $post_types The post types to walk. Those the index
	 *                             ignores are left out.
	 * @param int      $after_id   Walk the posts after this ID.
	 * @param int      $limit      The batch size.
	 *
	 * @return array{processed:int,indexed:int,last_id:int} The posts walked, those
	 *         whose index was written, and the ID to start the next batch after.
	 */
	public function reindex( $post_types, $after_id = 0, $limit = 100 ) {
		global $wpdb;

		$result = array(
			'processed' => 0,
			'indexed'   => 0,
			'last_id'   => (int) $after_id,
		);

		$types = $this->getReindexableTypes( $post_types );

		if ( empty( $types ) ) {
			return $result;
		}

		$in  = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( (int) $after_id, max( 1, (int) $limit ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in only holds placeholders, one per post type, and the replacements are built to match.

		foreach ( $ids as $id ) {
			$id = (int) $id;

			++$result['processed'];
			$result['last_id'] = $id;

			if ( $this->save( $id, get_post( $id ) ) ) {
				++$result['indexed'];
			}
		}

		return $result;
	}

	/**
	 * The requested post types the index covers.
	 *
	 * @since 10.5.0
	 *
	 * @param string[] $post_types The requested post types.
	 *
	 * @return string[]
	 */
	protected function getReindexableTypes( $post_types ) {
		$covered = array_keys( seopress_get_service( 'WordPressData' )->getPostTypes() );

		return array_values( array_intersect( array_map( 'strval', (array) $post_types ), $covered ) );
	}

	/**
	 * Index a post once WordPress has finished writing it.
	 *
	 * The post is read again rather than taken from the hook. Core passes
	 * `wp_after_insert_post` the object it read before `save_post`, so when a
	 * `save_post` or `acf/save_post` callback rewrites the same post with
	 * wp_update_post(), this outer pass runs last and would index the old
	 * content over the new one.
	 *
	 * @since 10.4.0
	 *
	 * @param int      $id   The post ID.
	 * @param \WP_Post $post The post, as read before `save_post`. Unused.
	 *
	 * @return void
	 */
	public function afterInsert( $id, $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		unset( $this->saving[ (int) $id ] );

		$this->save( (int) $id, get_post( $id ) );
	}

	/**
	 * Note that a post is being saved, until `wp_after_insert_post`.
	 *
	 * On the status transition rather than on `save_post`: wp_insert_post()
	 * and wp_publish_post() both fire it first, and core adds `_pingme` and
	 * `_encloseme` from it on every first publish.
	 *
	 * @since 10.5.0
	 *
	 * @param string   $new_status The new status. Unused.
	 * @param string   $old_status The old status. Unused.
	 * @param \WP_Post $post       The post being saved.
	 *
	 * @return void
	 */
	public function markSaving( $new_status, $old_status, $post ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( $post instanceof \WP_Post ) {
			$this->saving[ (int) $post->ID ] = true;
		}
	}

	/**
	 * Index a post once ACF has finished writing its fields.
	 *
	 * ACF passes the post ID it saved, which is not always a post: it also
	 * saves options and terms through the same hook, as `options` or
	 * `term_123`.
	 *
	 * Only the flows that write fields after the post row need this pass:
	 * ACF's REST integration, acf_form() and importers calling
	 * acf/save_post themselves.
	 *
	 * @since 10.4.0
	 *
	 * @param int|string $post_id What ACF saved.
	 *
	 * @return void
	 */
	public function afterAcfSave( $post_id ) {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		// An admin save fires `acf/save_post` from inside `save_post`, and
		// `wp_after_insert_post` follows with the fields in place. Extracting
		// here too would render the post twice for one save.
		if ( doing_action( 'save_post' ) ) {
			return;
		}

		$post = get_post( (int) $post_id );

		if ( ! $post ) {
			return;
		}

		$this->save( (int) $post_id, $post );
	}

	/**
	 * Index one post.
	 *
	 * @param int      $id   The post ID.
	 * @param \WP_Post $post The post.
	 *
	 * @since 10.4.0 Returns whether the index was written.
	 *
	 * @return bool Whether the index was written. False when the post is not
	 *              indexable, or when this request already stored the same
	 *              content for it.
	 */
	public function save( $id, $post ) {

		// This pass reads the fields as they are now, so a meta write earlier
		// in the request needs no second one when it ends.
		unset( $this->pending[ (int) $id ] );

		// Disable content analysis
		if ( seopress_get_service( 'AdvancedOption' )->getAppearanceCaMetaboxe() ) {
			return false;
		}

		// Check if $post is null
		if ( is_null( $post ) ) {
			return false;
		}

		$postTypes = seopress_get_service( 'WordPressData' )->getPostTypes();

		$canSave = true;
		if ( wp_is_post_revision( $id ) ) {
			$canSave = false;
		}

		if ( $post->post_status !== 'publish' ) {
			$canSave = false;
		}

		if ( ! in_array( $post->post_type, array_keys( $postTypes ) ) ) {
			$canSave = false;
		}

		if ( ! \property_exists( $post, 'post_content' ) ) {
			$canSave = false;
		}

		if ( ! $canSave ) {
			return false;
		}

		$content = seopress_pro_get_service( 'SignificantKeywords' )->getFullContentByPost( $post );

		// Already indexed from this exact content earlier in the request, by
		// the other hook. See $indexed.
		$signature = md5( (string) $content );

		if ( isset( $this->indexed[ $id ] ) && $this->indexed[ $id ] === $signature ) {
			return false;
		}

		$this->indexed[ $id ] = $signature;

		$keywords = seopress_pro_get_service( 'SignificantKeywords' )->retrieveSignificantKeywords( $content );
		$data     = seopress_pro_get_service( 'SignificantKeywords' )->prepareWordsToInsert( $keywords, $id, $content );

		$repository = seopress_pro_get_service( 'SignificantKeywordsRepository' );

		if ( ! empty( $data ) ) {
			$repository->removeSignificantKeywordsByPostId( $id );
			$repository->insertSignificantKeywords( $data );

			return true;
		}

		// Nothing to index. The delete above used to run unconditionally, so a
		// save that produced no keywords was not a no-op: it emptied the index
		// and nothing put it back. Internal link suggestions are built from
		// that table, so the post silently stopped being suggested anywhere,
		// while the save reported success.
		if ( $this->shouldClearIndex( $post, $content ) ) {
			$repository->removeSignificantKeywordsByPostId( $id );

			return true;
		}

		return false;
	}

	/**
	 * Whether an empty extraction is an answer about the post, or a failure to
	 * read it.
	 *
	 * The two are indistinguishable from the result alone, which is why the
	 * unconditional delete was destructive: a builder that renders nothing
	 * here looks exactly like a post with nothing in it.
	 *
	 * The emptiness is accounted for, so the index should be cleared, when the
	 * post genuinely carries no content, or when what it carries sits under the
	 * minimum length `retrieveSignificantKeywords()` deliberately refuses to
	 * work on. Measured with the same `cleanContent()` and the same filtered
	 * floor, so the two cannot drift apart.
	 *
	 * Anything else means readable text produced no keywords, which is what
	 * #1666 looks like on Divi 5: the stored content is substantial and the
	 * render comes back empty. Deleting on that loses an index this save
	 * cannot rebuild, and nothing surfaces it.
	 *
	 * @since 10.2.0
	 *
	 * @param \WP_Post $post    The post being saved.
	 * @param string   $content What the renderer handed back for it.
	 *
	 * @return bool
	 */
	protected function shouldClearIndex( $post, $content ) {
		$readable = seopress_pro_get_service( 'SignificantKeywords' )->cleanContent( (string) $content );

		if ( '' === trim( $readable ) ) {
			// Nothing readable. Only an equally empty post accounts for that;
			// stored content that did not survive the render does not.
			return '' === trim( (string) $post->post_content );
		}

		return strlen( $readable ) < apply_filters( 'seopress_pro_minimum_length_content_linking', 200 );
	}

	public function delete( $id ) {
		seopress_pro_get_service( 'SignificantKeywordsRepository' )->removeSignificantKeywordsByPostId( $id );
	}
}
