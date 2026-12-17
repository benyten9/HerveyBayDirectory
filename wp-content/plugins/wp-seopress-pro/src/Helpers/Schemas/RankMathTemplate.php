<?php
/**
 * Converts a Rank Math PRO schema template into an automatic schema.
 *
 * @package SEOPress PRO
 * @subpackage Schemas
 */

namespace SEOPressPro\Helpers\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * Rank Math PRO stores each schema template as a `rank_math_schema` post,
 * with the schema itself in a `rank_math_schema_{Type}` post meta:
 *
 *     array(
 *         '@type'       => 'NewsArticle',
 *         'metadata'    => array(
 *             'title'             => 'News Article',
 *             'type'              => 'template',
 *             'displayConditions' => array(
 *                 array( 'condition' => 'include', 'category' => 'singular', 'type' => 'post', 'value' => '' ),
 *             ),
 *         ),
 *         'headline'    => '%seo_title%',
 *         'description' => '%seo_description%',
 *         'author'      => array( '@type' => 'Person', 'name' => '%name%' ),
 *         'image'       => array( '@type' => 'ImageObject', 'url' => '%post_thumbnail%' ),
 *     )
 *
 * A display condition has a `condition` (include, exclude or insert), a
 * `category` (general for the entire site, singular, archive), a `type`
 * (all, a post type, a taxonomy, author or search) and a `value` (a post,
 * term or author ID, empty for all of them). A singular condition on terms
 * also names the taxonomy in `postTaxonomy`.
 *
 * On a single post, Rank Math checks the post ID conditions, then the term
 * ones, the post type ones and "all post types", exclusions first within each
 * kind. The first condition that matches the post decides, and "Entire Site"
 * applies when none did.
 *
 * Automatic schemas only apply to single posts, so the singular conditions
 * become rule groups (OR between groups, AND inside a group): one group per
 * included condition and post type, leaving out with "is NOT equal to" rules
 * the posts an earlier condition hides. Whatever has no equivalent is
 * reported in `notes`.
 *
 * Article, BlogPosting and NewsArticle templates become automatic Article
 * schemas, field by field. Every other type becomes an automatic Custom
 * schema: the JSON-LD of the template, with the Rank Math variables turned
 * into SEOPress ones (see jsonLd()). The WooCommerceProduct and EDDProduct
 * placeholders are not imported: Rank Math builds the Product itself.
 */
class RankMathTemplate {

	/**
	 * Rank Math schema types imported as an automatic Article schema.
	 *
	 * @var string[]
	 */
	const ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle' );

	/**
	 * Rank Math placeholders of the product schema of WooCommerce and Easy
	 * Digital Downloads. Rank Math leaves them out of its output and builds
	 * the Product from the product data instead: they are not schema.org types.
	 *
	 * @var string[]
	 */
	const PRODUCT_PLACEHOLDER_TYPES = array( 'WooCommerceProduct', 'EDDProduct' );

	/**
	 * Meta key prefix of the automatic Article schema.
	 *
	 * @var string
	 */
	const PREFIX = '_seopress_pro_rich_snippets_article_';

	/**
	 * Rank Math variables of a text field and the SEOPress mapping they become.
	 *
	 * @var array
	 */
	const TEXT_VARIABLES = array(
		'title'        => 'post_title',
		'excerpt_only' => 'post_excerpt',
		'name'         => 'post_author_name',
		'post_author'  => 'post_author_name',
		'sitename'     => 'site_title',
		'sitedesc'     => 'tagline',
		'url'          => 'post_permalink',
		'id'           => 'post_id',
	);

	/**
	 * Rank Math variables with a close SEOPress mapping that can output
	 * something else, so the user is told.
	 *
	 * %seo_title% and %seo_description% are the SEO title and meta
	 * description of the post. %excerpt% falls back to the post content.
	 *
	 * @var array
	 */
	const APPROXIMATE_VARIABLES = array(
		'seo_title'       => 'post_title',
		'seo_description' => 'post_excerpt',
		'excerpt'         => 'post_excerpt',
	);

