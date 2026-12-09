<?php

namespace DirectoristPricingPlan\App\Services;

defined( 'ABSPATH' ) || exit;

use Directorist\Enums\Order\Status as OrderStatus;
use Directorist\Enums\Payment\Status as PaymentStatus;
use Directorist\Order\Mutation;
use DirectoristPricingPlan\App\Enums\Order\RefType;
use DirectoristPricingPlan\App\Enums\Plan\Type as PlanType;
use DirectoristPricingPlan\App\Enums\UserPackage\Status as PackageStatus;
use DirectoristPricingPlan\App\Providers\CheckoutServiceProvider;
use DirectoristPricingPlan\App\Repositories\PlanOrderMetaRepository;
use DirectoristPricingPlan\App\Repositories\UserPackageRepository;
use WP_Error;

class PlanOrderEligibility {
    private PlanOrderMetaRepository $meta;
    private UserPackageRepository $packages;

    public function __construct( PlanOrderMetaRepository $meta, UserPackageRepository $packages ) {
        $this->meta = $meta;
        $this->packages = $packages;
    }

    public function switch_source( int $order_id ): int {
        return (int) ( $this->meta->get_by_order_id( $order_id )->switch_source_package_id ?? 0 );
    }

    public function renewal_package( object $order, object $plan ): ?object {
        return $this->packages->get_linked_package_for_order( (int) $order->id, (int) $order->user_id, (int) $plan->id );
    }

