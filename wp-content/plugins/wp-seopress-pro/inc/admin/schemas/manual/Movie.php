<?php

defined( 'ABSPATH' ) || exit;

/**
 * The Movie fields of the classic manual metabox.
 *
 * @since 10.5.0
 *
 * @param array $data       The stored schema.
 * @param mixed $key_schema The row of the schema.
 */
function seopress_get_schema_metaboxe_movie( $data, $key_schema = 0 ) {
	?>
	<div class="wrap-rich-snippets-item wrap-rich-snippets-movie">
	<?php
	foreach ( \SEOPressPro\Helpers\Schemas\Movie::fields() as $key => $field ) :
		$meta_key = \SEOPressPro\Helpers\Schemas\Movie::PREFIX . $key;
		$id       = 'seopress-movie-' . $key_schema . '-' . $key;
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
			<input type="text" id="<?php echo esc_attr( $id ); ?>" name="seopress_pro_rich_snippets_data[<?php echo esc_attr( $key_schema ); ?>][<?php echo esc_attr( ltrim( $meta_key, '_' ) ); ?>]" value="<?php echo esc_attr( isset( $data[ $meta_key ] ) ? $data[ $meta_key ] : '' ); ?>" />
			<span class="description"><?php echo esc_html( $field['description'] ); ?></span>
		</p>
	<?php endforeach; ?>
	</div>
	<?php
}
