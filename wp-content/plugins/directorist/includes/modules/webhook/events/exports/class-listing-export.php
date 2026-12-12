<?php
/** Canonical listing snapshot and its selectable builder fields. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events\Exports;

use Directorist\Modules\Webhook\Events\Event_Registry;

defined( 'ABSPATH' ) || exit();

final class Listing_Export {
    private Directory_Fields $builder;

    public function __construct() {
        $this->builder = new Directory_Fields();
    }

    public static function fields(): array {
        return [
            'id' => 'integer',
            'title' => 'string',
            'url' => 'string',
            'slug' => 'string',
            'content' => 'string',
            'excerpt' => 'string',
            'author_id' => 'integer',
            'directory_id' => 'integer',
            'directory_type_slug' => 'string',
            'directory_name' => 'string',
            'status' => 'string',
            'listing_status' => 'string',
            'created_at' => 'string',
            'updated_at' => 'string',
            'is_featured' => 'boolean',
            'latitude' => 'number',
            'longitude' => 'number',
            'categories' => 'array',
            'locations' => 'array',
            'tags' => 'array',
            'thumbnails' => 'array',
            'custom_fields' => 'object',
        ];
    }

    /** Only management requests enumerate all directories. */
    public function catalogue(): array {
        return $this->builder->catalogue( Event_Registry::describe( self::fields() ) );
    }

    public static function sample(): array {
        return [
            'id' => 123,
            'title' => 'Example listing',
            'url' => 'https://example.com/listing/example-listing/',
            'slug' => 'example-listing',
            'content' => 'Example listing content.',
            'excerpt' => '',
            'author_id' => 1,
            'directory_id' => 12,
            'directory_type_slug' => 'example-directory',
            'directory_name' => 'Example directory',
            'status' => 'publish',
            'listing_status' => 'post_status',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
            'is_featured' => false,
            'latitude' => null,
            'longitude' => null,
            'categories' => [],
            'locations' => [],
            'tags' => [],
            'thumbnails' => [],
            'custom_fields' => [],
        ];
    }

    public function snapshot( \WP_Post $post, int $directory_id ): array {
        $id = (int) $post->ID;
        $directory = $directory_id ? get_term( $directory_id, 'atbdp_listing_types' ) : null;
        $latitude = get_post_meta( $id, '_manual_lat', true );
        $longitude = get_post_meta( $id, '_manual_lng', true );
        $listing = [
            'id' => $id,
            'title' => (string) $post->post_title,
            'url' => (string) get_permalink( $id ),
            'slug' => (string) $post->post_name,
            'content' => (string) $post->post_content,
            'excerpt' => (string) $post->post_excerpt,
            'author_id' => (int) $post->post_author,
            'directory_id' => $directory_id ?: null,
            'directory_type_slug' => $directory && ! is_wp_error( $directory ) ? (string) $directory->slug : null,
            'directory_name' => $directory && ! is_wp_error( $directory ) ? (string) $directory->name : null,
            'status' => (string) $post->post_status,
            'listing_status' => (string) get_post_meta( $id, '_listing_status', true ),
            'created_at' => (string) $post->post_date_gmt,
            'updated_at' => (string) $post->post_modified_gmt,
            'is_featured' => filter_var( get_post_meta( $id, '_featured', true ), FILTER_VALIDATE_BOOLEAN ),
            'latitude' => is_numeric( $latitude ) ? (float) $latitude : null,
            'longitude' => is_numeric( $longitude ) ? (float) $longitude : null,
            'thumbnails' => $this->thumbnails( $id ),
        ];
        foreach ( ['category' => 'categories', 'location' => 'locations', 'tags' => 'tags'] as $taxonomy => $key ) {
            $terms = wp_get_object_terms( $id, 'at_biz_dir-' . $taxonomy, ['orderby' => 'term_id'] );
            $listing[$key] = is_wp_error( $terms ) ? [] : array_map(
                static function ( \WP_Term $term ): array {
                    return [ 'id' => (int) $term->term_id, 'name' => (string) $term->name, 'slug' => (string) $term->slug ];
                }, $terms
            );
        }
        return $this->builder->capture( $id, $directory_id, $listing );
    }

    private function thumbnails( int $id ): array {
        $primary = (int) get_post_thumbnail_id( $id );
        if ( ! $primary ) {
            $preview = get_post_meta( $id, '_listing_prv_img', true );
            $primary = is_numeric( $preview ) ? (int) $preview : 0;
        }
        $gallery = get_post_meta( $id, '_listing_img', true );
        $ids = array_unique( array_filter( array_merge( [$primary], is_array( $gallery ) ? array_map( 'absint', $gallery ) : [] ) ) );
        $thumbnails = [];
        foreach ( $ids as $attachment_id ) {
            $image = wp_get_attachment_image_src( $attachment_id, 'full' );
            if ( ! $image ) {
                continue;
            }
            $thumbnails[] = [
                'id' => (int) $attachment_id,
                'url' => (string) $image[0],
                'alt' => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
                'width' => (int) $image[1],
                'height' => (int) $image[2],
            ];
        }
        return $thumbnails;
    }
}
