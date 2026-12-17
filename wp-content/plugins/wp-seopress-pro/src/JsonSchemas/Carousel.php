<?php

namespace SEOPressPro\JsonSchemas;

defined( 'ABSPATH' ) || exit;

use SEOPress\Models\GetJsonData;
use SEOPressPro\Models\JsonSchemaValue;
use SEOPressPro\Helpers\Schemas\Carousel as Carousel_Data;

/**
 * Carousel (ItemList) schema.
 *
 * @since 10.5.0
 */
class Carousel extends JsonSchemaValue implements GetJsonData {
	const NAME = 'carousel';

	protected function getName() {
		return self::NAME;
	}

	public function getJsonData( $context = null ) {
		$manual = $this->getCurrentSchemaManual( $context );
		$values = $this->getVariablesByKeysAndData( Carousel_Data::meta_keys(), (array) $manual );

		return Carousel_Data::build( $values );
	}

	/**
	 * Read the items, which dynamic tags have now resolved.
	 *
	 * @param array $data The schema.
	 *
	 * @return array|null Null when the list is too short: nothing gets printed.
	 */
	public function cleanValues( $data ) {
		$data = Carousel_Data::normalize( $data );

		if ( null === $data ) {
			return null;
		}

		return parent::cleanValues( apply_filters( 'seopress_pro_get_json_data_carousel', $data ) );
	}
}
