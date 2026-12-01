<?php
/**
 * Deterministic "try asking" guidance for a completed request that produced nothing usable.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Chat;

use DirectoristAIPro\Orchestration\VisitorFastAnswer;

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.VariableComment -- Closed native visitor producer contract.

/**
 * Build one to three visitor suggestions from the question and native catalog terms, with no model call.
 *
 * The wording only offers ways to ask. It never describes the earlier answer or implies a fault.
 */
final class RephraseSuggestions {
	/** Most suggestions offered. */
	private const MAX = 3;
	/** Longest catalog term spoken in a suggestion. */
	private const MAX_TERM = 60;
	/** No suggestions. */
	private const EMPTY = array(
		'matched'     => false,
		'suggestions' => array(),
	);

	/** Public wording this class can speak, used by tests and translators. */
	public static function sentences(): array {
		return array(
			'lead_match' => __( 'Did you mean one of these?', 'directorist-ai' ),
			'lead'       => __( 'Try asking something like:', 'directorist-ai' ),
			/* translators: %s is a directory or category name. */
			'show'       => __( 'Show me %s', 'directorist-ai' ),
			/* translators: %s is a directory or category name. */
			'near'       => __( 'Find %s near me', 'directorist-ai' ),
			/* translators: %1$s is a directory or category name, %2$s a listing field label such as phone number. */
			'field'      => __( 'Which %1$s list a %2$s?', 'directorist-ai' ),
		);
	}

	/**
	 * Pure builder: choose up to three suggestions.
	 *
	 * @param string $question Visitor question.
	 * @param array  $terms    Native terms: directories, categories (names) and field (label or null).
	 * @param array  $words    Sentence templates from sentences(), in the reply language.
	 * @return array{matched:bool,suggestions:string[]}
	 */
	public static function build( string $question, array $terms, array $words ): array {
		$names = array();
		foreach ( array( 'categories', 'directories' ) as $kind ) {
			foreach ( (array) ( $terms[ $kind ] ?? array() ) as $name ) {
				$name = is_string( $name ) ? trim( wp_strip_all_tags( $name ) ) : '';
				if ( '' !== $name && mb_strlen( $name ) <= self::MAX_TERM && ! in_array( $name, $names, true ) ) {
					$names[] = $name;
				}
			}
		}
		if ( ! $names ) {
			return self::EMPTY;
		}
		$matched = array_values( array_filter( $names, static fn( string $name ): bool => self::mentions( $question, $name ) ) );
		$ordered = array_values( array_unique( array_merge( $matched, $names ) ) );
		$first   = $ordered[0];
		$second  = $ordered[1] ?? $first;
		$label   = isset( $terms['field'] ) && is_string( $terms['field'] ) && '' !== trim( $terms['field'] ) ? mb_substr( trim( $terms['field'] ), 0, 80 ) : null;
		$out     = array( sprintf( $words['show'], $first ), sprintf( $words['near'], $second ) );
		if ( null !== $label ) {
			$out[] = sprintf( $words['field'], $first, mb_strtolower( $label ) );
		}
		$out = array_values( array_filter( array_unique( $out ), static fn( string $text ): bool => 0 !== strcasecmp( trim( $text ), trim( $question ) ) ) );
		return array(
			'matched'     => (bool) $matched,
			'suggestions' => array_slice( $out, 0, self::MAX ),
		);
	}

	/** Whether the question names the term, or a whole word of at least four letters from it. */
	private static function mentions( string $question, string $name ): bool {
		if ( '' === $question ) {
			return false;
		}
		if ( false !== mb_stripos( $question, $name ) ) {
			return true;
		}
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( is_array( $parts ) ? $parts : array() as $word ) {
			if ( mb_strlen( $word ) >= 4 && 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/iu', $question ) ) {
				return true;
			}
		}
		return false;
	}

	/** Public catalog terms: directory names, popular category names and one common field label. */
	public static function catalog_terms(): array {
		$directories = array_column( Operations::public_directories(), 'name' );
		$categories  = array();
		if ( defined( 'ATBDP_CATEGORY' ) ) {
			$found = get_terms(
				array(
					'taxonomy'   => ATBDP_CATEGORY,
					'hide_empty' => true,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 12,
				)
			);
			foreach ( is_wp_error( $found ) ? array() : $found as $term ) {
				$categories[] = wp_strip_all_tags( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) );
			}
		}
		$field     = null;
		$directory = Operations::public_directories()[0]['id'] ?? null;
		if ( null !== $directory ) {
			$labels = ( new \DirectoristAIPro\Domain\DirectoristInspector() )->public_field_labels( (int) $directory );
			foreach ( array( 'phone', 'website', 'email', 'pricing', 'price', 'address' ) as $id ) {
				if ( isset( $labels[ $id ] ) ) {
					$field = $labels[ $id ];
					break;
				}
			}
		}
		return array(
			'directories' => $directories,
			'categories'  => $categories,
			'field'       => $field,
		);
	}

	/**
	 * Visitor payload for a failed run whose output was unusable, or null when nothing can be offered natively.
	 *
	 * @param string      $question Question to base suggestions on.
	 * @param object|null $policy   Run's conversation language policy.
	 * @param array|null  $terms    Catalog terms; read from the site when omitted.
	 * @return array{message:string,suggestions:string[]}|null
	 */
	public static function visitor( string $question, ?object $policy, ?array $terms = null ): ?array {
		if ( ! is_object( $policy ) ) {
			return null;
		}
		$terms  = $terms ?? self::catalog_terms();
		$spoken = VisitorFastAnswer::speak( $policy, static fn(): array => self::sentences() );
		$result = null === $spoken ? self::EMPTY : self::build( $question, $terms, $spoken );
		if ( null === $spoken || ! $result['suggestions'] ) {
			return null;
		}
		return array(
			'message'     => $result['matched'] ? $spoken['lead_match'] : $spoken['lead'],
			'suggestions' => $result['suggestions'],
		);
	}
}
