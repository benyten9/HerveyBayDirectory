<?php
/**
 * Help-center article drafts for AI assistants.
 *
 * @package DoubleScale\Modules\KnowledgeBase
 */

namespace DoubleScale\Modules\KnowledgeBase\Abilities;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Abilities\AbilityCategories;
use DoubleScale\Core\Abilities\AbilityInput;
use DoubleScale\Core\Abilities\AbilityResult;
use DoubleScale\Modules\KnowledgeBase\Models\KbArticleModel;
use DoubleScale\Modules\KnowledgeBase\Models\KbCategoryModel;
use DoubleScale\Modules\KnowledgeBase\Services\ArticlePages;
use DoubleScale\Modules\KnowledgeBase\Services\ArticleService;
use DoubleScale\Modules\KnowledgeBase\Services\KbAccess;

/**
 * Articles are created and changed as drafts only.
 *
 * A draft is never shown to customers, so the agent cannot publish or move an
 * article live. Only a draft can be changed from here: an article already
 * published is changed by a person in the help center. Visibility defaults to
 * the team only, so a new draft is not offered to customers until a person
 * chooses otherwise.
 */
final class KbDraftAbilities {

	private const MAX_TITLE   = 255;
	private const MAX_CONTENT = 200000;
	private const MAX_EXCERPT = 500;

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$permission = array( KbAccess::class, 'can_write' );
		$fields     = array(
			'title'       => array(
				'type'        => 'string',
				'description' => 'Article title.',
			),
			'content'     => array(
				'type'        => 'string',
				'description' => 'Article body as HTML (headings, paragraphs, lists, links).',
			),
			'excerpt'     => array(
				'type'        => 'string',
				'description' => 'Short summary shown in search. Optional.',
			),
			'category_id' => array(
				'type'        => 'integer',
				'description' => 'Category id from the help center. Optional.',
			),
			'visibility'  => array(
				'type'        => 'string',
				'enum'        => KbArticleModel::visibilities(),
				'description' => 'Who may read it once published: public, portal (signed-in clients) or internal (the team). Defaults to internal.',
			),
		);
		$meta       = array(
			'annotations' => array(
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'openWorldHint' => false,
			),
		);

		return array(
			'doublescale/create-kb-article-draft' => array(
				'module_slug'      => 'knowledge_base',
				'label'            => __( 'Create a help article draft', 'doublescale' ),
				'description'      => __( 'Create a DRAFT help-center article. It is not published and no customer can see it. A person reviews it in the help center and publishes it. Tell the user it is a draft.', 'doublescale' ),
				'category'         => AbilityCategories::SUPPORT,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => $fields,
					'required'   => array( 'title', 'content' ),
				),
				'meta'             => $meta,
				'execute_callback' => array( self::class, 'create_draft' ),
			),