	/**
	 * Rank Math variables of an image field and the SEOPress mapping they become.
	 *
	 * @var array
	 */
	const IMAGE_VARIABLES = array(
		'post_thumbnail' => 'post_thumbnail',
		'org_logo'       => 'knowledge_graph_logo',
	);

	/**
	 * Rank Math variables and the SEOPress variable a custom schema uses
	 * instead. The date variables take a format in Rank Math; SEOPress prints
	 * the ISO 8601 date schemas expect, whatever the format was.
	 *
	 * @var array
	 */
	const JSON_LD_VARIABLES = array(
		'title'          => 'post_title',
		'name'           => 'post_author',
		'post_author'    => 'post_author',
		'sitename'       => 'sitetitle',
		'sitedesc'       => 'tagline',
		'url'            => 'post_url',
		'post_thumbnail' => 'post_thumbnail_url',
		'date'           => 'schema_post_date',
		'modified'       => 'schema_post_modified_date',
		'category'       => 'post_category',
		'tag'            => 'post_tag',
		'keywords'       => 'target_keyword',
		'sep'            => 'sep',
		'page'           => 'page',
		'pt_plural'      => 'cpt_plural',
		'currentdate'    => 'currentdate',
		'currentday'     => 'currentday',
		'currentmonth'   => 'currentmonth',
		'currentyear'    => 'currentyear',
		'currenttime'    => 'currenttime',
		'org_name'       => 'social_knowledge_name',
		'org_logo'       => 'social_knowledge_image',
		'org_url'        => 'siteurl',
		'wc_price'       => 'wc_get_price',
		'wc_sku'         => 'wc_sku',
	);

	/**
	 * Rank Math variables whose argument is a date format, printed as the
	 * ISO 8601 date whatever the format. Any other variable of
	 * JSON_LD_VARIABLES written with an argument is reported: SEOPress does
	 * not read it.
	 *
	 * @var string[]
	 */
	const JSON_LD_DATE_VARIABLES = array( 'date', 'modified' );

	/**
	 * Rank Math variables a custom schema replaces with a close SEOPress
	 * variable that can print something else, so the user is told.
	 *
	 * %%post_excerpt%% falls back to the post content when the post has no
	 * excerpt, where %excerpt_only% and %wc_shortdesc% print nothing.
	 * %categories% and %tags% print every term of the post, %%post_category%%
	 * and %%post_tag%% one. %focuskw% prints the first focus keyword,
	 * %%target_keyword%% all of them.
	 *
	 * @var array
	 */
	const JSON_LD_APPROXIMATE_VARIABLES = array(
		'seo_title'              => 'post_title',
		'seo_description'        => 'post_excerpt',
		'excerpt'                => 'post_excerpt',
		'excerpt_only'           => 'post_excerpt',
		'wc_shortdesc'           => 'post_excerpt',
		'primary_taxonomy_terms' => 'post_category',
		'categories'             => 'post_category',
		'tags'                   => 'post_tag',
		'focuskw'                => 'target_keyword',
	);

	/**
	 * The other variables Rank Math registers (see `rank_math_register_var_replacement()`),
	 * which SEOPress has no equivalent for in a schema. A custom schema
	 * removes them from the text.
	 *
	 * Any other `%...%` is not a Rank Math variable and stays as it is, as in
	 * Rank Math: a percent-encoded URL, a discount, etc.
	 *
	 * @var string[]
	 */
	const JSON_LD_UNSUPPORTED_VARIABLES = array(
		'count',
		'customterm_desc',
		'filename',
		'group_desc',
		'group_name',
		'id',
		'pagenumber',
		'pagetotal',
		'parent_title',
		'pt_single',
		'search_query',
		'term',
		'term_description',
		'user_description',
		'userid',
		'wc_brand',
	);

	/**
	 * Rank Math variables taking the name of a custom field or a taxonomy,
	 * and the prefix of the SEOPress variable that reads the same thing.
	 *
	 * @var array
	 */
	const JSON_LD_NAMED_VARIABLES = array(
		'customfield' => '_cf_',
		'customterm'  => '_ct_',
	);

