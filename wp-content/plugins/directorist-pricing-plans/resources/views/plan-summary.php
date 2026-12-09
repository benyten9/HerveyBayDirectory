<?php

defined( "ABSPATH" ) || exit;

/**
 * @var \DirectoristPricingPlan\App\DTO\Plan\DTO         $plan
 * @var \stdClass                                        $plan_data
 * @var float                                            $subtotal
 * @var float                                            $tax_amount
 * @var \DirectoristPricingPlan\App\DTO\Proration\Result $proration_result
 * @var array                                           $upgrade_choices
 * @var \WP_REST_Request                                 $request
 */

$is_recurring = directorist_plan_has_subscription( $plan_data );
$expiry_value = null;

if ( 
    null !== $proration_result->get_extending_days() ||
    $proration_result->get_override_period_end() || 
    $proration_result->get_adjusted_price() !== (float) $plan->get_price()
) {
    $is_recurring = false;
}

if ( ! empty( $proration_result ) && $proration_result->get_override_period_end() ) {
    // Proration-adjusted expiry date takes priority.
    $expiry_value = $proration_result->get_override_period_end()->format( get_option( 'date_format' ) );
} elseif ( ! empty( $proration_result ) && null !== $proration_result->get_extending_days() ) {
    $_expiry_str = directorist_get_expiry_date( $plan->get_interval_count(), $plan->get_interval_type(), $proration_result->get_extending_days() );
    if ( $_expiry_str ) {
        $expiry_value = date_i18n( get_option( 'date_format' ), strtotime( $_expiry_str ) );
    }
} elseif ( 'lifetime' === $plan->get_interval_type() ) {
    $expiry_value = __( 'Never Expires', 'directorist-pricing-plans' );
} else {
    $_expiry_str = directorist_get_expiry_date( $plan->get_interval_count(), $plan->get_interval_type() );
    if ( $_expiry_str ) {
        $expiry_value = date_i18n( get_option( 'date_format' ), strtotime( $_expiry_str ) );
    }
}

$first_renewal_label = __( 'First renewal', 'directorist-pricing-plans' );
$expiry_label        = __( 'Expires on', 'directorist-pricing-plans' );
$expiry_rows         = [];
$selected_gateway    = null;

if ( ! empty( $upgrade_choices ) ) {
    $default_gateway  = get_directorist_option( 'default_gateway', 'bank_transfer' );
    $selected_gateway = isset( $upgrade_choices[$default_gateway] ) ? $default_gateway : array_key_first( $upgrade_choices );
    $is_recurring     = ! empty( $upgrade_choices[$selected_gateway]['renewal'] );
    $renewal          = directorist_get_expiry_date( $plan->get_interval_count(), $plan->get_interval_type() );
    $renewal_value    = $renewal ? date_i18n( get_option( 'date_format' ), strtotime( $renewal ) ) : null;

    foreach ( $upgrade_choices as $gateway => $quote ) {
        $recurring = ! empty( $quote['renewal'] );
        $value     = $recurring ? $renewal_value : $expiry_value;
        if ( $value ) {
            $expiry_rows[] = [ $recurring ? $first_renewal_label : $expiry_label, $value, $gateway ];
        }
    }
} elseif ( $expiry_value ) {
    $expiry_rows[] = [ $is_recurring ? $first_renewal_label : $expiry_label, $expiry_value, null ];
}

$trial_end_value = null;

if ( isset( $trial_end_at ) ) {
    $trial_end_value = date_i18n( get_option( 'date_format' ), strtotime( $trial_end_at ) );
}
?>
<input type="hidden" name="plan_id" value="<?php echo esc_attr( $plan->get_id() ); ?>">
<input type="hidden" name="is_recurring" value="<?php echo esc_attr( $is_recurring ? 1 : 0 ); ?>">
<tr>
    <td colspan="2">
        <span class="directorist-summery-label">
            <?php echo esc_html( $plan->get_title() ); ?>
        </span>
    </td>
    <td class="directorist-text-right">
        <div class="directorist-summery-amount">
            <?php echo wp_kses_post( directorist_price( $plan->get_price() ) ); ?>
        </div>
    </td>
</tr>

<?php if ( $trial_end_value ): ?>
<?php $trial_duration_label = sprintf( ' ( %d %s )', $plan->get_trial_interval_count(), ( $plan->get_trial_interval_type() . ( $plan->get_trial_interval_count() > 1 ? 's' : '' ) ) ); ?>
<tr>
    <td colspan="2">
        <span class="directorist-summery-label">
            <?php echo esc_html__( 'Trial ends on', 'directorist-pricing-plans' ) . $trial_duration_label; ?>
        </span>
    </td>
    <td class="directorist-text-right">
        <div class="directorist-summery-amount">
            <?php echo esc_html( $trial_end_value ); ?>
        </div>
    </td>
</tr>

<?php else : ?>
    <?php foreach ( $expiry_rows as [ $label, $date, $gateway ] ) : ?>
        <tr <?php if ( null !== $gateway ) : ?>data-checkout-gateway="<?php echo esc_attr( $gateway ); ?>" <?php echo $gateway === $selected_gateway ? '' : 'hidden'; ?><?php endif; ?>>
            <td colspan="2">
                <span class="directorist-summery-label"><?php echo esc_html( $label ); ?></span>
            </td>
            <td class="directorist-text-right">
                <div class="directorist-summery-amount"><?php echo esc_html( $date ); ?></div>
            </td>
        </tr>
    <?php endforeach; ?>
<?php endif; ?>

<?php directorist_template_render( 'checkout/checkout-order-sub-total', [ 'sub_total' => $subtotal ] ) ?>
<?php directorist_template_render( 'checkout/checkout-order-tax', [ 'rate' => $plan->get_tax_rate(), 'type' => $plan->get_tax_type(), 'amount' => $tax_amount ] ) ?>
