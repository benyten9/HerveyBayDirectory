<?php

namespace SEOPressPro\JsonSchemas;

defined( 'ABSPATH' ) || exit;

use SEOPress\Models\GetJsonData;
use SEOPressPro\Models\JsonSchemaValue;
use SEOPressPro\Helpers\Schemas\Movie as Movie_Data;

/**
 * Movie schema.
 *
 * @since 10.5.0
 */
class Movie extends JsonSchemaValue implements GetJsonData {
	const NAME = 'movie';

	protected function getName() {
		return self::NAME;
	}

	public function getJsonData( $context = null ) {
		$manual = $this->getCurrentSchemaManual( $context );
		$values = $this->getVariablesByKeysAndData( Movie_Data::meta_keys(), (array) $manual );

		return Movie_Data::build( $values );
	}

	/**
	 * Check the values, which dynamic tags have now resolved.
	 *
	 * @param array $data The schema.
	 *
	 * @return array|null Null without a title: nothing gets printed, as with
	 *                    the automatic schema.
	 */
	public function cleanValues( $data ) {
		$data = Movie_Data::normalize( $data );

		if ( empty( $data['name'] ) ) {
			return null;
		}

		return parent::cleanValues( apply_filters( 'seopress_pro_get_json_data_movie', $data ) );
	}
}
