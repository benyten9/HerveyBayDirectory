<?php

namespace DirectoristPricingPlan\App\Providers;

defined( "ABSPATH" ) || exit;

use stdClass;
use WP_Post;
use WP_REST_Request;

use Directorist\Checkout\Quote;
use Directorist\Utils\RequestValidator as DirectoristValidator;
use Directorist\Utils\Database\Query\Builder as OrderQueryBuilder;
use Directorist\Utils\Mime;
use Directorist\Contracts\PaymentInterface;
use Directorist\DTO\Order\DTO as OrderDTO;
use Directorist\DTO\Refund\DTO as RefundDTO;
use Directorist\Enums\Order\Status;
use Directorist\Enums\Payment\Status as PaymentStatus;
use Directorist\Enums\Refund\Status as RefundStatus;
use Directorist\Helpers\DateTime;
use Directorist\Order\Mutation;
use Directorist\Repositories\RefundRepository;

use DirectoristPricingPlan\App\DTO\PlanOrderMeta\DTO as PlanOrderMetaDTO;
use DirectoristPricingPlan\App\DTO\Proration\Result as ProrationResult;
use DirectoristPricingPlan\App\DTO\UserPackage\Activation as UserPackageActivationDTO;
use DirectoristPricingPlan\App\DTO\UserPackage\DTO as UserPackageDTO;
use DirectoristPricingPlan\App\Enums\UserPackage\Status as PackageStatus;
use DirectoristPricingPlan\App\Enums\Plan\FeeType;
use DirectoristPricingPlan\App\Enums\Order\RefType as OrderRefType;
use DirectoristPricingPlan\App\Enums\Plan\Interval as PlanInterval;
use DirectoristPricingPlan\App\Enums\Plan\Type as PlanType;
use DirectoristPricingPlan\App\Models\Plan;
use DirectoristPricingPlan\App\Repositories\Admin\PlanRepository;
use DirectoristPricingPlan\App\Repositories\PlanOrderMetaRepository;
use DirectoristPricingPlan\App\Repositories\UsesRepository;
use DirectoristPricingPlan\App\Utils\PlanProration;
use DirectoristPricingPlan\App\Services\ExpiredListingRenewalService;
use DirectoristPricingPlan\App\Services\ListingPlanAssignmentService;
use DirectoristPricingPlan\App\Services\PlanOrderEligibility;
use DirectoristPricingPlan\WpMVC\View\View;
use DirectoristPricingPlan\WpMVC\Contracts\Provider;
use DirectoristPricingPlan\WpMVC\Exceptions\Exception;

class CheckoutServiceProvider implements Provider {
    const CHECKOUT_TYPE         = 'plan';
    const REASSIGNMENT_META_KEY = '_directorist_pricing_plan_reassignment';
    const RENEWAL_META_KEY      = '_directorist_pricing_plan_listing_renewal';
    const CLAIM_PLAN_REASSIGNMENT = '2';
    private const CLAIM_ORDER_OPTION = 'directorist_pricing_plan_claim_order_';
    private const CLAIM_PURCHASE_REJECTION_OPTION = 'directorist_pricing_plan_claim_rejection_';
    private const CLAIM_PURCHASE_META_PREFIX = '_directorist_pricing_plan_claim_purchase_';

    /** @var ProrationResult[] Cached proration results for the current request. */
    private array $proration_results = [];

    public function boot() {
        add_action( 'directorist_before_order_create', [ $this, 'normalize_free_plan_order_amounts' ] );
        add_filter( 'directorist_checkout_process_payment', [$this, 'checkout_process_payment'], 10, 3 );
        add_filter( 'directorist_checkout_types', [$this, 'add_checkout_type'] );
        add_filter( 'directorist_checkout_quote_context', [ $this, 'add_plan_quote_context' ], 10, 3 );
        add_action( 'directorist_checkout_validation', [$this, 'validate_checkout'], 10, 2 );
        add_action( 'directorist_checkout_validate_payment_processor', [ $this, 'validate_payment_processor' ], 10, 4 );
        add_filter( 'directorist_checkout_table', [$this, 'handle_checkout_table'], 5, 4 );
        add_filter( 'directorist_checkout_subtotal', [$this, 'handle_checkout_subtotal'], 10, 3 );
        add_filter( 'directorist_checkout_total', [$this, 'handle_checkout_total'], 10, 3 );
        add_filter( 'directorist_checkout_quote_terms', [ $this, 'checkout_quote_terms' ], 10, 4 );
        add_action( 'directorist_checkout_order_saved', [ $this, 'checkout_order_saved' ], 10, 3 );
        add_action( 'directorist_checkout_create_order', [$this, 'handle_checkout_create_order'], 10, 3 );
        add_action( 'directorist_before_order_update', [ $this, 'preserve_cancelled_claim_purchase' ], 10, 2 );
        add_action( 'directorist_after_order_update', [$this, 'activate_package_after_order_updated'], 10, 2 );
        add_action( 'directorist_package_updated', [ $this, 'cancel_inactive_source_orders' ], 10, 2 );
        $eligibility = $this->order_eligibility();
        add_filter( 'directorist_order_payment_error', [ $eligibility, 'payment_error' ], 10, 3 );
        add_action( 'directorist_order_payment_blocked', [ $eligibility, 'cancel_blocked_switch' ], 10, 2 );
        add_action( 'directorist_after_order_update', [$this, 'cancel_package_after_order_unpaid'], 10, 1 );
        add_filter( 'directorist_pricing_plans_claim_checkout_rejection', [ $this, 'get_claim_checkout_rejection' ], 10, 2 );
        add_action( 'directorist_pricing_plans_claim_plan_assigned', [ $this, 'cancel_open_claim_purchase_orders' ] );
        add_filter( 'directorist_payment_receipt_order_items', [$this, 'handle_payment_receipt_order_items'], 10, 2 );
        add_filter( 'directorist_order_list_query', [$this, 'add_plan_to_order_query'], 10, 2 );
        add_filter( 'directorist_order_data', [$this, 'handle_order_data'], 10, 1 );
        add_filter( 'directorist_checkout_product_name', [$this, 'handle_checkout_product_name'], 10, 2 );
        add_filter( 'directorist_ajax_listing_submission_response', [ $this, 'handle_listing_submission_response_data' ], 10, 2 );
        add_filter( 'directorist_listing_update_args_after_preview', [ $this, 'handle_listing_status_after_preview' ], 10, 1 );
        add_action( 'atbdp_before_checkout_form_end', [ $this, 'before_checkout_form_end' ], 10 );
        add_filter( 'directorist_checkout_active_gateways', [ $this, 'handle_active_gateways' ], 40, 3 );
        add_filter( 'directorist_rest_legacy_order_valid_plan', [ $this, 'validate_legacy_order_plan' ], 10, 2 );
        add_filter( 'directorist_rest_legacy_order_data', [ $this, 'handle_legacy_order_data' ], 10, 2 );
        add_filter( 'directorist_rest_legacy_order_remaining_listings', [ $this, 'handle_legacy_order_remaining_listings' ], 10, 2 );
        add_filter( 'directorist_rest_legacy_order_remaining_featured_listings', [ $this, 'handle_legacy_order_remaining_featured_listings' ], 10, 2 );
    }

    /**
     * Ignore retained pricing and tax values when creating an order for a free plan.
     */
    public function normalize_free_plan_order_amounts( OrderDTO $order_dto ): void {
        if ( ! $order_dto->is_initialized( 'ref_type' ) || ! $order_dto->is_initialized( 'ref' )
            || OrderRefType::PRICING_PLAN !== $order_dto->get_ref_type() ) {
            return;
        }

        $plan = directorist_get_pricing_plan_by_id( (int) $order_dto->get_ref() );

        if ( $plan && FeeType::FREE === $plan->fee_type ) {
            $order_dto->set_amount( 0 )->set_sub_total( 0 )->set_tax_rate( 0 );
        }
    }

    public function checkout_process_payment( bool $process_payment, OrderDTO $order_dto, WP_REST_Request $request ) {
        if ( self::CHECKOUT_TYPE !== $request->get_param( 'checkout_type' ) ) {
            return $process_payment;
        }

        if ( ! $order_dto->is_initialized( 'ref_type' ) || ! $order_dto->is_initialized( 'ref' ) ) {
            return $process_payment;
        }

        if ( $order_dto->get_ref_type() !== OrderRefType::PRICING_PLAN || empty( $order_dto->get_ref() ) ) {
            return $process_payment;
        }

        $plan = directorist_get_pricing_plan_by_id( (int) $order_dto->get_ref() );

        if ( ! $plan ) {
            return $process_payment;
        }

        if ( directorist_plan_has_subscription( $plan ) ) {
            $quote = class_exists( Quote::class ) ? Quote::stored( $order_dto ) : [];
            if ( isset( $quote['payable'] ) ) {
                return $process_payment || ! empty( $quote['renewal'] );
            }

            if ( $this->is_trial_checkout_without_gateway( $request ) ) {
                return false;
            }

            return true;
        }

        return $process_payment;
    }

    public function validate_payment_processor( PaymentInterface $payment_processor, OrderDTO $order_dto, string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        $plan = $this->get_plan_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            return;
        }

        if ( ! directorist_plan_has_subscription( $plan ) ) {
            return;
        }
        
