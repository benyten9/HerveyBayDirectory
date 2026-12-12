<?php
/**
 * @author  wpWax
 * @since   6.6
 * @version 7.3.1
 */

if ( ! defined( 'ABSPATH' ) ) exit;

$urls = ATBDP_Guest_Listing_Media::file_field_urls( $value, $data['listing_id'] ?? 0, $data['field_key'] ?? '' );
?>

<div class="directorist-single-info directorist-single-info-file">

    <div class="directorist-single-info__label">
        <span class="directorist-single-info__label-icon"><?php directorist_icon( $icon );?></span>
        <span class="directorist-single-info__label__text"><?php echo esc_html( $data['label'] ); ?></span>
    </div>

    <div class="directorist-single-info__value">
        <?php foreach ( $urls as $url ) : ?>
            <a href="<?php echo esc_url( $url ); ?>" target="_blank" download><?php echo esc_html( wp_basename( $url ) ); ?></a>
        <?php endforeach; ?>
    </div>

</div>