	/**
	 * The Article fields read from the template: Rank Math property, SEOPress
	 * field and the mapping used when the value cannot be carried over (the
	 * one the "Article for blog posts" template of the schemas screen uses).
	 *
	 * @var array
	 */
	const FIELDS = array(
		'headline'    => array(
			'field'   => 'title',
			'default' => 'post_title',
		),
		'description' => array(
			'field'   => 'desc',
			'default' => 'post_excerpt',
		),
		'author'      => array(
			'field'   => 'author',
			'default' => 'post_author_name',
		),
		'image'       => array(
			'field'   => 'img',
			'default' => 'post_thumbnail',
		),
	);

	/**
	 * Convert one Rank Math schema.
	 *
	 * @param array    $schema     The value of a rank_math_schema_{Type} meta.
	 * @param string[] $post_types The post types an "all post types" condition stands for.
	 *
	 * @return array `imported` (bool). When true: `type`, `meta`, `rules` and
	 *               `notes`, plus `custom` (the JSON-LD) for a Custom schema.
	 *               When false: `reason`, and `args` for its message.
	 */
	public static function convert( array $schema, array $post_types ) {
		$type = self::typeName( $schema );

		if ( '' === $type ) {
			return array(
				'imported' => false,
				'reason'   => 'unsupported_type',
				'args'     => array( 'type' => '' ),
			);
		}

		if ( in_array( $type, self::PRODUCT_PLACEHOLDER_TYPES, true ) ) {
			return array(
				'imported' => false,
				'reason'   => 'product_placeholder',
				'args'     => array( 'type' => $type ),
			);
		}

		if ( ! in_array( $type, self::ARTICLE_TYPES, true ) ) {
			return self::convertCustom( $schema, $post_types );
		}

		$notes      = array();
		$conditions = isset( $schema['metadata']['displayConditions'] ) && is_array( $schema['metadata']['displayConditions'] ) ? $schema['metadata']['displayConditions'] : array();
		$rules      = self::rules( $conditions, $post_types, $notes );

		if ( empty( $rules ) ) {
			return array(
				'imported' => false,
				'reason'   => 'no_condition',
				'args'     => array(),
				'notes'    => $notes,
			);
		}

		$meta = array( self::PREFIX . 'type' => $type );
		foreach ( self::FIELDS as $property => $field ) {
			$meta = array_merge( $meta, self::field( $schema[ $property ] ?? '', $property, $field, $notes ) );
		}

		return array(
			'imported' => true,
			'type'     => 'articles',
			'meta'     => $meta,
			'rules'    => $rules,
			'notes'    => $notes,
		);
	}

	/**
	 * The schema type, as a string: the types joined by commas when Rank Math
	 * stores several.
	 *
	 * @param array $schema A Rank Math schema.
	 *
	 * @return string Empty when the schema has no type.
	 */
	public static function typeName( array $schema ) {
		$type = $schema['@type'] ?? '';

		if ( is_array( $type ) ) {
			$type = implode( ', ', array_filter( array_map( 'strval', array_filter( $type, 'is_scalar' ) ) ) );
		}

		return is_string( $type ) ? trim( $type ) : '';
	}

	/**
	 * Convert a template of any type but Article into an automatic Custom schema.
	 *
	 * @param array    $schema     The value of a rank_math_schema_{Type} meta.
	 * @param string[] $post_types The post types an "all post types" condition stands for.
	 *
	 * @return array See convert().
	 */
	private static function convertCustom( array $schema, array $post_types ) {
		$notes      = array();
		$conditions = isset( $schema['metadata']['displayConditions'] ) && is_array( $schema['metadata']['displayConditions'] ) ? $schema['metadata']['displayConditions'] : array();
		$rules      = self::rules( $conditions, $post_types, $notes );

		if ( empty( $rules ) ) {
			return array(
				'imported' => false,
				'reason'   => 'no_condition',
				'args'     => array(),
				'notes'    => $notes,
			);
		}

		return array(
			'imported' => true,
			'type'     => 'custom',
			'meta'     => array( '_seopress_pro_rich_snippets_custom' => 'manual_custom_global' ),
			'custom'   => self::jsonLd( $schema, $notes ),
			'rules'    => $rules,
			'notes'    => $notes,
		);
	}

