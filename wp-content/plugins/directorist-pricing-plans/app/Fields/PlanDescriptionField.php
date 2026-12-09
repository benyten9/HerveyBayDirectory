<?php

namespace DirectoristPricingPlan\App\Fields;

defined( 'ABSPATH' ) || exit;

use Directorist\Fields\Description_Field;

class PlanDescriptionField extends Description_Field {
    public const TYPE = 'pricing_plan_description';

    public $type = self::TYPE;

    public function validate( $posted_data ) {
        if ( empty( $this->directorist_plan_count_description_text ) ) {
            return parent::validate( $posted_data );
        }

        $value = $this->get_value( $posted_data );
        $text  = is_string( $value ) ? $this->get_visible_text( $this->sanitize( $posted_data ) ) : null;

        if ( null === $text ) {
            $this->add_error( __( 'Invalid description.', 'directorist-pricing-plans' ) );

            return false;
        }

        $limit = (int) $this->max;

        // JavaScript counts supplementary Unicode characters as two UTF-16 code units.
        $length = preg_match_all( '/./us', $text ) + preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );

        if ( $length > $limit ) {
            $this->add_error(
                sprintf(
                    /* translators: %1$s: Maximum description length. */
                    _n( 'Only %1$s character is allowed.', 'Only %1$s characters are allowed.', $limit, 'directorist-pricing-plans' ),
                    $limit
                )
            );

            return false;
        }

        return true;
    }

    private function get_visible_text( string $html ): ?string {
        // Keep the whitespace that the editor displays inside preformatted blocks.
        $html = preg_replace_callback(
            '~(<pre\b[^>]*>)(?:\r\n|[\r\n])?(.*?)(</pre>)~is',
            static function ( array $matches ): string {
                $content = str_replace( [ "\r\n", "\r" ], "\n", $matches[2] );
                $content = strtr( $content, [ ' ' => '&#32;', "\t" => '&#9;', "\n" => '&#10;' ] );

                return $matches[1] . $content . $matches[3];
            },
            $html
        );
        $html = preg_replace( '/[\t\n\f\r ]+/', ' ', $html );

        // Paragraphs and other block elements contribute line breaks to the editor's visible text.
        $html = preg_replace( '~</?p\b[^>]*>~i', "\x1E", $html );
        $html = preg_replace( '~</?(?:address|blockquote|div|dl|dt|dd|h[1-6]|li|ol|ul|pre|table|tr)\b[^>]*>~i', "\x1F", $html );
        $html = preg_replace( '~<br\b[^>]*>~i', "\n", $html );

        // Spaces on either side of inline markup become adjacent in the rendered text.
        $text = preg_replace( '/ +/', ' ', wp_strip_all_tags( $html ) );
        $text = preg_replace_callback(
            '/ *(?:[\x1E\x1F] *)+/',
            static function ( array $matches ): string {
                return false === strpos( $matches[0], "\x1E" ) ? "\n" : "\n\n";
            },
            $text
        );
        $text = preg_replace( '/ *\n */', "\n", $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

        return preg_replace( '/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $text );
    }
}
