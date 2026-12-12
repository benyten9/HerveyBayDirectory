<?php
/** Saved directory-builder fields used by listing exports. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events\Exports;

defined( 'ABSPATH' ) || exit();

final class Directory_Fields {
    /** These presets are already represented by the required listing properties. */
    private const CORE_PRESETS = [
        'title', 'description', 'excerpt', 'listing-type', 'map',
        'category', 'location', 'tag', 'image_upload',
    ];

    public function definitions( int $directory_id ): array {
        $form = get_term_meta( $directory_id, 'submission_form_fields', true );
        return is_array( $form ) && is_array( $form['fields'] ?? null ) ? $form['fields'] : [];
    }

    public function is_custom( array $field ): bool {
        return 'custom' === ( $field['widget_group'] ?? '' );
    }

    public function is_exportable( array $field ): bool {
        $key = $field['field_key'] ?? '';
        return ( is_string( $key ) || is_int( $key ) ) && '' !== (string) $key
            && ! in_array( $key, ['__proto__', 'constructor', 'prototype'], true )
            && ( $this->is_custom( $field ) || ! in_array( $field['widget_name'] ?? '', self::CORE_PRESETS, true ) );
    }

    public static function encode_key( string $key ): string {
        return str_replace( '.', '%2E', rawurlencode( $key ) );
    }

    /** Discover configured field labels without reading any listing values. */
    public function catalogue( array $core ): array {
        $fields = $core;
        $directories = get_terms( ['taxonomy' => 'atbdp_listing_types', 'hide_empty' => false] );
        if ( is_wp_error( $directories ) ) {
            return $fields;
        }
        foreach ( $directories as $directory ) {
            foreach ( $this->definitions( (int) $directory->term_id ) as $field ) {
                if ( ! $this->is_exportable( $field ) ) {
                    continue;
                }
                $custom = $this->is_custom( $field );
                $key = (string) $field['field_key'];
                if ( ! $custom && array_key_exists( $key, $core ) ) {
                    continue;
                }
                $path = ( $custom ? 'custom_fields.' : '' ) . self::encode_key( $key );
                $label = wp_strip_all_tags( (string) ( $field['label'] ?? $key ) );
                $fields[$path] = [
                    'type' => 'value',
                    'label' => $label . ' (' . $directory->name . ')',
                    'group' => $custom ? __( 'Listing Custom Fields', 'directorist' ) : __( 'Listing Preset Fields', 'directorist' ),
                ];
            }
        }
        return $fields;
    }

    public function capture( int $listing_id, int $directory_id, array $listing ): array {
        $listing['custom_fields'] = [];
        foreach ( $this->definitions( $directory_id ) as $field ) {
            if ( ! $this->is_exportable( $field ) ) {
                continue;
            }
            $key = (string) $field['field_key'];
            $custom = $this->is_custom( $field );
            if ( ! $custom && array_key_exists( $key, $listing ) ) {
                continue;
            }
            $value = null;
            if ( ! $custom && 'pricing' === ( $field['widget_name'] ?? '' ) ) {
                $value = [
                    'pricing_type' => (string) get_post_meta( $listing_id, '_atbd_listing_pricing', true ),
                    'price' => (string) get_post_meta( $listing_id, '_price', true ),
                    'price_range' => (string) get_post_meta( $listing_id, '_price_range', true ),
                    'price_unit' => (string) get_post_meta( $listing_id, '_price_unit', true ),
                ];
            } elseif ( metadata_exists( 'post', $listing_id, '_' . $key ) ) {
                $value = get_post_meta( $listing_id, '_' . $key, true );
            } elseif ( metadata_exists( 'post', $listing_id, $key ) ) {
                $value = get_post_meta( $listing_id, $key, true );
            }
            if ( $custom ) {
                $listing['custom_fields'][$key] = self::value( $value );
            } else {
                $listing[$key] = self::value( $value );
            }
        }
        return $listing;
    }

    /**
     * Keep stored JSON-compatible field types, excluding PHP objects and resources.
     *
     * @param mixed $value Stored field value.
     * @return scalar|array|null Exportable field value.
     */
    private static function value( $value, int $depth = 0 ) {
        if ( $depth > 16 || ( ! is_scalar( $value ) && ! is_array( $value ) && null !== $value ) ) {
            return null;
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[$key] = self::value( $item, $depth + 1 );
            }
        }
        return $value;
    }
}