	/**
	 * The JSON-LD script element of a Rank Math schema, for a SEOPress custom
	 * schema.
	 *
	 * The Rank Math settings (`metadata`) are left out. Each Rank Math
	 * variable becomes the SEOPress variable that prints the same thing. A
	 * Rank Math variable SEOPress has no equivalent for is removed from the
	 * text, rather than printed as it is, and reported in `notes`: the text
	 * left may need editing. A property left with nothing but markup and
	 * spaces is left out, as it would print an empty value.
	 *
	 * Like Rank Math before it prints a schema (`validate_schema()`), the
	 * empty parts are left out too: empty values, objects with nothing but a
	 * type and a review without a rating. One that was only emptied by the
	 * removed variables is reported.
	 *
	 * `<`, `>` and `&` are written as JSON escapes: the field is filtered with
	 * wp_kses() when it is saved, which would otherwise take the HTML of a FAQ
	 * answer for tags and strip it. The front end re-encodes the JSON anyway.
	 *
	 * @param array $schema A Rank Math schema.
	 * @param array $notes  Notes, appended to.
	 *
	 * @return string
	 */
	public static function jsonLd( array $schema, array &$notes ) {
		unset( $schema['metadata'] );

		unset( $schema['@context'] );

		$data = array_merge( array( '@context' => 'https://schema.org' ), self::translateParts( $schema, '', $notes ) );

		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );

