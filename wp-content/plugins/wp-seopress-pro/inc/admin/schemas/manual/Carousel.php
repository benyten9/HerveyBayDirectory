<?php

defined( 'ABSPATH' ) || exit;

/**
 * The Carousel fields of the classic manual metabox.
 *
 * The pages listed come first, then one section per movie row, closed unless
 * the row holds a value.
 *
 * @since 10.5.0
 *
 * @param array $data       The stored schema.
 * @param mixed $key_schema The row of the schema.
 */
function seopress_get_schema_metaboxe_carousel( $data, $key_schema = 0 ) {
	$sections = array( 0 => array() );
	foreach ( \SEOPressPro\Helpers\Schemas\Carousel::fields() as $key => $field ) {
		$row                      = preg_match( '/^movie_(\d+)_/', $key, $matches ) ? (int) $matches[1] : 0;
		$sections[ $row ][ $key ] = $field;
	}
	?>
	<div class="wrap-rich-snippets-item wrap-rich-snippets-carousel">
	<?php
	foreach ( $sections as $row => $fields ) :
		$filled = false;
		foreach ( array_keys( $fields ) as $key ) {
			$meta_key = \SEOPressPro\Helpers\Schemas\Carousel::PREFIX . $key;
			if ( isset( $data[ $meta_key ] ) && '' !== (string) $data[ $meta_key ] ) {
				$filled = true;
			}
		}
		if ( $row ) :
			?>
		<details class="seopress-carousel-movie"<?php echo $filled ? ' open' : ''; ?>>
			<summary>
				<?php
				/* translators: %d: movie row number, from 1 to 10 */
				echo esc_html( sprintf( __( 'Movie %d', 'wp-seopress-pro' ), $row ) );
				?>
			</summary>
			<?php
		endif;
		foreach ( $fields as $key => $field ) :
			$meta_key = \SEOPressPro\Helpers\Schemas\Carousel::PREFIX . $key;
			$id       = 'seopress-carousel-' . $key_schema . '-' . $key;
			?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
			<input type="text" id="<?php echo esc_attr( $id ); ?>" name="seopress_pro_rich_snippets_data[<?php echo esc_attr( $key_schema ); ?>][<?php echo esc_attr( ltrim( $meta_key, '_' ) ); ?>]" value="<?php echo esc_attr( isset( $data[ $meta_key ] ) ? $data[ $meta_key ] : '' ); ?>" />
			<span class="description"><?php echo esc_html( $field['description'] ); ?></span>
		</p>
			<?php
		endforeach;
		if ( $row ) :
			?>
		</details>
			<?php
		endif;
	endforeach;
	?>
	</div>
	<?php
}
