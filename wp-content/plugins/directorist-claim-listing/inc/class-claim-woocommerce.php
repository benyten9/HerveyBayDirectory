<?php
/** WooCommerce plan selection, claim checkout and package assignment. */
defined( 'ABSPATH' ) || exit;

final class DCL_Claim_WooCommerce {
    private const CART_CLAIM = 'dcl_claim_id';
    private const ORDER_CLAIM = '_dcl_claim_id';
    private const CLAIM_ORDER = '_dcl_woo_order_id';
    private static $touched_orders = [];

    public static function active(): bool {
        return ! is_pricing_plans_active() && class_exists( 'DWPP_Pricing_Plans' )
            && function_exists( 'dwpp_get_pricing_plan_id' ) && class_exists( 'WooCommerce' )
            && get_directorist_option( 'woo_pricing_plans_enable', 1 );
    }

    public static function plans( int $directory_id = 0 ): array {
        $plans = [];
        foreach ( public_plans() as $post ) {
            $plan = self::plan( $post->ID, $directory_id );
            if ( $plan && self::purchase_product( $plan->get_id() ) ) {
                $plans[] = $plan;
            }
        }
        return $plans;
    }

    private static function plan( int $plan_id, int $directory_id = 0 ) {
        $plan = wc_get_product( $plan_id );
        if ( ! $plan || ! $plan->is_type( 'listing_pricing_plans' ) || 'publish' !== $plan->get_status()
            || wc_string_to_bool( $plan->get_meta( '_hide_from_plans' ) )
            || ( $directory_id && $directory_id !== (int) $plan->get_meta( '_assign_to_directory' ) ) ) {
            return null;
        }

        return $plan;
    }

    private static function purchase_product( int $plan_id ): int {
        if ( 'package' === get_post_meta( $plan_id, 'plan_type', true )
            && ! get_post_meta( $plan_id, 'num_regular_unl', true ) && (int) get_post_meta( $plan_id, 'num_regular', true ) <= 0
            && ! get_post_meta( $plan_id, 'num_featured_unl', true ) && (int) get_post_meta( $plan_id, 'num_featured', true ) <= 0 ) {
            return 0;
        }
        $product = wc_get_product( self::purchase_product_id( $plan_id ) );
        return $product && 'publish' === $product->get_status() && $product->is_purchasable()
            && $product->is_in_stock() && $plan_id === dwpp_get_pricing_plan_id( $product->get_id() ) ? $product->get_id() : 0;
    }

    private static function purchase_product_id( int $plan_id ): int {
        return (int) ( directoirst_wc_plan_auto_renewal( $plan_id ) ?: $plan_id );
    }

    public static function payment( int $listing_id, int $user_id, int $plan_id, int $claim_id ): array {
        DCL_Claim_Service::check( self::active(), 'WooCommerce Pricing Plans is unavailable.', 'entitlement_blocked' );
        $directory_id = (int) directorist_get_listings_directory_type( $listing_id );
        $plan = $directory_id && $plan_id ? self::plan( $plan_id, $directory_id ) : null;
        DCL_Claim_Service::check( $plan, 'Select an available WooCommerce pricing plan for this directory.', 'entitlement_blocked' );

        $preferred_featured = (bool) get_post_meta( $listing_id, '_featured', true );
        $order_id = $claim_id ? (int) get_post_meta( $claim_id, self::CLAIM_ORDER, true ) : 0;
        $order = $order_id ? wc_get_order( $order_id ) : null;
        if ( $order ) {
            DCL_Claim_Service::check( (int) $order->get_customer_id() === $user_id && (int) $order->get_meta( self::ORDER_CLAIM ) === $claim_id
                && self::contains_plan( $order, $plan_id ), 'WooCommerce order does not match this claim.', 'entitlement_blocked' );
        }

        $entitlement = $order ? self::entitlement( $order, $plan, $user_id, $preferred_featured ) : null;
        $active_order = $order && ! $order->has_status( [ 'cancelled', 'refunded', 'trash' ] );
        if ( ! $active_order && 'package' === $plan->get_meta( 'plan_type' ) ) {
            $entitlement = self::available_package( $plan, $user_id, $preferred_featured );
        }
        if ( ! $active_order && ! $entitlement ) {
            DCL_Claim_Service::check( self::purchase_product( $plan_id ), 'This WooCommerce plan is unavailable for purchase.', 'entitlement_blocked' );
        }

        return [
            'mode' => 'pricing_plan',
            'provider' => 'woocommerce',
            'plan_id' => $plan_id,
            'order_id' => 0,
            'woo_order_id' => $entitlement['order_id'] ?? ( $active_order ? $order_id : 0 ),
            'verified' => null !== $entitlement,
            'checkout_required' => ! $entitlement && ( ! $active_order || $order->needs_payment() ),
            'checkout_url' => '',
            'featured' => $entitlement['featured'] ?? $preferred_featured,
            'entitlement' => $entitlement,
            'order_status' => $order ? $order->get_status() : '',
        ];
    }