		return '<script type="application/ld+json">' . "\n" . $json . "\n" . '</script>';
	}

	/**
	 * Translate the Rank Math variables of one value, nested values included.
	 *
	 * @param mixed  $value    The value.
	 * @param string $property The property it belongs to, for the notes.
	 * @param array  $notes    Notes, appended to.
	 *
	 * @return mixed Null when the value has to be left out.
	 */
	private static function translateValue( $value, $property, array &$notes ) {
		if ( is_array( $value ) ) {
			$out = self::translateParts( $value, $property, $notes );
			if ( ! self::isEmptyPart( $out ) ) {
				return $out;
			}
			// Empty in Rank Math too, it is not printed there either.
			if ( ! self::isEmptyPart( $value ) ) {
				self::note( $notes, 'part_dropped', array( 'field' => $property ) );
			}

			return null;
		}

		if ( '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		$removed = array();
		$result  = preg_replace_callback(
			'/%([a-z_]+)(?:\(([^)%]*)\))?%/',
			function ( $match ) use ( &$removed, &$notes, $property, $value ) {
				$name     = $match[1];
				$argument = isset( $match[2] ) ? trim( $match[2] ) : '';

				if ( isset( self::JSON_LD_NAMED_VARIABLES[ $name ] ) ) {
					if ( '' !== $argument ) {
						return '%%' . self::JSON_LD_NAMED_VARIABLES[ $name ] . $argument . '%%';
					}
					$removed[] = $match[0];

					return '';
				}
				if ( isset( self::JSON_LD_VARIABLES[ $name ] ) ) {
					$mapping = '%%' . self::JSON_LD_VARIABLES[ $name ] . '%%';
					// The ISO 8601 date a date property expects, but not
					// the date of a sentence.
					if ( in_array( $name, self::JSON_LD_DATE_VARIABLES, true ) && trim( $value ) !== $match[0] ) {
						self::note(
							$notes,
							'date_in_text',
							array(
								'field'   => $property,
								'value'   => $match[0],
								'mapping' => $mapping,
							)
						);
					}
					if ( '' !== $argument && ! in_array( $name, self::JSON_LD_DATE_VARIABLES, true ) ) {
						self::note(
							$notes,
							'argument_ignored',
							array(
								'field'   => $property,
								'value'   => $match[0],
								'mapping' => $mapping,
							)
						);
					}

					return $mapping;
				}
				if ( isset( self::JSON_LD_APPROXIMATE_VARIABLES[ $name ] ) ) {
					self::note(
						$notes,
						'field_approximated',
						array(
							'field'   => $property,
							'value'   => $match[0],
							'mapping' => '%%' . self::JSON_LD_APPROXIMATE_VARIABLES[ $name ] . '%%',
						)
					);

					return '%%' . self::JSON_LD_APPROXIMATE_VARIABLES[ $name ] . '%%';
				}

				if ( in_array( $name, self::JSON_LD_UNSUPPORTED_VARIABLES, true ) ) {
					$removed[] = $match[0];

					return '';
				}

				// Not a Rank Math variable: Rank Math prints it as it is.
				return $match[0];
			},
			$value
		);

		if ( null === $result ) {
			return $value;
		}

		if ( ! $removed ) {
			return $result;
		}

		$removed = array_values( array_unique( $removed ) );
		$result  = trim( (string) preg_replace( '/ {2,}/', ' ', $result ) );

		if ( '' === trim( wp_strip_all_tags( $result ) ) ) {
			self::note(
				$notes,
				'field_dropped',
				array(
					'field'    => $property,
					'variable' => implode( ', ', $removed ),
				)
			);

			return null;
		}

		foreach ( $removed as $variable ) {
			self::note(
				$notes,
				'variable_removed',
				array(
					'field'    => $property,
					'variable' => $variable,
				)
			);
		}

		return $result;
	}

	/**
	 * Translate the values of an object or a list, leaving out the empty ones.
	 *
	 * @param array  $value    The object or the list.
	 * @param string $property The property it belongs to, for the notes.
	 * @param array  $notes    Notes, appended to.
	 *
	 * @return array
	 */
	private static function translateParts( array $value, $property, array &$notes ) {
		$is_list = array_values( $value ) === $value;
		$out     = array();

		foreach ( $value as $key => $item ) {
			$translated = self::translateValue( $item, $is_list ? $property : (string) $key, $notes );

			// Rank Math leaves out a review without a rating.
			if ( ! $is_list && 'review' === $key && self::isUnratedReview( $translated ) ) {
				if ( ! self::isUnratedReview( $item ) ) {
					self::note( $notes, 'review_dropped', array( 'field' => 'review' ) );
				}
				$translated = null;
			}

			if ( null === $translated ) {
				continue;
			}
			if ( $is_list ) {
				$out[] = $translated;
			} else {
				$out[ $key ] = $translated;
			}
		}

		return $out;
	}

	/**
	 * Whether a value is a part Rank Math leaves out: an empty list or
	 * object, or an object with nothing but a type.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function isEmptyPart( $value ) {
		return array() === $value || ( is_array( $value ) && isset( $value['@type'] ) && 1 === count( $value ) );
	}

	/**
	 * Whether a value is a review with no rating value.
	 *
	 * @param mixed $value The value of a `review` property.
	 *
	 * @return bool
	 */
	private static function isUnratedReview( $value ) {
		return is_array( $value ) && isset( $value['@type'] ) && ! isset( $value['reviewRating']['ratingValue'] );
	}

	/**
	 * Turn the display conditions into automatic schema rule groups.
	 *
	 * @param array    $conditions The displayConditions of the template.
	 * @param string[] $post_types The post types an "all post types" condition stands for.
	 * @param array    $notes      Notes, appended to.
	 *
	 * @return array Rule groups, empty when nothing applies to single posts.
	 */
	public static function rules( array $conditions, array $post_types, array &$notes ) {
		// Rank Math checks the conditions of a single post kind by kind, in
		// this order, exclusions first within a kind. The first condition that
		// matches the post decides whether the schema is printed.
		$kinds    = array(
			'post_id'   => array(),
			'term'      => array(),
			'post_type' => array(),
			'all'       => array(),
		);
		$generals = array();

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			$operator = isset( $condition['condition'] ) ? (string) $condition['condition'] : '';
			$category = isset( $condition['category'] ) ? (string) $condition['category'] : '';
			$type     = isset( $condition['type'] ) ? (string) $condition['type'] : '';
			$value    = isset( $condition['value'] ) ? absint( $condition['value'] ) : 0;
			$taxonomy = ! empty( $condition['postTaxonomy'] ) ? (string) $condition['postTaxonomy'] : '';
			$include  = 'include' === $operator;

			if ( 'insert' === $operator ) {
				self::note( $notes, 'insert_condition' );
				continue;
			}

			if ( 'general' === $category ) {
				$generals[] = $include;
				continue;
			}

			if ( 'singular' !== $category ) {
				self::note( $notes, 'archive_condition' );
				continue;
			}

			if ( $taxonomy && $value ) {
				$kind = 'term';
				// A rule on a deleted term never matches in the schemas
				// screen, so its group would never match either.
				if ( ! term_exists( $value ) ) {
					self::note( $notes, 'missing_term', array( 'term' => $value ) );
					continue;
				}
				// An excluded term hides a post whatever its post type.
				if ( $include && 'all' !== $type && ! post_type_exists( $type ) ) {
					self::note( $notes, 'missing_post_type', array( 'type' => $type ) );
					continue;
				}
			} elseif ( $value ) {
				$kind = 'post_id';
				$type = (string) get_post_type( $value );
				if ( '' === $type ) {
					self::note( $notes, 'missing_post', array( 'post' => $value ) );
					continue;
				}
			} elseif ( 'all' === $type ) {
				$kind = 'all';
			} else {
				$kind = 'post_type';
				if ( ! post_type_exists( $type ) ) {
					self::note( $notes, 'missing_post_type', array( 'type' => $type ) );
					continue;
				}
			}

			$item = array(
				'include' => $include,
				'kind'    => $kind,
				'type'    => $type,
				'value'   => $value,
			);

			if ( $include ) {
				$kinds[ $kind ][] = $item;
			} else {
				array_unshift( $kinds[ $kind ], $item );
			}
		}

		$ordered = array_merge( $kinds['post_id'], $kinds['term'], $kinds['post_type'], $kinds['all'] );
		$groups  = array();

		foreach ( $ordered as $index => $item ) {
			if ( ! $item['include'] ) {
				continue;
			}
			$targets = in_array( $item['kind'], array( 'post_id', 'post_type' ), true ) || 'all' !== $item['type'] ? array( $item['type'] ) : $post_types;
			foreach ( $targets as $post_type ) {
				$group = self::group( $item, $post_type, array_slice( $ordered, 0, $index ) );
				if ( null !== $group ) {
					$groups[ wp_json_encode( $group ) ] = $group;
				}
			}
		}

		// "Entire Site" applies when no singular condition matched the post,
		// and only when it is not excluded too: Rank Math reads the first
		// entire site condition, exclusions first.
		if ( in_array( true, $generals, true ) && ! in_array( false, $generals, true ) ) {
			self::note( $notes, 'entire_site' );
			$entire_site = array(
				'include' => true,
				'kind'    => 'general',
				'type'    => 'all',
				'value'   => 0,
			);
			foreach ( $post_types as $post_type ) {
				$group = self::group( $entire_site, $post_type, $ordered );
				if ( null !== $group ) {
					$groups[ wp_json_encode( $group ) ] = $group;
				}
			}
		}

		return array_values( $groups );
	}

	/**
	 * The rule group of an included condition, for the posts of one post type.
	 *
	 * Every earlier condition that matches a post of this type without
	 * showing the schema there stops Rank Math first: the group leaves out
	 * the posts it matches. An earlier condition that shows the schema needs
	 * nothing, its own group already covers those posts.
	 *
	 * @param array  $item      The included condition.
	 * @param string $post_type The post type of the posts the group is for.
	 * @param array  $earlier   The conditions Rank Math checks before it.
	 *
	 * @return array|null The rules, null when no post can be left.
	 */
	private static function group( array $item, $post_type, array $earlier ) {
		if ( 'post_id' === $item['kind'] ) {
			$rules = array( self::rule( 'postId', 'equal', $item['value'] ) );
		} elseif ( 'term' === $item['kind'] ) {
			$rules = array(
				self::rule( 'post_type', 'equal', $post_type ),
				self::rule( 'taxonomy', 'equal', $item['value'] ),
			);
		} else {
			$rules = array( self::rule( 'post_type', 'equal', $post_type ) );
		}

		foreach ( $earlier as $previous ) {
			if ( $previous['include'] && ( in_array( $previous['kind'], array( 'post_type', 'all' ), true ) || in_array( $previous['type'], array( 'all', $post_type ), true ) ) ) {
				continue;
			}

			switch ( $previous['kind'] ) {
				case 'post_id':
					if ( 'post_id' === $item['kind'] ) {
						if ( $previous['value'] === $item['value'] ) {
							return null;
						}
						break;
					}
					$rules[] = self::rule( 'postId', 'not_equal', $previous['value'] );
					break;
				case 'term':
					$rules[] = self::rule( 'taxonomy', 'not_equal', $previous['value'] );
					break;
				case 'post_type':
					if ( $previous['type'] === $post_type ) {
						return null;
					}
					break;
				default:
					return null;
			}
		}

		return $rules;
	}

	/**
	 * Map one Rank Math field to the SEOPress mapping and its manual value.
	 *
	 * @param mixed  $value    The Rank Math value (a string, or an array with `name` or `url`).
	 * @param string $property The Rank Math property.
	 * @param array  $field    The SEOPress field and its default mapping.
	 * @param array  $notes    Notes, appended to.
	 *
	 * @return array Meta key => value.
	 */
	public static function field( $value, $property, array $field, array &$notes ) {
		$key      = self::PREFIX . $field['field'];
		$is_image = 'image' === $property;

		if ( is_array( $value ) ) {
			$value = $is_image ? ( $value['url'] ?? '' ) : ( $value['name'] ?? '' );
		}
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';

		if ( '' === $value ) {
			return array( $key => $field['default'] );
		}

		$variables = $is_image ? self::IMAGE_VARIABLES : self::TEXT_VARIABLES;

		if ( preg_match( '/^%([a-z_]+)%$/', $value, $match ) ) {
			if ( isset( $variables[ $match[1] ] ) ) {
				return array( $key => $variables[ $match[1] ] );
			}
			if ( ! $is_image && isset( self::APPROXIMATE_VARIABLES[ $match[1] ] ) ) {
				self::note(
					$notes,
					'field_approximated',
					array(
						'field'   => $property,
						'value'   => $value,
						'mapping' => self::APPROXIMATE_VARIABLES[ $match[1] ],
					)
				);

				return array( $key => self::APPROXIMATE_VARIABLES[ $match[1] ] );
			}
		}

		// A Rank Math variable, alone or mixed with text: no equivalent.
		if ( preg_match( '/%[a-z_]+(\([^)]*\))?%/', $value ) ) {
			self::note(
				$notes,
				'field_default',
				array(
					'field'   => $property,
					'value'   => $value,
					'mapping' => $field['default'],
				)
			);

			return array( $key => $field['default'] );
		}

		if ( $is_image ) {
			return array(
				$key                        => 'manual_img_global',
				$key . '_manual_img_global' => esc_url_raw( $value ),
			);
		}

		return array(
			$key                    => 'manual_global',
			$key . '_manual_global' => sanitize_text_field( $value ),
		);
	}

	/**
	 * One automatic schema rule, with every key the rules editor reads.
	 *
	 * @param string     $filter post_type, taxonomy or postId.
	 * @param string     $cond   equal or not_equal.
	 * @param string|int $target The post type, term ID or post ID.
	 *
	 * @return array
	 */
	private static function rule( $filter, $cond, $target ) {
		return array(
			'filter' => $filter,
			'cond'   => $cond,
			'cpt'    => 'post_type' === $filter ? (string) $target : '',
			'taxo'   => 'taxonomy' === $filter ? (string) $target : '',
			'postId' => 'postId' === $filter ? (string) $target : '',
		);
	}

	/**
	 * Add a note once.
	 *
	 * @param array  $notes Notes, appended to.
	 * @param string $code  The note code.
	 * @param array  $args  The values of its message.
	 *
	 * @return void
	 */
	private static function note( array &$notes, $code, array $args = array() ) {
		$note = array(
			'code' => $code,
			'args' => $args,
		);

		if ( ! in_array( $note, $notes, true ) ) {
			$notes[] = $note;
		}
	}
}
