<?php

namespace SEOPressPro\Services\Forms\Schemas;

defined( 'ABSPATH' ) || exit;

use SEOPressPro\Core\FormApi;
use SEOPressPro\Helpers\Schemas\Carousel;

/**
 * The Carousel fields of the manual schema form.
 *
 * @since 10.5.0
 */
class FormSchemaCarousel extends FormApi {
	protected function getDetails( $post_id = null ) {
		return array_map(
			static function ( $key ) {
				return array( 'key' => $key );
			},
			array_values( Carousel::meta_keys() )
		);
	}

	protected function getLabelByField( $field ) {
		$fields = Carousel::fields();
		return $fields[ substr( $field, strlen( Carousel::PREFIX ) ) ]['label'];
	}

	protected function getDescriptionByField( $field ) {
		$fields = Carousel::fields();
		return $fields[ substr( $field, strlen( Carousel::PREFIX ) ) ]['description'];
	}
}
