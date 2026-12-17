<?php

namespace SEOPressPro\Services\Forms\Schemas;

defined( 'ABSPATH' ) || exit;

use SEOPressPro\Core\FormApi;
use SEOPressPro\Helpers\Schemas\Movie;

/**
 * The Movie fields of the manual schema form.
 *
 * @since 10.5.0
 */
class FormSchemaMovie extends FormApi {
	protected function getDetails( $post_id = null ) {
		return array_map(
			static function ( $key ) {
				return array( 'key' => $key );
			},
			array_values( Movie::meta_keys() )
		);
	}

	protected function getLabelByField( $field ) {
		$fields = Movie::fields();
		return $fields[ substr( $field, strlen( Movie::PREFIX ) ) ]['label'];
	}

	protected function getDescriptionByField( $field ) {
		$fields = Movie::fields();
		return $fields[ substr( $field, strlen( Movie::PREFIX ) ) ]['description'];
	}
}