    private static function available_package( WC_Product $plan, int $user_id, bool $preferred_featured ): ?array {
        $plan_id = $plan->get_id();
        $product_id = self::purchase_product_id( $plan_id );
        $orders = directorist_active_orders( $plan_id, $user_id );
        if ( $product_id !== $plan_id ) {
            $orders = array_unique( array_merge( $orders, directorist_active_orders( $product_id, $user_id ) ) );
        }

        foreach ( $orders as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                continue;
            }
            // Reserve a newly purchased package for the claim that initiated checkout.
            $origin = (int) $order->get_meta( self::ORDER_CLAIM );
            if ( $origin && ! in_array( get_post_meta( $origin, '_claim_status', true ), [ 'approved', 'declined' ], true ) ) {
                continue;
            }
            $entitlement = self::entitlement( $order, $plan, $user_id, $preferred_featured );
            if ( $entitlement ) {
                return $entitlement;
            }
        }
        return null;
    }

    private static function contains_plan( WC_Order $order, int $plan_id ): bool {
        foreach ( $order->get_items() as $item ) {
            if ( $plan_id === dwpp_get_pricing_plan_id( $item->get_product_id() ) ) {
                return true;
            }
        }
        return false;
    }

    public static function check_approval_payment( int $listing_id, int $user_id, int $plan_id, int $order_id, array $payment, bool $assigned ): void {
        $order = self::active() && $order_id ? wc_get_order( $order_id ) : null;
        $directory = (int) directorist_get_listings_directory_type( $listing_id );
        $plan = $order && $directory ? self::plan( $plan_id, $directory ) : null;
        $featured = $payment['featured'] ?? (bool) get_post_meta( $listing_id, '_featured', true );
        $entitlement = $plan ? self::entitlement( $order, $plan, $user_id, $featured, $listing_id ) : null;
        $expected = $payment['entitlement'] ?? null;
        DCL_Claim_Service::check( $entitlement && ( ! $expected || ( $entitlement['subscription_id'] === $expected['subscription_id'] && $entitlement['expiration'] === $expected['expiration'] ) ),
            'The WooCommerce payment or term for this interrupted claim is no longer valid.', 'entitlement_blocked' );

        $bound = in_array( $listing_id, self::normalize_listings( (array) $order->get_meta( '_listing_id' ) ), true );
        $has_plan = $order_id === (int) get_post_meta( $listing_id, '_plan_order_id', true ) && $plan_id === (int) get_post_meta( $listing_id, '_fm_plans', true )
            && $featured === (bool) get_post_meta( $listing_id, '_featured', true );
        DCL_Claim_Service::check( ! $assigned || ( $bound && $has_plan ), 'The saved WooCommerce plan assignment changed during approval.', 'entitlement_blocked' );
        if ( 'package' === $plan->get_meta( 'plan_type' ) ) {
            $counted = $bound && $has_plan && $user_id === (int) get_post_field( 'post_author', $listing_id ) && in_array( get_post_status( $listing_id ), [ 'publish', 'pending' ], true );
            if ( $counted ) {
                // The listing already consumes a slot. Compare usage to the current limit to detect an overage.
                $limit = $featured ? 'num_featured' : 'num_regular';
                $has_slot = (bool) $plan->get_meta( $limit . '_unl' );
                if ( ! $has_slot ) {
                    global $wpdb;
                    $used = listings_data_with_plan( $user_id, $featured ? '1' : '0', $plan_id, $order_id );
                    DCL_Claim_Service::check( '' === $wpdb->last_error, 'Could not verify WooCommerce package usage.', 'operation_failed' );
                    $has_slot = $used && (int) $used <= (int) $plan->get_meta( $limit );
                }
            } else {
                $remaining = $entitlement['remaining'] ?: plans_remaining( $plan_id, $order_id, $user_id );
                $has_slot = ! empty( $remaining[ $featured ? 'featured' : 'regular' ] );
            }
            DCL_Claim_Service::check( $has_slot, 'The WooCommerce package no longer has the required listing slot.', 'entitlement_blocked' );
        } else {
            DCL_Claim_Service::check( $featured === $entitlement['featured'], 'The WooCommerce plan changed during approval.', 'entitlement_blocked' );
        }
    }

    private static function entitlement( WC_Order $order, WC_Product $plan, int $user_id, bool $preferred_featured, int $assigned_listing_id = 0 ): ?array {
        $plan_id = $plan->get_id();
        if ( (int) $order->get_customer_id() !== $user_id || ! dwpp_is_approved_order( $order ) || ! $order->is_paid()
            || $order->get_total_refunded() > 0 || ! self::contains_plan( $order, $plan_id ) ) {
            return null;
        }

        $package = 'package' === $plan->get_meta( 'plan_type' );
        $subscription = self::active_subscription( $plan_id, $order );
        $expiry = self::expiration( $plan, $order, $subscription );
        if ( null === $expiry || ( $expiry && $expiry <= current_time( 'mysql' ) ) ) {
            return null;
        }
        $featured = (bool) $plan->get_meta( 'is_featured_listing' );
        $remaining = [];
        $already_assigned = $assigned_listing_id && in_array( $assigned_listing_id, array_map( 'absint', (array) $order->get_meta( '_listing_id' ) ), true );
        if ( $package && ! $already_assigned ) {
            $remaining = plans_remaining( $plan_id, $order->get_id(), $user_id );
            if ( empty( $remaining['regular'] ) && empty( $remaining['featured'] ) ) {
                return null;
            }
            $featured = empty( $remaining['regular'] ) || ( $preferred_featured && ! empty( $remaining['featured'] ) );
        } elseif ( ! $package && ! $already_assigned && $order->get_meta( '_listing_id' ) ) {
            return null;
        }

        return [ 'order_id' => $order->get_id(), 'featured' => $featured, 'expiration' => $expiry, 'remaining' => $remaining, 'subscription_id' => $subscription ? $subscription->get_id() : 0 ];
    }

    private static function active_subscription( int $plan_id, WC_Order $order ) {
        if ( self::purchase_product_id( $plan_id ) === $plan_id || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
            return null;
        }
        foreach ( wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
            if ( $subscription->has_status( 'active' ) && self::contains_plan( $subscription, $plan_id ) ) {
                return $subscription;
            }
        }
        return null;
    }

    /** Empty string is a lifetime plan. Null means the order has no active term. */
    private static function expiration( WC_Product $plan, WC_Order $order, $subscription ): ?string {
        if ( self::purchase_product_id( $plan->get_id() ) !== $plan->get_id() ) {
            if ( ! $subscription ) {
                return null;
            }
            $boundary = $subscription->get_time( 'next_payment' ) ?: $subscription->get_time( 'end' );
            return $boundary ? wp_date( 'Y-m-d H:i:s', $boundary ) : '';
        }

        if ( $plan->get_meta( 'fm_length_unl' ) ) {
            return '';
        }
        $paid_at = $order->get_date_paid() ?: $order->get_date_created();
        if ( ! $paid_at ) {
            return null;
        }
        $duration = max( 1, (int) directorist_plan_lifetime( $plan->get_id() ) );
        $start = new DateTimeImmutable( wp_date( 'Y-m-d H:i:s', $paid_at->getTimestamp() ), wp_timezone() );
        return $start->add( new DateInterval( 'P' . $duration . 'D' ) )->format( 'Y-m-d H:i:s' );
    }

    public static function checkout_url( int $claim_id ): string {
        return add_query_arg( [ 'dcl_checkout' => $claim_id, '_wpnonce' => wp_create_nonce( 'dcl_checkout_' . $claim_id ) ], wc_get_checkout_url() );
    }

    private static function checkout_claim( int $claim_id ): array {
        $user_id = get_current_user_id();
        $listing_id = (int) get_post_meta( $claim_id, '_claimed_listing', true );
        $plan_id = (int) get_post_meta( $claim_id, '_dcl_plan_id', true );
        $eligibility = DCL_Claim_Service::eligibility( $listing_id );
        DCL_Claim_Service::check( $user_id && 'dcl_claim_listing' === get_post_type( $claim_id ) && 'publish' === get_post_status( $claim_id )
            && 'pending' === get_post_meta( $claim_id, '_claim_status', true ) && 'woocommerce' === get_post_meta( $claim_id, '_dcl_plan_provider', true )
            && $user_id === (int) get_post_meta( $claim_id, '_listing_claimer', true )
            && 'pricing_plan' === DCL_Claim_Service::mode( $listing_id )
            && (int) get_post_field( 'post_author', $listing_id ) === (int) get_post_meta( $claim_id, '_dcl_owner', true )
            && $claim_id === $eligibility['own_claim_id'] && 'own_pending_claim' === $eligibility['reason'],
            'This claim is no longer available for checkout.', 'claim_ineligible' );
        return self::payment( $listing_id, $user_id, $plan_id, $claim_id );
    }

    public static function start_checkout(): void {
        if ( ! self::active() || ! is_checkout() || ! isset( $_GET['dcl_checkout'] ) ) {
            return;
        }

        $claim_id = absint( $_GET['dcl_checkout'] );
        $nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) );
        $url = wc_get_checkout_url();
        try {
            DCL_Claim_Service::check( wp_verify_nonce( $nonce, 'dcl_checkout_' . $claim_id ), 'This claim checkout link has expired.' );
            $payment = self::checkout_claim( $claim_id );
            if ( ! $payment['checkout_required'] ) {
                wc_add_notice( __( 'Your claim is awaiting review or payment confirmation.', 'directorist-claim-listing' ), 'notice' );
                $url = get_permalink( (int) get_post_meta( $claim_id, '_claimed_listing', true ) );
            } elseif ( $payment['woo_order_id'] ) {
                $url = wc_get_order( $payment['woo_order_id'] )->get_checkout_payment_url();
            } else {
                self::add_to_cart( $claim_id, self::purchase_product( $payment['plan_id'] ) );
            }
        } catch ( Exception $error ) {
            wc_add_notice( $error->getMessage(), 'error' );
        }
        wp_safe_redirect( $url );
        exit;
    }

    private static function add_to_cart( int $claim_id, int $product_id ): void {
        $cart = WC()->cart;
        $previous = [];
        $has_item = false;
        foreach ( $cart->get_cart() as $key => $item ) {
            if ( empty( $item[ self::CART_CLAIM ] ) ) {
                continue;
            }
            if ( $claim_id === (int) $item[ self::CART_CLAIM ] && $product_id === (int) $item['product_id'] ) {
                $cart->set_quantity( $key, 1 );
                $has_item = true;
            } else {
                $previous[] = $key;
            }
        }
        foreach ( $previous as $key ) {
            $cart->remove_cart_item( $key );
        }
        if ( $has_item || $cart->add_to_cart( $product_id, 1, 0, [], [ self::CART_CLAIM => $claim_id ] ) ) {
            return;
        }
        foreach ( $previous as $key ) {
            $cart->restore_cart_item( $key );
        }
        DCL_Claim_Service::check( false, 'The claim plan could not be added to the cart.' );
    }

    public static function stamp_order( WC_Order $order ): void {
        if ( ! WC()->cart ) {
            return;
        }
        $cart = WC()->cart->get_cart();
        $claim_items = array_values( array_filter( $cart, static function ( $item ) {
            return ! empty( $item[ self::CART_CLAIM ] );
        } ) );
        if ( ! $claim_items ) {
            $previous_claim = (int) $order->get_meta( self::ORDER_CLAIM );
            if ( $previous_claim ) {
                DCL_Claim_Service::check( (int) get_post_meta( $previous_claim, self::CLAIM_ORDER, true ) !== $order->get_id(), 'Open checkout again from your claim.' );
                foreach ( [ self::ORDER_CLAIM, '_fm_plan_ordered', '_fm_plans' ] as $key ) {
                    $order->delete_meta_data( $key );
                }
            }
            return;
        }

        DCL_Claim_Service::check( self::active(), 'WooCommerce Pricing Plans is unavailable.' );
        $plan_count = count( array_filter( $cart, static function ( $item ) {
            return dwpp_get_pricing_plan_id( $item['product_id'] );
        } ) );
        DCL_Claim_Service::check( 1 === count( $claim_items ) && 1 === $plan_count && 1 === (int) $claim_items[0]['quantity'],
            'Check out with one listing plan at a time when paying for a claim.' );
        $claim_id = (int) $claim_items[0][ self::CART_CLAIM ];
        $payment = self::checkout_claim( $claim_id );
        DCL_Claim_Service::check( $payment['checkout_required'] && ( ! $payment['woo_order_id'] || $order->get_id() === $payment['woo_order_id'] )
            && (int) $claim_items[0]['product_id'] === self::purchase_product_id( $payment['plan_id'] ), 'Open checkout again from your claim.' );
        $order->update_meta_data( self::ORDER_CLAIM, $claim_id );
        $order->update_meta_data( '_fm_plan_ordered', $payment['plan_id'] );
        $order->update_meta_data( '_fm_plans', $payment['plan_id'] );
        $order->delete_meta_data( '_listing_id' );
    }

    public static function bind_order( WC_Order $order ): void {
        $claim_id = (int) $order->get_meta( self::ORDER_CLAIM );
        if ( ! $claim_id ) {
            return;
        }
        DCL_Claim_Service::write( static function () use ( $order, $claim_id ): array {
            $listing_id = (int) get_post_meta( $claim_id, '_claimed_listing', true );
            DCL_Claim_Service::touch( $listing_id, $claim_id );
            $payment = self::checkout_claim( $claim_id );
            DCL_Claim_Service::check( $payment['checkout_required'] && ( ! $payment['woo_order_id'] || $payment['woo_order_id'] === $order->get_id() )
                && get_current_user_id() === (int) $order->get_customer_id() && self::contains_plan( $order, $payment['plan_id'] ),
                'Open checkout again from your claim.' );
            DCL_Claim_Service::meta( $claim_id, self::CLAIM_ORDER, $order->get_id() );
            return [];
        } );
    }

    public static function assign( int $listing_id, int $claim_id, array $payment, bool $restore_on_failure = false, ?callable $record_undo = null ): void {
        $order = wc_get_order( $payment['woo_order_id'] );
        DCL_Claim_Service::check( $order, 'The WooCommerce order is no longer available.', 'entitlement_blocked' );

        $detach = [];
        $old_order = (int) get_post_meta( $listing_id, '_plan_order_id', true );
        if ( $old_order && $old_order !== $order->get_id() ) {
            $previous = wc_get_order( $old_order );
            if ( $previous ) {
                $detach[] = $previous;
                if ( function_exists( 'wcs_get_subscriptions_for_order' ) ) {
                    $detach = array_merge( $detach, wcs_get_subscriptions_for_order( $previous, [ 'order_type' => 'parent' ] ) );
                }
            }
        }

        $attach = [ $order ];
        if ( $payment['entitlement']['subscription_id'] ) {
            $subscription = wcs_get_subscription( $payment['entitlement']['subscription_id'] );
            DCL_Claim_Service::check( $subscription, 'The WooCommerce subscription is no longer available.', 'entitlement_blocked' );
            $attach[] = $subscription;
        }

        $expiration = $payment['entitlement']['expiration'];
        $listing_meta = [
            '_fm_plans'            => $payment['plan_id'],
            '_plan_order_id'       => $order->get_id(),
            '_listing_order_id'    => $order->get_id(),
            '_listing_wc_order_id' => $order->get_id(),
            '_featured'            => (int) $payment['featured'],
            '_listing_status'      => 'post_status',
            '_expiry_date'         => $expiration,
        ];
        $snapshot = $restore_on_failure ? self::snapshot_assignment( $listing_id, $claim_id, array_merge( $detach, $attach ), $listing_meta ) : [];
        if ( $record_undo ) {
            $record_undo( $snapshot );
        }

        try {
            foreach ( $detach as $previous ) {
                self::detach_listing( $previous, $listing_id );
            }
            foreach ( $attach as $target ) {
                self::save_listings( $target, array_merge( self::order_listings( $target ), [ $listing_id ] ) );
            }
            if ( $expiration ) {
                delete_post_meta( $listing_id, '_never_expire' );
                DCL_Claim_Service::check( ! metadata_exists( 'post', $listing_id, '_never_expire' ), 'Could not set the WooCommerce listing expiration.', 'operation_failed' );
            } else {
                DCL_Claim_Service::meta( $listing_id, '_never_expire', 1 );
            }
            foreach ( $listing_meta as $key => $value ) {
                DCL_Claim_Service::meta( $listing_id, $key, $value );
            }
            DCL_Claim_Service::meta( $claim_id, '_dcl_woo_entitlement_order', $order->get_id() );
        } catch ( Throwable $error ) {
            if ( $snapshot ) {
                self::restore_assignment( $listing_id, $snapshot );
            }
            throw $error;
        }
    }

    /** Record the state needed to undo an assignment before its approval can be resumed. */
    private static function snapshot_assignment( int $listing_id, int $claim_id, array $orders, array $listing_meta ): array {
        $bindings = [];
        foreach ( $orders as $order ) {
            $bindings[ $order->get_id() ] = [ $order->meta_exists( '_listing_id' ), $order->get_meta( '_listing_id' ), self::normalize_listings( self::order_listings( $order ) ) ];
        }

        $metadata = [];
        foreach ( $listing_meta as $key => $value ) {
            $metadata[ $listing_id ][ $key ] = [ get_post_meta( $listing_id, $key, false ), [ (string) $value ] ];
        }
        $metadata[ $listing_id ]['_never_expire'] = [ get_post_meta( $listing_id, '_never_expire', false ), $listing_meta['_expiry_date'] ? [] : [ '1' ] ];
        $metadata[ $claim_id ]['_dcl_woo_entitlement_order'] = [ get_post_meta( $claim_id, '_dcl_woo_entitlement_order', false ), [ (string) $listing_meta['_plan_order_id'] ] ];
        return [ 'bindings' => $bindings, 'metadata' => $metadata ];
    }

    public static function restore_assignment( int $listing_id, array $snapshot ): void {
        global $wpdb;
        $restored = true;
        foreach ( $snapshot['metadata'] as $post_id => $metadata ) {
            foreach ( $metadata as $key => [ $original, $written ] ) {
                try {
                    DCL_Claim_Service::restore_metadata( 'post', $post_id, $key, $original, $written );
                } catch ( Throwable $error ) {
                    $restored = false;
                }
            }
        }
        foreach ( $snapshot['bindings'] as $order_id => [ $had_meta, $original, $original_ids ] ) {
            try {
                $order = wc_get_order( $order_id );
                if ( ! $order && '' === $wpdb->last_error && ! in_array( $listing_id, $original_ids, true ) ) {
                    $order_type = WC_Data_Store::load( 'order' )->get_order_type( $order_id );
                    if ( ! $order_type && '' === $wpdb->last_error ) {
                        // A deleted purchase with no original binding has nothing left to undo.
                        continue;
                    }
                }
                DCL_Claim_Service::check( $order, 'Could not load the WooCommerce order to restore its assignment.', 'outcome_unknown' );
                $order->read_meta_data( true );
                $ids = self::normalize_listings( self::order_listings( $order ) );
                $other_ids = array_diff( $ids, [ $listing_id ] );
                $original_other_ids = array_diff( $original_ids, [ $listing_id ] );
                if ( ! array_diff( $other_ids, $original_other_ids ) && ! array_diff( $original_other_ids, $other_ids ) ) {
                    if ( $had_meta !== $order->meta_exists( '_listing_id' ) || ( $had_meta && $original !== $order->get_meta( '_listing_id' ) ) ) {
                        self::save_order_binding( $order, $had_meta, $original );
                    }
                } elseif ( in_array( $listing_id, $original_ids, true ) !== in_array( $listing_id, $ids, true ) ) {
                    self::save_listings( $order, in_array( $listing_id, $original_ids, true ) ? array_merge( $ids, [ $listing_id ] ) : $other_ids );
                }
            } catch ( Throwable $error ) {
                $restored = false;
            }
        }
        DCL_Claim_Service::check( $restored, __( 'Could not restore the WooCommerce plan assignment. Check the order and listing before retrying.', 'directorist-claim-listing' ), 'outcome_unknown' );
    }

    private static function order_listings( WC_Order $order ): array {
        return (array) ( $order->meta_exists( '_listing_id' ) ? $order->get_meta( '_listing_id' ) : get_post_meta( $order->get_id(), '_listing_id', true ) );
    }

    private static function detach_listing( WC_Order $order, int $listing_id ): void {
        $ids = self::order_listings( $order );
        $remaining = array_diff( $ids, [ $listing_id ] );
        if ( $ids !== $remaining ) {
            self::save_listings( $order, $remaining );
        }
    }

    private static function save_listings( WC_Order $order, array $ids ): void {
        self::save_order_binding( $order, true, self::normalize_listings( $ids ) );
    }

    private static function normalize_listings( array $ids ): array {
        return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
    }

    private static function save_order_binding( WC_Order $order, bool $exists, $value ): void {
        self::$touched_orders[ $order->get_id() ] = true;
        if ( $exists ) {
            $order->update_meta_data( '_listing_id', $value );
        } else {
            $order->delete_meta_data( '_listing_id' );
        }
        $order->save_meta_data();
        $order->read_meta_data( true );
        DCL_Claim_Service::check( $exists === $order->meta_exists( '_listing_id' ) && ( ! $exists || $value === $order->get_meta( '_listing_id' ) ), 'Could not save the WooCommerce listing assignment.', 'operation_failed' );
    }

    public static function invalidate(): void {
        foreach ( array_keys( self::$touched_orders ) as $order_id ) {
            \WC_Cache_Helper::invalidate_cache_group( 'object_' . $order_id );
            if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
                wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
            }
        }
        self::$touched_orders = [];
    }
}

add_action( 'template_redirect', [ DCL_Claim_WooCommerce::class, 'start_checkout' ], 5 );
add_action( 'woocommerce_checkout_create_order', [ DCL_Claim_WooCommerce::class, 'stamp_order' ], 5 );
add_action( 'woocommerce_store_api_checkout_update_order_meta', [ DCL_Claim_WooCommerce::class, 'stamp_order' ] );
add_action( 'woocommerce_checkout_order_created', [ DCL_Claim_WooCommerce::class, 'bind_order' ] );
add_action( 'woocommerce_store_api_checkout_order_processed', [ DCL_Claim_WooCommerce::class, 'bind_order' ], 5 );
