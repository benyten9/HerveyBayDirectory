<?php
/**
 * @author  wpWax
 * @since   6.6
 * @version 8.0
 */

use \Directorist\Helper;

if ( ! defined( 'ABSPATH' ) ) exit;

$action_url = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
$listing_id = ! empty( $p_id ) ? $p_id : '';
$has_sidebar = (bool) $enable_sidebar;
$guest_media = ! $listing_id && ! is_user_logged_in() && directorist_is_guest_submission_enabled();
$guest_limits = $guest_media ? ATBDP_Guest_Listing_Media::form_limits( $form_data ) : [ 'count' => 0, 'total' => 0 ];
$guest_request = $guest_media ? ATBDP_Guest_Listing_Media::request_limits() : [ 'request_count' => 0, 'request_total' => 0 ];

?>
<div class="directorist-add-listing-wrapper directorist-w-100">
    <div class="<?php Helper::directorist_container_fluid(); ?>">
        <?php do_action( 'directorist_before_add_listing_from_frontend' );?>
        <form action="<?php echo esc_url( $action_url ); ?>" method="post" id="directorist-add-listing-form"
            data-directorist-guest-media="<?php echo $guest_media ? '1' : '0'; ?>"
            data-directorist-guest-file-count="<?php echo esc_attr( $guest_limits['count'] ); ?>"
            data-directorist-guest-file-bytes="<?php echo esc_attr( $guest_limits['total'] ); ?>"
            data-directorist-guest-request-count="<?php echo esc_attr( $guest_request['request_count'] ); ?>"
            data-directorist-guest-request-bytes="<?php echo esc_attr( $guest_request['request_total'] ); ?>"
            data-directorist-guest-upload-error="<?php esc_attr_e( 'The listing could not be submitted. Check your selected files and try again.', 'directorist' ); ?>"
            data-directorist-guest-upload-limit-error="<?php esc_attr_e( 'Reduce the number or total size of your selected files and try again.', 'directorist' ); ?>">
            <div class="directorist-add-listing-form">
                <?php ATBDP()->listing->add_listing->show_nonce_field(); ?>
                <input type="hidden" name="add_listing_form" value="1">
                <input type="hidden" name="listing_id" value="<?php echo esc_attr( $listing_id ); ?>">
                <?php if ( $guest_limits['count'] && $guest_limits['total'] ) : ?>
                    <p class="directorist-description">
                        <?php
                        printf(
                            /* translators: 1: maximum number of files, 2: maximum combined upload size. */
                            esc_html( _n( 'Upload up to %1$s file (%2$s total), including gallery images and any custom files.', 'Upload up to %1$s files (%2$s total), including gallery images and any custom files.', $guest_limits['count'], 'directorist' ) ),
                            esc_html( number_format_i18n( $guest_limits['count'] ) ),
                            esc_html( size_format( $guest_limits['total'], 2 ) )
                        );
                        ?>
                    </p>
                <?php endif; ?>
                <div class="multistep-wizard default-add-listing">

                    <?php if ( $has_sidebar ) : ?>
                        <div class="multistep-wizard__nav">
                            <?php
                            foreach ( $form_data as $key => $section ) {
                                $label              = $section['label'] ?? '';
                                $id                 = str_replace( ' ', '-', strtolower( $label ) );
                                $listing_type       = isset( $section['fields']['listing_type'] ) ? $section['fields']['listing_type']['widget_name'] : '';
                                $section['fields']  = array_filter(
                                    $section['fields'], function( $field ) {
                                        return empty( $field['only_for_admin'] );
                                    }
                                );

                                if ( empty( $listing_type ) && ! empty( $section['fields'] ) ) {
                                    printf( '<a href="#add-listing-content-%s" id="add-listing-nav-%s" class="multistep-wizard__nav__btn">%s %s</a>', esc_attr( $id ), esc_attr( $id ), wp_kses_post( isset( $section['icon'] ) ? directorist_icon( $section['icon'], false ) : directorist_icon( 'fas fa-circle', false ) ), esc_html( $section['label'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                }
                            }
                            ?>
                            <a href="#add-listing-last-content" id="add-listing-last-nav" class="multistep-wizard__nav__btn multistep-wizard__nav__btn--finish  add-listing-nav-999"><?php directorist_icon( 'fas fa-check' ); ?><?php esc_html_e( 'Finish', 'directorist' ); ?></a>
                        </div>
                    <?php endif; ?>

                    <div class="multistep-wizard__content">
                        <div class="multistep-wizard__wrapper">
                            <?php
                            if ( ! empty( $is_edit_mode ) || ! empty( $single_directory ) ) {
                                $listing_form->type_hidden_field();
                            }
                            foreach ( $form_data as $section ) {
                                    $listing_form->section_template( $section );
                            }
                            ?>
                            <div id="add-listing-last-content" class="multistep-wizard__single add-listing-content-999">
                                <?php $listing_form->submit_template(); ?>
                            </div>
                        </div>

                        <div class="multistep-wizard__progressbar">
                            <span class="multistep-wizard__progressbar__width"></span>
                        </div>

                        <div class="multistep-wizard__bottom">
                            <a class="directorist-btn multistep-wizard__btn multistep-wizard__btn--prev" disabled="true" aria-label="Return to Back"></a>
                                <?php
                                    directorist_icon( 'fas fa-arrow-left' );
                                    esc_html_e( 'Back', 'directorist' );
                                ?>
                            </a>

                            <div class="multistep-wizard__count">
                                <span class="multistep-wizard__count__current"></span> / <span class="multistep-wizard__count__total"></span>
                            </div>

                            <a type="submit" class="directorist-btn multistep-wizard__btn multistep-wizard__btn--next" aria-label="Go to Next">Save & Next<?php directorist_icon( 'fas fa-arrow-right' ); ?></a>

                            <button type="submit" class="directorist-btn directorist-form-submit__btn multistep-wizard__btn multistep-wizard__btn--save-preview"><?php echo esc_html( $listing_form->submit_label() ); ?></button>

                            <button type="submit" class="directorist-btn directorist-btn-primary directorist-form-submit__btn multistep-wizard__btn multistep-wizard__btn--skip-preview"><?php esc_html_e( 'Skip preview and submit listing', 'directorist' ); ?></button>
                        </div>

                        <?php do_action( 'directorist_before_submit_listing_frontend' ); ?>

                        <div class="default-add-listing-bottom">
                            <button type="submit" class="directorist-btn directorist-btn-primary directorist-form-submit__btn"><?php echo esc_html( $listing_form->submit_label() ); ?></button>
                        </div>

                        <?php do_action( 'directorist_after_submit_listing_frontend' ); ?>

                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<?php Helper::get_template( 'listing-form/quick-login' ); ?>
