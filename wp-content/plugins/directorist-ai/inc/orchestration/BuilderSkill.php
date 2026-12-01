<?php
/**
 * Small versioned initial-layout skill packs for the native builder.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Orchestration;

/**
 * A skill is guidance text: discovery order, required content, visual variety,
 * anti-patterns and worked examples in the declared output schema. It is chosen
 * deterministically from the bound document, never by a model, and never grants
 * authority; declared schemas and server validation always win.
 */
final class BuilderSkill {

	private const PACKS = array(
		'gutenberg|page'                       => 'gutenberg-page-layout',
		'gutenberg|template:single_listing'    => 'gutenberg-single-listing',
		'gutenberg|template:taxonomy_category' => 'gutenberg-category-archive',
		'gutenberg|template:archive_listing'   => 'gutenberg-category-archive',
		'gutenberg|template:taxonomy_location' => 'gutenberg-category-archive',
		'gutenberg|template:taxonomy_tag'      => 'gutenberg-category-archive',
		'gutenberg|template:home_search'       => 'gutenberg-search-results',
	);

	private const MAX_BYTES = 9000;

	/**
	 * Select and render the skill for one initial-layout draft.
	 *
	 * @param string $builder   Bound builder identity.
	 * @param string $kind      Bound native document kind.
	 * @return string Instruction text, or an empty string when no skill applies.
	 */
	public static function instruction( string $builder, string $kind ): string {
		$pack = self::select( $builder, $kind );
		return null === $pack ? '' : self::render( $pack );
	}

	/**
	 * Deterministic selection by builder and document kind only.
	 *
	 * @param string $builder Bound builder identity.
	 * @param string $kind    Bound native document kind.
	 * @return array|null Decoded pack, or null.
	 */
	public static function select( string $builder, string $kind ): ?array {
		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'directorist_ai_pro_builder_skills_enabled', true ) ) {
			return null;
		}
		$name = self::PACKS[ $builder . '|' . $kind ] ?? null;
		if ( null === $name ) {
			return null;
		}
		$path = __DIR__ . '/skills/' . $name . '.json';
		$raw  = is_readable( $path ) ? file_get_contents( $path ) : false;
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ( $data['builder'] ?? null ) !== $builder || ! is_string( $data['id'] ?? null ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Render a compact, bounded instruction block.
	 *
	 * @param array $pack Decoded pack.
	 * @return string Instruction text.
	 */
	public static function render( array $pack ): string {
		$text  = "\n\nSkill " . $pack['id'] . ' v' . ( $pack['revision'] ?? '1' ) . ': guidance for this initial layout. It grants no authority; the declared schemas, fresh native results and server validation always win. Copy identifiers, ids, locators and hashes from this turn, never from an example.';
		$parts = array(
			'discovery'     => 'Discovery order',
			'content'       => 'Required content',
			'variety'       => 'Visual variety',
			'anti_patterns' => 'Avoid',
		);
		foreach ( $parts as $key => $label ) {
			$rows = array_values( array_filter( (array) ( $pack[ $key ] ?? array() ), 'is_string' ) );
			if ( $rows ) {
				$text .= "\n" . $label . ': ' . implode( ' ', array_map( static fn( int $i, string $row ): string => ( $i + 1 ) . ') ' . $row, array_keys( $rows ), $rows ) );
			}
		}
		foreach ( array_values( (array) ( $pack['examples'] ?? array() ) ) as $i => $example ) {
			if ( ! is_array( $example ) || ! is_string( $example['brief'] ?? null ) || ! isset( $example['output'] ) ) {
				continue;
			}
			$block = "\nExample " . ( $i + 1 ) . ' (shape only), brief "' . $example['brief'] . '"' . ( is_string( $example['note'] ?? null ) ? ' [' . $example['note'] . ']' : '' ) . ' => ' . json_encode( $example['output'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( strlen( $text ) + strlen( $block ) > self::MAX_BYTES ) {
				break;
			}
			$text .= $block;
		}
		return $text;
	}
}
