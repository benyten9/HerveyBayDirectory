<?php
/**
 * Imports the Rank Math PRO schema templates as automatic schemas.
 *
 * @package SEOPress PRO
 * @subpackage Schemas
 */

namespace SEOPressPro\Actions\Admin\Importer;

defined( 'ABSPATH' ) || exit;

use SEOPress\Core\Hooks\ExecuteHooksBackend;
use SEOPressPro\Helpers\Schemas\RankMathTemplate;

/**
 * The Rank Math importer of the free plugin (SEO > Tools > Plugins) migrates
 * titles, metas, social data and robots, then fires
 * `seopress_third_importer_rank_math` after every batch. Its last batch passes
 * the offset "done": this is when the templates are imported, once.
 *
 * The schemas Rank Math keeps on a post itself (`rank_math_schema_{Type}`
 * post meta, see `RankMath\Schema\DB::get_schemas()`) are imported a batch at
 * a time, on every call: each becomes a manual custom schema of the post.
 * There are never more posts holding one than posts, and every call handles
 * as many posts as a batch of the importer, so the last call is reached with
 * all of them done.
 *
 * Every template ends up in a report shown on the SEOPress pages: the
 * schemas created, what could not be carried over, and the templates left
 * out with the reason. The per-post schemas are counted there too.
 */
class RankMathSchemaTemplates implements ExecuteHooksBackend {

	/**
	 * Rank Math PRO post type of the schema templates.
	 *
	 * @var string
	 */
	const TEMPLATE_POST_TYPE = 'rank_math_schema';

	/**
	 * Meta of an imported schema holding the ID of its Rank Math template.
	 *
	 * @var string
	 */
	const SOURCE_META = '_seopress_rank_math_schema_template';

	/**
	 * Option holding the report of the last import.
	 *
	 * @var string
	 */
	const REPORT_OPTION = 'seopress_rank_math_schemas_import_report';

	/**
	 * Action of the link that hides the report.
	 *
	 * @var string
	 */
	const DISMISS_ACTION = 'seopress_dismiss_rank_math_schemas_report';

	/**
	 * Meta marking a post whose Rank Math schemas were imported, holding how
	 * many manual schemas they gave. A second run leaves the post alone.
	 *
	 * @var string
	 */
	const POST_DONE_META = '_seopress_rank_math_schemas_imported';

	/**
	 * Post meta holding the manual schemas of a post.
	 *
	 * @var string
	 */
	const MANUAL_META = '_seopress_pro_schemas_manual';

	/**
	 * Posts whose schemas are imported per call, as many as a batch of the importer.
	 *
	 * @var int
	 */
	const POSTS_PER_BATCH = 200;

	/**
	 * Posts named after each note of the per-post report.
	 *
	 * @var int
	 */
	const POSTS_PER_NOTE = 5;