			'doublescale/update-kb-article-draft' => array(
				'module_slug'      => 'knowledge_base',
				'label'            => __( 'Update a help article draft', 'doublescale' ),
				'description'      => __( 'Change a help-center article that is still a DRAFT: pass only what changes. A published article cannot be changed from here; a person edits it in the help center. Tell the user it is still a draft.', 'doublescale' ),
				'category'         => AbilityCategories::SUPPORT,
				'permission'       => $permission,
				'input_schema'     => array(
					'type'       => 'object',
					'properties' => array_merge( array( 'id' => array( 'type' => 'integer' ) ), $fields ),
					'required'   => array( 'id' ),
				),
				'meta'             => $meta,
				'execute_callback' => array( self::class, 'update_draft' ),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_draft( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::required( $input, array( 'title', 'content' ) );
		if ( $invalid ) {
			return $invalid;
		}

		$data = self::fields( $input, true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$data['status'] = KbArticleModel::STATUS_DRAFT;

		$article = ArticlePages::with_text_as_written(
			$data,
			static fn() => ( new ArticleService() )->create( $data )
		);
		if ( is_wp_error( $article ) ) {
			return $article;
		}

		return array(
			'created'    => true,
			'id'         => (int) $article->id,
			'title'      => (string) $article->title,
			'status'     => KbArticleModel::STATUS_DRAFT,
			'visibility' => (string) $article->visibility,
			'published'  => false,
			'note'       => __( 'This is a draft and no customer can see it. Tell the user it is a draft for them to review and publish.', 'doublescale' ),
		);
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_draft( $input ) {
		$input   = (array) $input;
		$invalid = AbilityInput::id( $input['id'] ?? null, 'id' );
		if ( $invalid ) {
			return $invalid;
		}

		$article = KbArticleModel::query()->where( 'id', (int) $input['id'] )->first();
		if ( ! $article instanceof KbArticleModel || ! KbAccess::can_edit( $article ) ) {
			// One answer for a missing article and one someone else wrote.
			return AbilityResult::not_found( __( 'Article not found.', 'doublescale' ) );
		}

		if ( KbArticleModel::STATUS_DRAFT !== (string) $article->status ) {
			return new \WP_Error(
				'doublescale_article_published',
				__( 'This article is already published, so it cannot be changed from here. A person edits it in the help center.', 'doublescale' ),
				array( 'status' => 409 )
			);
		}

		$data = self::fields( $input, false );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( array() === $data ) {
			return array(
				'updated' => false,
				'id'      => (int) $article->id,
				'message' => __( 'Nothing to change: pass at least one field.', 'doublescale' ),
			);
		}

		$saved = ArticlePages::with_text_as_written(
			$data,
			static fn() => ( new ArticleService() )->update( $article, $data )
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'updated'    => true,
			'id'         => (int) $saved->id,
			'changed'    => array_keys( $data ),
			'status'     => KbArticleModel::STATUS_DRAFT,
			'published'  => false,
			'visibility' => (string) $saved->visibility,
		);
	}

	/**
	 * The fields an agent may set, cleaned and length-checked. Status and
	 * publication dates are never read from input.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @param bool                 $all   Whether a missing field is an error (create).
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function fields( array $input, bool $all ) {
		$out = array();

		if ( array_key_exists( 'title', $input ) || $all ) {
			$title = trim( sanitize_text_field( (string) ( $input['title'] ?? '' ) ) );
			if ( '' === $title || mb_strlen( $title ) > self::MAX_TITLE ) {
				return self::bad( 'title', __( 'must be between 1 and 255 characters.', 'doublescale' ) );
			}
			$out['title'] = $title;
		}

		if ( array_key_exists( 'content', $input ) || $all ) {
			$content = (string) ( $input['content'] ?? '' );
			if ( mb_strlen( $content ) > self::MAX_CONTENT ) {
				return self::bad( 'content', __( 'is too long.', 'doublescale' ) );
			}
			if ( '' === trim( wp_strip_all_tags( $content ) ) ) {
				return self::bad( 'content', __( 'must not be empty.', 'doublescale' ) );
			}
			$out['content'] = $content;
		}

		if ( array_key_exists( 'excerpt', $input ) ) {
			$excerpt = (string) $input['excerpt'];
			if ( mb_strlen( $excerpt ) > self::MAX_EXCERPT ) {
				return self::bad( 'excerpt', __( 'is too long.', 'doublescale' ) );
			}
			$out['excerpt'] = $excerpt;
		}

		if ( array_key_exists( 'visibility', $input ) ) {
			$bad = AbilityInput::enum( (string) $input['visibility'], KbArticleModel::visibilities(), 'visibility' );
			if ( $bad ) {
				return $bad;
			}
			$out['visibility'] = (string) $input['visibility'];
		} elseif ( $all ) {
			$out['visibility'] = KbArticleModel::VISIBILITY_INTERNAL;
		}

		if ( array_key_exists( 'category_id', $input ) ) {
			$category = (int) $input['category_id'];
			if ( $category > 0 && ! KbCategoryModel::find( $category ) ) {
				return self::bad( 'category_id', __( 'does not match a help-center category.', 'doublescale' ) );
			}
			$out['category_id'] = $category > 0 ? $category : null;
		}

		return $out;
	}

	private static function bad( string $field, string $problem ): \WP_Error {
		return new \WP_Error(
			'doublescale_invalid_field',
			$field . ' ' . $problem,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