    public function switch_error( int $source_id, int $user_id, object $plan ): ?WP_Error {
        $source = $this->packages->get_by_id( $source_id );
        $period_end = $source ? $this->packages->to_dto( $source )->get_current_period_end() : null;
        if ( ! $source || ! directorist_is_package_active( $source ) || ( $period_end && $period_end <= directorist_now() ) ) {
            return new WP_Error( 'plan_switch_source_inactive', __( 'This switch order cannot be paid because the source package is no longer active.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
        }

        $active_count = $this->packages->count_active_packages_for_directory( $user_id, (int) $plan->directory_type_id );
        $source_plan = directorist_get_pricing_plan_by_id( (int) $source->plan_id );
        if ( directorist_allow_multiple_plans_per_directory_type() || 1 !== $active_count
            || (int) $source->user_id !== $user_id || (int) $source->directory_type_id !== (int) $plan->directory_type_id
            || (int) $source->plan_id === (int) $plan->id || ! empty( $source->is_recurring ) || empty( $plan->is_published )
            || PlanType::PACKAGE !== ( $source_plan->type ?? null )
            || PlanType::PACKAGE !== $plan->type
        ) {
            return new WP_Error( 'plan_switch_unavailable', __( 'This switch order cannot be paid with your current packages or directory settings.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
        }

        return null;
    }

    public function renewal_error( ?object $package, ?object $order = null ): ?WP_Error {
        if ( ! $package || ( ! directorist_allow_multiple_plans_per_directory_type() && in_array( $package->status, [ PackageStatus::ARCHIVED, PackageStatus::CANCELLED ], true ) ) ) {
            return new WP_Error( 'plan_renewal_unavailable', __( 'The package linked to this renewal is no longer eligible for renewal.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
        }

        if ( ! directorist_allow_multiple_plans_per_directory_type() && empty( $package->is_recurring )
            && ! $this->is_prepaid_renewal( $package, $order )
        ) {
            return new WP_Error( 'plan_renewal_requires_subscription', __( 'Only recurring subscription packages can be renewed when multiple plans are disabled.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
        }

        return null;
    }

    private function is_prepaid_renewal( object $package, ?object $order ): bool {
        return OrderStatus::PREPAID === ( $order->status ?? null )
            && $this->packages->has_package_order( (int) $package->id, (int) $order->id );
    }

    public function payment_error( ?WP_Error $error, object $order, ?string $gateway = null ): ?WP_Error {
        if ( $error || RefType::PRICING_PLAN !== ( $order->ref_type ?? null ) ) {
            return $error;
        }

        $plan = directorist_get_pricing_plan_by_id( (int) $order->ref );
        if ( ! $plan ) {
            $listing_id = (int) ( $order->listing_id ?? 0 );
            if ( $gateway && $listing_id
                && ( CheckoutServiceProvider::get_order_claim_id( (int) $order->id )
                    || CheckoutServiceProvider::is_claim_plan_purchase_order( $listing_id, (int) $order->id ) )
                && $this->has_full_capture( $order, $gateway )
            ) {
                // Let claim settlement reconcile the captured payment for the deleted plan.
                return null;
            }

            return new WP_Error( 'plan_order_unavailable', __( 'The plan for this order is no longer available.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
        }

        $source_id = $this->switch_source( (int) $order->id );
        if ( $source_id ) {
            return $this->switch_error( $source_id, (int) $order->user_id, $plan );
        }

        if ( $renewal = $this->renewal_package( $order, $plan ) ) {
            return $this->renewal_error( $renewal, $order );
        }

        if ( directorist_allow_multiple_plans_per_directory_type()
            || ! $this->packages->count_active_packages_for_directory( (int) $order->user_id, (int) $plan->directory_type_id )
            || ( PlanType::PAY_PER_LISTING === $plan->type && $this->packages->get_package_by_plan( (int) $order->user_id, (int) $plan->id ) )
        ) {
            return null;
        }

        if ( $gateway && OrderStatus::PENDING === $order->status && $this->has_full_capture( $order, $gateway ) ) {
            return null;
        }

        return new WP_Error( 'plan_order_active_package', __( 'This order cannot be paid because you already have an active package in this directory. Start a new plan switch if you want to change plans.', 'directorist-pricing-plans' ), [ 'status' => 409 ] );
    }

    private function has_full_capture( object $order, string $gateway ): bool {
        $total = directorist_order_payable( directorist_order_repository()->to_dto( $order ) );
        if ( $total <= 0 ) {
            return false;
        }

        $payments = directorist_payment_repository()->get_query_builder()
            ->where( 'order_id', (int) $order->id )
            ->where_in( 'method', array_unique( [ 'stripe_gateway', 'paypal_gateway', $gateway ] ) )
            ->where( 'status', PaymentStatus::PAID )
            ->where( 'currency', $order->currency )
            ->get();

        $captures = [];
        foreach ( $payments as $payment ) {
            if ( ! empty( $payment->transaction_id ) && (float) $payment->amount > 0 ) {
                $captures[$payment->method . ':' . $payment->transaction_id] = (float) $payment->amount;
            }
        }
        $precision = \Directorist\Checkout\Currency::precision( $order->currency );
        return round( array_sum( $captures ), $precision ) >= round( $total, $precision );
    }

    public function cancel_blocked_switch( WP_Error $error, object $order ): void {
        if ( RefType::PRICING_PLAN === ( $order->ref_type ?? null ) && 'plan_switch_source_inactive' === $error->get_error_code() ) {
            $this->cancel_unpaid_switch( (int) $order->id );
        }
    }

    public function cancel_source_orders( int $source_id ): void {
        $linked = $this->meta->get_query_builder()->where( 'switch_source_package_id', $source_id )->get();

        foreach ( $linked as $meta ) {
            $this->cancel_unpaid_switch( (int) $meta->order_id );
        }
    }

    private function cancel_unpaid_switch( int $order_id ): void {
        $orders = directorist_order_repository();
        $unpaid_statuses = [ OrderStatus::PENDING, OrderStatus::FAILED, OrderStatus::UNPAID ];
        if ( ! class_exists( Mutation::class ) ) {
            $orders->get_query_builder()->where( 'id', $order_id )->where_in( 'status', $unpaid_statuses )
                ->update( [ 'status' => OrderStatus::CANCELLED ] );
            return;
        }

        Mutation::run(
            static function () use ( $order_id, $orders, $unpaid_statuses ) {
                $order = Mutation::locked_row( $orders->get_query_builder()->where( 'id', $order_id ) );

                if ( $order && in_array( $order->status, $unpaid_statuses, true ) ) {
                    $orders->update_status( $order_id, OrderStatus::CANCELLED );
                }
            }
        );
    }
}