	/**
	 * Notes kept in the per-post report. The notes are grouped by property
	 * and variable, and the ones past this number are only counted.
	 *
	 * @var int
	 */
	const MAX_POST_NOTES = 20;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'seopress_third_importer_rank_math', array( $this, 'maybeImport' ), 10, 2 );
		add_action( 'seopress_admin_notices', array( $this, 'renderReport' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'dismissReport' ) );
	}

	/**
	 * Import the per-post schemas of a batch of posts on every batch of the
	 * Rank Math importer, and the templates on the last one.
	 *
	 * @param int|string $offset    The offset the batch returns, "done" on the last one.
	 * @param int        $increment The posts per batch.
	 *
	 * @return void
	 */
	public function maybeImport( $offset, $increment = self::POSTS_PER_BATCH ) {
		if ( ! current_user_can( $this->capability() ) ) {
			return;
		}

		// The first batch starts at 0 and returns its size: a new run, whose
		// report replaces the one of the previous run.
		if ( is_numeric( $offset ) && (int) $offset === (int) $increment ) {
			delete_option( self::REPORT_OPTION );
		}

		// At least as many posts as the batch of the importer, so the last
		// call is reached with all of them done.
		$this->importPostSchemas( max( (int) $increment, self::POSTS_PER_BATCH ) );

		if ( 'done' === $offset ) {
			$this->import();
		}
	}

	/**
	 * Import every published template not imported yet and save the report.
	 *
	 * @return array The report items, one per Rank Math schema.
	 */
	public function import() {
		$templates = get_posts(
			array(
				'post_type'        => self::TEMPLATE_POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);

		$items = array();
		foreach ( $templates as $template ) {
			$schema = $this->templateSchema( $template->ID );
			if ( null !== $schema ) {
				$items[] = $this->importSchema( $template, $schema );
			}
		}

		$report = $this->report();

		if ( empty( $items ) && empty( $report['posts'] ) ) {
			delete_option( self::REPORT_OPTION );

			return $items;
		}

		$report['time']  = time();
		$report['items'] = $items;
		update_option( self::REPORT_OPTION, $report, false );

		return $items;
	}

	/**
	 * Import the schemas Rank Math keeps on the next posts not imported yet.
	 *
	 * Each schema becomes a manual custom schema (JSON-LD) added after the
	 * manual schemas the post already has. The Article, BlogPosting and
	 * NewsArticle ones are counted and left: Rank Math stores its default
	 * Article on every post saved with it, and the automatic schemas print
	 * the Article of a post. So are the WooCommerceProduct and EDDProduct
	 * placeholders, which Rank Math replaces with a Product built from the
	 * product data.
	 *
	 * @param int $limit Posts to handle.
	 *
	 * @return int[] The posts handled.
	 */
	public function importPostSchemas( $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Runs once per batch of the import; the meta API cannot select posts on a meta key prefix.
		$post_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					LEFT JOIN {$wpdb->postmeta} done ON done.post_id = pm.post_id AND done.meta_key = %s
					WHERE pm.meta_key LIKE %s AND p.post_type <> %s AND done.meta_id IS NULL
					ORDER BY pm.post_id
					LIMIT %d",
					self::POST_DONE_META,
					$wpdb->esc_like( 'rank_math_schema_' ) . '%',
					self::TEMPLATE_POST_TYPE,
					(int) $limit
				)
			)
		);

		if ( empty( $post_ids ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every ID is an int; the schemas are read in the order Rank Math prints them.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', $post_ids ) . ') AND meta_key LIKE %s ORDER BY meta_id',
				$wpdb->esc_like( 'rank_math_schema_' ) . '%'
			)
		);

		$schemas = array_fill_keys( $post_ids, array() );
		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			if ( is_array( $value ) && '' !== RankMathTemplate::typeName( $value ) ) {
				$schemas[ (int) $row->post_id ][] = $value;
			}
		}

		$report = $this->report();
		$stats  = wp_parse_args(
			$report['posts'] ?? array(),
			array(
				'posts'      => 0,
				'schemas'    => 0,
				'articles'   => 0,
				'products'   => 0,
				'notes'      => array(),
				'more_notes' => 0,
			)
		);

		foreach ( $schemas as $post_id => $post_schemas ) {
			$added = array();

			foreach ( $post_schemas as $schema ) {
				$type = RankMathTemplate::typeName( $schema );
				if ( in_array( $type, RankMathTemplate::ARTICLE_TYPES, true ) ) {
					++$stats['articles'];
					continue;
				}
				if ( in_array( $type, RankMathTemplate::PRODUCT_PLACEHOLDER_TYPES, true ) ) {
					++$stats['products'];
					continue;
				}

				$notes   = array();
				$added[] = array(
					'_seopress_pro_rich_snippets_type'   => 'custom',
					'_seopress_pro_rich_snippets_custom' => seopress_pro_kses_json_ld( RankMathTemplate::jsonLd( $schema, $notes ) ),
				);

				// The notes name a property and a variable, never the text
				// of the post: the same note on many posts is kept once.
				$unlisted = false;
				foreach ( $notes as $note ) {
					$key = md5( wp_json_encode( $note ) );
					if ( ! isset( $stats['notes'][ $key ] ) ) {
						if ( count( $stats['notes'] ) >= self::MAX_POST_NOTES ) {
							$unlisted = true;
							continue;
						}
						$stats['notes'][ $key ] = $note + array( 'posts' => array() );
					}
					if ( count( $stats['notes'][ $key ]['posts'] ) < self::POSTS_PER_NOTE && ! in_array( $post_id, $stats['notes'][ $key ]['posts'], true ) ) {
						$stats['notes'][ $key ]['posts'][] = $post_id;
					}
				}
				if ( $unlisted ) {
					++$stats['more_notes'];
				}
			}

			if ( $added ) {
				$existing = get_post_meta( $post_id, self::MANUAL_META, true );
				$existing = is_array( $existing ) ? array_values( $existing ) : array();
				// Like the metabox: update_post_meta() unslashes its value.
				update_post_meta( $post_id, self::MANUAL_META, wp_slash( array_merge( $existing, $added ) ) );

				++$stats['posts'];
				$stats['schemas'] += count( $added );
			}

			update_post_meta( $post_id, self::POST_DONE_META, count( $added ) );
		}

		$report['time']  = time();
		$report['posts'] = $stats;
		update_option( self::REPORT_OPTION, $report, false );

		return $post_ids;
	}

	/**
	 * The report saved so far.
	 *
	 * @return array
	 */
	private function report() {
		$report = get_option( self::REPORT_OPTION );

		return is_array( $report ) ? $report : array();
	}

	/**
	 * The schema Rank Math prints for a template: the first non-empty
	 * rank_math_schema_{Type} meta, by meta ID. Rank Math ignores the others.
	 *
	 * get_post_meta() loads the metas by meta ID, and keeps the keys in the
	 * order of their first meta, so the first value found is the lowest ID.
	 *
	 * @param int $template_id The template ID.
	 *
	 * @return array|null Null when the first schema is not one Rank Math can print.
	 */
	private function templateSchema( $template_id ) {
		foreach ( get_post_meta( $template_id ) as $key => $values ) {
			if ( 0 !== strpos( $key, 'rank_math_schema' ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				$value = maybe_unserialize( $value );
				if ( empty( $value ) ) {
					continue;
				}

				return is_array( $value ) && isset( $value['@type'] ) ? $value : null;
			}
		}

		return null;
	}

	/**
	 * Create the automatic schema of one Rank Math schema.
	 *
	 * @param \WP_Post $template The template.
	 * @param array    $schema   The Rank Math schema.
	 *
	 * @return array The report item.
	 */
	private function importSchema( \WP_Post $template, array $schema ) {
		$title = '' !== $template->post_title ? $template->post_title : (string) ( $schema['metadata']['title'] ?? '' );
		$item  = array(
			'template_id' => (int) $template->ID,
			'title'       => sanitize_text_field( $title ),
			'imported'    => false,
			'schema_id'   => 0,
			'reason'      => '',
			'args'        => array(),
			'notes'       => array(),
		);

		$existing = get_posts(
			array(
				'post_type'        => 'seopress_schemas',
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- Runs once, at the end of an import.
				'meta_value'       => (int) $template->ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value -- Runs once, at the end of an import.
				'suppress_filters' => true,
			)
		);
		if ( ! empty( $existing ) ) {
			$item['reason']    = 'already_imported';
			$item['schema_id'] = (int) $existing[0];

			return $item;
		}

		$converted     = RankMathTemplate::convert( $schema, $this->postTypes() );
		$item['notes'] = $converted['notes'] ?? array();

		if ( ! $converted['imported'] ) {
			$item['reason'] = $converted['reason'];
			$item['args']   = $converted['args'];

			return $item;
		}

		$schema_id = wp_insert_post(
			array(
				'post_title'  => $item['title'],
				'post_type'   => 'seopress_schemas',
				'post_status' => 'publish',
			),
			true
		);

		if ( is_wp_error( $schema_id ) || ! $schema_id ) {
			$item['reason'] = 'insert_failed';

			return $item;
		}

		update_post_meta( $schema_id, '_seopress_pro_rich_snippets_type', $converted['type'] );
		update_post_meta( $schema_id, '_seopress_pro_rich_snippets_rules', $converted['rules'] );
		foreach ( $converted['meta'] as $key => $value ) {
			// Like the schemas screen: update_post_meta() unslashes its value.
			update_post_meta( $schema_id, $key, wp_slash( esc_html( $value ) ) );
		}
		if ( isset( $converted['custom'] ) ) {
			// Filtered like the JSON-LD of the schemas screen.
			update_post_meta( $schema_id, '_seopress_pro_rich_snippets_custom_manual_custom_global', wp_slash( seopress_pro_kses_json_ld( $converted['custom'] ) ) );
		}
		update_post_meta( $schema_id, self::SOURCE_META, (int) $template->ID );

		$item['imported']  = true;
		$item['format']    = $converted['type'];
		$item['schema_id'] = (int) $schema_id;

		return $item;
	}

	/**
	 * The post types an "all post types" or "entire site" condition stands for.
	 *
	 * @return string[]
	 */
	private function postTypes() {
		$service = function_exists( 'seopress_get_service' ) ? seopress_get_service( 'WordPressData' ) : null;
		if ( $service && method_exists( $service, 'getPostTypes' ) ) {
			return array_keys( $service->getPostTypes() );
		}

		return array_values( get_post_types( array( 'public' => true ) ) );
	}

	/**
	 * Capability needed to run the import and see its report.
	 *
	 * @return string
	 */
	private function capability() {
		return function_exists( 'seopress_capability' ) ? seopress_capability( 'manage_options', 'migration' ) : 'manage_options';
	}

	/**
	 * Show the report of the last import on the SEOPress pages.
	 *
	 * @return void
	 */
	public function renderReport() {
		$report = $this->report();
		$items  = isset( $report['items'] ) && is_array( $report['items'] ) ? $report['items'] : array();
		$posts  = isset( $report['posts'] ) && is_array( $report['posts'] ) ? $report['posts'] : array();
		if ( ( empty( $items ) && empty( $posts ) ) || ! current_user_can( $this->capability() ) ) {
			return;
		}

		$imported = array_filter( $items, function ( $item ) {
			return ! empty( $item['imported'] );
		} );

		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		?>
		<div class="notice notice-info seopress-rank-math-schemas-report">
			<?php if ( $items ) : ?>
			<p>
				<strong><?php esc_html_e( 'Rank Math schema templates', 'wp-seopress-pro' ); ?></strong>
			</p>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of Rank Math schemas found */
						_n( '%d Rank Math schema template found.', '%d Rank Math schema templates found.', count( $items ), 'wp-seopress-pro' ),
						count( $items )
					)
				);
				echo ' ';
				echo esc_html(
					sprintf(
						/* translators: %d: number of automatic schemas created */
						_n( '%d automatic schema created.', '%d automatic schemas created.', count( $imported ), 'wp-seopress-pro' ),
						count( $imported )
					)
				);
				?>
			</p>
			<ul class="ul-disc">
				<?php foreach ( $items as $item ) : ?>
					<li>
						<?php echo wp_kses_post( $this->itemSummary( $item ) ); ?>
						<?php if ( ! empty( $item['notes'] ) ) : ?>
							<ul class="ul-square">
								<?php foreach ( $item['notes'] as $note ) : ?>
									<li><?php echo esc_html( $this->noteMessage( $note ) ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php endif; ?>
			<?php if ( $posts ) : ?>
				<?php $this->renderPostsReport( $posts ); ?>
			<?php endif; ?>
			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=seopress-schemas' ) ); ?>"><?php esc_html_e( 'Review your schemas', 'wp-seopress-pro' ); ?></a>
				|
				<a href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Hide this report', 'wp-seopress-pro' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * The part of the report about the schemas set on single posts.
	 *
	 * @param array $posts `posts`, `schemas`, `articles`, `products`, `notes` and `more_notes`.
	 *
	 * @return void
	 */
	private function renderPostsReport( array $posts ) {
		$schemas    = (int) ( $posts['schemas'] ?? 0 );
		$count      = (int) ( $posts['posts'] ?? 0 );
		$articles   = (int) ( $posts['articles'] ?? 0 );
		$products   = (int) ( $posts['products'] ?? 0 );
		$more_notes = (int) ( $posts['more_notes'] ?? 0 );
		$notes      = isset( $posts['notes'] ) && is_array( $posts['notes'] ) ? $posts['notes'] : array();
		?>
		<p>
			<strong><?php esc_html_e( 'Rank Math schemas set on single posts', 'wp-seopress-pro' ); ?></strong>
		</p>
		<ul class="ul-disc">
			<li>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of schemas */
						_n( '%d schema imported as a manual custom schema (JSON-LD).', '%d schemas imported as manual custom schemas (JSON-LD).', $schemas, 'wp-seopress-pro' ),
						$schemas
					)
				);
				echo ' ';
				echo esc_html(
					sprintf(
						/* translators: %d: number of posts */
						_n( '%d post updated.', '%d posts updated.', $count, 'wp-seopress-pro' ),
						$count
					)
				);
				?>
			</li>
			<?php if ( $products ) : ?>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of WooCommerceProduct or EDDProduct schemas */
							_n( '%d WooCommerceProduct or EDDProduct schema was left out: it is not a schema type, Rank Math builds the Product schema from the product data instead. Describe your products with an automatic Product schema.', '%d WooCommerceProduct or EDDProduct schemas were left out: they are not a schema type, Rank Math builds the Product schema from the product data instead. Describe your products with an automatic Product schema.', $products, 'wp-seopress-pro' ),
							$products
						)
					);
					?>
				</li>
			<?php endif; ?>
			<?php if ( $articles ) : ?>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of Article, BlogPosting or NewsArticle schemas */
							_n( '%d Article, BlogPosting or NewsArticle schema was left out: Rank Math adds one to every post it saves. Describe these posts with an automatic Article schema.', '%d Article, BlogPosting or NewsArticle schemas were left out: Rank Math adds one to every post it saves. Describe these posts with an automatic Article schema.', $articles, 'wp-seopress-pro' ),
							$articles
						)
					);
					?>
				</li>
			<?php endif; ?>
			<?php foreach ( $notes as $note ) : ?>
				<?php
				$message = $this->noteMessage( $note );
				if ( '' === $message ) {
					continue;
				}
				$links = array();
				foreach ( array_slice( (array) ( $note['posts'] ?? array() ), 0, self::POSTS_PER_NOTE ) as $post_id ) {
					$links[] = '<a href="' . esc_url( (string) get_edit_post_link( (int) $post_id ) ) . '">#' . (int) $post_id . '</a>';
				}
				?>
				<li>
					<?php echo esc_html( $message ); ?>
					<?php if ( $links ) : ?>
						<?php
						/* translators: %s: links to posts, e.g. #12, #34 */
						echo wp_kses_post( sprintf( __( 'For example: %s.', 'wp-seopress-pro' ), implode( ', ', $links ) ) );
						?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
			<?php if ( $more_notes ) : ?>
				<li>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of schemas */
							_n( '%d more schema has fields to check that are not listed here.', '%d more schemas have fields to check that are not listed here.', $more_notes, 'wp-seopress-pro' ),
							$more_notes
						)
					);
					?>
				</li>
			<?php endif; ?>
		</ul>
		<?php
	}

	/**
	 * The line of one template in the report.
	 *
	 * @param array $item The report item.
	 *
	 * @return string Escaped HTML.
	 */
	private function itemSummary( array $item ) {
		$title = '<strong>' . esc_html( '' !== $item['title'] ? $item['title'] : '#' . (int) $item['template_id'] ) . '</strong>';

		if ( ! empty( $item['imported'] ) ) {
			if ( 'custom' === ( $item['format'] ?? '' ) ) {
				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: imported as a custom schema (JSON-LD).', 'wp-seopress-pro' ), $title );
			}

			/* translators: %s: name of the Rank Math schema template */
			return sprintf( esc_html__( '%s: imported.', 'wp-seopress-pro' ), $title );
		}

		switch ( $item['reason'] ) {
			case 'already_imported':
				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: already imported, left as it is.', 'wp-seopress-pro' ), $title );
			case 'unsupported_type':
				// A report saved by an earlier version, which only imported
				// the Article types.
				if ( ! empty( $item['args']['type'] ) ) {
					return sprintf(
						/* translators: 1: name of the Rank Math schema template, 2: schema type, e.g. Product */
						esc_html__( '%1$s: not imported by an earlier version, which only imported Article, BlogPosting and NewsArticle. Run the Rank Math import again to bring over its %2$s schema.', 'wp-seopress-pro' ),
						$title,
						esc_html( (string) $item['args']['type'] )
					);
				}

				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: not imported. Its schema has no type.', 'wp-seopress-pro' ), $title );
			case 'product_placeholder':
				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: not imported. It is not a schema type: Rank Math builds the Product schema from the product data instead. Describe your products with an automatic Product schema.', 'wp-seopress-pro' ), $title );
			case 'no_condition':
				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: not imported. None of its display conditions applies to single posts, pages or post types.', 'wp-seopress-pro' ), $title );
			default:
				/* translators: %s: name of the Rank Math schema template */
				return sprintf( esc_html__( '%s: not imported. The schema could not be created.', 'wp-seopress-pro' ), $title );
		}
	}

	/**
	 * The message of a note.
	 *
	 * @param array $note `code` and `args`.
	 *
	 * @return string Plain text.
	 */
	private function noteMessage( array $note ) {
		$args = isset( $note['args'] ) && is_array( $note['args'] ) ? $note['args'] : array();

		switch ( $note['code'] ?? '' ) {
			case 'entire_site':
				return __( '"Entire Site" became a rule for each post type: automatic schemas apply to single posts, pages and post types only.', 'wp-seopress-pro' );
			case 'archive_condition':
				return __( 'Its archive and search page conditions were not imported: automatic schemas apply to single posts, pages and post types only.', 'wp-seopress-pro' );
			case 'insert_condition':
				return __( 'Its "Insert into another schema" condition was not imported.', 'wp-seopress-pro' );
			case 'missing_term':
				return sprintf(
					/* translators: %d: term ID */
					__( 'Its condition on the term #%d was not imported: this term does not exist on this site.', 'wp-seopress-pro' ),
					(int) ( $args['term'] ?? 0 )
				);
			case 'missing_post':
				return sprintf(
					/* translators: %d: post ID */
					__( 'Its condition on the post #%d was not imported: this post does not exist on this site.', 'wp-seopress-pro' ),
					(int) ( $args['post'] ?? 0 )
				);
			case 'missing_post_type':
				return sprintf(
					/* translators: %s: post type slug */
					__( 'Its condition on the "%s" post type was not imported: this post type does not exist on this site.', 'wp-seopress-pro' ),
					$args['type'] ?? ''
				);
			case 'field_approximated':
				$variable = (string) ( $args['value'] ?? '' );
				if ( in_array( $variable, array( '%excerpt_only%', '%wc_shortdesc%' ), true ) ) {
					return sprintf(
						/* translators: 1: schema property, e.g. description, 2: Rank Math variable, e.g. %excerpt_only%, 3: SEOPress mapping, e.g. %%post_excerpt%% */
						__( '%1$s: %2$s now uses %3$s. Check this field: it prints the post content when the post has no excerpt.', 'wp-seopress-pro' ),
						$args['field'] ?? '',
						$variable,
						$args['mapping'] ?? ''
					);
				}
				if ( in_array( $variable, array( '%categories%', '%tags%' ), true ) ) {
					return sprintf(
						/* translators: 1: schema property, e.g. keywords, 2: Rank Math variable, e.g. %categories%, 3: SEOPress mapping, e.g. %%post_category%% */
						__( '%1$s: %2$s now uses %3$s. Check this field: it prints one term, not every term of the post.', 'wp-seopress-pro' ),
						$args['field'] ?? '',
						$variable,
						$args['mapping'] ?? ''
					);
				}
				if ( '%focuskw%' === $variable ) {
					return sprintf(
						/* translators: 1: schema property, e.g. keywords, 2: Rank Math variable, e.g. %focuskw%, 3: SEOPress mapping, e.g. %%target_keyword%% */
						__( '%1$s: %2$s now uses %3$s. Check this field: it prints every target keyword, not only the first one.', 'wp-seopress-pro' ),
						$args['field'] ?? '',
						$variable,
						$args['mapping'] ?? ''
					);
				}
				if ( ! in_array( $variable, array( '%seo_title%', '%seo_description%' ), true ) ) {
					return sprintf(
						/* translators: 1: schema property, e.g. keywords, 2: Rank Math variable, e.g. %primary_taxonomy_terms%, 3: SEOPress mapping, e.g. %%post_category%% */
						__( '%1$s: %2$s now uses %3$s. Check this field: it can print something else.', 'wp-seopress-pro' ),
						$args['field'] ?? '',
						$variable,
						$args['mapping'] ?? ''
					);
				}

				return sprintf(
					/* translators: 1: schema property, e.g. headline, 2: Rank Math variable, e.g. %seo_title%, 3: SEOPress mapping, e.g. post_title */
					__( '%1$s: %2$s now uses %3$s. Check this field: it can print something else, for example when your posts have a custom SEO title or meta description.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['value'] ?? '',
					$args['mapping'] ?? ''
				);
			case 'field_default':
				return sprintf(
					/* translators: 1: schema property, e.g. headline, 2: Rank Math value, 3: SEOPress mapping, e.g. post_title */
					__( '%1$s: "%2$s" has no equivalent and was replaced by %3$s.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['value'] ?? '',
					$args['mapping'] ?? ''
				);
			case 'argument_ignored':
				return sprintf(
					/* translators: 1: schema property, e.g. dateCreated, 2: Rank Math variable, e.g. %currentdate(Y-m-d)%, 3: SEOPress variable, e.g. %%currentdate%% */
					__( '%1$s: %2$s now uses %3$s, which does not read the format or the settings in brackets. Check this field: it can print something else.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['value'] ?? '',
					$args['mapping'] ?? ''
				);
			case 'variable_removed':
				return sprintf(
					/* translators: 1: schema property, e.g. text, 2: Rank Math variable, e.g. %wc_brand% */
					__( '%1$s: %2$s has no equivalent and was removed. Check the text left around it.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['variable'] ?? ''
				);
			case 'date_in_text':
				return sprintf(
					/* translators: 1: schema property, e.g. description, 2: Rank Math variable, e.g. %date(F j, Y)%, 3: SEOPress variable, e.g. %%schema_post_date%% */
					__( '%1$s: %2$s now uses %3$s, which prints the date in the ISO 8601 format (2026-08-10T09:00:00+00:00). Check the text around it.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['value'] ?? '',
					$args['mapping'] ?? ''
				);
			case 'part_dropped':
				return sprintf(
					/* translators: %s: schema property, e.g. offers */
					__( '%s: nothing was left in it once the variables with no equivalent were removed, so this property was left out.', 'wp-seopress-pro' ),
					$args['field'] ?? ''
				);
			case 'review_dropped':
				return __( 'review: its rating was removed with a variable that has no equivalent, and a review without a rating is not printed, so this property was left out.', 'wp-seopress-pro' );
			case 'field_dropped':
				return sprintf(
					/* translators: 1: schema property, e.g. sku, 2: Rank Math variables, e.g. %wc_brand% */
					__( '%1$s: %2$s has no equivalent and nothing else was left, so this property was left out.', 'wp-seopress-pro' ),
					$args['field'] ?? '',
					$args['variable'] ?? ''
				);
			default:
				return '';
		}
	}

	/**
	 * Hide the report.
	 *
	 * @return void
	 */
	public function dismissReport() {
		check_admin_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( $this->capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wp-seopress-pro' ), 403 );
		}

		delete_option( self::REPORT_OPTION );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=seopress-schemas' ) );
		exit;
	}
}
