<?php
/** Shared claim policy and persistence. */
defined( 'ABSPATH' ) || exit;

use DirectoristPricingPlan\App\Providers\CheckoutServiceProvider;
use DirectoristPricingPlan\App\Services\ListingPlanAssignmentService;
use DirectoristPricingPlan\App\Repositories\UserPackageRepository;

final class DCL_Claim_Service {
    const APPROVAL_CHECKPOINT = '_dcl_approval_checkpoint';
    const PLAN_PURCHASE_REQUIRED = '_dcl_plan_purchase_required';

    private static $posts = [];
    private static $users = [];
    private static $depth = 0;
    private static $nontransactional = false;

    public static function check( $condition, string $message, string $code = 'invalid_claim' ): void {
        if ( $condition ) { return; }
        if ( class_exists( '\Directorist\MCP\Support\Failure' ) ) {
            throw new \Directorist\MCP\Support\Failure( $code, $message );
        }
        throw new RuntimeException( $message );
    }

    public static function error_message( Throwable $error, bool $review = false ): string {
        $reason = $error instanceof \Directorist\MCP\Support\Failure ? $error->reason : 'unexpected';
        $messages = [
            'claim_fields'             => __( 'Enter a name, phone number, and verification details within the allowed lengths.', 'directorist-claim-listing' ),
            'claim_plan_unavailable'   => __( 'This plan is unavailable for the listing. Choose another plan.', 'directorist-claim-listing' ),
            'claim_featured_quota'      => __( 'This plan has no room for a featured listing. Choose another plan.', 'directorist-claim-listing' ),
            'claim_fee_unsettled'      => __( 'The claim fee is still awaiting payment. Approve the claim after payment is confirmed.', 'directorist-claim-listing' ),
            'claim_payment_unverified' => __( 'A payment for this claim could not be verified. Check the order before retrying.', 'directorist-claim-listing' ),
            'claim_paid_entitlement'  => __( 'Review the paid order and the claimant’s plan entitlement before approving this claim.', 'directorist-claim-listing' ),
            'claim_ineligible'        => __( 'This listing or claimant is no longer eligible. Refresh the listing and check the claim settings.', 'directorist-claim-listing' ),
            'claim_conflict'          => __( 'An existing claim conflicts with this request. Refresh the claim before retrying.', 'directorist-claim-listing' ),
            'state_changed'           => __( 'The listing or claim has changed. Refresh the record before trying again.', 'directorist-claim-listing' ),
            'entitlement_blocked'     => __( 'The required plan entitlement could not be verified. Check the listing plan and order before retrying.', 'directorist-claim-listing' ),
            'forbidden'               => __( 'Sign in with an account that has permission to perform this claim action.', 'directorist-claim-listing' ),
            'not_found'               => __( 'The requested listing or claim is unavailable.', 'directorist-claim-listing' ),
            'adapter_unavailable'     => __( 'The required claim integration is unavailable. Contact the site administrator.', 'directorist-claim-listing' ),
        ];
        if ( isset( $messages[ $reason ] ) ) {
            return $messages[ $reason ];
        }

        // Record the failure type without including claim details or payment data.
        if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            error_log( 'Directorist Claim Listing: ' . $reason . ' (' . get_class( $error ) . ')' );
        }
        return $review
            ? __( 'The claim review could not be completed. Try again or contact support.', 'directorist-claim-listing' )
            : __( 'The claim could not be submitted. Try again or contact the site administrator.', 'directorist-claim-listing' );
    }

    public static function admin(): bool {
        return is_user_logged_in() && current_user_can( 'manage_options' );
    }

    public static function tables(): array {
        global $wpdb;
        $tables = [ $wpdb->posts, $wpdb->postmeta, $wpdb->users, $wpdb->usermeta, $wpdb->options ];
        foreach ( [ 'orders', 'payments', 'refunds' ] as $table ) { $tables[] = $wpdb->prefix . 'directorist_' . $table; }
        if ( function_exists( 'is_pricing_plans_active' ) && is_pricing_plans_active() ) {
            self::check( class_exists( '\DirectoristPricingPlan\App\MCP\Integration' ), 'The native pricing entitlement adapter is unavailable.', 'adapter_unavailable' );
            $tables = array_merge( $tables, \DirectoristPricingPlan\App\MCP\Integration::tables() );
        }
        if ( DCL_Claim_WooCommerce::active() && class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
            $tables[] = $wpdb->prefix . 'wc_orders_meta';
        }
        return array_values( array_unique( $tables ) );
    }

    /** Native routes and MCP use the same site-wide lock, even with MCP disabled. */
    public static function lock(): void {
        self::check( class_exists( '\Directorist\MCP\Safety\Write_Lock' ), 'Update Directorist before changing claims.', 'adapter_unavailable' );
        \Directorist\MCP\Safety\Write_Lock::lock();
    }

    /** Join an existing write or serialize a native write under the same lock. */
    public static function write( callable $writer ): array {
        self::check( class_exists( '\Directorist\MCP\Safety\Write_Lock' ), 'Update Directorist before changing claims.', 'adapter_unavailable' );
        \Directorist\MCP\Safety\Read_Guard::assert_writable();
        $owned = ! \Directorist\MCP\Safety\Write_Lock::is_locked();
        self::lock();
        if ( self::is_writing() ) {
            return $writer();
        }
        ++self::$depth;
        try {
            $tables = self::tables();
            if ( self::supports_transaction( $tables ) ) {
                return \Directorist\MCP\Safety\Transaction::atomic( $writer, $tables, [ self::class, 'invalidate' ] );
            }

            // Choose the native storage path before running the writer so it never needs to be replayed.
            self::$nontransactional = true;
            try {
                return $writer();
            } finally {
                self::$nontransactional = false;
                self::invalidate();
            }
        } finally {
            --self::$depth;
            if ( $owned ) { \Directorist\MCP\Safety\Write_Lock::unlock(); }
        }
    }

    private static function supports_transaction( array $tables ): bool {
        global $wpdb;

        $tables = array_values( array_unique( array_merge( \Directorist\MCP\Safety\Write_Readiness::tables(), $tables ) ) );
        $placeholders = implode( ', ', array_fill( 0, count( $tables ), '%s' ) );
        $previous = $wpdb->suppress_errors();
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated string consists of generated placeholders.
            $engines = $wpdb->get_col( $wpdb->prepare( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE IS NOT NULL AND TABLE_NAME IN ($placeholders)", $tables ) );
            self::check( '' === $wpdb->last_error && count( $engines ) === count( $tables ), __( 'Could not verify the storage engine for all claim tables. Check table availability and try again.', 'directorist-claim-listing' ), 'write_storage_unavailable' );
        } finally {
            $wpdb->suppress_errors( $previous );
        }

        return [ 'INNODB' ] === array_values( array_unique( array_map( 'strtoupper', $engines ) ) );
    }

    public static function is_writing(): bool {
        return self::$depth > 0 || ( class_exists( '\Directorist\MCP\Safety\Write_Guard' ) && \Directorist\MCP\Safety\Write_Guard::is_mutating() );
    }

    /** Pricing Plans uses this method to defer callbacks until the claim write finishes. */
    public static function in_transaction(): bool {
        return self::is_writing();
    }

    public static function invalidate(): void {
        foreach ( array_keys( self::$posts ) as $id ) { clean_post_cache( $id ); wp_cache_delete( $id, 'post_meta' ); }
        foreach ( array_keys( self::$users ) as $id ) { clean_user_cache( $id ); wp_cache_delete( $id, 'user_meta' ); }
        DCL_Claim_WooCommerce::invalidate();
        if ( class_exists( '\DirectoristPricingPlan\App\MCP\Integration' ) ) { \DirectoristPricingPlan\App\MCP\Integration::invalidate(); }
    }

    public static function touch( int $listing_id, int $claim_id = 0, int $user_id = 0 ): void {
        foreach ( [ $listing_id, $claim_id ] as $id ) {
            if ( $id ) { self::$posts[ $id ] = true; clean_post_cache( $id ); wp_cache_delete( $id, 'post_meta' ); }
        }
        if ( $user_id ) { self::$users[ $user_id ] = true; clean_user_cache( $user_id ); }
    }

    public static function listing( int $id ): WP_Post {
        $post = get_post( $id );
        self::check( $post && ATBDP_POST_TYPE === $post->post_type && ( self::admin() || \Directorist\MCP\Runtime\Access_Control::public_listing( $post ) ), 'Listing unavailable.', 'not_found' );
        return $post;
    }

    /** Claim privacy is independent of listing ownership. */
    public static function claim( int $id ): WP_Post {
        $claim = get_post( $id );
        self::check( $claim && 'dcl_claim_listing' === $claim->post_type && 'publish' === $claim->post_status && ( self::admin() ? current_user_can( 'edit_post', $id ) : get_current_user_id() > 0 && get_current_user_id() === (int) get_post_meta( $id, '_listing_claimer', true ) ), 'Claim unavailable.', 'not_found' );
        return $claim;
    }

    public static function mode( int $listing_id ): string {
        $mode = get_post_meta( $listing_id, '_claim_fee', true );
        return (string) ( '' !== $mode ? $mode : get_directorist_option( 'claim_charge_by', 'free_claim' ) );
    }

    public static function pending( int $listing_id, int $user_id ): int {
        $ids = get_posts( [ 'post_type' => 'dcl_claim_listing', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_query' => [
            [ 'key' => '_claimed_listing', 'value' => $listing_id ], [ 'key' => '_listing_claimer', 'value' => $user_id ], [ 'key' => '_claim_status', 'value' => 'pending' ],
        ] ] );
        return $ids ? (int) $ids[0] : 0;
    }

    public static function checkout_claim_id( int $claim_id, WP_Post $listing, int $user_id, int $plan_id ): int {
        if ( $claim_id || ! $user_id || get_current_user_id() !== $user_id || 'pricing_plan' !== self::mode( $listing->ID ) ) {
            return $claim_id;
        }
        $eligibility = self::eligibility( $listing->ID );
        if ( 'own_pending_claim' !== $eligibility['reason'] ) {
            return 0;
        }
        $claim_id = $eligibility['own_claim_id'];
        $matches = (int) get_post_meta( $claim_id, '_dcl_plan_id', true ) === $plan_id
            && (int) get_post_meta( $claim_id, '_dcl_owner', true ) === (int) $listing->post_author
            && 'pricing_plan' === get_post_meta( $claim_id, '_dcl_policy', true )
            && 'woocommerce' !== get_post_meta( $claim_id, '_dcl_plan_provider', true );
        if ( ! $matches ) {
            return 0;
        }
        $plan = directorist_get_pricing_plan_by_id( $plan_id );
        self::check_native_payment_read();
        self::check( $plan && ! empty( $plan->is_published ), 'The selected claim plan is unavailable.', 'claim_plan_unavailable' );
        self::claim_plan_features( $plan );
        return $claim_id;
    }

    public static function plan_purchase_required( bool $required, WP_Post $listing ): bool {
        $claim_id = (int) get_post_meta( $listing->ID, self::PLAN_PURCHASE_REQUIRED, true );
        return $required || ( $claim_id && 'pending' === $listing->post_status
            && 'approved' === get_post_meta( $claim_id, '_claim_status', true )
            && (int) get_post_meta( $claim_id, '_listing_claimer', true ) === (int) $listing->post_author
            && (int) get_post_meta( $listing->ID, '_dcl_approved_claim', true ) === $claim_id );
    }

    public static function complete_plan_purchase( int $listing_id ): void {
        if ( 'publish' === get_post_status( $listing_id ) && directorist_get_listing_package( $listing_id ) ) {
            delete_post_meta( $listing_id, self::PLAN_PURCHASE_REQUIRED );
        }
    }

    public static function order_claim_id( int $order_id ): int {
        return method_exists( CheckoutServiceProvider::class, 'get_order_claim_id' ) ? CheckoutServiceProvider::get_order_claim_id( $order_id ) : 0;
    }

    public static function order_matches_claim( int $order_id, int $claim_id ): bool {
        $binding = method_exists( CheckoutServiceProvider::class, 'get_order_claim' ) ? CheckoutServiceProvider::get_order_claim( $order_id ) : [];
        $bound_claim = (int) ( $binding['claim_id'] ?? self::order_claim_id( $order_id ) );
        if ( $bound_claim ) {
            return $bound_claim === $claim_id && empty( $binding['cancelled'] );
        }

        // New claims can keep the specific unbound order verified at submission.
        return $claim_id && (
            ! get_post_meta( $claim_id, '_dcl_bound_checkout', true )
            || $order_id === (int) get_post_meta( $claim_id, '_dcl_order_id', true )
        );
    }

    public static function checkout_order_settled( bool $settled, int $order_id ): bool {
        if ( ! self::order_claim_id( $order_id ) ) {
            return $settled;
        }
        $order = self::native_order( $order_id );
        return $order && 'paid' === $order->status && self::paid( $order );
    }

    public static function eligibility( int $id ): array {
        try { $post = self::listing( $id ); } catch ( Throwable $error ) {
            return [ 'listing_id' => $id, 'eligible' => false, 'reason' => 'unavailable', 'own_claim_id' => 0, 'payment_required' => false, 'next_step' => 'unavailable' ];
        }
        $reason = '';
        if ( ! get_directorist_option( 'enable_claim_listing', 1 ) ) { $reason = 'disabled'; }
        elseif ( ! \Directorist\MCP\Runtime\Access_Control::public_listing( $post ) ) { $reason = 'listing_visibility'; }
        elseif ( get_post_meta( $id, '_claimed_by_admin', true ) || get_post_meta( $id, self::APPROVAL_CHECKPOINT, true ) || 'claim_approved' === self::mode( $id ) ) { $reason = 'already_claimed'; }
        elseif ( (int) $post->post_author === get_current_user_id() ) { $reason = 'already_owner'; }
        elseif ( get_directorist_option( 'admin_only_claimable', 0 ) && ! user_can( (int) $post->post_author, 'manage_options' ) ) { $reason = 'listing_policy'; }
        elseif ( function_exists( 'directorist_is_listing_feature_available' ) && ! directorist_is_listing_feature_available( 'claim_listing', $id ) ) { $reason = 'listing_policy'; }
        elseif ( ! in_array( self::mode( $id ), [ 'free_claim', 'static_fee', 'pricing_plan' ], true ) ) { $reason = 'unsupported_policy'; }
        $existing = self::pending( $id, get_current_user_id() );
        return [ 'listing_id' => $id, 'eligible' => '' === $reason && ! $existing, 'reason' => $reason ?: ( $existing ? 'own_pending_claim' : '' ), 'own_claim_id' => $existing, 'payment_required' => 'free_claim' !== self::mode( $id ), 'next_step' => $existing ? 'get-claim' : ( '' === $reason ? 'submit-claim' : 'unavailable' ) ];
    }

    public static function fields( array $args ): array {
        $out = [];
        foreach ( [ 'claimer_name' => 200, 'claimer_phone' => 50, 'claimer_details' => 5000 ] as $key => $max ) {
            self::check( isset( $args[ $key ] ) && is_string( $args[ $key ] ), 'Name, phone and claim details are required.', 'claim_fields' );
            $out[ $key ] = 'claimer_details' === $key ? sanitize_textarea_field( $args[ $key ] ) : sanitize_text_field( $args[ $key ] );
            $length = function_exists( 'mb_strlen' ) ? mb_strlen( $out[ $key ] ) : strlen( $out[ $key ] );
            self::check( $length > 0 && $length <= $max, 'A required claim field is empty or too long.', 'claim_fields' );
        }
        return $out;
    }

    /** Pure entitlement resolution: client order/plan IDs never confer payment. */
    public static function payment( int $listing_id, int $user_id, int $plan_id, int $order_id, int $claim_id = 0, bool $mcp = false ): array {
        $mode = self::mode( $listing_id );
        if ( 'pricing_plan' === $mode && ( $claim_id ? 'woocommerce' === get_post_meta( $claim_id, '_dcl_plan_provider', true ) : DCL_Claim_WooCommerce::active() ) ) {
            self::check( ! $order_id, 'WooCommerce orders are linked at checkout.', 'entitlement_blocked' );
            return DCL_Claim_WooCommerce::payment( $listing_id, $user_id, $plan_id, $claim_id );
        }
        // Native checkout occurs after submission. Find only a paid order belonging to this claim.
        if ( ! $order_id && ( 'static_fee' === $mode || ( 'pricing_plan' === $mode && $claim_id ) ) && function_exists( 'directorist_order_repository' ) ) {
            $order_id = self::find_paid_order( $listing_id, $user_id, $mode, $plan_id, $claim_id );
        }
        $result = [ 'mode' => $mode, 'plan_id' => $plan_id, 'order_id' => $order_id, 'verified' => 'free_claim' === $mode, 'checkout_url' => '', 'featured' => (bool) get_post_meta( $listing_id, '_featured', true ), 'package' => null, 'plan' => null ];
        $order = null;
        if ( $order_id ) {
            self::check( function_exists( 'directorist_order_repository' ), 'Native order adapter unavailable.' );
            $order = self::native_order( $order_id );
            self::check( $order && (int) $order->user_id === $user_id && (int) $order->listing_id === $listing_id && 'paid' === $order->status, 'Purchase reference is not a paid purchase for this claimant and listing.', 'claim_payment_unverified' );
            $result['order'] = (array) $order;
        }
        if ( 'static_fee' === $mode ) {
            $fee = get_post_meta( $listing_id, '_claim_charge', true );
            $currency = (string) atbdp_get_payment_currency();
            $fee = '' !== $fee && self::minor( $fee, $currency ) > 0 ? $fee : get_directorist_option( 'claim_listing_price', 0 );
            if ( $order ) {
                self::check( 'claim_listing' === $order->ref_type && self::minor( $order->amount, $currency ) >= self::minor( $fee, $currency ) && self::minor( $order->amount, $currency ) > 0 && (string) $order->currency === $currency && self::paid( $order ), 'Claim payment does not match the native fee.', 'entitlement_blocked' );
                $result['verified'] = true;
            }
            $result['fee'] = (string) $fee;
            $result['checkout_url'] = directorist_get_checkout_page_url( 'claim_listing', [ 'listing_id' => $listing_id ] );
            self::check( ! $plan_id, 'Static-fee claims do not accept a plan reference.' );
        } elseif ( 'pricing_plan' === $mode ) {
            self::check( is_pricing_plans_active() && $plan_id && function_exists( 'directorist_get_pricing_plan_by_id' ), 'Select an available native pricing plan.', 'claim_plan_unavailable' );
            if ( $mcp || ! method_exists( CheckoutServiceProvider::class, 'get_order_claim_id' ) ) {
                \DirectoristPricingPlan\App\MCP\Entitlements::payment_adapter();
            }
            $plan = directorist_get_pricing_plan_by_id( $plan_id );
            self::check_native_payment_read();
            self::check( $plan && ! empty( $plan->is_published ) && (int) $plan->directory_type_id === (int) directorist_get_listings_directory_type( $listing_id ), 'The plan does not belong to this listing directory.', 'claim_plan_unavailable' );
            $bound_order = $order && self::order_claim_id( $order_id ) > 0;
            if ( $order ) {
                $matches_claim = $claim_id ? self::order_matches_claim( $order_id, $claim_id ) : ! $bound_order;
                self::check( $matches_claim && 'pricing_plan' === $order->ref_type
                    && (int) $order->ref === $plan_id && self::paid( $order ), 'Order and plan do not match a settled purchase.', 'claim_payment_unverified' );
            }
            if ( $bound_order ) {
                $result['featured'] = ! empty( $order->is_featured_listing );
            } elseif ( 'pay_per_listing' === $plan->type ) {
                $result['featured'] = ! empty( $plan->is_featured );
            }
            $package = self::native_claim_package( $user_id, $plan_id, $bound_order ? $order_id : 0 );
            $result['plan'] = (array) $plan;
            $features = self::claim_plan_features( $plan );
            $result['features'] = $features;
            $result['package'] = $package ? (array) $package : null;
            $result['checkout_url'] = directorist_get_checkout_page_url( 'plan', [ 'listing_id' => $listing_id, 'plan_id' => $plan_id ] );
            if ( $package && \DirectoristPricingPlan\App\MCP\Reader::active( $package ) && empty( $package->is_legacy ) ) {
                $proof = $bound_order ? $order : self::native_order( (int) $package->last_order_id );
                $valid = $proof && 'paid' === $proof->status && (int) $proof->user_id === $user_id && 'pricing_plan' === $proof->ref_type && (int) $proof->ref === $plan_id && (int) $package->directory_type_id === (int) $plan->directory_type_id && self::paid( $proof );
                if ( $valid && $bound_order ) {
                    $valid = directorist_user_package_repository()->has_package_order( (int) $package->id, $order_id );
                    self::check_native_payment_read();
                } elseif ( $valid ) {
                    $currency = (string) atbdp_get_payment_currency();
                    $price = directorist_get_plan_effective_price( $plan );
                    $minimum = self::minor( $price, $currency );
                    if ( $price > 0 && ! empty( $plan->is_taxable ) ) { $minimum += self::minor( directorist_compute_fixed_or_percent_amount( $plan->tax_type, (float) $plan->tax_rate, $price ), $currency ); }
                    $valid = (string) $proof->currency === $currency && self::minor( $proof->amount, $currency ) >= $minimum;
                }
                if ( 'pay_per_listing' === $plan->type ) { $valid = $valid && $order && (int) $proof->id === $order_id; }
                [ $total, $featured ] = self::native_package_usage( $user_id, $plan, true, $package );
                $result['usage'] = [ $total, $featured ];
                $result['proof'] = $proof ? (array) $proof : null;
                $result['verified'] = (bool) ( $valid && 0 !== (int) $total['remaining'] && ( ! $result['featured'] || 0 !== (int) $featured['remaining'] ) );
            }
            if ( ! $claim_id && $order ) {
                self::check( $result['verified'], 'The existing order does not provide an eligible plan entitlement.', 'claim_paid_entitlement' );
            }
            if ( ! $claim_id && ! $order && 'package' === $plan->type && $result['featured'] ) {
                $featured_usage = $result['usage'][1] ?? directorist_package_usage()->get_featured_uses( $user_id, $plan );
                self::check_native_payment_read();
                self::check( self::has_package_slot( $featured_usage, false ), 'The selected plan has no featured listing slots available.', 'claim_featured_quota' );
            }
        } else {
            self::check( 'free_claim' === $mode, 'Unsupported claim payment policy.', 'entitlement_blocked' );
            self::check( ! $order_id && ! $plan_id, 'Free claims do not accept purchase references.' );
        }
        return $result;
    }

    private static function native_claim_package( int $user_id, int $plan_id, int $bound_order_id ): ?stdClass {
        $repository = directorist_user_package_repository();
        $package = $bound_order_id && method_exists( $repository, 'get_package_by_order' )
            ? $repository->get_package_by_order( $bound_order_id, $user_id, $plan_id )
            : $repository->get_package_by_plan( $user_id, $plan_id );
        self::check_native_payment_read();

        return $package;
    }

    private static function find_paid_order( int $listing_id, int $user_id, string $mode, int $plan_id, int $claim_id = 0 ): int {
        $query = directorist_order_repository()->get_query_builder()->where( 'user_id', $user_id )->where( 'listing_id', $listing_id )->where( 'status', 'paid' )->where( 'ref_type', 'static_fee' === $mode ? 'claim_listing' : 'pricing_plan' );
        if ( $plan_id ) { $query->where( 'ref', $plan_id ); }
        if ( 'pricing_plan' === $mode && $claim_id ) {
            $candidates = $query->select( 'id' )->order_by_desc( 'id' )->get();
            self::check_native_payment_read();
            foreach ( $candidates as $candidate ) {
                if ( self::order_matches_claim( (int) $candidate->id, $claim_id ) ) {
                    return (int) $candidate->id;
                }
            }
            return 0;
        }
        $candidate = $query->order_by_desc( 'id' )->first();
        self::check_native_payment_read();
        return (int) ( $candidate->id ?? 0 );
    }

    public static function native_order( int $order_id ) {
        $order = directorist_order_repository()->get_by_id( $order_id );
        self::check_native_payment_read();
        return $order;
    }

    private static function check_native_payment_read(): void {
        global $wpdb;
        self::check( '' === $wpdb->last_error, 'Could not read native claim payment data.', 'operation_failed' );
    }

    private static function claim_plan_features( stdClass $plan ): array {
        $features = directorist_pricing_plans_singleton( \DirectoristPricingPlan\App\Repositories\Admin\PlanFeatureRepository::class )->get( $plan );
        foreach ( $features as $feature ) {
            self::check( 'claim_listing' !== $feature->key || ! empty( $feature->is_enabled ), 'The selected plan does not permit claim listing.', 'claim_plan_unavailable' );
        }
        return $features;
    }

    /** Everything whose change must invalidate confirmation, never returned as public output. */
    public static function state( int $listing_id, int $claim_id, array $payment ): array {
        return [ 'listing' => (array) get_post( $listing_id ), 'listing_meta' => get_post_meta( $listing_id ), 'claim' => $claim_id ? (array) get_post( $claim_id ) : [], 'claim_meta' => $claim_id ? get_post_meta( $claim_id ) : [], 'settings' => get_option( 'atbdp_option', [] ), 'directory' => get_term_meta( (int) directorist_get_listings_directory_type( $listing_id ) ), 'payment' => $payment ];
    }

    public static function prepare_submit( array $args, bool $mcp = false ): array {
        self::check( is_user_logged_in() && current_user_can( 'read' ), 'Authentication is required.', 'forbidden' );
        $id = (int) $args['listing_id'];
        $eligibility = self::eligibility( $id );
        $fields = self::fields( $args );
        self::check( $eligibility['eligible'] || ( $eligibility['own_claim_id'] && 'own_pending_claim' === $eligibility['reason'] ), 'Listing cannot be claimed.', 'claim_ineligible' );
        $existing = $eligibility['own_claim_id'];
        $payment = self::payment( $id, get_current_user_id(), (int) ( $args['plan_id'] ?? 0 ), (int) ( $args['order_id'] ?? 0 ), $existing, $mcp );
        if ( $existing ) {
            foreach ( $fields as $key => $value ) { self::check( (string) get_post_meta( $existing, '_' . $key, true ) === $value, 'A different pending claim already exists.', 'claim_conflict' ); }
            self::check( (int) get_post_meta( $existing, '_dcl_plan_id', true ) === $payment['plan_id'] && ( ! ( $args['order_id'] ?? 0 ) || (int) get_post_meta( $existing, '_dcl_order_id', true ) === (int) $args['order_id'] ), 'Pending claim purchase references differ.', 'claim_conflict' );
        }
        return [ 'state' => self::state( $id, $existing, $payment ), 'preview' => [ 'listing_id' => $id, 'claimant_id' => get_current_user_id(), 'status' => 'pending', 'checkout_required' => $payment['checkout_required'] ?? ! $payment['verified'], 'notifications' => DCL_Claim_Outbox::recipients( 'submitted' ), 'profile_effect' => '', 'existing_claim_id' => $existing ], 'execute' => static function () use ( $args, $mcp ): array { return self::submit( $args, $mcp ); } ];
    }

    public static function submit( array $args, bool $mcp = false ): array {
        return self::write( static function () use ( $args, $mcp ): array {
            $id = (int) $args['listing_id'];
            self::touch( $id );
            $submission = self::prepare_submit( $args, $mcp );
            $existing = $submission['preview']['existing_claim_id'];
            $payment = $submission['state']['payment'];
            if ( ! $existing ) {
                $existing = self::create_pending_claim( $id, self::fields( $args ), $payment );
            }
            DCL_Claim_Outbox::enqueue_pending_notice( $existing, 'submitted' );
            $checkout_required = $submission['preview']['checkout_required'];
            $checkout_url = $payment['checkout_url'];
            if ( $checkout_required && 'woocommerce' === ( $payment['provider'] ?? '' ) ) {
                $checkout_url = DCL_Claim_WooCommerce::checkout_url( (int) $existing );
            }
            return [ 'claim_id' => (int) $existing, 'listing_id' => $id, 'status' => 'pending', 'checkout_required' => $checkout_required, 'checkout_url' => $checkout_required ? $checkout_url : '' ];
        } );
    }

    private static function create_pending_claim( int $listing_id, array $fields, array $payment ): int {
        $user_id = get_current_user_id();
        $claim_id = wp_insert_post( [ 'post_type' => 'dcl_claim_listing', 'post_status' => 'draft', 'post_title' => get_the_title( $listing_id ), 'post_author' => $user_id, 'comment_status' => 'closed' ], true );
        self::check( ! is_wp_error( $claim_id ) && $claim_id, 'Could not create claim.', 'operation_failed' );
        self::touch( $listing_id, $claim_id );
        try {
            foreach ( $fields as $key => $value ) {
                self::meta( $claim_id, '_' . $key, $value );
            }
            $metadata = [
                '_listing_claimer' => $user_id,
                '_claimed_listing' => $listing_id,
                '_dcl_owner'       => (int) get_post_field( 'post_author', $listing_id ),
                '_dcl_plan_id'     => $payment['plan_id'],
                '_dcl_order_id'    => $payment['order_id'],
                '_dcl_policy'      => $payment['mode'],
            ];
            if ( ! empty( $payment['provider'] ) ) {
                $metadata['_dcl_plan_provider'] = $payment['provider'];
            }
            if ( 'pricing_plan' === $payment['mode'] && 'woocommerce' !== ( $payment['provider'] ?? '' )
                && method_exists( CheckoutServiceProvider::class, 'get_order_claim_id' ) ) {
                $metadata['_dcl_bound_checkout'] = 1;
            }
            foreach ( $metadata as $key => $value ) {
                self::meta( $claim_id, $key, $value );
            }
            DCL_Claim_Outbox::mark_notice_pending( $claim_id, 'submitted' );
            self::meta( $claim_id, '_claim_status', 'pending' );
            $published = wp_update_post( [ 'ID' => $claim_id, 'post_status' => 'publish' ], true );
            self::check( $claim_id === $published && 'publish' === get_post_status( $claim_id ), 'Could not publish claim.', 'operation_failed' );
        } catch ( Throwable $error ) {
            if ( self::$nontransactional && 'draft' === get_post_status( $claim_id ) ) {
                wp_delete_post( $claim_id, true );
            }
            throw $error;
        }
        return $claim_id;
    }

    private static function check_new_approval_context( WP_Post $claim, WP_Post $listing, int $user, array $checkpoint ): void {
        $id = $listing->ID;
        $owns_checkpoint = (int) ( $checkpoint['claim_id'] ?? 0 ) === (int) $claim->ID;
        self::check( ( $owns_checkpoint || empty( $checkpoint['claim_id'] ) ) && ! get_post_meta( $id, '_claimed_by_admin', true ) && 'claim_approved' !== self::mode( $id ), 'Another claim already owns this listing or has an approval in progress.', 'claim_conflict' );
        self::check( metadata_exists( 'post', $claim->ID, '_dcl_owner' ) && (int) get_post_meta( $claim->ID, '_dcl_owner', true ) === (int) $listing->post_author && (int) $listing->post_author !== $user, 'Listing owner changed or the legacy claim has no ownership baseline. Submit a new claim.', 'state_changed' );
        self::check( (string) get_post_meta( $claim->ID, '_dcl_policy', true ) === self::mode( $id ), 'Claim payment policy changed. Submit a new claim.', 'state_changed' );
        self::check( \Directorist\MCP\Runtime\Access_Control::public_listing( $listing ), 'Listing is no longer public.', 'claim_ineligible' );
        self::check( ! get_directorist_option( 'admin_only_claimable', 0 ) || user_can( (int) $listing->post_author, 'manage_options' ), 'Listing claim policy changed.', 'claim_ineligible' );
        self::check( ! function_exists( 'directorist_is_listing_feature_available' ) || directorist_is_listing_feature_available( 'claim_listing', $id ), 'Listing entitlement no longer permits claims.', 'claim_ineligible' );
    }

    public static function bound_claim_settlement_block( string $reason, \Directorist\DTO\Order\DTO $order, int $claim_id, stdClass $plan ): string {
        if ( $reason ) {
            return $reason;
        }

        try {
            $claim = get_post( $claim_id );
            $listing = $order->get_listing_id() ? get_post( $order->get_listing_id() ) : null;
            $user = $order->get_user_id();
            self::check( $claim && 'dcl_claim_listing' === $claim->post_type && 'publish' === $claim->post_status
                && $listing && ATBDP_POST_TYPE === $listing->post_type, 'Claim or listing unavailable.', 'claim_ineligible' );
            $previous_order = (int) get_post_meta( $claim_id, '_dcl_order_id', true );
            self::check( 'pending' === get_post_meta( $claim_id, '_claim_status', true )
                && (int) get_post_meta( $claim_id, '_claimed_listing', true ) === $listing->ID
                && (int) get_post_meta( $claim_id, '_listing_claimer', true ) === $user
                && (int) get_post_meta( $claim_id, '_dcl_plan_id', true ) === (int) $plan->id
                && 'pricing_plan' === get_post_meta( $claim_id, '_dcl_policy', true )
                && 'woocommerce' !== get_post_meta( $claim_id, '_dcl_plan_provider', true )
                && ( ! $previous_order || $previous_order === $order->get_id() ), 'The settled order no longer matches a pending claim.', 'claim_conflict' );
            $claimant = get_userdata( $user );
            self::check_native_payment_read();
            self::check( $claimant && user_can( $user, 'read' ) && empty( $claimant->spam ) && empty( $claimant->deleted )
                && get_directorist_option( 'enable_claim_listing', 1 ), 'The stored claimant is no longer eligible.', 'claim_ineligible' );
            self::check( ! empty( $plan->is_published ) && (int) $plan->directory_type_id === (int) directorist_get_listings_directory_type( $listing->ID ),
                'The selected plan is no longer available for this listing.', 'claim_plan_unavailable' );
            self::claim_plan_features( $plan );
            self::check_native_payment_read();
            self::check_new_approval_context( $claim, $listing, $user, (array) get_post_meta( $listing->ID, self::APPROVAL_CHECKPOINT, true ) );
        } catch ( \Directorist\MCP\Support\Failure $error ) {
            if ( in_array( $error->reason, [ 'claim_ineligible', 'claim_conflict', 'state_changed', 'claim_plan_unavailable' ], true ) ) {
                return __( 'Payment received for a claim that can no longer be approved.', 'directorist-claim-listing' );
            }
            throw $error;
        }

        return '';
    }

    public static function prepare_review( array $args, bool $system = false, bool $mcp = false ): array {
        global $wpdb;

        $claim = $system ? get_post( (int) $args['claim_id'] ) : self::claim( (int) $args['claim_id'] );
        self::check( $claim && 'dcl_claim_listing' === $claim->post_type && 'publish' === $claim->post_status, 'Claim unavailable.', 'not_found' );
        $id = (int) get_post_meta( $claim->ID, '_claimed_listing', true );
        $listing = get_post( $id );
        $user = (int) get_post_meta( $claim->ID, '_listing_claimer', true );
        self::check( $listing && ATBDP_POST_TYPE === $listing->post_type && $user > 0, 'Claim target or claimant unavailable.', 'not_found' );
        self::check( $system || ( self::admin() && current_user_can( 'edit_post', $id ) && current_user_can( 'edit_post', $claim->ID ) ), 'Claim review requires administrator and native edit capabilities.', 'forbidden' );
        self::check( get_directorist_option( 'enable_claim_listing', 1 ), 'Claim listing is disabled.', 'unavailable' );
        $decision = $args['decision'];
        self::check( in_array( $decision, [ 'approved', 'declined' ], true ), 'Use an approved or declined decision.' );
        $reason = sanitize_textarea_field( $args['reason'] ?? '' );
        self::check( strlen( $reason ) <= 2000, 'Review reason is too long.' );
        $status = (string) get_post_meta( $claim->ID, '_claim_status', true );
        self::check( 'pending' === $status || $status === $decision, 'Unsupported claim transition.', 'claim_conflict' );
        $claimant = get_userdata( $user );
        self::check( $claimant || '' === $wpdb->last_error, 'Could not read the claimant account.', 'operation_failed' );
        if ( 'approved' === $decision && 'pending' === $status ) {
            self::check( $claimant && user_can( $user, 'read' ) && empty( $claimant->spam ) && empty( $claimant->deleted ), 'The stored claimant is no longer eligible.', 'claim_ineligible' );
        }
        if ( $status === $decision ) { self::check( (string) get_post_meta( $claim->ID, '_dcl_review_reason', true ) === $reason, 'A completed decision cannot be edited.', 'claim_conflict' ); }
        $checkpoint = (array) get_post_meta( $id, self::APPROVAL_CHECKPOINT, true );
        $owns_checkpoint = (int) ( $checkpoint['claim_id'] ?? 0 ) === (int) $claim->ID;
        $owner = (int) $listing->post_author;
        // WordPress can reassign the listing when deleting the provisional owner. Undo the claim without replacing that author.
        $declining_deleted_claimant = $owns_checkpoint && 'declined' === $decision && ! $system && ! $claimant;
        $resume = $owns_checkpoint && ( $declining_deleted_claimant || ! empty( $checkpoint['plan_started'] ) || ! empty( $checkpoint['plan_assigned'] ) || ! empty( $checkpoint['reversing'] ) || $owner === $user );
        if ( $owns_checkpoint ) {
            $can_cancel = self::can_discard_approval( $checkpoint, $owner, $status );
            $can_resume = $resume && ( $declining_deleted_claimant || in_array( $owner, [ $checkpoint['owner'], $user ], true ) )
                && ( 'declined' === $decision ? ! $system : empty( $checkpoint['reversing'] ) );
            self::check( $user === $checkpoint['claimant'] && ( $status === $decision || $can_cancel || $can_resume ), 'This claim has an interrupted approval. Resume or decline it with the same owner and claimant.', 'state_changed' );
        }
        $payment = [];
        if ( $resume && 'approved' === $decision && 'pending' === $status ) {
            self::check_approval_visibility( $listing, $checkpoint );
            $payment = $checkpoint['payment'] ?? [];
            if ( $mcp && 'pricing_plan' === get_post_meta( $claim->ID, '_dcl_policy', true )
                && 'woocommerce' !== get_post_meta( $claim->ID, '_dcl_plan_provider', true ) ) {
                \DirectoristPricingPlan\App\MCP\Entitlements::payment_adapter();
            }
            self::check_approval_payment( $id, (int) $claim->ID, $user, $payment, $checkpoint );
            if ( isset( $payment['handoff'] ) ) {
                if ( $mcp ) {
                    \DirectoristPricingPlan\App\MCP\Entitlements::payment_adapter();
                }
                self::verify_handoff( $listing, $user, $payment['handoff'], $checkpoint );
            }
        }
        if ( 'approved' === $decision && 'pending' === $status && ! $resume ) {
            self::check_new_approval_context( $claim, $listing, $user, $checkpoint );
            $payment = self::payment( $id, $user, (int) get_post_meta( $claim->ID, '_dcl_plan_id', true ), (int) get_post_meta( $claim->ID, '_dcl_order_id', true ), $claim->ID, $mcp );
            $payment_reason = 'static_fee' === $payment['mode'] ? 'claim_fee_unsettled' : 'claim_payment_unverified';
            if ( ! empty( $payment['order_id'] ) && 'pricing_plan' === $payment['mode'] ) {
                $payment_reason = 'claim_paid_entitlement';
            }
            self::check( $payment['verified'], 'Verified payment or active plan entitlement is required.', $payment_reason );
            if ( ! empty( $payment['plan'] ) ) {
                self::native_expiration( $payment );
            }
            $old_plan = (int) get_post_meta( $id, function_exists( 'directorist_plan_key' ) ? directorist_plan_key() : '_plan_id', true );
            if ( $old_plan && in_array( $payment['mode'], [ 'free_claim', 'static_fee' ], true )
                && function_exists( 'is_pricing_plans_active' ) && is_pricing_plans_active()
                && method_exists( ListingPlanAssignmentService::class, 'get_claim_transfer_package' ) ) {
                if ( $mcp ) {
                    \DirectoristPricingPlan\App\MCP\Entitlements::payment_adapter();
                }
                $package = self::handoff_package( $listing, $user, $old_plan );
                $payment['handoff'] = [
                    'source_plan_id' => $old_plan,
                    'plan_id'        => (int) ( $package['plan_id'] ?? 0 ),
                    'package_id'     => (int) ( $package['package_id'] ?? 0 ),
                    'expires_at'     => self::handoff_expiration( $package ),
                    'featured'       => $package && $payment['featured'],
                ];
            } else {
                self::check( ! $old_plan || ! empty( $payment['plan'] ), 'The existing listing plan requires a validated replacement entitlement.', 'entitlement_blocked' );
            }
        }
        $reversing = 'declined' === $decision && 'pending' === $status && $resume;
        $listing_status = $listing->post_status;
        if ( 'approved' === $decision && 'pending' === $status ) {
            if ( $resume ) {
                $listing_status = $checkpoint['listing_status'] ?? $listing_status;
            } elseif ( isset( $payment['handoff'] ) ) {
                $listing_status = $payment['handoff']['package_id'] ? 'publish' : 'pending';
            } elseif ( ! empty( $payment['plan'] ) ) {
                $listing_status = 'publish' === directorist_get_directory_meta( directorist_get_listings_directory_type( $id ), 'edit_listing_status' ) ? 'publish' : 'pending';
            }
        } elseif ( $reversing && self::restore_listing_visibility( $checkpoint, $listing ) ) {
            $listing_status = 'publish';
        }
        return [ 'checkpoint' => $owns_checkpoint ? $checkpoint : [], 'resume' => $resume, 'state' => self::state( $id, (int) $claim->ID, $payment ) + [ 'profile' => get_user_meta( $user, '_user_type', true ), 'claimant' => [ 'id' => $user, 'status' => (int) ( $claimant->user_status ?? 0 ) ] ], 'preview' => [
            'claim_id' => (int) $claim->ID, 'listing_id' => $id, 'decision' => $decision, 'old_owner_id' => $owner,
            'new_owner_id' => $reversing && $owner === $user ? $checkpoint['owner'] : ( 'approved' === $decision && 'pending' === $status ? $user : $owner ),
            'plan_id' => (int) ( $payment['handoff']['plan_id'] ?? $payment['plan_id'] ?? 0 ), 'featured' => (bool) ( $payment['handoff']['featured'] ?? $payment['featured'] ?? get_post_meta( $id, '_featured', true ) ),
            'profile_effect' => $reversing ? 'Restore claim-related author access if changed.' : ( 'approved' === $decision && 'pending' === $status ? '_user_type=author' : '' ),
            'listing_status' => $listing_status,
            'expiration_effect' => self::expiration_effect( $payment ), 'notifications' => ! $claimant || ( $status === $decision && ! $owns_checkpoint ) ? [] : DCL_Claim_Outbox::recipients( $decision ), 'no_op' => $status === $decision && ! $owns_checkpoint,
        ], 'execute' => static function () use ( $args, $system, $mcp ): array { return self::review( $args, $system, $mcp ); } ];
    }

    public static function review( array $args, bool $system = false, bool $mcp = false ): array {
        return self::write( static function () use ( $args, $system, $mcp ): array {
            return DCL_Claim_Outbox::capture( (int) $args['claim_id'], (string) $args['decision'], static function () use ( $args, $system, $mcp ): array {
                $claim_id = (int) $args['claim_id'];
                $id = (int) get_post_meta( $claim_id, '_claimed_listing', true );
                $user = (int) get_post_meta( $claim_id, '_listing_claimer', true );
                self::touch( $id, $claim_id, $user );
                $plan = self::prepare_review( $args, $system, $mcp );
                $decision = $args['decision'];
                if ( ! $plan['preview']['no_op'] ) {
                    $checkpoint = $plan['checkpoint'];
                    $notice = [];
                    if ( 'approved' === $decision ) {
                        if ( 'approved' !== get_post_meta( $claim_id, '_claim_status', true ) ) {
                            $checkpoint = self::approve( $id, $claim_id, $user, $plan, $system );
                        }
                        if ( $system || ! empty( $checkpoint['system'] ) ) {
                            $notice['order_id'] = (int) get_post_meta( $claim_id, '_dcl_order_id', true );
                        }
                        if ( ! empty( $checkpoint['payment']['package'] ) ) {
                            $notice['assignment'] = [ $id, $checkpoint['payment']['plan_id'], (int) $checkpoint['payment']['package']['id'] ];
                        }
                        $handoff = $plan['state']['payment']['handoff'] ?? $checkpoint['payment']['handoff'] ?? [];
                        if ( ! empty( $handoff['package_id'] ) ) {
                            $notice['assignment'] = [ $id, $handoff['plan_id'], $handoff['package_id'] ];
                        }
                    } elseif ( $plan['resume'] && 'pending' === get_post_meta( $claim_id, '_claim_status', true ) ) {
                        self::reverse_approval( $id, $claim_id, $checkpoint );
                    }
                    DCL_Claim_Outbox::mark_notice_pending( $claim_id, $decision, $notice );
                    // A losing decline never modifies listing markers or ownership.
                    self::meta( $claim_id, '_dcl_review_reason', sanitize_textarea_field( $args['reason'] ?? '' ) );
                    self::meta( $claim_id, '_claim_status', $decision );
                }
                DCL_Claim_Outbox::enqueue_pending_notice( $claim_id, $decision );
                return [ 'claim_id' => $claim_id, 'listing_id' => $id, 'status' => $decision, 'owner_id' => (int) get_post_field( 'post_author', $id ), 'no_op' => $plan['preview']['no_op'],
                    'plan_purchase_required' => 'approved' === $decision && self::plan_purchase_required( false, get_post( $id ) ) ];
            } );
        } );
    }

    private static function approve( int $id, int $claim_id, int $user, array $plan, bool $system ): array {
        $checkpoint = $plan['checkpoint'];
        $old_owner = (int) get_post_field( 'post_author', $id );
        $payment = $plan['state']['payment'];
        $assigns_plan = ! empty( $payment['plan_id'] );

        if ( isset( $payment['handoff'] ) ) {
            $handoff = $payment['handoff'];
            if ( self::$nontransactional || $checkpoint ) {
                if ( ! $plan['resume'] ) {
                    $checkpoint = self::start_approval( $id, $claim_id, $old_owner, $user, $payment, $plan['preview']['listing_status'], $system );
                }
                if ( empty( $checkpoint['plan_started'] ) ) {
                    $checkpoint['plan_started'] = true;
                    $checkpoint['pending_transition_started'] = ! $handoff['package_id'];
                    self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
                }
            }
            if ( $checkpoint && defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' ) ) {
                $package_key = UserPackageRepository::LISTING_PACKAGE_META_KEY;
                if ( ! isset( $checkpoint['listing_undo'][ $package_key ] ) ) {
                    $checkpoint['listing_undo'][ $package_key ] = [
                        get_post_meta( $id, $package_key, false ),
                        self::handoff_metadata( $claim_id, $handoff )[ $package_key ],
                    ];
                    self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
                }
            }
            self::apply_handoff( $id, $claim_id, $handoff );
            if ( $checkpoint && empty( $checkpoint['plan_assigned'] ) ) {
                $checkpoint['plan_assigned'] = true;
                self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
            }
            if ( $old_owner !== $user ) {
                self::transfer_author( $id, $old_owner, $user );
            }
            if ( $handoff['package_id'] ) {
                $package = directorist_get_listing_package( $id );
                self::check_native_payment_read();
                self::check( (int) ( $package->id ?? 0 ) === $handoff['package_id'] && 'publish' === get_post_status( $id ),
                    'The claimant package or listing publication could not be verified.', 'operation_failed' );
            }
        } elseif ( self::$nontransactional || $checkpoint ) {
            if ( ! $plan['resume'] ) {
                $checkpoint = self::start_approval( $id, $claim_id, $old_owner, $user, $payment, $plan['preview']['listing_status'], $system );
            }
            if ( $assigns_plan && empty( $checkpoint['plan_assigned'] ) ) {
                if ( empty( $checkpoint['plan_started'] ) ) {
                    $checkpoint['plan_started'] = true;
                    self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
                }
                if ( 'woocommerce' === ( $payment['provider'] ?? '' ) ) {
                    $record = empty( $checkpoint['woo_undo'] ) ? static function ( array $snapshot ) use ( $id, &$checkpoint ): void {
                        $checkpoint['woo_undo'] = $snapshot;
                        self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
                    } : null;
                    DCL_Claim_WooCommerce::assign( $id, $claim_id, $payment, true, $record );
                } else {
                    self::assign_checkpointed_native_plan( $id, $payment, $checkpoint );
                }
                $checkpoint['plan_assigned'] = true;
                self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
            }
            if ( $old_owner !== $user ) {
                self::transfer_author( $id, $old_owner, $user );
            }
        } else {
            self::transfer_author( $id, $old_owner, $user );
            if ( $assigns_plan ) {
                self::assign_plan( $id, $claim_id, $payment, $plan['preview'] );
            }
        }
        self::meta( $id, '_claimed_by_admin', 1 );
        self::meta( $id, '_claim_fee', 'claim_approved' );
        self::meta( $id, '_dcl_approved_claim', $claim_id );
        update_user_meta( $user, '_user_type', 'author' );
        self::check( 'author' === get_user_meta( $user, '_user_type', true ), 'Could not save native author marker.', 'operation_failed' );
        return $checkpoint;
    }

    private static function start_approval( int $id, int $claim_id, int $owner, int $user, array $payment, string $listing_status, bool $system ): array {
        $checkpoint = [
            'claim_id'                   => $claim_id,
            'owner'                      => $owner,
            'claimant'                   => $user,
            'system'                     => $system,
            'plan_started'               => false,
            'plan_assigned'              => false,
            'listing_status'             => $listing_status,
            'pending_transition_started' => false,
            'payment'                    => array_intersect_key( $payment, array_flip( [ 'mode', 'provider', 'order_id', 'woo_order_id', 'plan_id', 'featured', 'entitlement', 'handoff' ] ) ),
            'user_type'                  => get_user_meta( $user, '_user_type', false ),
        ];
        $writes = [ '_claimed_by_admin' => [ '1' ], '_claim_fee' => [ 'claim_approved' ], '_dcl_approved_claim' => [ (string) $claim_id ] ];
        if ( isset( $payment['handoff'] ) ) {
            $writes += self::handoff_metadata( $claim_id, $payment['handoff'] );
        } elseif ( ! empty( $payment['plan'] ) ) {
            $native_plan = $payment['plan'];
            $checkpoint['payment']['plan'] = array_intersect_key( $native_plan, array_flip( [ 'id', 'type', 'interval_type', 'interval_count', 'is_featured' ] ) );
            $checkpoint['payment']['package'] = array_intersect_key( $payment['package'], array_flip( [ 'id', 'current_period_end' ] ) );
            $checkpoint['payment']['proof_id'] = (int) ( $payment['proof']['id'] ?? 0 );
            $expiration = self::native_expiration( $payment );
            $checkpoint['expiration'] = $expiration;
            $writes += [
                directorist_plan_key() => [ (string) $payment['plan_id'] ],
                '_expiry_date'         => $expiration ? [ $expiration ] : [],
                '_never_expire'        => $expiration ? [] : [ '1' ],
                '_featured'            => [ $payment['featured'] ? '1' : '0' ],
                '_listing_status'      => [ 'post_status' ],
            ];
            $package_id = self::native_package_pin( $payment );
            if ( $package_id ) {
                $writes[ UserPackageRepository::LISTING_PACKAGE_META_KEY ] = [ (string) $package_id ];
            }
        }
        foreach ( $writes as $key => $value ) {
            $checkpoint['listing_undo'][ $key ] = [ get_post_meta( $id, $key, false ), $value ];
        }
        self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
        return $checkpoint;
    }

    private static function handoff_package( WP_Post $listing, int $claimant, int $previous_plan, int $expected_package = 0 ): ?array {
        self::check( function_exists( 'is_pricing_plans_active' ) && is_pricing_plans_active()
            && method_exists( ListingPlanAssignmentService::class, 'get_claim_transfer_package' ),
            'Pricing Plans is required to finish this transfer.', 'adapter_unavailable' );
        return directorist_pricing_plans_singleton( ListingPlanAssignmentService::class )
            ->get_claim_transfer_package( $listing, $claimant, $previous_plan, $expected_package );
    }

    private static function handoff_expiration( ?array $package ): string {
        $expires_at = $package['expires_at'] ?? '';
        return '0000-00-00 00:00:00' === $expires_at ? '' : $expires_at;
    }

    private static function handoff_metadata( int $claim_id, array $handoff ): array {
        $has_package = $handoff['package_id'] > 0;
        $metadata = [
            directorist_plan_key()       => $has_package ? [ (string) $handoff['plan_id'] ] : [],
            '_expiry_date'               => $handoff['expires_at'] ? [ $handoff['expires_at'] ] : [],
            '_never_expire'              => $has_package && ! $handoff['expires_at'] ? [ '1' ] : [],
            '_featured'                  => [ $handoff['featured'] ? '1' : '0' ],
            '_listing_status'            => [ 'post_status' ],
            self::PLAN_PURCHASE_REQUIRED => $has_package ? [] : [ (string) $claim_id ],
        ];
        if ( defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' ) ) {
            $metadata[ UserPackageRepository::LISTING_PACKAGE_META_KEY ] = $has_package ? [ (string) $handoff['package_id'] ] : [];
        }

        return $metadata;
    }

    private static function verify_handoff( WP_Post $listing, int $claimant, array $handoff, array $checkpoint ): void {
        foreach ( self::handoff_metadata( (int) $checkpoint['claim_id'], $handoff ) as $key => $expected ) {
            if ( defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' ) && UserPackageRepository::LISTING_PACKAGE_META_KEY === $key
                && ! isset( $checkpoint['listing_undo'][ $key ] ) ) {
                continue;
            }
            $stored = get_post_meta( $listing->ID, $key, false );
            self::check( $stored === $expected || ( empty( $checkpoint['plan_assigned'] ) && $stored === $checkpoint['listing_undo'][ $key ][0] ),
                'Listing plan settings changed during approval.', 'state_changed' );
        }
        if ( $handoff['package_id'] ) {
            $package = self::handoff_package( $listing, $claimant, $handoff['source_plan_id'], $handoff['package_id'] );
            self::check( $package && $package['plan_id'] === $handoff['plan_id'] && self::handoff_expiration( $package ) === $handoff['expires_at'],
                'The selected package changed or no longer has room for this listing.', 'entitlement_blocked' );
        }
    }

    private static function apply_handoff( int $id, int $claim_id, array $handoff ): void {
        $status = $handoff['package_id'] ? 'publish' : 'pending';
        if ( 'pending' === $status && 'publish' === get_post_status( $id ) ) {
            directorist_set_listing_status( $id, 'pending' );
        }
        self::check( $status === get_post_status( $id ), 'The listing status could not be saved.', 'operation_failed' );

        foreach ( self::handoff_metadata( $claim_id, $handoff ) as $key => $values ) {
            if ( $values ) {
                self::meta( $id, $key, $values[0] );
            } else {
                delete_post_meta( $id, $key );
            }
            self::check( $values === get_post_meta( $id, $key, false ), 'The listing entitlement could not be saved.', 'operation_failed' );
        }
    }

    public static function can_discard_approval( array $checkpoint, int $owner, string $status ): bool {
        return empty( $checkpoint['plan_started'] ) && empty( $checkpoint['plan_assigned'] )
            && empty( $checkpoint['reversing'] ) && $owner !== $checkpoint['claimant'] && 'approved' !== $status
            && get_userdata( $checkpoint['claimant'] );
    }

    public static function clear_approval( int $id, array $checkpoint ): void {
        delete_post_meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
        self::check( ! metadata_exists( 'post', $id, self::APPROVAL_CHECKPOINT ), 'Could not clear the claim approval checkpoint.', 'operation_failed' );
    }

    private static function reverse_approval( int $id, int $claim_id, array $checkpoint ): void {
        $listing = get_post( $id );
        if ( ! self::visibility_changed( $listing, $checkpoint ) ) {
            unset( $checkpoint['visibility_before_edit'] );
        }
        $checkpoint['reversing'] = true;
        self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );

        $user = $checkpoint['claimant'];
        if ( $user === (int) get_post_field( 'post_author', $id ) ) {
            self::transfer_author( $id, $user, $checkpoint['owner'] );
        }
        if ( $claim_id === (int) get_post_meta( $id, '_dcl_approved_claim', true ) && isset( $checkpoint['user_type'] ) && [ 'author' ] !== $checkpoint['user_type'] && get_userdata( $user ) ) {
            // A separate approved claim may have independently granted Directorist author access.
            $other_approvals = get_posts( [
                'post_type' => 'dcl_claim_listing', 'post_status' => array_values( get_post_stati() ), 'fields' => 'ids', 'numberposts' => 1,
                'exclude' => [ $claim_id ],
                'meta_query' => [ [ 'key' => '_listing_claimer', 'value' => $user ], [ 'key' => '_claim_status', 'value' => 'approved' ] ],
            ] );
            if ( ! $other_approvals ) {
                self::restore_metadata( 'user', $user, '_user_type', $checkpoint['user_type'], [ 'author' ] );
            }
        }

        if ( ! empty( $checkpoint['woo_undo'] ) ) {
            DCL_Claim_WooCommerce::restore_assignment( $id, $checkpoint['woo_undo'] );
        }
        if ( empty( $checkpoint['listing_undo'] ) ) {
            // Legacy checkpoints identify the previous owner and policy, but lack the previous plan.
            $policy = (string) get_post_meta( $claim_id, '_dcl_policy', true );
            self::restore_metadata( 'post', $id, '_claim_fee', [ $policy ], [ 'claim_approved' ] );
            self::restore_metadata( 'post', $id, '_claimed_by_admin', [], [ '1' ] );
            self::restore_metadata( 'post', $id, '_dcl_approved_claim', [], [ (string) $claim_id ] );
        }
        foreach ( $checkpoint['listing_undo'] ?? [] as $key => [ $before, $written ] ) {
            self::restore_metadata( 'post', $id, $key, $before, $written );
        }
        if ( self::restore_listing_visibility( $checkpoint, get_post( $id ) ) ) {
            directorist_set_listing_status( $id, 'publish' );
            self::check( 'publish' === get_post_status( $id ), 'Could not restore the original listing status.', 'operation_failed' );
        }
    }

    private static function restore_listing_visibility( array $checkpoint, WP_Post $listing ): bool {
        return ! empty( $checkpoint['pending_transition_started'] ) && ! self::visibility_changed( $listing, $checkpoint )
            && 'pending' === $listing->post_status && '' === $listing->post_password;
    }

    public static function visibility_changed( WP_Post $listing, array $checkpoint ): bool {
        return ! empty( $checkpoint['visibility_changed'] )
            || ( isset( $checkpoint['visibility_before_edit'] ) && $listing->post_status !== $checkpoint['visibility_before_edit'] );
    }

    /** Restore a claim-owned value while leaving subsequent edits to that field intact. */
    public static function restore_metadata( string $type, int $id, string $key, array $before, array $written ): void {
        if ( $before === $written || $written !== get_metadata( $type, $id, $key, false ) ) {
            return;
        }
        if ( count( $before ) === 1 && count( $written ) === 1 ) {
            update_metadata( $type, $id, $key, wp_slash( $before[0] ) );
        } else {
            if ( $written ) {
                delete_metadata( $type, $id, $key );
                self::check( [] === get_metadata( $type, $id, $key, false ), 'Could not remove the interrupted claim value.', 'operation_failed' );
            }
            foreach ( $before as $value ) {
                add_metadata( $type, $id, $key, wp_slash( $value ) );
            }
        }
        self::check( $before === get_metadata( $type, $id, $key, false ), 'Could not restore the previous claim value.', 'operation_failed' );
    }

    private static function check_approval_visibility( WP_Post $listing, array $checkpoint ): void {
        $visible = clone $listing;
        $legacy_pending = ! array_key_exists( 'pending_transition_started', $checkpoint ) && ! empty( $checkpoint['plan_assigned'] )
            && ! empty( $checkpoint['payment']['plan'] ) && 'pending' === $checkpoint['listing_status'];
        if ( 'pending' === $listing->post_status && ( ! empty( $checkpoint['pending_transition_started'] ) || $legacy_pending ) ) {
            $visible->post_status = 'publish';
        }
        self::check( ! self::visibility_changed( $listing, $checkpoint ) && \Directorist\MCP\Runtime\Access_Control::public_listing( $visible ), 'Listing visibility changed during approval. Review the listing or decline the interrupted claim.', 'state_changed' );
    }

    private static function check_approval_payment( int $id, int $claim_id, int $user, array $payment, array $checkpoint ): void {
        $mode = $payment['mode'] ?? (string) get_post_meta( $claim_id, '_dcl_policy', true );
        if ( 'free_claim' === $mode ) {
            return;
        }
        $plan_id = $payment['plan_id'] ?? (int) get_post_meta( $claim_id, '_dcl_plan_id', true );
        if ( 'woocommerce' === ( $payment['provider'] ?? get_post_meta( $claim_id, '_dcl_plan_provider', true ) ) ) {
            $order_id = $payment['woo_order_id'] ?? (int) get_post_meta( $claim_id, '_dcl_woo_entitlement_order', true );
            DCL_Claim_WooCommerce::check_approval_payment( $id, $user, $plan_id, $order_id, $payment, ! empty( $checkpoint['plan_assigned'] ) );
            return;
        }

        $order_id = $payment['order_id'] ?? (int) get_post_meta( $claim_id, '_dcl_order_id', true );
        $proof_id = (int) ( $payment['proof_id'] ?? 0 );
        if ( ! $payment ) {
            // Older checkpoints did not record the verified order or package proof.
            if ( 'static_fee' === $mode && ! $order_id ) {
                $order_id = self::find_paid_order( $id, $user, $mode, $plan_id );
            } elseif ( 'pricing_plan' === $mode && function_exists( 'directorist_user_package_repository' ) ) {
                $package = directorist_user_package_repository()->get_package_by_plan( $user, $plan_id );
                self::check_native_payment_read();
                $proof_id = (int) ( $package->last_order_id ?? 0 );
            }
        }
        $refs = array_unique( array_filter( [ $order_id, $proof_id ] ) );
        self::check( $refs, 'The interrupted approval has no payment to verify.', 'entitlement_blocked' );
        foreach ( $refs as $ref ) {
            $order = self::native_order( $ref );
            $valid = $order && $user === (int) $order->user_id && 'paid' === $order->status
                && ( $ref !== $order_id || $id === (int) $order->listing_id )
                && ( 'static_fee' === $mode ? 'claim_listing' === $order->ref_type : 'pricing_plan' === $order->ref_type && $plan_id === (int) $order->ref )
                && ( 'pricing_plan' !== $mode || $ref !== $order_id || self::order_matches_claim( $ref, $claim_id ) )
                && self::paid( $order );
            self::check( $valid, 'The payment for this interrupted claim is no longer settled. Reconcile the order before approving the claim.', 'entitlement_blocked' );
        }
        if ( 'pricing_plan' === $mode ) {
            self::check_live_native_package( $id, $user, $plan_id, $payment, $checkpoint );
        }
    }

    private static function check_live_native_package( int $id, int $user, int $plan_id, array $payment, array $checkpoint ): void {
        self::check( is_pricing_plans_active() && function_exists( 'directorist_get_pricing_plan_by_id' ), 'Native pricing plans are unavailable.', 'entitlement_blocked' );
        $plan = directorist_get_pricing_plan_by_id( $plan_id );
        self::check_native_payment_read();
        $proof_id = (int) ( $payment['proof_id'] ?? $payment['order_id'] ?? 0 );
        $bound_order_id = self::order_claim_id( $proof_id ) ? $proof_id : 0;
        $package = self::native_claim_package( $user, $plan_id, $bound_order_id );
        $directory_id = (int) directorist_get_listings_directory_type( $id );
        self::check( $plan && ! empty( $plan->is_published ) && $directory_id === (int) $plan->directory_type_id
            && $package && empty( $package->is_legacy ) && $directory_id === (int) $package->directory_type_id
            && \DirectoristPricingPlan\App\MCP\Reader::active( $package ), 'The package for this interrupted claim is no longer active in this directory.', 'entitlement_blocked' );
        self::claim_plan_features( $plan );

        if ( isset( $payment['package'] ) ) {
            $same_order = $bound_order_id
                ? directorist_user_package_repository()->has_package_order( (int) $package->id, $bound_order_id )
                : (int) $package->last_order_id === $proof_id;
            self::check_native_payment_read();
            self::check( (int) $payment['package']['id'] === (int) $package->id && $same_order
                && $plan->type === $payment['plan']['type']
                && (string) ( $package->current_period_end ?? '' ) === (string) ( $payment['package']['current_period_end'] ?? '' ),
                'The package terms changed during approval. Decline the interrupted claim before starting a new one.', 'entitlement_blocked' );
            $listing_status = 'publish' === directorist_get_directory_meta( $directory_id, 'edit_listing_status' ) ? 'publish' : 'pending';
            self::check( $listing_status === $checkpoint['listing_status'], 'The directory listing status policy changed during this claim approval.', 'state_changed' );
        }
        if ( 'pay_per_listing' === $plan->type && isset( $checkpoint['expiration'] ) ) {
            $same_interval = $plan->interval_type === $payment['plan']['interval_type']
                && ( 'lifetime' === $plan->interval_type || (int) $plan->interval_count === (int) $payment['plan']['interval_count'] );
            self::check( $same_interval && ( 'lifetime' === $plan->interval_type || $checkpoint['expiration'] > current_time( 'mysql' ) )
                && ( $bound_order_id || ! empty( $plan->is_featured ) === (bool) $payment['featured'] ),
                'The listing plan duration expired or changed during approval.', 'entitlement_blocked' );
        }

        $featured = $payment['featured'] ?? (bool) get_post_meta( $id, '_featured', true );
        $counted = $user === (int) get_post_field( 'post_author', $id ) && 'publish' === get_post_status( $id )
            && $plan_id === (int) get_post_meta( $id, directorist_plan_key(), true );
        if ( $counted && 'package' === $plan->type && method_exists( UserPackageRepository::class, 'get_listing_usage_for_package' ) ) {
            $counted = (int) ( directorist_get_listing_package( $id )->id ?? 0 ) === (int) $package->id;
            self::check_native_payment_read();
        }
        [ $total_usage, $featured_usage ] = self::native_package_usage( $user, $plan, $featured, $package );
        self::check( self::has_package_slot( $total_usage, $counted )
            && ( ! $featured || self::has_package_slot( $featured_usage, $counted && (bool) get_post_meta( $id, '_featured', true ) ) ),
            'The package no longer has the required listing slot.', 'entitlement_blocked' );

        $plan_meta_keys = [ directorist_plan_key(), '_expiry_date', '_never_expire', '_featured', '_listing_status' ];
        if ( defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' ) ) {
            $plan_meta_keys[] = UserPackageRepository::LISTING_PACKAGE_META_KEY;
        }
        foreach ( $plan_meta_keys as $key ) {
            if ( isset( $checkpoint['listing_undo'][ $key ] ) ) {
                [ $before, $written ] = $checkpoint['listing_undo'][ $key ];
                $stored = get_post_meta( $id, $key, false );
                self::check( $written === $stored || ( empty( $checkpoint['plan_assigned'] ) && $before === $stored ), 'The listing plan settings changed during this claim approval.', 'state_changed' );
            }
        }
    }

    private static function native_package_usage( int $user, stdClass $plan, bool $include_featured, stdClass $package ): array {
        if ( 'package' === $plan->type && method_exists( UserPackageRepository::class, 'get_listing_usage_for_package' ) ) {
            $usage = directorist_user_package_repository()->get_listing_usage_for_package( $package, $plan );

            return [ $usage['listings'], $include_featured ? $usage['featured_listings'] : [] ];
        }

        $usage = directorist_package_usage();
        if ( 'pay_per_listing' === $plan->type ) {
            $total = $usage->get_total_uses( $user, $plan );
            $featured = $include_featured ? $usage->get_featured_uses( $user, $plan ) : [];
            if ( $include_featured ) {
                self::check_native_payment_read();
            }
            return [ $total, $featured ];
        }

        $scope = $usage instanceof \DirectoristPricingPlan\App\Repositories\PreMigrationUsesRepository ? $plan->directory_type_id : $plan->id;
        // Check each count before the next query can clear its database error.
        $regular_used = $usage->get_regular_listings_count( $user, (int) $scope );
        self::check_native_payment_read();
        $featured_used = $usage->get_featured_listings_count( $user, (int) $scope );
        self::check_native_payment_read();

        $total_used = $regular_used + $featured_used;
        $total_allowed = $usage->get_plan_allowed_listings( $plan );
        $featured_allowed = $usage->get_plan_allowed_featured_listings( $plan );
        return [
            [ 'allowed' => $total_allowed, 'used' => $total_used, 'remaining' => $usage->get_remaining_listings( $total_allowed, $total_used ) ],
            [ 'allowed' => $featured_allowed, 'used' => $featured_used, 'remaining' => $usage->get_remaining_listings( $featured_allowed, $featured_used ) ],
        ];
    }

    private static function has_package_slot( array $usage, bool $counted ): bool {
        return 0 !== (int) $usage['remaining'] || ( $counted && isset( $usage['used'], $usage['allowed'] ) && (int) $usage['used'] <= (int) $usage['allowed'] );
    }

    private static function native_expiration( array $payment ): string {
        $plan = $payment['plan'];
        if ( 'pay_per_listing' !== $plan['type'] ) {
            return (string) ( $payment['package']['current_period_end'] ?? '' );
        }
        if ( 'lifetime' === $plan['interval_type'] ) {
            return '';
        }
        $expiration = directorist_get_expiry_date( (int) $plan['interval_count'], $plan['interval_type'] );
        self::check( $expiration, 'The selected plan does not have a valid finite duration.', 'entitlement_blocked' );
        return $expiration;
    }

    private static function transfer_author( int $id, int $from, int $to ): void {
        global $wpdb;
        self::lock();
        $updated = $wpdb->update( $wpdb->posts, [
            'post_author'       => $to,
            'post_modified'     => current_time( 'mysql' ),
            'post_modified_gmt' => current_time( 'mysql', true ),
        ], [ 'ID' => $id, 'post_author' => $from ] );
        self::check( 1 === $updated, 'Could not update claim ownership.', 'operation_failed' );
        clean_post_cache( $id );
    }

    private static function native_package_pin( array $payment ): int {
        return 'package' === $payment['plan']['type']
            && ! empty( $payment['order_id'] ) && self::order_claim_id( (int) $payment['order_id'] )
            && defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' )
            ? (int) $payment['package']['id']
            : 0;
    }

    private static function assign_plan( int $id, int $claim_id, array $payment, array $preview ): void {
        if ( 'woocommerce' === ( $payment['provider'] ?? '' ) ) {
            DCL_Claim_WooCommerce::assign( $id, $claim_id, $payment );
            return;
        }
        $package_id = self::native_package_pin( $payment );
        if ( $package_id ) {
            self::meta( $id, UserPackageRepository::LISTING_PACKAGE_META_KEY, $package_id );
        }
        $native_plan = (object) $payment['plan'];
        $expiry_before = 'pay_per_listing' === $native_plan->type && 'lifetime' !== $native_plan->interval_type ? directorist_get_expiry_date( (int) $native_plan->interval_count, $native_plan->interval_type ) : null;
        \DirectoristPricingPlan\App\MCP\Entitlements::service()->apply_assignment( $id, (object) $payment['package'], $native_plan );
        self::check( (int) get_post_meta( $id, directorist_plan_key(), true ) === $preview['plan_id'] && get_post_status( $id ) === $preview['listing_status'] && 'post_status' === get_post_meta( $id, '_listing_status', true ), 'Native plan assignment could not be verified.', 'operation_failed' );
        $expiration = (string) get_post_meta( $id, '_expiry_date', true );
        $never = (bool) get_post_meta( $id, '_never_expire', true );
        if ( $expiry_before ) {
            $expiry_after = directorist_get_expiry_date( (int) $native_plan->interval_count, $native_plan->interval_type );
            self::check( ! $never && $expiration >= $expiry_before && $expiration <= $expiry_after, 'Native plan expiration could not be verified.', 'operation_failed' );
        } else {
            $expected = 'package' === $native_plan->type ? (string) ( $payment['package']['current_period_end'] ?? '' ) : '';
            self::check( $expected ? ! $never && $expiration === $expected : $never && '' === $expiration, 'Native package expiration could not be verified.', 'operation_failed' );
        }
        self::meta( $id, '_featured', $payment['featured'] ? 1 : 0 );
    }

    private static function assign_checkpointed_native_plan( int $id, array $payment, array &$checkpoint ): void {
        // Replay the verified plan fields even if the first attempt already moved the listing to pending.
        // The claim outbox emits the assignment event after approval is durable.
        self::check_approval_visibility( get_post( $id ), $checkpoint );
        self::meta( $id, directorist_plan_key(), $payment['plan_id'] );
        if ( defined( UserPackageRepository::class . '::LISTING_PACKAGE_META_KEY' ) ) {
            $package_key = UserPackageRepository::LISTING_PACKAGE_META_KEY;
            if ( isset( $checkpoint['listing_undo'][ $package_key ] ) ) {
                self::meta( $id, $package_key, $checkpoint['listing_undo'][ $package_key ][1][0] );
            }
        }
        $expiration = (string) $checkpoint['expiration'];
        if ( $expiration ) {
            directorist_pricing_plan_set_listing_expiry_date( $id, $expiration );
        } else {
            directorist_pricing_plan_set_listing_never_expire( $id );
        }
        self::check( $expiration === (string) get_post_meta( $id, '_expiry_date', true ) && ( '' === $expiration ) === (bool) get_post_meta( $id, '_never_expire', true ), 'Native plan expiration could not be verified.', 'operation_failed' );
        if ( 'pending' === $checkpoint['listing_status'] && 'publish' === get_post_status( $id ) ) {
            if ( empty( $checkpoint['pending_transition_started'] ) || isset( $checkpoint['visibility_before_edit'] ) ) {
                $checkpoint['pending_transition_started'] = true;
                unset( $checkpoint['visibility_before_edit'] );
                self::meta( $id, self::APPROVAL_CHECKPOINT, $checkpoint );
            }
            directorist_set_listing_status( $id, 'pending' );
        }
        self::check( get_post_status( $id ) === $checkpoint['listing_status'], 'Native plan assignment could not be verified.', 'operation_failed' );
        self::meta( $id, '_listing_status', 'post_status' );
        self::meta( $id, '_featured', $payment['featured'] ? 1 : 0 );
    }

    public static function meta( int $id, string $key, $value ): void {
        update_post_meta( $id, $key, wp_slash( $value ) );
        $stored = get_post_meta( $id, $key, true );
        self::check( is_array( $value ) ? $value === $stored : (string) $value === (string) $stored, 'Could not persist claim state.', 'operation_failed' );
    }

    private static function minor( $value, string $currency ): int {
        return \Directorist\MCP\Tool_Providers\Orders\Money::minor( \Directorist\MCP\Tool_Providers\Orders\Money::stored( $value, $currency ), $currency );
    }

    private static function expiration_effect( array $payment ): string {
        if ( ! empty( $payment['entitlement'] ) ) {
            return $payment['entitlement']['expiration'] ?: 'Plan never expires.';
        }
        if ( empty( $payment['plan'] ) ) { return ''; }
        if ( 'package' === $payment['plan']['type'] ) { return 'Package expiration: ' . ( $payment['package']['current_period_end'] ?? 'never expires' ); }
        return 'lifetime' === $payment['plan']['interval_type'] ? 'Plan never expires.' : 'Native plan duration: ' . $payment['plan']['interval_count'] . ' ' . $payment['plan']['interval_type'];
    }

    /** Resolve real native settlement, including refunds, instead of trusting a paid flag. */
    private static function paid( $order ): bool {
        $payments = directorist_payment_repository()->get( (int) $order->id );
        self::check_native_payment_read();
        $quote = class_exists( '\Directorist\Checkout\Quote' ) ? \Directorist\Checkout\Quote::decode( $order->checkout_quote ?? null ) : [];
        $checkout = method_exists( CheckoutServiceProvider::class, 'get_order_claim' ) ? CheckoutServiceProvider::get_order_claim( (int) $order->id ) : [];
        $currency = (string) ( $quote['currency'] ?? $checkout['currency'] ?? $order->currency );
        $expected = self::minor( $quote['payable']['total'] ?? $checkout['amount'] ?? $order->amount, $currency );
        if ( $currency !== (string) $order->currency ) {
            return false;
        }
        $paid = 0;
        foreach ( $payments as $payment ) {
            if ( 'paid' === $payment->status && (string) $payment->currency === $currency ) {
                $paid += self::minor( $payment->amount, $currency );
            }
        }
        global $wpdb;
        $refund = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}directorist_refunds WHERE order_id = %d AND status <> 'rejected'", (int) $order->id ) );
        self::check_native_payment_read();
        // Any refund requires native reconciliation before an ownership grant.
        return ! $refund && $paid >= $expected && ( $paid > 0 || 0 === $expected );
    }
}
