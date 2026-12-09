<?php

defined( 'ABSPATH' ) || exit;

$count        = count( $orders );
$order        = $orders[0];
$single_order = 1 === $count;
$title_id     = wp_unique_id( 'directorist-pending-orders-title-' );
$select_id    = wp_unique_id( 'directorist-pending-orders-select-' );
?>

<div class="directorist-col-md-12">
    <section class="directorist-pending-orders" data-pending-orders aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
        <header class="directorist-pending-orders__header">
            <span class="directorist-pending-orders__icon" aria-hidden="true"><?php directorist_icon( 'las la-clock' ); ?></span>
            <div>
                <h2 id="<?php echo esc_attr( $title_id ); ?>">
                    <?php
                    printf(
                        /* translators: %s: Number of pending orders. */
                        esc_html( _n( 'You have a pending order', 'You have %s pending orders', $count, 'directorist-pricing-plans' ) ),
                        esc_html( number_format_i18n( $count ) )
                    );
                    ?>
                </h2>
                <p>
                    <?php
                    echo esc_html( $single_order
                        ? __( 'Complete payment for this order before submitting a listing.', 'directorist-pricing-plans' )
                        : __( 'Select the order you want to pay before submitting a listing.', 'directorist-pricing-plans' ) );
                    ?>
                </p>
            </div>
        </header>

        <?php if ( $single_order ) : ?>
            <dl class="directorist-pending-orders__details">
                <div>
                    <dt><?php esc_html_e( 'Order ID', 'directorist-pricing-plans' ); ?></dt>
                    <dd>#<?php echo esc_html( $order['id'] ); ?></dd>
                </div>
                <div>
                    <dt><?php esc_html_e( 'Order type', 'directorist-pricing-plans' ); ?></dt>
                    <dd><?php echo esc_html( $order['type'] ); ?></dd>
                </div>
                <div>
                    <dt><?php esc_html_e( 'Plan name', 'directorist-pricing-plans' ); ?></dt>
                    <dd><?php echo esc_html( $order['plan'] ); ?></dd>
                </div>
                <div>
                    <dt><?php esc_html_e( 'Amount', 'directorist-pricing-plans' ); ?></dt>
                    <dd><?php echo esc_html( $order['amount'] ); ?> <small><?php echo esc_html( $order['currency'] ); ?></small></dd>
                </div>
            </dl>
        <?php else : ?>
            <div class="directorist-pending-orders__selection">
                <label for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Choose an order', 'directorist-pricing-plans' ); ?></label>
                <select id="<?php echo esc_attr( $select_id ); ?>" data-pending-order-select>
                    <option value=""><?php esc_html_e( 'Select a pending order', 'directorist-pricing-plans' ); ?></option>
                    <?php foreach ( $orders as $order_option ) : ?>
                        <option value="<?php echo esc_url( $order_option['url'] ); ?>">
                            <?php
                            printf(
                                /* translators: 1: Order ID, 2: Order type, 3: Plan name, 4: Order amount, 5: Currency code. */
                                esc_html__( '#%1$d · %2$s · %3$s · %4$s %5$s', 'directorist-pricing-plans' ),
                                (int) $order_option['id'],
                                esc_html( $order_option['type'] ),
                                esc_html( $order_option['plan'] ),
                                esc_html( $order_option['amount'] ),
                                esc_html( $order_option['currency'] )
                            );
                            ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <footer class="directorist-pending-orders__footer">
            <p>
                <?php if ( ! $single_order ) : ?>
                    <span data-pending-order-prompt><?php esc_html_e( 'Select an order to continue to checkout.', 'directorist-pricing-plans' ); ?></span>
                <?php endif; ?>
                <span data-pending-order-review <?php echo $single_order ? '' : 'hidden'; ?>>
                    <?php esc_html_e( 'You’ll review this order at checkout.', 'directorist-pricing-plans' ); ?>
                </span>
            </p>
            <div class="directorist-pending-orders__actions">
                <a class="directorist-pending-orders__history" href="<?php echo esc_url( $history_url ); ?>">
                    <?php esc_html_e( 'View Order History', 'directorist-pricing-plans' ); ?>
                </a>
                <?php if ( $single_order ) : ?>
                    <a class="directorist-pending-orders__pay" href="<?php echo esc_url( $order['url'] ); ?>">
                        <?php esc_html_e( 'Pay Now', 'directorist-pricing-plans' ); ?>
                        <span aria-hidden="true"><?php directorist_icon( 'las la-arrow-right' ); ?></span>
                    </a>
                <?php else : ?>
                    <button class="directorist-pending-orders__pay" type="button" data-pending-order-pay disabled>
                        <?php esc_html_e( 'Pay Now', 'directorist-pricing-plans' ); ?>
                        <span aria-hidden="true"><?php directorist_icon( 'las la-arrow-right' ); ?></span>
                    </button>
                <?php endif; ?>
            </div>
        </footer>
    </section>
</div>
