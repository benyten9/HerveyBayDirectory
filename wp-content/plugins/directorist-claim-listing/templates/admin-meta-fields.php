<?php
// Exit if accessed directly
if (!defined('ABSPATH')) exit;
$post_meta = get_post_meta($post->ID) ? get_post_meta($post->ID) : '';
$post_id = $post->ID;
$claimed_listing = get_post_meta($post->ID, '_claimed_listing', true);
$claimer_phone = get_post_meta($post->ID, '_claimer_phone', true);
$woo_order = false;
if ( function_exists( 'wc_get_order' ) && 'woocommerce' === get_post_meta( $post_id, '_dcl_plan_provider', true ) ) {
    $woo_order_id = (int) ( get_post_meta( $post_id, '_dcl_woo_entitlement_order', true ) ?: get_post_meta( $post_id, '_dcl_woo_order_id', true ) );
    $woo_order = $woo_order_id ? wc_get_order( $woo_order_id ) : false;
}
?>
<table class="atbdp-input widefat" id="atbdp-field-details">

    <tbody>
    <tr class="field-type">
        <td class="label">
            <label for="dcl_select_listing"
                   class="widefat"><?php _e('Select Listing for Claim', 'directorist-claim-listing'); ?></label>
        </td>
        <td class="field_lable">
            <select id="dcl_select_listing" disabled name="claimed_listing" class="atbdp-radio-list radio horizontal">
                <?php

                echo '<option>' . __("-Select a Listing-", 'directorist-claim-listing') . '</option>';
                $args = array(
                    'post_type'         => ATBDP_POST_TYPE,
                    'post_status'       => 'any',
                    'posts_per_page'    => -1,
                    'fields'            => 'ids',
                );
                $listings = new WP_Query($args);
                if ($listings->have_posts()) {
                    foreach ( $listings->posts as $post ) {
                        printf('<option value="%s" %s>%s</option>', $post, selected($post, $claimed_listing), get_the_title( $post ) );
                    }
                }
                ?>
            </select>
        </td>
    </tr>

    <tr class="field-type">
        <td class="label">
            <label for="dcl_listing_claimer"
                   class="widefat"><?php _e('Claimed by', 'directorist-claim-listing'); ?></label>
        </td>
        <td class="field_lable">
            <select id="dcl_listing_claimer" disabled name="listing_claimer" class="atbdp-radio-list radio horizontal">
                <?php
                $current_author = isset($post_meta['_listing_claimer']) ? esc_attr($post_meta['_listing_claimer'][0]) : '';
                $users = get_users();
                echo '<option>' . __("-Select user-", 'directorist-claim-listing') . '</option>';
                foreach ($users as $user_id) {
                    printf('<option value="%s" %s>%s</option>', $user_id->ID, selected($user_id->ID, $current_author), $user_id->display_name);
                } ?>
            </select>
        </td>
    </tr>

    <tr class="field-type">
        <td class="label">
            <label for="dcl_claim_status" class="widefat"><?php _e('Status', 'directorist-claim-listing'); ?></label>
        </td>
        <td class="field_lable">
            <select id="dcl_claim_status" name="claim_status" class="atbdp-radio-list radio horizontal">
                <?php
                $current_status = isset($post_meta['_claim_status']) ? esc_attr($post_meta['_claim_status'][0]) : '';
                $status = dcl_claim_status();
                foreach ($status as $key => $value) {
                    printf('<option value="%s" %s>%s</option>', $key, selected($key, $current_status), $value);
                } ?>
            </select>
        </td>
    </tr>

    <?php if ( $woo_order ) : ?>
        <tr>
            <td class="label"><?php esc_html_e( 'WooCommerce order', 'directorist-claim-listing' ); ?></td>
            <td>
                <a href="<?php echo esc_url( $woo_order->get_edit_order_url() ); ?>"><?php echo esc_html( '#' . $woo_order->get_order_number() ); ?></a>
                <?php echo esc_html( wc_get_order_status_name( $woo_order->get_status() ) ); ?>
            </td>
        </tr>
    <?php endif; ?>

    <tr class="field-instructions">
        <td class="label">
            <label for="dcl_claimer_details"><?php _e('Claimer Details', 'directorist-claim-listing'); ?></label>
        </td>
        <td>
            <textarea id="dcl_claimer_details" class="textarea" readonly name="claimer_details" rows="6"
                      cols="64"><?php if (isset($post_meta['_claimer_details'])) echo esc_textarea($post_meta['_claimer_details'][0]); ?></textarea>
        </td>
    </tr>


    <tr class="field-instructions">
        <td class="label">
            <label for="dcl_claimer_phone"><?php _e('Claimer Phone', 'directorist-claim-listing'); ?></label>
        </td>

        <td>
            <input id="dcl_claimer_phone" type="tel" readonly
                   value="<?php echo !empty($claimer_phone) ? esc_attr($claimer_phone) : ''; ?>" name="claimer_phone">
        </td>
    </tr>
    <tr>
        <td class="label"><label for="dcl-review-reason"><?php esc_html_e( 'Review outcome', 'directorist-claim-listing' ); ?></label></td>
        <td><textarea id="dcl-review-reason" name="dcl_review_reason" maxlength="2000" rows="3"><?php echo esc_textarea( get_post_meta( $post_id, '_dcl_review_reason', true ) ); ?></textarea></td>
    </tr>
    </tbody>
</table>