        if ( ! $payment_processor->supports_recurring() ) {
            throw new Exception( __( 'This payment processor does not support recurring payments.', 'directorist-pricing-plans' ), 400 );
        }
    }

    public function handle_listing_submission_response_data( array $data, array $request ) {
        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();

        if ( directorist_pricing_plans_excludes_listing( (int) ( $data['id'] ?? 0 ) ) ) {
            return $data;
        }

        if ( ! empty( $data['edited_listing'] ) ) {
            return $data;
        }

        $listing_id          = (int) $data['id'];
        $is_featured_listing = isset( $request['listing_type'] ) && 'featured' === $request['listing_type'];
        $directory_type_id   = directorist_get_listings_directory_type( $listing_id );

        if ( ! $directory_type_id ) {
            throw new \Exception( __( 'Invalid directory selected.', 'directorist-pricing-plans' ) );
        }

        $selected_plan_id       = isset( $request['plan_id'] ) ? (int) $request['plan_id'] : null;
        $current_active_package = null;
        $allow_multiple         = directorist_allow_multiple_plans_per_directory_type();

        $active_packages = directorist_user_package_repository()->get_active_packages_for_directory(
            get_current_user_id(),
            $directory_type_id
        );

        foreach ( $active_packages as $active_pkg ) {
            if ( $selected_plan_id && (int) $active_pkg->plan_id === $selected_plan_id ) {
                $current_active_package = $active_pkg;
                break;
            }
        }

        if ( \count( $active_packages ) > 1 && ! $current_active_package && ! $allow_multiple ) {
            throw new \Exception( __( 'You already have multiple active plans and cannot purchase or activate another one at this time.', 'directorist-pricing-plans' ) );
        }

        if ( \count( $active_packages ) === 1 && ( ! $selected_plan_id || (int) $active_packages[0]->plan_id === $selected_plan_id || ! $allow_multiple ) ) {
            $current_active_package = $active_packages[0]; 
        }

        // Validate if the plan id is provided or the user has an active package
        if ( ! $selected_plan_id && ! $current_active_package ) {
            throw new \Exception( __( 'A plan is required to submit listing.', 'directorist-pricing-plans' ) );
        }

        $selected_plan = null;
        $active_plan   = null;

        if ( $selected_plan_id ) {
            $selected_plan = directorist_get_pricing_plan_by_id( $selected_plan_id );

            if ( $current_active_package && (int) $current_active_package->plan_id === $selected_plan_id ) {
                $active_plan = $selected_plan;
            }
        }

        if ( $current_active_package && ! $active_plan ) {
            $active_plan = directorist_get_pricing_plan_by_id( (int) $current_active_package->plan_id );
        }

        if ( ! $selected_plan && ! $active_plan ) {
            throw new \Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        if ( $selected_plan && ! $active_plan && empty( $selected_plan->is_published ) ) {
            throw new \Exception( __( 'The selected plan is not available.', 'directorist-pricing-plans' ) );
        }

        // Prevent reuse of free one-time plans
        $this->validate_one_time_plan_usage( $selected_plan, $active_plan );

        $current_plan = $selected_plan ?? $active_plan;

        if ( (int) $current_plan->directory_type_id !== (int) $directory_type_id ) {
            throw new \Exception( __( 'The selected plan is not available for this directory.', 'directorist-pricing-plans' ) );
        }

        if ( ! $allow_multiple && $current_active_package && (int) $current_active_package->plan_id !== (int) $current_plan->id ) {
            throw new Exception( __( 'Start a plan switch from your dashboard to change this package.', 'directorist-pricing-plans' ), 409 );
        }

        update_post_meta( $listing_id, directorist_plan_key(), (int) $current_plan->id );

        if ( ! directorist_plan_has_listing_quota( $current_plan ) ) {
            throw new \Exception( directorist_plan_no_listing_quota_message() );
        }

        if ( $active_plan && (int) $active_plan->id === (int) $current_plan->id ) {
            // For package plans, validate the listing can be approved under the current active package before allowing submission,
            if ( PlanType::PACKAGE === $current_plan->type ) {
                try {
                    do_action( 'directorist_validate_listing_plan_approval', $directory_type_id, $listing_id, $is_featured_listing, $current_active_package );

                    return $data;
                } catch ( \Exception $e ) {
                    throw new \Exception( $e->getMessage() );
                }
            }
        }

        if ( ! $active_plan && PlanType::PACKAGE === $selected_plan->type ) {
            // Package plans do not allow multiple pending orders
            if ( directorist_current_user_has_pending_order( $directory_type_id, $allow_multiple ? (int) $selected_plan->id : null ) ) {
                throw new \Exception( __( 'You have a pending order. Please wait for the payment to be completed.', 'directorist-pricing-plans' ) );
            }

            // If the plan is free then assign the plan to the listing
            if ( $selected_plan->fee_type === FeeType::FREE ) {
                // Create a new order
                $order_repository = directorist_order_repository();
                $order_id         = $order_repository->create(
                    ( new OrderDTO() )
                        ->set_user_id( get_current_user_id() )
                        ->set_listing_id( $listing_id )
                        ->set_is_featured_listing( $is_featured_listing )
                        ->set_ref( (string) $selected_plan->id )
                        ->set_ref_type( OrderRefType::PRICING_PLAN )
                        ->set_currency( atbdp_get_payment_currency() )
                        ->set_amount( directorist_get_plan_effective_price( $selected_plan ) )
                        ->set_sub_total( directorist_get_plan_effective_price( $selected_plan ) )
                );

                $this->plan_order_meta_repository()->upsert_by_order_id(
                    $this->build_plan_order_meta_dto( $order_id, $selected_plan )
                );

                $order_repository->update( ( new OrderDTO() )->set_id( $order_id )->set_status( Status::PAID ) );

                return $data;
            }
        }

        // For direct purchase compatibility
        if ( $current_active_package && PlanType::PAY_PER_LISTING === $current_plan->type ) {
            $paid_order = directorist_get_paid_order_without_listing( $current_active_package->plan_id );

            if ( $paid_order ) {
                directorist_order_repository()
                    ->get_query_builder()
                    ->where( 'id', $paid_order->id )
                    ->update(
                        [
                            'listing_id'          => $listing_id,
                            'is_featured_listing' => $current_active_package->is_plan_featured,
                        ]
                    );

                if ( $current_active_package->is_plan_featured ) {
                    directorist_set_listing_featured( $listing_id );
                }

                return $data;
            }
        }

        // Set the listing status to pending if it is published
        if ( get_post_status( $listing_id ) === 'publish' ) {
            directorist_set_listing_status( $listing_id, 'pending' );
        }
        
        // Redirect to the checkout page
        $data['need_payment'] = true;
        $data['redirect_url'] = directorist_get_checkout_page_url(
            'plan', 
            [
                'plan_id'     => $current_plan->id,
                'listing_id'  => $data['id'],
                'is_featured' => $is_featured_listing ? '1' : '0',
            ]
        );
        
        return $data;
    }

    public function handle_listing_status_after_preview( array $args ): array {
        $listing_id = isset( $args['ID'] ) ? (int) $args['ID'] : 0;

        if ( ! $listing_id || directorist_pricing_plans_excludes_listing( $listing_id ) || $this->listing_has_active_package( $listing_id ) ) {
            return $args;
        }

        $args['post_status'] = 'pending';

        return $args;
    }

    private function listing_has_active_package( int $listing_id ): bool {
        return directorist_get_listing_package( $listing_id ) ? true : false;
    }

    public function validate_one_time_plan_usage( ?stdClass $selected_plan, ?stdClass $active_plan ) {
        if ( ! $selected_plan ) {
            return;
        }

        if ( ( ! $active_plan || $active_plan && $active_plan->id !== $selected_plan->id ) && $selected_plan->fee_type === FeeType::FREE && $selected_plan->interval_type !== PlanInterval::LIFETIME ) {
            $has_ever_used = directorist_user_package_repository()->has_ever_used_plan( get_current_user_id(), (int) $selected_plan->id );

            if ( $has_ever_used ) {
                throw new \Exception( __( 'This free plan has already been used and cannot be activated again.', 'directorist-pricing-plans' ) );
            }
        }
    }

    public function add_checkout_type( array $checkout_types ) {
        $checkout_types[] = self::CHECKOUT_TYPE;
        return $checkout_types;
    }

    public function add_plan_quote_context( array $context, string $checkout_type, WP_REST_Request $request ): array {
        // Keep the original field order so existing signed plan quotes remain valid.
        array_splice( $context, 2, 0, [ (int) $request->get_param( 'plan_id' ) ] );
        foreach ( [ 'is_trial', 'plan_reassignment', 'listing_renewal' ] as $key ) {
            $context[] = (int) $request->get_param( $key );
        }

        foreach ( [ 'switch_package_id', 'renew_package_id' ] as $key ) {
            if ( $request->get_param( $key ) ) {
                $context[$key] = (int) $request->get_param( $key );
            }
        }

        return $context;
    }

    public function validate_checkout( string $checkout_type, WP_REST_Request $request ) {
        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();
        if ( $checkout_type !== self::CHECKOUT_TYPE ) return;

        $validator = new DirectoristValidator( $request, new Mime );

        $validation_rules = [
            'plan_id'    => 'required|numeric',
            'listing_id' => 'numeric',
        ];

        if ( $request->has_param( 'is_featured' ) ) {
            $validation_rules['is_featured'] = 'numeric|accepted:0,1';
        }

        if ( $request->has_param( 'plan_reassignment' ) ) {
            $validation_rules['plan_reassignment'] = 'numeric|accepted:0,1,' . self::CLAIM_PLAN_REASSIGNMENT;
        }

        if ( $request->has_param( 'listing_renewal' ) ) {
            $validation_rules['listing_renewal'] = 'numeric|accepted:0,1';
        }

        $errors = $validator->validate( $validation_rules, false );

        if ( ! empty( $errors ) ) {
            throw new \Exception( array_values( $errors )[0][0], 422 );
        }

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            throw new \Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        $claim_id = $this->validate_checkout_listing_context(
            (int) $request->get_param( 'listing_id' ),
            (int) $plan->directory_type_id,
            get_current_user_id(),
            (int) $plan->id
        );
        if ( $this->validate_claim_checkout_type( $request, $claim_id ) ) {
            $this->require_no_open_claim_purchase_order( (int) $request->get_param( 'listing_id' ) );
        }
        if ( $claim_id ) {
            $this->require_no_bound_claim_checkout_order( (int) $request->get_param( 'listing_id' ), $claim_id );
        }

        if ( ! directorist_plan_has_listing_quota( $plan ) ) {
            throw new \Exception( directorist_plan_no_listing_quota_message(), 400 );
        }

        if ( $this->is_plan_reassignment( $request ) ) {
            $listing_id = (int) $request->get_param( 'listing_id' );

            if ( ! $listing_id ) {
                throw new \Exception( __( 'A listing is required for plan reassignment.', 'directorist-pricing-plans' ), 400 );
            }

            directorist_pricing_plans_singleton( ListingPlanAssignmentService::class )->validate_checkout_reassignment(
                $listing_id,
                (int) $plan->id,
                get_current_user_id()
            );
        }

        if ( '1' === (string) $request->get_param( 'listing_renewal' ) ) {
            if ( $this->is_plan_reassignment( $request ) ) {
                throw new \Exception( __( 'A listing renewal cannot also be a plan reassignment.', 'directorist-pricing-plans' ), 400 );
            }

            directorist_pricing_plans_singleton( ExpiredListingRenewalService::class )->validate_pay_per_listing_checkout(
                (int) $request->get_param( 'listing_id' ),
                (int) $plan->id,
                get_current_user_id()
            );
        }

        // Block checkout for users who already have multiple active packages for this directory,
        // unless the selected plan is already among their active packages (renewal / upgrade).
        $active_packages = directorist_user_package_repository()->get_active_packages_for_directory(
            get_current_user_id(),
            (int) $plan->directory_type_id
        );

        $active_package          = null;
        $selected_active_package = null;
        $allow_multiple          = directorist_allow_multiple_plans_per_directory_type();
        
        foreach ( $active_packages as $active_pkg ) {
            if ( (int) $active_pkg->plan_id === (int) $plan->id ) {
                $selected_active_package = $active_pkg;
                break;
            }
        }

        $this->validate_package_checkout( $request, $plan, $active_packages );

        if ( ! $selected_active_package && empty( $plan->is_published ) ) {
            throw new \Exception( __( 'The selected plan is not available.', 'directorist-pricing-plans' ), 400 );
        }

        if ( count( $active_packages ) === 1 && ( ! $allow_multiple || $selected_active_package ) ) {
            $active_package = $active_packages[0];

            // Prevent if user is switching away from an active recurring subscription
            if ( ! $allow_multiple && (int) $active_package->is_recurring === 1 && (int) $plan->id !== (int) $active_package->plan_id ) {
                throw new Exception( __( 'You must cancel your existing subscription before switching plans.', 'directorist-pricing-plans' ) );
            }
        } else if ( count( $active_packages ) > 1 ) {
            if ( ! $selected_active_package && ! $allow_multiple ) {
                throw new \Exception( __( 'You already have multiple active plans and cannot purchase or activate another one at this time.', 'directorist-pricing-plans' ) );
            }

            $active_package = $selected_active_package;
        }

        // Prevent reuse of free one-time plans
        $this->validate_one_time_plan_usage( $plan, $active_package );

        $selected_plan_type       = $plan->type;
        $active_package_plan_type = null;

        if ( $active_package ) {
            $active_package_plan_type = $active_package->plan_type;
            
            if ( $active_package_plan_type === PlanType::PAY_PER_LISTING && $selected_plan_type === PlanType::PAY_PER_LISTING && (int) $active_package->plan_id !== (int) $plan->id ) {
                throw new \Exception( __( 'You are not allowed to switch plans while on the Pay-Per-Listing plan. Please cancel your current package before switching to a different plan.', 'directorist-pricing-plans' ) );
            }

            if ( ( $selected_plan_type === PlanType::PACKAGE && $active_package->plan_type !== PlanType::PACKAGE ) ) {
                throw new \Exception( __( 'You are not allowed to switch to the Pay-Per-Listing plan from your current package. Please cancel your existing package or wait until it expires before switching to another plan.', 'directorist-pricing-plans' ) );
            }
        }

        $pending_plan_order = directorist_get_user_pending_order(
            get_current_user_id(),
            (int) $plan->directory_type_id,
            $allow_multiple ? (int) $plan->id : null
        );

        // A matching pending order is resumed by checkout; other plans retain the directory restriction.
        if ( PlanType::PAY_PER_LISTING !== $selected_plan_type && $pending_plan_order && (int) $pending_plan_order->ref !== (int) $plan->id ) {
            throw new \Exception( __( 'You have a pending order. Please wait for the payment to be completed.', 'directorist-pricing-plans' ) );
        }

        if ( PlanType::PAY_PER_LISTING !== $selected_plan_type && $pending_plan_order
            && ! directorist_pending_plan_order_matches_context( $pending_plan_order, $request->get_params() )
        ) {
            throw new Exception( __( 'Your pending order is for a different listing or checkout. Please complete or cancel it before continuing.', 'directorist-pricing-plans' ), 409 );
        }

        $is_featured_listing = $this->checkout_is_featured( $request, $plan, $claim_id );

        // Quota check only applies to package plans
        if ( PlanType::PAY_PER_LISTING !== $selected_plan_type && ! $this->has_checkout_allowed_quota( $plan, $is_featured_listing, $request ) ) {
            if ( $claim_id && $is_featured_listing ) {
                throw new Exception( __( 'This plan has no room for the featured listing. Choose a plan with available listing and featured slots.', 'directorist-pricing-plans' ), 400 );
            }
            throw new \Exception( __( 'You have reached the maximum number of allowed listings.', 'directorist-pricing-plans' ) );
        }

        // Proration only applies to package plans
        if ( PlanType::PAY_PER_LISTING !== $active_package_plan_type ) {
            $proration_result = $this->get_proration_result( $request );

            if ( ! $proration_result->is_allowed() ) {
                throw new \Exception( $proration_result->get_error_message() );
            }
        }

        $this->restore_legacy_coupon_gateway( $request );
    }

    private function order_eligibility(): PlanOrderEligibility {
        return directorist_pricing_plans_singleton( PlanOrderEligibility::class );
    }

    private function validate_package_checkout( WP_REST_Request $request, stdClass $plan, array $active_packages ): void {
        $switch_id = (int) $request->get_param( 'switch_package_id' );
        $renew_id  = (int) $request->get_param( 'renew_package_id' );
        $user_id   = get_current_user_id();
        $error     = null;

        if ( $switch_id && $renew_id ) {
            throw new Exception( __( 'A checkout cannot be both a switch and a renewal.', 'directorist-pricing-plans' ), 409 );
        }

        if ( $switch_id ) {
            $error = $this->order_eligibility()->switch_error( $switch_id, $user_id, $plan );
        } elseif ( $renew_id ) {
            $package = directorist_user_package_repository()->get_by_id( $renew_id );
            if ( ! $package || (int) $package->user_id !== $user_id || (int) $package->plan_id !== (int) $plan->id || PlanType::PACKAGE !== $plan->type ) {
                throw new Exception( __( 'This package cannot be renewed from this checkout.', 'directorist-pricing-plans' ), 409 );
            }
            $error = $this->order_eligibility()->renewal_error( $package );
        } elseif ( ! directorist_allow_multiple_plans_per_directory_type() && $active_packages
            && ( PlanType::PAY_PER_LISTING !== $plan->type || ! directorist_user_package_repository()->get_package_by_plan( $user_id, (int) $plan->id ) )
        ) {
            throw new Exception( __( 'You already have an active package in this directory. Start a plan switch or renew an eligible subscription.', 'directorist-pricing-plans' ), 409 );
        }

        if ( $error ) {
            throw new Exception( $error->get_error_message(), 409 );
        }
    }

    public function cancel_inactive_source_orders( UserPackageDTO $package, ?UserPackageDTO $previous = null ): void {
        $active = [ PackageStatus::ACTIVE, PackageStatus::CANCELLED_AT_PERIOD_END ];
        if ( $previous && in_array( $previous->get_status(), $active, true ) && ! in_array( $package->get_status(), $active, true ) ) {
            $this->order_eligibility()->cancel_source_orders( $package->get_id() );
        }
    }

    private function checkout_is_featured( WP_REST_Request $request, stdClass $plan, int $claim_id ): bool {
        if ( ! $claim_id ) {
            return '1' === (string) $request->get_param( 'is_featured' );
        }

        return PlanType::PAY_PER_LISTING === $plan->type
            ? ! empty( $plan->is_featured )
            : (bool) get_post_meta( (int) $request->get_param( 'listing_id' ), '_featured', true );
    }

    private function has_checkout_allowed_quota( stdClass $plan, bool $is_featured_listing, WP_REST_Request $request ): bool {
        $plan_type = $plan->type ?? PlanType::PACKAGE;

        if ( PlanType::PAY_PER_LISTING === $plan_type ) {
            return true;
        }

        if ( ! directorist_plan_has_listing_quota( $plan ) ) {
            return false;
        }

        $current_package  = directorist_user_package_repository()->get_current_package( get_current_user_id(), (int) $plan->directory_type_id );
        $package_usage    = directorist_package_usage( ! empty( $current_package->is_legacy ) );
        $requires_quota   = (bool) $request->get_param( 'listing_id' );
        $total_uses       = $package_usage->get_regular_uses( get_current_user_id(), $plan );
        $has_total_quota  = $this->is_checkout_usage_allowed( $total_uses, $requires_quota );

        if ( ! $has_total_quota ) {
            return false;
        }

        if ( ! $is_featured_listing ) {
            return true;
        }

        return $this->is_checkout_usage_allowed(
            $package_usage->get_featured_uses( get_current_user_id(), $plan ),
            $requires_quota
        );
    }

    private function is_checkout_usage_allowed( array $uses, bool $requires_quota ): bool {
        if ( ( $uses['remaining'] ?? 0 ) === -1 ) {
            return true;
        }

        if ( $requires_quota ) {
            return (int) ( $uses['remaining'] ?? 0 ) > 0;
        }

        return (int) ( $uses['used'] ?? 0 ) <= (int) ( $uses['allowed'] ?? 0 );
    }

    public function handle_checkout_table( string $checkout_type, float $total, float $subtotal, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) return;

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            throw new Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        $this->validate_checkout_listing_context(
            (int) $request->get_param( 'listing_id' ),
            (int) $plan->directory_type_id,
            get_current_user_id(),
            (int) $plan->id
        );

        $plan_dto         = $plan_repository->to_dto( $plan );
        $tax_amount       = directorist_compute_fixed_or_percent_amount( $plan_dto->get_tax_type(), $plan_dto->get_tax_rate(), $subtotal );
        $proration_result = $this->get_proration_result( $request );
        $upgrade_choices  = [];

        if ( class_exists( Quote::class ) && $this->is_prorated_subscription_upgrade( $plan, $request, $proration_result ) ) {
            $review          = Quote::choices( $checkout_type, $request, $subtotal, $total );
            $upgrade_choices = $review['choices'];
        }

        View::render(
            'plan-summary', apply_filters(
                'directorist_checkout_plan_summary_data', [
                    'plan'             => $plan_dto,
                    'plan_data'        => $plan,
                    'subtotal'         => $subtotal,
                    'tax_amount'       => $tax_amount,
                    'total'            => $total,
                    'proration_result' => $proration_result,
                    'upgrade_choices'  => $upgrade_choices,
                    'request'          => $request,
                ] 
            )
        );
    }

    public function handle_checkout_subtotal( float $subtotal, string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) return $subtotal;

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            throw new Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        return $this->get_proration_result( $request )->get_adjusted_price();
    }

    public function handle_checkout_total( float $total, string $checkout_type, WP_REST_Request $request ) {
        if ( $total <= 0 ) {
            return $total;
        }

        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return $total;
        }

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            throw new Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        $total += directorist_get_plan_tax_amount( $plan, $total );

        return $total;
    }

    private function has_legacy_coupon_checkout(): bool {
        return class_exists( \SWBDPCouponHandler::class )
            && ! method_exists( \SWBDPCouponHandler::class, 'apply_checkout_quote_discount' );
    }

    private function restore_legacy_coupon_gateway( WP_REST_Request $request ): void {
        $token = $request->get_param( 'checkout_quote_token' );
        if ( ! is_string( $token ) || '' === $token || $request->get_param( 'payment_gateway' )
            || ! $request->get_param( 'directorist_order_coupon' ) || ! $this->has_legacy_coupon_checkout()
            || ! class_exists( Quote::class ) ) {
            return;
        }

        // Older Coupon clears the gateway inputs when the discount covers the total.
        // Recover the gateway from the original token so Core can still validate it.
        [ $subtotal, $total ] = Quote::totals( self::CHECKOUT_TYPE, $request );
        $review = Quote::choices( self::CHECKOUT_TYPE, $request, $subtotal, $total );
        foreach ( $review['choices'] as $gateway => $quote ) {
            if ( '' !== $gateway && hash_equals( Quote::token( $quote, self::CHECKOUT_TYPE, $request ), $token ) ) {
                $request->set_param( 'payment_gateway', $gateway );
                break;
            }
        }
    }

    public function checkout_quote_terms( array $terms, string $checkout_type, WP_REST_Request $request, ?stdClass $order ): array {
        if ( self::CHECKOUT_TYPE === $checkout_type ) {
            $plan = directorist_get_pricing_plan_by_id( (int) $request->get_param( 'plan_id' ) );
        } elseif ( 'payment' === $checkout_type && $order && OrderRefType::PRICING_PLAN === $order->ref_type ) {
            $plan = directorist_get_pricing_plan_by_id( (int) $order->ref );
        } else {
            return $terms;
        }

        // The older Coupon form keeps the token for the original, undiscounted checkout.
        // Use Core's legacy pricing path until Coupon can refresh the signed quote.
        if ( ! $plan || ( ! $order && $this->has_legacy_coupon_checkout() ) ) {
            return $terms;
        }

        if ( $order ) {
            $meta      = $this->plan_order_meta_repository()->get_by_order_id( (int) $order->id );
            $recurring = ! empty( $meta->is_recurring ) && empty( $order->subscription_id );
            $trial     = ! empty( $meta->is_trial );
        } else {
            // Use the same rules as order metadata, independent of the selected gateway.
            $preview = clone $request;
            $preview->set_param( 'payment_gateway', 'preview' );
            $meta      = $this->build_checkout_plan_order_meta_dto( 0, $plan, $preview, true );
            $recurring = $meta->is_is_recurring();
            $trial     = $meta->is_is_trial();
        }

        $terms['pricing_plans'] = true;
        $tax_type               = ! empty( $plan->is_taxable ) ? $plan->tax_type : null;
        $tax_rate               = ! empty( $plan->is_taxable ) ? (float) $plan->tax_rate : null;

        if ( ! $order ) {
            $terms['tax_type'] = $tax_type;
            $terms['tax_rate'] = $tax_rate;
            $terms['due']      = \Directorist\Checkout\Quote::breakdown( $trial ? 0 : $terms['due']['subtotal'], null, null, $tax_type, $tax_rate );
        }

        if ( $recurring ) {
            $terms['recurring'] = \Directorist\Checkout\Quote::breakdown(
                directorist_get_plan_effective_price( $plan ), null, null, $tax_type, $tax_rate
            );
            $terms['schedule']  = [
                'interval'       => $plan->interval_type,
                'count'          => (int) $plan->interval_count,
                'trial_interval' => $trial ? $plan->trial_interval_type : null,
                'trial_count'    => $trial ? (int) $plan->trial_interval_count : null,
            ];
        }

        return $terms;
    }

    public function handle_checkout_create_order( OrderDTO $dto, string $checkout_type, WP_REST_Request $request ) {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();
        $plan = directorist_get_pricing_plan_by_id( (int) $request->get_param( 'plan_id' ) );

        if ( $plan && PlanType::PAY_PER_LISTING === $plan->type ) {
            $this->create_plan_checkout_order( $dto, $checkout_type, $request );
            return;
        }

        global $wpdb;

        // Serialize same-user, same-plan creation so simultaneous checkouts cannot insert duplicates.
        $lock_name = 'directorist_plan_order_' . md5( DB_NAME . $wpdb->prefix . ':' . get_current_user_id() . ':' . (int) $request->get_param( 'plan_id' ) );

        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) ) ) {
            throw new Exception( __( 'Another checkout is in progress for this plan. Please try again.', 'directorist-pricing-plans' ), 409 );
        }

        $release_lock = static function () use ( $wpdb, $lock_name ): void {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
        };
        $defer_unlock = false;

        try {
            $pending_order = directorist_get_user_pending_order( get_current_user_id(), null, (int) $request->get_param( 'plan_id' ) );

            if ( $pending_order ) {
                if ( ! directorist_pending_plan_order_matches_context( $pending_order, $request->get_params() ) ) {
                    throw new Exception( __( 'Your pending order is for a different listing or checkout. Please complete or cancel it before continuing.', 'directorist-pricing-plans' ), 409 );
                }

                $dto->set_id( (int) $pending_order->id );
                throw new Exception( __( 'You already have a pending order for this plan. Please complete its payment.', 'directorist-pricing-plans' ), 409 );
            }

            $this->create_plan_checkout_order( $dto, $checkout_type, $request );

            $attributes = $request->get_attributes();
            if ( ! empty( $attributes['directorist_persists_checkout_order'] ) ) {
                // Native checkout inserts the order after this hook returns.
                $attributes['directorist_pricing_plans_release_order_lock'] = $release_lock;
                $request->set_attributes( $attributes );
                add_action( 'shutdown', $release_lock );
                $defer_unlock = true;
            }
        } finally {
            if ( ! $defer_unlock ) {
                $release_lock();
            }
        }
    }

    private function create_plan_checkout_order( OrderDTO $dto, string $checkout_type, WP_REST_Request $request ): void {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return;
        }

        $plan = directorist_get_pricing_plan_by_id( $request->get_param( 'plan_id' ) );

        if ( ! $plan ) {
            throw new Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
        }

        $listing_id        = (int) $request->get_param( 'listing_id' );
        $claim_id          = $this->validate_checkout_listing_context(
            $listing_id,
            (int) $plan->directory_type_id,
            get_current_user_id(),
            (int) $plan->id
        );
        $purchase_required = $this->validate_claim_checkout_type( $request, $claim_id );

        if ( ! directorist_plan_has_listing_quota( $plan ) ) {
            throw new Exception( directorist_plan_no_listing_quota_message(), 400 );
        }

        $packages = directorist_user_package_repository();
        $this->validate_package_checkout( $request, $plan, $packages->get_active_packages_for_directory( get_current_user_id(), (int) $plan->directory_type_id ) );

        $plan_type = $plan->type ?? PlanType::PACKAGE;

        // Cross-plan pending orders only block package purchases when multiple plans are disabled.
        $has_pending_plan_order = directorist_current_user_has_pending_order(
            (int) $plan->directory_type_id,
            directorist_allow_multiple_plans_per_directory_type() ? (int) $plan->id : null
        );

        if ( PlanType::PAY_PER_LISTING !== $plan_type && $has_pending_plan_order ) {
            throw new Exception( __( 'You have a pending order. Please wait for the payment to be completed.', 'directorist-pricing-plans' ), 400 );
        }

        if ( $request->get_param( 'listing_id' ) ) {
            $dto->set_listing_id( $request->get_param( 'listing_id' ) );
        }

        $is_featured_listing = $this->checkout_is_featured( $request, $plan, $claim_id );
        if ( $claim_id || $is_featured_listing ) {
            $dto->set_is_featured_listing( $is_featured_listing );
        }

        $adjusted_price = $this->get_proration_result( $request )->get_adjusted_price();
        $dto->set_ref( (string) $plan->id )->set_ref_type( OrderRefType::PRICING_PLAN )->set_amount( $adjusted_price )->set_sub_total( $adjusted_price );

        if ( $adjusted_price > 0 && $plan->is_taxable ) {
            $dto->set_tax_type( $plan->tax_type )->set_tax_rate( $plan->tax_rate );
        }

        $prepared          = apply_filters( 'directorist_plan_checkout_create_order', $dto, $request, $plan );
        $attributes        = $request->get_attributes();
        $is_claim_checkout = $claim_id || $purchase_required;
        if ( $is_claim_checkout ) {
            $attributes['directorist_pricing_plans_claim_checkout'] = [
                'claim_id'          => $claim_id,
                'purchase_required' => $purchase_required,
            ];
            $request->set_attributes( $attributes );
        }

        if ( ! empty( $attributes['directorist_persists_checkout_order'] ) ) {
            if ( $prepared !== $dto ) {
                $this->replace_checkout_order_fields( $dto, $prepared );
            }

            if ( $is_claim_checkout ) {
                // Keep the order non-payable until its saved quote and claim can be linked.
                $dto->set_status( Status::CANCELLED );
            }

            return;
        }

        $create = function () use ( $prepared, $plan, $request, $is_claim_checkout, $claim_id, $listing_id, $purchase_required ): int {
            $order_id = $is_claim_checkout
                ? $this->save_claim_order( $prepared, $claim_id, $listing_id, (int) $plan->id, $purchase_required )
                : directorist_order_repository()->create( $prepared );

            if ( ! $order_id ) {
                throw new Exception( __( 'Failed to create order.', 'directorist-pricing-plans' ) );
            }

            $prepared->set_id( $order_id );
            $this->save_checkout_order_metadata( $prepared, $plan, $request );
            return $order_id;
        };

        $dto->set_id( class_exists( Mutation::class ) ? Mutation::run( $create ) : $create() );
        $this->update_checkout_listing( $prepared, $plan, $request );
    }

    private function replace_checkout_order_fields( OrderDTO $order, OrderDTO $prepared ): void {
        // Core holds the original object. Copy the replacement's initialized fields
        // and unset omissions so the repository still applies its column defaults.
        $copy_fields = \Closure::bind(
            static function ( OrderDTO $order, OrderDTO $prepared ): void {
                $fields = get_object_vars( $prepared );
                foreach ( array_keys( $fields + get_object_vars( $order ) ) as $field ) {
                    if ( 'id' === $field || ! property_exists( OrderDTO::class, $field ) ) {
                        continue;
                    }

                    if ( array_key_exists( $field, $fields ) ) {
                        $order->{$field} = $fields[$field];
                    } else {
                        unset( $order->{$field} );
                    }
                }
            },
            null,
            OrderDTO::class
        );

        $copy_fields( $order, $prepared );
    }

    public function checkout_order_saved( OrderDTO $dto, string $checkout_type, WP_REST_Request $request ): void {
        if ( self::CHECKOUT_TYPE !== $checkout_type ) {
            return;
        }

        $release_lock = $request->get_attributes()['directorist_pricing_plans_release_order_lock'] ?? null;
        try {
            $plan = directorist_get_pricing_plan_by_id( (int) $dto->get_ref() );
            if ( ! $plan ) {
                throw new Exception( __( 'Invalid plan id.', 'directorist-pricing-plans' ) );
            }

            $save = function () use ( $dto, $plan, $request ): void {
                $this->save_checkout_order_metadata( $dto, $plan, $request );
            };
            if ( class_exists( Mutation::class ) ) {
                Mutation::run( $save );
            } else {
                $save();
            }
        } catch ( \Throwable $error ) {
            // Core already inserted this order. Cancel it and release the coupon in one
            // update because Coupon counts the code even on cancelled orders.
            $cancelled = directorist_order_repository()->get_query_builder()->where( 'id', $dto->get_id() )
                ->where_in( 'status', [ Status::PENDING, Status::CANCELLED ] )
                ->update(
                    [
                        'status'               => Status::CANCELLED,
                        'coupon_code'          => null,
                        'coupon_discount'      => 0.0,
                        'coupon_discount_type' => null,
                    ]
                );

            if ( $cancelled ) {
                $dto->set_status( Status::CANCELLED )->set_coupon_code( null )->set_coupon_discount( 0.0 )->set_coupon_discount_type( null );
            }

            throw $error;
        } finally {
            if ( $release_lock ) {
                remove_action( 'shutdown', $release_lock );
                $release_lock();
            }
        }

        $this->update_checkout_listing( $dto, $plan, $request );
    }

    private function save_checkout_order_metadata( OrderDTO $dto, stdClass $plan, WP_REST_Request $request ): void {
        $quote     = class_exists( Quote::class ) ? Quote::stored( $dto ) : [];
        $meta      = $this->build_checkout_plan_order_meta_dto( $dto->get_id(), $plan, $request, ! empty( $quote['renewal'] ) );
        $source_id = (int) $request->get_param( 'switch_package_id' );
        if ( $source_id ) {
            $meta->set_switch_source_package_id( $source_id );
        }

        $attributes     = $request->get_attributes();
        $claim          = $attributes['directorist_pricing_plans_claim_checkout'] ?? null;
        $complete_claim = $claim && ! empty( $attributes['directorist_persists_checkout_order'] );
        if ( $complete_claim ) {
            $this->save_claim_order( $dto, $claim['claim_id'], (int) $request->get_param( 'listing_id' ), (int) $plan->id, $claim['purchase_required'], $meta );
        } elseif ( ! $this->plan_order_meta_repository()->upsert_by_order_id( $meta ) ) {
            throw new Exception( __( 'Failed to save the plan for this order.', 'directorist-pricing-plans' ) );
        }

        $renew_id = (int) $request->get_param( 'renew_package_id' );
        if ( $renew_id ) {
            $packages = directorist_user_package_repository();
            $packages->link_package_order( $renew_id, $dto->get_id() );
            if ( ! $packages->has_package_order( $renew_id, $dto->get_id() ) ) {
                throw new Exception( __( 'Failed to link this order to the package being renewed.', 'directorist-pricing-plans' ) );
            }
        }

        if ( $complete_claim ) {
            $dto->set_status( Status::PENDING );
        }
    }

    private function update_checkout_listing( OrderDTO $dto, stdClass $plan, WP_REST_Request $request ): void {
        if ( ! empty( $request->get_attributes()['directorist_pricing_plans_claim_checkout'] ) ) {
            return;
        }

        $listing_id = (int) $request->get_param( 'listing_id' );
        if ( $listing_id
            && $this->get_proration_result( $request )->get_adjusted_price() > 0
            && ! $this->is_plan_reassignment( $request )
            && '1' !== (string) $request->get_param( 'listing_renewal' )
        ) {
            directorist_set_listing_status( $listing_id, Status::PENDING );
        }

        if ( $this->is_plan_reassignment( $request ) && $listing_id ) {
            update_post_meta(
                $listing_id,
                self::REASSIGNMENT_META_KEY,
                [
                    'order_id' => (int) $dto->get_id(),
                    'plan_id'  => (int) $plan->id,
                ]
            );
        }

        if ( '1' === (string) $request->get_param( 'listing_renewal' ) && $request->get_param( 'listing_id' ) ) {
            update_post_meta(
                (int) $request->get_param( 'listing_id' ),
                self::RENEWAL_META_KEY,
                [
                    'order_id' => (int) $dto->get_id(),
                    'plan_id'  => (int) $plan->id,
                ]
            );
        }
    }

    private function save_claim_order( OrderDTO $dto, int $claim_id, int $listing_id, int $plan_id, bool $purchase_required, ?PlanOrderMetaDTO $saved_order_meta = null ): int {
        $repository = directorist_order_repository();
        if ( $purchase_required ) {
            // The order lock also protects against settlement between validation and order creation.
            wp_cache_delete( $listing_id, 'posts' );
            wp_cache_delete( $listing_id, 'post_meta' );
            $listing = get_post( $listing_id );
            if ( ! $listing || (int) $listing->post_author !== get_current_user_id() || ! ListingPlanAssignmentService::claim_plan_purchase_required( $listing ) ) {
                throw new Exception( __( 'This listing no longer needs a claim plan purchase.', 'directorist-pricing-plans' ), 409 );
            }

            $this->require_no_open_claim_purchase_order( $listing_id );
        } else {
            $this->require_no_bound_claim_checkout_order( $listing_id, $claim_id );
        }

        $order_id = $saved_order_meta ? $saved_order_meta->get_order_id() : (int) $repository->create( $dto );
        if ( ! $order_id ) {
            return 0;
        }

        $stored_order = $repository->get_by_id( $order_id );
        if ( $stored_order && (int) $stored_order->user_id === get_current_user_id()
            && (int) $stored_order->listing_id === $listing_id && (int) $stored_order->ref === $plan_id
            && OrderRefType::PRICING_PLAN === $stored_order->ref_type
            && ( ! $saved_order_meta || Status::CANCELLED === $stored_order->status ) ) {
            // An Assign Plan checkout must stay recognizable even after another attempt succeeds.
            $saved = $purchase_required
                ? add_post_meta( $listing_id, self::CLAIM_PURCHASE_META_PREFIX . $order_id, $plan_id, true )
                : add_option(
                    self::CLAIM_ORDER_OPTION . $order_id,
                    [
                        'claim_id' => $claim_id,
                        'currency' => $stored_order->currency,
                        'amount'   => (string) directorist_order_total_amount( $stored_order ),
                    ],
                    '',
                    false
                );

            if ( $saved ) {
                if ( ! $saved_order_meta ) {
                    return $order_id;
                }

                if ( $this->plan_order_meta_repository()->upsert_by_order_id( $saved_order_meta )
                    && $repository->get_query_builder()->where( 'id', $order_id )->where( 'status', Status::CANCELLED )
                        ->update( [ 'status' => Status::PENDING ] )
                ) {
                    return $order_id;
                }
            }
        }

        if ( ! class_exists( Mutation::class ) && ! $saved_order_meta ) {
            $repository->get_query_builder()->where( 'id', $order_id )->where( 'status', Status::PENDING )
                ->update( [ 'status' => Status::CANCELLED ] );
        }
        throw new Exception( __( 'The order could not be linked to your claim. Please try again.', 'directorist-pricing-plans' ), 503 );
    }

    private function is_prorated_subscription_upgrade( stdClass $plan, WP_REST_Request $request, ProrationResult $proration ): bool {
        return (int) $request->get_param( 'switch_package_id' ) > 0
            && 1 !== (int) $request->get_param( 'is_trial' )
            && directorist_plan_has_subscription( $plan )
            && null !== $proration->get_override_period_end()
            && $proration->get_adjusted_price() > 0;
    }

    private function build_checkout_plan_order_meta_dto( int $order_id, stdClass $plan, WP_REST_Request $request, bool $allow_recurring_upgrade = false ): PlanOrderMetaDTO {
        $is_trial     = (int) $request->get_param( 'is_trial' ) === 1 && ! empty( $plan->is_trial_enabled ) && (int) $plan->trial_interval_count > 0;
        $is_recurring = directorist_plan_has_subscription( $plan );

        if ( $is_trial && empty( $request->get_param( 'payment_gateway' ) ) ) {
            $is_recurring = false;
        }

        $interval_type       = null;
        $interval_count      = null;
        $current_period_end  = null;
        $proration_result    = $this->get_proration_result( $request );
        $plan_interval_count = $is_trial ? (int) $plan->trial_interval_count : (int) $plan->interval_count;
        $plan_interval_type  = $is_trial ? $plan->trial_interval_type : $plan->interval_type;

        if ( PlanInterval::LIFETIME !== $plan_interval_type && $plan_interval_count > 0 ) {
            $interval_type  = $plan_interval_type;
            $interval_count = $plan_interval_count;
        }

        if ( null !== $proration_result->get_extending_days() ) {
            $is_recurring = false; // Proration extensions are one-time adjustments, not recurring intervals.
        }

        // Quote-aware gateways charge the adjusted amount for the first regular billing interval.
        $recurring_upgrade = $allow_recurring_upgrade && $this->is_prorated_subscription_upgrade( $plan, $request, $proration_result );
        if ( ! $recurring_upgrade ) {
            $current_period_end = $proration_result->get_override_period_end();
            if ( $current_period_end || $proration_result->get_adjusted_price() !== directorist_get_plan_effective_price( $plan ) ) {
                $is_recurring = false;
            }
        }

        $dto = ( new PlanOrderMetaDTO )
            ->set_order_id( $order_id )
            ->set_is_recurring( (bool) $is_recurring )
            ->set_is_trial( (bool) $is_trial )
            ->set_interval_type( $interval_type )
            ->set_interval_count( $interval_count )
            ->set_extension_days( $proration_result->get_extending_days() ?? 0 )
            ->set_current_period_end( $current_period_end );

        return apply_filters( 'directorist_pricing_plan_checkout_order_meta_dto', $dto, $order_id, $plan, $request );
    }

    private function build_plan_order_meta_dto( int $order_id, stdClass $plan ): PlanOrderMetaDTO {
        $is_trial     = ! empty( $plan->is_trial_enabled ) && (int) $plan->trial_interval_count > 0;
        $is_recurring = directorist_plan_has_subscription( $plan );

        $interval_type       = null;
        $interval_count      = null;
        $plan_interval_count = $is_trial ? (int) $plan->trial_interval_count : (int) $plan->interval_count;
        $plan_interval_type  = $is_trial ? $plan->trial_interval_type : $plan->interval_type;

        if ( PlanInterval::LIFETIME !== $plan_interval_type && $plan_interval_count > 0 ) {
            $interval_type  = $plan_interval_type;
            $interval_count = $plan_interval_count;
        }

        $dto = ( new PlanOrderMetaDTO )
            ->set_order_id( $order_id )
            ->set_is_recurring( (bool) $is_recurring )
            ->set_is_trial( (bool) $is_trial )
            ->set_interval_type( $interval_type )
            ->set_interval_count( $interval_count );

        return apply_filters( 'directorist_pricing_plan_free_order_meta_dto', $dto, $order_id, $plan );
    }

    private function is_trial_checkout_without_gateway( WP_REST_Request $request ): bool {
        return (int) $request->get_param( 'is_trial' ) === 1 && empty( $request->get_param( 'payment_gateway' ) );
    }

    public function cancel_package_after_order_unpaid( OrderDTO $order_dto ) {
        if ( Status::PAID === $order_dto->get_status() ) {
            return;
        }

        if ( ! $order_dto->is_initialized( 'ref_type' ) || ! $order_dto->is_initialized( 'ref' ) ) {
            return;
        }

        if ( $order_dto->get_ref_type() !== OrderRefType::PRICING_PLAN || null === $order_dto->get_ref() ) {
            return;
        }

        if ( in_array( $order_dto->get_status(), [ Status::FAILED, Status::CANCELLED, Status::REFUNDED ], true )
            && $order_dto->is_initialized( 'listing_id' )
            && null !== $order_dto->get_listing_id()
        ) {
            $listing_id = (int) $order_dto->get_listing_id();
            $renewal    = get_post_meta( $listing_id, self::RENEWAL_META_KEY, true );

            if ( is_array( $renewal ) && (int) ( $renewal['order_id'] ?? 0 ) === (int) $order_dto->get_id() ) {
                delete_post_meta( $listing_id, self::RENEWAL_META_KEY );
            }
        }

        $user_package_repository = directorist_user_package_repository();
        $package                 = $user_package_repository->get_by_last_order_id( $order_dto->get_id() );

        if ( ! $package ) {
            return;
        }

        $user_package_repository->cancel_package( $package->id );
    }

    public function preserve_cancelled_claim_purchase( OrderDTO $update, stdClass $previous_order ): void {
        if ( Status::CANCELLED !== $previous_order->status || OrderRefType::PRICING_PLAN !== $previous_order->ref_type
            || ! $previous_order->listing_id || ! $update->is_initialized( 'status' ) ) {
            return;
        }

        $listing_id = (int) $previous_order->listing_id;
        $order_id = (int) $previous_order->id;
        $binding = self::get_order_claim( $order_id );
        if ( ! empty( $binding['claim_id'] ) ) {
            if ( in_array( $update->get_status(), [ Status::PENDING, Status::FAILED ], true ) ) {
                $update->set_status( Status::CANCELLED );
            } elseif ( Status::PAID === $update->get_status() ) {
                $this->mark_bound_claim_order_cancelled( $order_id, $binding );
            }
            return;
        }

        $assignment = self::get_plan_reassignment( $listing_id, $order_id );
        if ( empty( $assignment['claim_purchase'] ) || (int) $assignment['plan_id'] !== (int) $previous_order->ref ) {
            return;
        }

        if ( in_array( $update->get_status(), [ Status::PENDING, Status::FAILED ], true ) ) {
            $update->set_status( Status::CANCELLED );
        } elseif ( Status::PAID === $update->get_status() ) {
            // Retain the cancellation even when a late gateway payment changes the order status.
            $key = self::CLAIM_PURCHASE_META_PREFIX . $previous_order->id;
            $assignment['cancelled'] = true;
            update_post_meta( $listing_id, $key, $assignment );
            if ( $assignment !== get_post_meta( $listing_id, $key, true ) ) {
                throw new Exception( __( 'Could not preserve the cancelled listing order. Please try again.', 'directorist-pricing-plans' ), 503 );
            }
        }
    }

    public function activate_package_after_order_updated( OrderDTO $order_dto, ?stdClass $previous = null ) {
        if ( Status::PAID !== $order_dto->get_status() ) {
            return;
        }

        if ( ! $order_dto->is_initialized( 'ref_type' ) || ! $order_dto->is_initialized( 'ref' ) ) {
            return;
        }

        if ( $order_dto->get_ref_type() !== OrderRefType::PRICING_PLAN || null === $order_dto->get_ref() ) {
            return;
        }

        $order_id = (int) $order_dto->get_id();
        $plan_id = (int) $order_dto->get_ref();
        $claim_id = self::get_order_claim_id( $order_id );
        $plan = directorist_get_pricing_plan_by_id( $plan_id );
        $user_package_repository = directorist_user_package_repository();
        $listing_id = $order_dto->is_initialized( 'listing_id' ) ? (int) $order_dto->get_listing_id() : 0;
        $reassignment = $listing_id ? self::get_plan_reassignment( $listing_id, $order_id ) : [];
        $is_reassignment_order = $plan_id > 0 && (int) ( $reassignment['plan_id'] ?? 0 ) === $plan_id;
        if ( ! $plan ) {
            if ( ( $claim_id || ( $is_reassignment_order && ! empty( $reassignment['claim_purchase'] ) ) )
                && ! $user_package_repository->has_activated_package_for_order( $order_id ) ) {
                $this->record_unfulfilled_claim_purchase_refund( $order_dto, __( 'Payment received for a claim plan that is no longer available.', 'directorist-pricing-plans' ) );
            }
            return;
        }

        $claim_listing = null;
        $activated = $user_package_repository->has_activated_package_for_order( $order_id );

        if ( $claim_id && ! apply_filters( 'directorist_pricing_plans_claim_order_settled', false, $order_id ) ) {
            // A subscription can start with a trial. Check eligibility even before collecting the first charge.
            if ( ! $activated ) {
                $reason = apply_filters( 'directorist_pricing_plans_bound_claim_settlement_block', '', $order_dto, $claim_id, $plan );
                if ( $reason ) {
                    $this->refund_bound_claim_checkout( $order_dto, $reason );
                }
            }
            return;
        }

        if ( $claim_id && ! $activated ) {
            if ( $this->accept_bound_claim_checkout_payment( $order_dto, $claim_id, $listing_id ) ) {
                $this->settle_bound_claim_checkout( $order_dto, $plan, $claim_id, $listing_id );
            }
            return;
        }

        if ( ! empty( $reassignment['claim_purchase'] ) ) {
            $claim_listing = get_post( $listing_id );
            if ( ! $is_reassignment_order ) {
                return;
            }

            if ( ! empty( $reassignment['cancelled'] ) || ! $claim_listing
                || (int) $claim_listing->post_author !== $order_dto->get_user_id()
                || (int) $plan->directory_type_id !== (int) directorist_get_listings_directory_type( $listing_id )
                || ! ListingPlanAssignmentService::claim_plan_purchase_required( $claim_listing ) ) {
                if ( ! $activated ) {
                    $this->record_unfulfilled_claim_purchase_refund( $order_dto, __( 'Payment received for a cancelled or superseded Assign Plan checkout.', 'directorist-pricing-plans' ) );
                }
                return;
            }

            // A repeat callback for a cancelled checkout must follow its existing refund.
            if ( ! $activated && $this->get_claim_purchase_refunds( $order_id ) ) {
                return;
            }
        }

        if ( ! $claim_id && ! $claim_listing ) {
            if ( Status::PAID === ( $previous->status ?? null ) ) {
                return;
            }

            if ( PlanType::PACKAGE === $plan->type && ! $this->order_eligibility()->switch_source( $order_id ) ) {
                $renewal = $user_package_repository->get_linked_package_for_order( $order_id, $order_dto->get_user_id(), $plan_id );
                if ( $renewal ) {
                    if ( (int) $renewal->last_order_id !== $order_id && apply_filters( 'directorist_pricing_plans_fulfill_linked_renewal', true, $order_id ) ) {
                        $user_package_repository->renew( (int) $renewal->id, $order_id );
                    }
                    return;
                }
            }
        }

        if ( $activated ) {
            if ( $claim_listing ) {
                $package = $user_package_repository->get_package_by_order( $order_id, $order_dto->get_user_id(), (int) $plan->id );
                if ( $package ) {
                    $this->complete_plan_reassignment( $listing_id, $package, $plan, $reassignment, $claim_listing );
                }
            }
            return;
        }

        $this->apply_paid_plan_order( $order_dto, $plan, $listing_id, $reassignment, $is_reassignment_order, $claim_listing );
    }

    private function settle_bound_claim_checkout( OrderDTO $order, stdClass $plan, int $claim_id, int $listing_id ): void {
        $reason = apply_filters( 'directorist_pricing_plans_bound_claim_settlement_block', '', $order, $claim_id, $plan );
        if ( $reason ) {
            $this->refund_bound_claim_checkout( $order, $reason );
            return;
        }

        if ( ! directorist_allow_multiple_plans_per_directory_type() ) {
            $current_package = directorist_get_current_package( (int) $plan->directory_type_id, $order->get_user_id() );
            if ( $current_package && ! empty( $current_package->is_recurring ) && (int) $current_package->plan_id !== (int) $plan->id ) {
                $this->refund_bound_claim_checkout( $order, __( 'The paid claim cannot replace an existing subscription.', 'directorist-pricing-plans' ) );
                return;
            }
        }

        $activate = function () use ( $order, $plan, $listing_id ): void {
            $this->apply_paid_plan_order( $order, $plan, $listing_id, [], false, null, true );
        };

        if ( PlanType::PACKAGE !== $plan->type ) {
            $activate();
            return;
        }

        $featured = $order->is_initialized( 'is_featured_listing' ) && $order->get_is_featured_listing();
        $quota_message = __( 'The paid claim no longer has the required package quota.', 'directorist-pricing-plans' );
        if ( ! class_exists( Mutation::class ) ) {
            // Older Core versions cannot roll back package activation from an order callback.
            $usage = directorist_package_usage();
            $listings = $usage->get_total_uses( $order->get_user_id(), $plan );
            if ( 0 === (int) $listings['remaining']
                || ( $featured && 0 === (int) $usage->get_featured_uses( $order->get_user_id(), $plan )['remaining'] ) ) {
                $this->refund_bound_claim_checkout( $order, $quota_message );
                return;
            }
            $activate();
            return;
        }

        // Check the package actually selected by activation, including extension filters and plan switches.
        // Roll back that activation when the paid order can no longer grant the listing slot.
        $quota_unavailable = false;
        try {
            Mutation::run( static function () use ( $activate, $order, $plan, $listing_id, $featured, $quota_message, &$quota_unavailable ): void {
                $activate();
                $repository = directorist_user_package_repository();
                $package = Mutation::check_result( $repository->get_package_by_order( $order->get_id(), $order->get_user_id(), (int) $plan->id ) );
                if ( ! $package ) {
                    throw new Exception( __( 'Could not verify the package for the paid claim. Please try again.', 'directorist-pricing-plans' ), 503 );
                }

                $usage = $repository->get_listing_usage_for_package( $package, $plan, $listing_id );
                $quota_unavailable = 0 === (int) $usage['listings']['remaining']
                    || ( $featured && 0 === (int) $usage['featured_listings']['remaining'] );
                if ( $quota_unavailable ) {
                    throw new Exception( $quota_message, 409 );
                }
            } );
        } catch ( Exception $error ) {
            if ( ! $quota_unavailable ) {
                throw $error;
            }
            $this->refund_bound_claim_checkout( $order, $error->getMessage() );
        }
    }

    private function refund_bound_claim_checkout( OrderDTO $order, string $reason ): void {
        $order_id = $order->get_id();
        $this->mark_bound_claim_order_cancelled( $order_id, self::get_order_claim( $order_id ) );
        $this->record_unfulfilled_claim_purchase_refund( $order, $reason );
    }

    private function apply_paid_plan_order( OrderDTO $order_dto, stdClass $plan, int $listing_id, array $reassignment, bool $is_reassignment_order, ?WP_Post $claim_listing, bool $bound_claim = false ): void {
        $user_package_repository = directorist_user_package_repository();
        $order_id = (int) $order_dto->get_id();
        $old_package = $user_package_repository->get_package_by_plan( $order_dto->get_user_id(), (int) $plan->id );
        $source_id = $this->order_eligibility()->switch_source( $order_id );

        if ( $source_id ) {
            $source = $user_package_repository->get_by_id( $source_id );
            $listing_plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
            $listing_plan_repository->reassign_belonging_listings(
                (int) $order_dto->get_user_id(),
                (int) $source->plan_id,
                (int) $plan->id
            );

            if ( PlanType::PACKAGE === ( $plan->type ?? PlanType::PACKAGE ) ) {
                if ( empty( $plan->is_allowed_unlimited_listings ) ) {
                    $listing_plan_repository->make_exceeding_listings_as_private(
                        (int) $order_dto->get_user_id(),
                        (int) $plan->id,
                        (int) $plan->allowed_listings
                    );
                }

                if ( empty( $plan->is_allowed_unlimited_featured_listings ) ) {
                    $listing_plan_repository->make_exceeding_featured_listings_as_regular(
                        (int) $order_dto->get_user_id(),
                        (int) $plan->id,
                        (int) $plan->allowed_featured_listings
                    );
                }
            }
        }

        // For pay per listing plans, if package already exists (active), just handle listing publication
        if ( PlanType::PAY_PER_LISTING === $plan->type ) {
            if ( $old_package && (int) $old_package->plan_id === (int) $plan->id ) {
                if ( $listing_id ) {
                    $renewal = get_post_meta( $listing_id, self::RENEWAL_META_KEY, true );

                    $is_renewal_order = is_array( $renewal )
                        && (int) ( $renewal['order_id'] ?? 0 ) === (int) $order_dto->get_id()
                        && (int) ( $renewal['plan_id'] ?? 0 ) === (int) $plan->id;

                    if ( $is_renewal_order ) {
                        directorist_pricing_plans_singleton( ExpiredListingRenewalService::class )->complete_pay_per_listing_renewal(
                            (int) $listing_id,
                            (int) $plan->id,
                            (int) $order_dto->get_user_id()
                        );
                        $user_package_repository->link_package_order( $old_package->id, $order_dto->get_id() );
                        delete_post_meta( $listing_id, self::RENEWAL_META_KEY );
                        return;
                    }
                }

                $user_package_repository->link_package_order( $old_package->id, $order_dto->get_id() );
                if ( $bound_claim ) {
                    return;
                }

                // Package already active — just publish the listing
                if ( $listing_id ) {
                    if ( $is_reassignment_order ) {
                        $this->complete_plan_reassignment( $listing_id, $old_package, $plan, $reassignment, $claim_listing );
                        return;
                    }

                    $is_featured_listing = $order_dto->is_initialized( 'is_featured_listing' ) ? $order_dto->get_is_featured_listing() : false;
                    update_post_meta( $listing_id, directorist_plan_key(), (int) $plan->id );

                    do_action( 'directorist_after_listing_plan_approval', $listing_id, $is_featured_listing );

                    directorist_pricing_plan_apply_plan_listing_expiration( $listing_id, $plan );
                }
                return;
            }
        }

        if ( $old_package && empty( $old_package->is_trial ) && directorist_is_package_active( $old_package ) && ! directorist_allow_multiple_plans_per_directory_type() ) {
            $user_package_repository->link_package_order( (int) $old_package->id, $order_id );
        } else {
            $user_package_repository->activate_package( $this->build_package_activation_dto_from_order( $order_dto, $plan ) );
        }
        if ( $source_id ) {
            $user_package_repository->archive_switched_package( $source );
        }

        if ( $bound_claim || ! $is_reassignment_order ) {
            return;
        }

        $new_package = $claim_listing
            ? $user_package_repository->get_package_by_order( $order_id, $order_dto->get_user_id(), (int) $plan->id )
            : $user_package_repository->get_package_by_plan( $order_dto->get_user_id(), (int) $plan->id );

        if ( ! $new_package ) {
            return;
        }

        $this->complete_plan_reassignment( $listing_id, $new_package, $plan, $reassignment, $claim_listing );
    }

    private function complete_plan_reassignment( int $listing_id, stdClass $package, stdClass $plan, array $reassignment, ?WP_Post $claim_listing ): void {
        $service = directorist_pricing_plans_singleton( ListingPlanAssignmentService::class );
        if ( $claim_listing ) {
            $service->apply_claim_plan_purchase( $claim_listing, $package, $plan );
            $this->cancel_open_claim_purchase_orders( $listing_id );
            do_action( 'directorist_pricing_plans_claim_plan_purchased', $listing_id );
        } else {
            $service->apply_assignment( $listing_id, $package, $plan );
        }
        delete_post_meta( $listing_id, self::REASSIGNMENT_META_KEY, $reassignment );
    }

    private function require_no_open_claim_purchase_order( int $listing_id ): void {
        if ( $this->get_open_claim_purchase_orders( $listing_id, get_current_user_id() ) ) {
            throw new Exception( __( 'You already have an order for this listing. Continue payment from My Orders.', 'directorist-pricing-plans' ), 409 );
        }
    }

    private function get_open_claim_purchase_orders( int $listing_id, int $user_id ): array {
        $orders = $this->get_listing_plan_orders( $listing_id, $user_id, [ Status::PENDING, Status::FAILED ] );

        return array_filter(
            $orders,
            static function ( stdClass $order ) use ( $listing_id ): bool {
                $assignment = self::get_plan_reassignment( $listing_id, (int) $order->id );

                return ! empty( $assignment['claim_purchase'] ) && (int) ( $assignment['plan_id'] ?? 0 ) === (int) $order->ref;
            }
        );
    }

    private function get_listing_plan_orders( int $listing_id, int $user_id, array $statuses ): array {
        global $wpdb;
        $orders = directorist_order_repository()->get_query_builder()
            ->select( 'id', 'ref', 'status' )
            ->where( 'listing_id', $listing_id )
            ->where( 'user_id', $user_id )
            ->where( 'ref_type', OrderRefType::PRICING_PLAN )
            ->where_in( 'status', $statuses )
            ->get();

        if ( '' !== $wpdb->last_error ) {
            throw new Exception( __( 'Could not check existing orders for this listing. Please try again.', 'directorist-pricing-plans' ), 503 );
        }

        return $orders;
    }

    private function get_bound_claim_orders( int $listing_id, int $user_id, int $claim_id, array $statuses ): array {
        return array_filter(
            $this->get_listing_plan_orders( $listing_id, $user_id, $statuses ),
            static function ( stdClass $order ) use ( $claim_id ): bool {
                $binding = self::get_order_claim( (int) $order->id );
                return $claim_id === (int) ( $binding['claim_id'] ?? 0 ) && empty( $binding['cancelled'] );
            }
        );
    }

    private function require_no_bound_claim_checkout_order( int $listing_id, int $claim_id ): void {
        $orders = $this->get_bound_claim_orders( $listing_id, get_current_user_id(), $claim_id, [ Status::PENDING, Status::FAILED, Status::PAID ] );
        if ( $orders ) {
            throw new Exception( __( 'You already have an order for this claim. Check its status or continue payment from My Orders.', 'directorist-pricing-plans' ), 409 );
        }
    }

    private function mark_bound_claim_order_cancelled( int $order_id, array $binding ): void {
        $binding['cancelled'] = true;
        update_option( self::CLAIM_ORDER_OPTION . $order_id, $binding, false );
        if ( $binding !== self::get_order_claim( $order_id ) ) {
            throw new Exception( __( 'Could not preserve the cancelled claim order. Please try again.', 'directorist-pricing-plans' ), 503 );
        }
    }

    private function accept_bound_claim_checkout_payment( OrderDTO $order, int $claim_id, int $listing_id ): bool {
        $order_id = (int) $order->get_id();
        $binding = self::get_order_claim( $order_id );
        if ( empty( $binding['cancelled'] ) ) {
            foreach ( $this->get_bound_claim_orders( $listing_id, $order->get_user_id(), $claim_id, [ Status::PAID ] ) as $paid_order ) {
                if ( $order_id !== (int) $paid_order->id && apply_filters( 'directorist_pricing_plans_claim_order_settled', false, (int) $paid_order->id ) ) {
                    $this->mark_bound_claim_order_cancelled( $order_id, $binding );
                    $binding['cancelled'] = true;
                    break;
                }
            }
        }
        if ( ! empty( $binding['cancelled'] ) ) {
            $this->record_unfulfilled_claim_purchase_refund( $order, __( 'Payment received for a cancelled or superseded claim checkout.', 'directorist-pricing-plans' ) );
            return false;
        }

        // Earlier versions could leave multiple open orders for one claim.
        $repository = directorist_order_repository();
        foreach ( $this->get_bound_claim_orders( $listing_id, $order->get_user_id(), $claim_id, [ Status::PENDING, Status::FAILED ] ) as $open_order ) {
            $repository->update_status( (int) $open_order->id, Status::CANCELLED );
        }

        return true;
    }

    public function cancel_open_claim_purchase_orders( int $listing_id ): void {
        $cancel = function () use ( $listing_id ): void {
            $user_id = (int) get_post_field( 'post_author', $listing_id );
            $repository = directorist_order_repository();

            foreach ( $this->get_open_claim_purchase_orders( $listing_id, $user_id ) as $order ) {
                $repository->update_status( (int) $order->id, Status::CANCELLED );
            }
        };

        if ( class_exists( Mutation::class ) ) {
            Mutation::run( $cancel );
        } else {
            $cancel();
        }
    }

    private function get_claim_purchase_refunds( int $order_id ): array {
        return ( new RefundRepository() )->get_query_builder()
            ->where( 'order_id', $order_id )
            ->where_in( 'status', [ RefundStatus::PENDING, RefundStatus::PROCESSING, RefundStatus::PAID ] )
            ->get();
    }

    public function get_claim_checkout_rejection( string $reason, OrderDTO $order ): string {
        $order_id = $order->get_id();
        $key = self::CLAIM_PURCHASE_REJECTION_OPTION . $order_id;
        // Gateway callbacks must read a rejection that survived the ledger transaction.
        wp_cache_delete( $key, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        $rejection = (string) get_option( $key, '' );
        if ( '' !== $rejection ) {
            return $rejection;
        }

        // Recover rejections settled before the order-level marker was introduced.
        if ( self::get_order_claim_id( $order_id ) || ( $order->is_initialized( 'listing_id' )
            && self::is_claim_plan_purchase_order( (int) $order->get_listing_id(), $order_id ) ) ) {
            $refunds = $this->get_claim_purchase_refunds( $order_id );
            if ( $refunds && ! directorist_user_package_repository()->has_activated_package_for_order( $order_id ) ) {
                return (string) $refunds[0]->reason ?: __( 'The claim checkout could not be fulfilled.', 'directorist-pricing-plans' );
            }
        }

        return $reason;
    }

    private function record_unfulfilled_claim_purchase_refund( OrderDTO $order, string $reason ): void {
        // Recurring checkouts also need to stop billing when the first charge is zero.
        $key = self::CLAIM_PURCHASE_REJECTION_OPTION . $order->get_id();
        if ( ! get_option( $key ) && ! add_option( $key, $reason, '', false ) && ! get_option( $key ) ) {
            throw new Exception( __( 'Could not preserve the rejected claim checkout. Please try again.', 'directorist-pricing-plans' ), 503 );
        }

        $paid = 0.0;
        foreach ( directorist_payment_repository()->get( $order->get_id() ) as $payment ) {
            if ( PaymentStatus::PAID === $payment->status && $order->get_currency() === $payment->currency ) {
                $paid += (float) $payment->amount;
            }
        }

        // The local ledger can request a refund but cannot attest to a gateway refund.
        $refunds = $this->get_claim_purchase_refunds( $order->get_id() );
        $amount = round( min( $paid, directorist_order_payable( $order ) ) - array_sum( array_column( $refunds, 'amount' ) ), 2 );

        if ( $amount > 0 ) {
            ( new RefundRepository() )->create(
                ( new RefundDTO() )
                    ->set_order_id( $order->get_id() )
                    ->set_amount( $amount )
                    ->set_status( RefundStatus::PENDING )
                    ->set_reason( $reason )
            );
        }
    }

    private static function get_plan_reassignment( int $listing_id, int $order_id ): array {
        $purchase = get_post_meta( $listing_id, self::CLAIM_PURCHASE_META_PREFIX . $order_id, true );
        if ( is_array( $purchase ) ) {
            return $purchase;
        }
        if ( (int) $purchase ) {
            return [ 'order_id' => $order_id, 'plan_id' => (int) $purchase, 'claim_purchase' => true ];
        }

        $reassignment = get_post_meta( $listing_id, self::REASSIGNMENT_META_KEY, true );

        return is_array( $reassignment ) && $order_id === (int) ( $reassignment['order_id'] ?? 0 ) ? $reassignment : [];
    }

    public static function is_claim_plan_purchase_order( int $listing_id, int $order_id ): bool {
        return ! empty( self::get_plan_reassignment( $listing_id, $order_id )['claim_purchase'] );
    }

    public static function get_order_claim_id( int $order_id ): int {
        return (int) ( self::get_order_claim( $order_id )['claim_id'] ?? 0 );
    }

    public static function get_order_claim( int $order_id ): array {
        return (array) get_option( self::CLAIM_ORDER_OPTION . $order_id, [] );
    }

    private function build_package_activation_dto_from_order( OrderDTO $order_dto, stdClass $plan ): UserPackageActivationDTO {
        $activation_dto = ( new UserPackageActivationDTO )
            ->set_user_id( $order_dto->get_user_id() )
            ->set_plan( $plan )
            ->set_order_id( $order_dto->get_id() );

        $order_meta = $this->plan_order_meta_repository()->get_by_order_id( $order_dto->get_id() );

        if ( ! $order_meta ) {
            return $activation_dto;
        }

        if ( ! empty( $order_meta->is_trial ) ) {
            $activation_dto->set_is_trial( true );
        }

        $activation_dto->set_is_recurring( ! empty( $order_meta->is_recurring ) );

        if ( null !== $order_meta->interval_type ) {
            $activation_dto->set_interval_type( $order_meta->interval_type );
        }

        if ( null !== $order_meta->interval_count ) {
            $activation_dto->set_interval_count( (int) $order_meta->interval_count );
        }

        $activation_dto->set_extension_days( (int) ( $order_meta->extension_days ?? 0 ) );

        if ( ! empty( $order_meta->current_period_end ) ) {
            $activation_dto->set_current_period_end( new DateTime( $order_meta->current_period_end ) );
        }

        return $activation_dto;
    }

    public function handle_payment_receipt_order_items( array $order_items, OrderDTO $order ) {
        if ( ! $order->is_initialized( 'ref_type' ) || ! $order->is_initialized( 'ref' ) ) {
            return $order_items;
        }

        if ( $order->get_ref_type() !== OrderRefType::PRICING_PLAN || null === $order->get_ref() ) {
            return $order_items;
        }

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( (int) $order->get_ref() );
        $quote           = class_exists( Quote::class ) ? Quote::stored( $order ) : [];
        $price           = $quote['payable']['subtotal'] ?? $order->get_amount();

        $order_meta_repo = directorist_pricing_plans_singleton( PlanOrderMetaRepository::class );
        $order_meta      = $order_meta_repo->get_by_order_id( $order->get_id() );

        if ( ! isset( $quote['payable'] ) && $order_meta && (int) $order_meta->is_trial === 1 ) {
            $price = directorist_get_plan_effective_price( $plan );
        }

        $order_items[] = [
            'title' => $plan->title,
            'desc'  => $plan->description,
            'price' => $price,
        ];

        return $order_items;
    }

    public function add_plan_to_order_query( OrderQueryBuilder $query ): OrderQueryBuilder {
        $query->columns[] = 'pricing_plan.title as plan_title';
        
        return $query->left_join(
            Plan::get_table_name() . ' as pricing_plan',
            function( $join ) {
                $join->on_column( 'd_order.ref', '=', 'pricing_plan.id' )
                     ->on( 'd_order.ref_type', '=', OrderRefType::PRICING_PLAN );
            }
        );
    }

    public function handle_order_data( $order ) {
        if ( OrderRefType::PRICING_PLAN !== $order->ref_type ) {
            return $order;
        }

        $order->order_type = ! empty( $order->plan_title )
            ? sprintf( __( 'Pricing Plan - %s', 'directorist-pricing-plans' ), $order->plan_title )
            : __( 'Pricing Plan', 'directorist-pricing-plans' );

        if ( in_array( $order->status, [ Status::PENDING, Status::FAILED, Status::CANCELLED ], true ) ) {
            $error = directorist_get_plan_order_payment_error( $order );
            if ( $error && ( Status::CANCELLED !== $order->status || 'plan_switch_source_inactive' === $error->get_error_code() ) ) {
                $order->payment_block_reason = $error->get_error_message();
            }
        }

        return $order;
    }

    public function validate_legacy_order_plan( bool $valid, int $plan_id ): bool {
        return $valid || (bool) directorist_get_pricing_plan_by_id( $plan_id );
    }

    public function handle_legacy_order_data( array $data, $order ): array {
        if ( OrderRefType::PRICING_PLAN !== ( $order->ref_type ?? '' ) ) {
            return $data;
        }

        $plan = directorist_get_pricing_plan_by_id( (int) $order->ref );

        if ( ! $plan ) {
            return $data;
        }

        $data['plan']      = (int) $plan->id;
        $data['directory'] = (int) $plan->directory_type_id;

        return $data;
    }

    public function handle_legacy_order_remaining_listings( int $remaining, $order ): int {
        return $this->get_legacy_order_remaining_quota( $remaining, $order, false );
    }

    public function handle_legacy_order_remaining_featured_listings( int $remaining, $order ): int {
        return $this->get_legacy_order_remaining_quota( $remaining, $order, true );
    }

    private function get_legacy_order_remaining_quota( int $remaining, $order, bool $is_featured_listing ): int {
        if ( OrderRefType::PRICING_PLAN !== ( $order->ref_type ?? '' ) ) {
            return $remaining;
        }

        $plan = directorist_get_pricing_plan_by_id( (int) $order->ref );

        if ( ! $plan ) {
            return $remaining;
        }

        $usage = directorist_pricing_plans_singleton( UsesRepository::class )
            ->get_listings_uses( (int) $order->user_id, $plan, $is_featured_listing );

        return (int) ( $usage['remaining'] ?? $remaining );
    }

    public function handle_checkout_product_name( string $product_name, OrderDTO $dto ) {
        if ( ! $dto->is_initialized( 'ref_type' ) || ! $dto->is_initialized( 'ref' ) ) {
            return $product_name;
        }
    
        if ( OrderRefType::PRICING_PLAN !== $dto->get_ref_type() || null === $dto->get_ref() ) {
            return $product_name;
        }

        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $dto->get_ref() );

        return $plan->title;
    }

    public function before_checkout_form_end() {
        if ( isset( $_GET['directory_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<input type="hidden" name="directory_type" value="' . esc_attr( sanitize_text_field( wp_unslash( $_GET['directory_type'] ) ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        if ( isset( $_GET['listing_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<input type="hidden" name="listing_id" value="' . esc_attr( absint( $_GET['listing_id'] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        if ( isset( $_GET['is_featured'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<input type="hidden" name="is_featured" value="' . esc_attr( absint( $_GET['is_featured'] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        if ( isset( $_GET['plan_reassignment'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<input type="hidden" name="plan_reassignment" value="' . esc_attr( absint( $_GET['plan_reassignment'] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }

        foreach ( [ 'switch_package_id', 'renew_package_id' ] as $key ) {
            if ( isset( $_GET[$key] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( absint( $_GET[$key] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            }
        }

        if ( isset( $_GET['listing_renewal'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            echo '<input type="hidden" name="listing_renewal" value="' . esc_attr( absint( $_GET['listing_renewal'] ) ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }
    }

    private function get_plan_by_id( int $plan_id ): ?stdClass {
        $plan_repository = directorist_pricing_plans_singleton( PlanRepository::class );
        $plan            = $plan_repository->get_by_id( $plan_id );

        return $plan;
    }

    private function is_plan_reassignment( WP_REST_Request $request ): bool {
        return in_array( (string) $request->get_param( 'plan_reassignment' ), [ '1', self::CLAIM_PLAN_REASSIGNMENT ], true );
    }

    private function validate_claim_checkout_type( WP_REST_Request $request, int $claim_id ): bool {
        $listing_id = (int) $request->get_param( 'listing_id' );
        $listing = $listing_id ? get_post( $listing_id ) : null;
        $purchase_required = $listing && ListingPlanAssignmentService::claim_plan_purchase_required( $listing );
        $reassignment = $this->is_plan_reassignment( $request );
        $renewal = '1' === (string) $request->get_param( 'listing_renewal' );
        if ( ! $purchase_required && self::CLAIM_PLAN_REASSIGNMENT === (string) $request->get_param( 'plan_reassignment' ) ) {
            throw new Exception( __( 'This listing no longer needs a claim plan purchase.', 'directorist-pricing-plans' ), 409 );
        }

        if ( ( $claim_id && ( $reassignment || $renewal ) ) || ( $purchase_required && ( ! $reassignment || $renewal ) ) ) {
            throw new Exception( __( 'Open plan checkout again from your claim or from Assign Plan on the listing dashboard.', 'directorist-pricing-plans' ), 400 );
        }

        return (bool) $purchase_required;
    }

    private function validate_checkout_listing_context( int $listing_id, int $directory_type_id, int $user_id, int $plan_id ): int {
        if ( ! $listing_id ) {
            return 0;
        }

        $listing = get_post( $listing_id );

        if ( ! $listing || ATBDP_POST_TYPE !== $listing->post_type ) {
            throw new Exception( __( 'The listing was not found.', 'directorist-pricing-plans' ), 404 );
        }

        $can_purchase_for_listing = (int) $listing->post_author === $user_id;
        $claim_id = $can_purchase_for_listing ? 0 : (int) apply_filters(
            'directorist_pricing_plans_checkout_claim_id', 0, $listing, $user_id, $plan_id
        );

        /**
         * Filter whether a user can purchase a plan for a listing they do not own.
         *
         * Integrations must perform their own authorization checks before allowing
         * the purchase.
         *
         * @param bool     $can_purchase_for_listing Whether the user can purchase the plan.
         * @param int      $listing_id               Listing ID.
         * @param int      $user_id                  User ID.
         * @param \WP_Post $listing                  Listing post object.
         */
        $can_purchase_for_listing = (bool) apply_filters(
            'directorist_pricing_plans_can_purchase_plan_for_listing',
            $can_purchase_for_listing || $claim_id > 0,
            $listing_id,
            $user_id,
            $listing
        );

        if ( ! $can_purchase_for_listing ) {
            throw new Exception( __( 'You are not allowed to purchase a plan for this listing.', 'directorist-pricing-plans' ), 403 );
        }

        if ( directorist_get_listings_directory_type( $listing_id ) !== $directory_type_id ) {
            throw new Exception( __( 'The selected plan is not available for this listing directory.', 'directorist-pricing-plans' ), 400 );
        }

        return $claim_id;
    }

    private function plan_order_meta_repository(): PlanOrderMetaRepository {
        return directorist_pricing_plans_singleton( PlanOrderMetaRepository::class );
    }

    /**
     * Lazily compute and cache the proration result for the current checkout request.
     */
    private function get_proration_result( WP_REST_Request $request ): ProrationResult {
        $source_id = (int) $request->get_param( 'switch_package_id' );
        $key       = get_current_user_id() . ':' . (int) $request->get_param( 'plan_id' ) . ':' . $source_id;
        if ( isset( $this->proration_results[$key] ) ) {
            return $this->proration_results[$key];
        }

        $new_plan = $this->get_plan_by_id( (int) $request->get_param( 'plan_id' ) );

        if ( ! $new_plan ) {
            $this->proration_results[$key] = ProrationResult::allow( 0.0, null, 0.0 );
            return $this->proration_results[$key];
        }

        if ( ! $source_id ) {
            $this->proration_results[$key] = ProrationResult::allow( directorist_get_plan_effective_price( $new_plan ), null, 0.0 );
            return $this->proration_results[$key];
        }

        // Proration does not apply to pay per listing plans
        $new_plan_type = $new_plan->type ?? PlanType::PACKAGE;

        if ( PlanType::PAY_PER_LISTING === $new_plan_type ) {
            $this->proration_results[$key] = ProrationResult::allow( directorist_get_plan_effective_price( $new_plan ), null, 0.0 );
            return $this->proration_results[$key];
        }

        $current_package = directorist_user_package_repository()->get_by_id( $source_id );

        if ( $current_package && $current_package->is_trial ) {
            return ProrationResult::allow( directorist_get_plan_effective_price( $new_plan ), null, 0.0 );
        }

        $current_plan = $current_package ? directorist_get_pricing_plan_by_id( (int) $current_package->plan_id ) : null;

        $plan_proration                 = directorist_pricing_plans_singleton( PlanProration::class );
        $this->proration_results[$key] = $plan_proration->calculate_result( $current_package, $current_plan, $new_plan );

        return $this->proration_results[$key];
    }

    public function handle_active_gateways( array $active_gateways, string $checkout_type, ?WP_REST_Request $request = null ): array {
        if ( $checkout_type !== self::CHECKOUT_TYPE ) {
            return $active_gateways;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the display-only URL fallback for callers that omit the request.
        $plan_id = $request ? $request->get_param( 'plan_id' ) : ( isset( $_GET['plan_id'] ) ? wp_unslash( $_GET['plan_id'] ) : null );
        if ( ! is_numeric( $plan_id ) || (int) $plan_id < 1 ) {
            return $active_gateways;
        }

        $plan = $this->get_plan_by_id( (int) $plan_id );

        // If no plan then show all gateways
        if ( ! $plan ) {
            return $active_gateways;
        }
        
        // If subscription is not enabled, show all gateways
        if ( ! directorist_plan_has_subscription( $plan ) ) {
            return $active_gateways;
        }

        $payment_processors = directorist_get_payment_processors();

        // If no payment processors found, return default active gateways
        if ( empty( $payment_processors ) || ! is_array( $payment_processors ) ) {
            return $active_gateways;
        }

        // If subscription is enabled, hide gateways that do not have subscription support
        foreach ( $active_gateways as $gateway_name ) {
            if ( ! isset( $payment_processors[ $gateway_name ] ) ) {
                continue;
            }

            /**
             * @var PaymentInterface $instance
             */
            $instance = directorist_make( $payment_processors[ $gateway_name ], __( 'Invalid payment gateway.', 'directorist-pricing-plans' ) );

            // If subscription is not enabled, hide the gateway
            if ( apply_filters( 'directorist_pricing_plan_hide_gateway_for_subscription', ! $instance->supports_recurring(), $instance, $plan, $active_gateways, $checkout_type ) ) {
                $index = array_search( $gateway_name, $active_gateways );
                unset( $active_gateways[ $index ] );
            }
        }

        return $active_gateways;
    }
}
