<?php
/**
 * Plan selector partial for claim listing forms.
 *
 * Expects: $listing_id (int)
 *
 * @since 2.6.0
 */

defined( 'ABSPATH' ) || exit;

if ( 'pricing_plan' !== DCL_Claim_Service::mode( $listing_id ) ) {
    return;
}

$woo_plans = DCL_Claim_WooCommerce::active();

if ( ! $woo_plans && ! is_pricing_plans_active() ) {
    return;
}

$directory_type_id = $woo_plans ? (int) directorist_get_listings_directory_type( $listing_id ) : (int) get_post_meta( $listing_id, '_directory_type', true );

if ( ! $directory_type_id ) {
    return;
}

$plans = $woo_plans ? DCL_Claim_WooCommerce::plans( $directory_type_id ) : directorist_pricing_plan_repository()->get_by_directory_type( $directory_type_id );

if ( empty( $plans ) ) {
    return;
}

$user_id = get_current_user_id();
?>
<label for="directorist-claimer_plan"><?php esc_html_e( 'Select Plan', 'directorist-claim-listing' ); ?></label>
<select name="claimer_plan" id="directorist-claimer_plan" required>
    <option value=""><?php esc_html_e( 'Select Plan', 'directorist-claim-listing' ); ?></option>
    <?php foreach ( $plans as $plan ) :
        $plan_id = $woo_plans ? $plan->get_id() : $plan->id;
        $title   = $woo_plans ? $plan->get_name() : $plan->title;
        $is_active = ! $woo_plans && ! empty( $plan->is_active ) && \DirectoristPricingPlan\App\Enums\Plan\Type::PACKAGE === ( $plan->type ?? \DirectoristPricingPlan\App\Enums\Plan\Type::PACKAGE );
    ?>
        <option <?php echo $is_active ? 'class="directorist__active-plan"' : ''; ?> value="<?php echo esc_attr( $plan_id ); ?>">
            <?php echo esc_html( $title ); ?>
            <?php if ( $is_active ) : ?>
                <?php echo esc_html__( '- Active', 'directorist-claim-listing' ); ?>
            <?php endif; ?>
        </option>
    <?php endforeach; ?>
</select>
<?php if ( ! $woo_plans ) : ?>
    <div id="directorist__plan-allowances" data-author_id="<?php echo esc_attr( $user_id ); ?>"></div>
<?php endif; ?>
<?php if ( ( ! $woo_plans || get_directorist_option( 'pricing_plans' ) ) && class_exists( 'ATBDP_Permalink' ) && method_exists( 'ATBDP_Permalink', 'get_fee_plan_page_link' ) ) :
    $details_url = ATBDP_Permalink::get_fee_plan_page_link();
    if ( $woo_plans ) {
        $details_url = add_query_arg( 'directory_type', $directory_type_id, $details_url );
    }
    ?>
    <a target="_blank" href="<?php echo esc_url( $details_url ); ?>" class="directorist__plans">
        <?php esc_html_e( 'Show plan details', 'directorist-claim-listing' ); ?>
    </a>
<?php endif; ?>
