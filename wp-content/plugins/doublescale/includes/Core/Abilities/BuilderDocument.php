<?php
/**
 * Wraps plain HTML in the structure the email builder stores.
 *
 * @package DoubleScale\Core
 */

namespace DoubleScale\Core\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * The email builder opens only bodies saved in its own structure: a body that
 * is plain HTML shows as an empty canvas, and saving that canvas would replace
 * the agent's text with nothing. A draft exists to be reviewed in the app, so
 * what an agent writes is wrapped as one section, one column and one text
 * block, exactly the shape the builder itself saves. The sender renders it the
 * same way as any builder email, and the reviewer sees the text in the editor
 * and can change it there.
 */
final class BuilderDocument {

	/**
	 * Wrap HTML in a builder document.
	 *
	 * @since 1.0.0
	 *
	 * @param string $html Cleaned HTML (see {@see SafeHtml::clean()}).
	 * @return string JSON, as stored in a template or step body.
	 */
	public static function from_html( string $html ): string {
		$stamp = (string) round( microtime( true ) * 1000 );

		$document = array(
			'type'  => 'builder',
			'value' => array(
				'sections'       => array(
					array(
						'id'      => 'section-' . $stamp . '-1',
						'columns' => array(
							array(
								'id'     => 'column-' . $stamp . '-2',
								'width'  => 100,
								'blocks' => array(
									array(
										'id'    => 'block-' . $stamp . '-3',
										'type'  => 'text',
										'props' => self::text_props( $html ),
									),
								),
							),
						),
						'layout'  => array(
							'name'  => 'Single Column',
							'width' => array( 100 ),
							'value' => 'single-column',
						),
						'styles'  => array(
							'backgroundColor' => 'transparent',
							'padding'         => '40px 40px 40px 40px',
						),
					),
				),
				'globalSettings' => array(
					'canvasColor'        => '#ffffff',
					'backgroundImage'    => null,
					'backgroundRepeat'   => 'no-repeat',
					'backgroundSize'     => 'cover',
					'backgroundPosition' => 'center',
					'canvasWidth'        => 900,
				),
				'buttonSettings' => array(
					'primary'   => self::button( '#ffffff', '#1e398a', 0, '#1e398a' ),
					'secondary' => self::button( '#1e398a', 'transparent', 1, '#1e398a' ),
					'tertiary'  => self::button( '#1e398a', '#ffffff', 0, 'transparent' ),
				),
				'linkSettings'   => array(
					'font'          => 'Arial, sans-serif',
					'size'          => 16,
					'letterSpacing' => '0px',
					'color'         => '#458DC7',
					'bold'          => false,
					'italic'        => false,
					'underline'     => true,
					'strikethrough' => false,
				),
				'attachments'    => array(),
			),
		);

		return (string) wp_json_encode( $document );
	}

	/**
	 * Props of a text block holding the HTML.
	 *
	 * The same defaults the builder gives a new text block.
	 *
	 * @since 1.0.0
	 *
	 * @param string $html Block content.
	 * @return array<string, mixed>
	 */
	private static function text_props( string $html ): array {
		return array(
			'content'         => $html,
			'hyperlink'       => 'https://',
			'fontSize'        => 16,
			'color'           => '#333',
			'align'           => 'center',
			'fontFamily'      => 'Arial',
			'bold'            => false,
			'italic'          => false,
			'underline'       => false,
			'line-through'    => false,
			'lineHeight'      => '1.5',
			'letterSpacing'   => '0px',
			'borderRadius'    => '0px',
			'borderWidth'     => '0px',
			'linkColor'       => '#333',
			'backgroundColor' => 'transparent',
			'textAlign'       => 'left',
			'textDirection'   => 'ltr',
			'listType'        => 'none',
			'headingStyle'    => 'p',
			'padding'         => array(
				'top'    => 4,
				'right'  => 8,
				'bottom' => 4,
				'left'   => 8,
			),
		);
	}

	/**
	 * One button style, with the builder's defaults.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text_color   Text colour.
	 * @param string $background   Background colour.
	 * @param int    $border_width Border width.
	 * @param string $border_color Border colour.
	 * @return array<string, mixed>
	 */
	private static function button( string $text_color, string $background, int $border_width, string $border_color ): array {
		return array(
			'font'            => 'Arial, sans-serif',
			'size'            => 16,
			'letterSpacing'   => '0px',
			'borderRadius'    => 4,
			'textColor'       => $text_color,
			'backgroundColor' => $background,
			'borderWidth'     => $border_width,
			'borderColor'     => $border_color,
			'padding'         => array(
				'top'    => 6,
				'right'  => 8,
				'bottom' => 6,
				'left'   => 8,
			),
			'bold'            => false,
			'italic'          => false,
			'underline'       => false,
			'strikethrough'   => false,
		);
	}
}
