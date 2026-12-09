<?php
/** Request parsing at native boundaries; all policy and persistence live in the service. */
defined( 'ABSPATH' ) || exit;

final class DCL_Claim_Native {
    public static function lock_request(): void {
        if ( class_exists( '\Directorist\MCP\Safety\Write_Lock' ) && ! \Directorist\MCP\Safety\Write_Lock::is_locked() ) {
            DCL_Claim_Service::lock();
            register_shutdown_function( [ '\Directorist\MCP\Safety\Write_Lock', 'unlock' ] );
        }
    }

    public static function admin_write(): void {
        if ( 'editpost' === ( $_POST['action'] ?? '' ) && isset( $_POST['post_ID'] ) && in_array( get_post_type( absint( $_POST['post_ID'] ) ), [ ATBDP_POST_TYPE, 'dcl_claim_listing' ], true ) ) { self::lock_request(); }
    }

    public static function rest_write( $result, array $handler, WP_REST_Request $request ) {
        if ( ! in_array( $request->get_method(), [ 'GET', 'HEAD', 'OPTIONS' ], true ) && preg_match( '#^/(?:directorist/v[12]/listings|wp/v2/at_biz_dir)(?:/|$)#', $request->get_route() ) ) { self::lock_request(); }
        return $result;
    }

    public static function before_post( array $data, array $postarr ): array {
        if ( ! in_array( $data['post_type'] ?? '', [ ATBDP_POST_TYPE, 'dcl_claim_listing' ], true ) || ! class_exists( '\Directorist\MCP\Safety\Write_Lock' ) ) {
            return $data;
        }
        self::lock_request();
        $before = empty( $postarr['ID'] ) ? null : get_post( (int) $postarr['ID'] );
        if ( $before && ATBDP_POST_TYPE === $before->post_type && ! DCL_Claim_Service::is_writing()
            && in_array( $data['post_status'] ?? '', [ 'pending', 'publish' ], true ) && $data['post_status'] !== $before->post_status ) {
            [ , $approval ] = self::approval_for_post( $before );
            if ( ! empty( $approval['pending_transition_started'] ) && empty( $approval['visibility_changed'] )
                && 'pending' === get_post_meta( $approval['claim_id'], '_claim_status', true ) ) {
                try {
                    if ( DCL_Claim_Service::visibility_changed( $before, $approval ) ) {
                        self::record_visibility_change( $before->ID, $approval );
                    } else {
                        // Keep the original status so recovery can tell whether WordPress applied the edit.
                        $approval['visibility_before_edit'] = $before->post_status;
                        DCL_Claim_Service::meta( $before->ID, DCL_Claim_Service::APPROVAL_CHECKPOINT, $approval );
                    }
                } catch ( Throwable $error ) {
                    $data['post_status'] = $before->post_status;
                    self::redirect_listing_save_notice( $before->ID, 'approval_status_skipped' );
                }
            }
        }
        $field = $before ? self::approval_edit_field( $before, $data ) : '';
        if ( $field ) {
            [ $listing_id, $checkpoint ] = self::approval_for_post( $before );
            if ( $checkpoint && ! self::can_discard_approval( $listing_id, $checkpoint ) && 'approved' !== get_post_meta( $checkpoint['claim_id'], '_claim_status', true ) ) {
                $data[ $field ] = $before->$field;
                if ( ATBDP_POST_TYPE === $before->post_type ) {
                    self::redirect_listing_save_notice( $before->ID, 'approval_author' );
                } elseif ( is_admin() ) {
                    set_transient( 'dcl_review_error_' . get_current_user_id(), __( 'The claim post status was kept published because approval is in progress.', 'directorist-claim-listing' ), 60 );
                }
            }
        }
        return $data;
    }

    public static function reconcile_post_update( int $id, WP_Post $after, WP_Post $before ): void {
        if ( ATBDP_POST_TYPE === $before->post_type && ! DCL_Claim_Service::is_writing()
            && ( $before->post_status !== $after->post_status || $before->post_password !== $after->post_password ) ) {
            [ , $approval ] = self::approval_for_post( $before );
            if ( $approval && ! self::can_discard_approval( $id, $approval ) && 'pending' === get_post_meta( $approval['claim_id'], '_claim_status', true ) ) {
                try {
                    self::record_visibility_change( $id, $approval );
                } catch ( Throwable $error ) {
                    self::redirect_listing_save_notice( $id, 'approval_visibility' );
                }
            }
        }
        if ( ! self::approval_edit_field( $before, (array) $after ) ) {
            return;
        }
        [ $listing_id, $checkpoint ] = self::approval_for_post( $before );
        $previous_author = ATBDP_POST_TYPE === $before->post_type ? (int) $before->post_author : null;
        if ( $checkpoint && self::can_discard_approval( $listing_id, $checkpoint, $previous_author ) ) {
            try {
                DCL_Claim_Service::clear_approval( $listing_id, $checkpoint );
            } catch ( Throwable $error ) {
                if ( ATBDP_POST_TYPE === $before->post_type ) {
                    self::redirect_listing_save_notice( $id, 'approval_settings' );
                } elseif ( is_admin() ) {
                    set_transient( 'dcl_review_error_' . get_current_user_id(), __( 'The claim was updated. Its unfinished approval could not be cleared.', 'directorist-claim-listing' ), 60 );
                }
            }
        }
    }

    private static function record_visibility_change( int $id, array $approval ): void {
        if ( empty( $approval['visibility_changed'] ) ) {
            $approval['visibility_changed'] = true;
            unset( $approval['visibility_before_edit'] );
            DCL_Claim_Service::meta( $id, DCL_Claim_Service::APPROVAL_CHECKPOINT, $approval );
        }
    }

    private static function approval_edit_field( WP_Post $before, array $data ): string {
        if ( ATBDP_POST_TYPE === $before->post_type && (int) $before->post_author !== (int) $data['post_author'] ) {
            return 'post_author';
        }
        if ( 'dcl_claim_listing' === $before->post_type && 'publish' === $before->post_status && 'publish' !== $data['post_status'] ) {
            return 'post_status';
        }
        return '';
    }

    private static function approval_for_post( WP_Post $post ): array {
        $listing_id = ATBDP_POST_TYPE === $post->post_type ? (int) $post->ID : (int) get_post_meta( $post->ID, '_claimed_listing', true );
        $checkpoint = (array) get_post_meta( $listing_id, DCL_Claim_Service::APPROVAL_CHECKPOINT, true );
        if ( empty( $checkpoint['claim_id'] ) || ( 'dcl_claim_listing' === $post->post_type && (int) $post->ID !== $checkpoint['claim_id'] ) ) {
            $checkpoint = [];
        }
        return [ $listing_id, $checkpoint ];
    }

    private static function can_discard_approval( int $listing_id, array $checkpoint, ?int $owner = null ): bool {
        $owner = $owner ?? (int) get_post_field( 'post_author', $listing_id );
        return DCL_Claim_Service::can_discard_approval( $checkpoint, $owner, (string) get_post_meta( $checkpoint['claim_id'], '_claim_status', true ) );
    }

    public static function before_remove_claim( $result, WP_Post $claim ) {
        if ( null !== $result || 'dcl_claim_listing' !== $claim->post_type ) {
            return $result;
        }

        try {
            // Keep claim removal and approval serialized through the WordPress post update.
            self::lock_request();
            $listing_id = (int) get_post_meta( $claim->ID, '_claimed_listing', true );
            DCL_Claim_Service::touch( $listing_id, $claim->ID );
            $status = (string) get_post_meta( $claim->ID, '_claim_status', true );
            if ( in_array( $status, [ 'approved', 'declined' ], true ) ) {
                DCL_Claim_Outbox::enqueue_pending_notice( $claim->ID, $status );
            }
            [ , $checkpoint ] = self::approval_for_post( $claim );
            if ( ! $checkpoint ) {
                return $result;
            }

            if ( ! self::can_discard_approval( $listing_id, $checkpoint ) ) {
                return false;
            }
            DCL_Claim_Service::clear_approval( $listing_id, $checkpoint );
            return $result;
        } catch ( Throwable $error ) {
            return false;
        }
    }

    public static function save_review( int $id ): int {
        if ( 'dcl_claim_listing' !== get_post_type( $id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $id ) || ! isset( $_POST['dcl_claim_details_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dcl_claim_details_nonce'] ) ), 'dcl_save_claim_details' ) ) { return $id; }
        try {
            DCL_Claim_Service::check( DCL_Claim_Service::admin() && current_user_can( 'edit_post', $id ), 'Administrator review capability is required.', 'forbidden' );
            DCL_Claim_Service::check( ! isset( $_POST['listing_claimer'] ) || absint( $_POST['listing_claimer'] ) === (int) get_post_meta( $id, '_listing_claimer', true ), 'Stored claimant cannot be replaced.' );
            DCL_Claim_Service::check( ! isset( $_POST['claimed_listing'] ) || absint( $_POST['claimed_listing'] ) === (int) get_post_meta( $id, '_claimed_listing', true ), 'Stored listing cannot be replaced.' );
            $decision = sanitize_text_field( wp_unslash( $_POST['claim_status'] ?? '' ) );
            if ( 'pending' === $decision && 'pending' === get_post_meta( $id, '_claim_status', true ) ) { return $id; }
            $result = DCL_Claim_Service::review( [ 'claim_id' => $id, 'decision' => $decision, 'reason' => sanitize_textarea_field( wp_unslash( $_POST['dcl_review_reason'] ?? '' ) ) ] );
            if ( $result['plan_purchase_required'] && ! $result['no_op'] ) {
                set_transient( 'dcl_review_pending_plan_' . get_current_user_id(), $id, 60 );
            }
        } catch ( Throwable $error ) {
            $listing_id = (int) get_post_meta( $id, '_claimed_listing', true );
            $checkpoint = get_post_meta( $listing_id, DCL_Claim_Service::APPROVAL_CHECKPOINT, true );
            $status = (string) get_post_meta( $id, '_claim_status', true );
            if ( $error instanceof \Directorist\MCP\Support\Failure && 'outcome_unknown' === $error->reason ) {
                $message = __( 'The result of this review could not be verified. Check the claim, listing and order before retrying.', 'directorist-claim-listing' );
            } elseif ( in_array( $status, [ 'approved', 'declined' ], true ) && DCL_Claim_Outbox::has_pending_notice( $id, $status ) ) {
                $message = __( 'The claim decision was saved. Its notifications will be retried automatically.', 'directorist-claim-listing' );
            } elseif ( $error instanceof \Directorist\MCP\Support\Failure && 'entitlement_blocked' === $error->reason && $id === (int) ( $checkpoint['claim_id'] ?? 0 ) ) {
                $message = __( 'The claim is still pending. Reconcile the payment or plan entitlement, or decline the claim to reverse the interrupted approval.', 'directorist-claim-listing' );
            } elseif ( $id === (int) ( $checkpoint['claim_id'] ?? 0 ) ) {
                $message = __( 'This claim has an unfinished approval. Refresh the claim and retry the review.', 'directorist-claim-listing' );
            } else {
                $message = DCL_Claim_Service::error_message( $error, true );
            }
            set_transient( 'dcl_review_error_' . get_current_user_id(), $message, 60 );
        }
        return $id;
    }

    public static function notice(): void {
        $message = get_transient( 'dcl_review_error_' . get_current_user_id() );
        if ( $message ) { delete_transient( 'dcl_review_error_' . get_current_user_id() ); echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>'; }
        $claim_id = (int) get_transient( 'dcl_review_pending_plan_' . get_current_user_id() );
        if ( $claim_id && $claim_id === (int) get_the_ID() && current_user_can( 'edit_post', $claim_id ) ) {
            delete_transient( 'dcl_review_pending_plan_' . get_current_user_id() );
            echo '<div class="notice notice-success"><p>' . esc_html__( 'Ownership transferred. The listing is pending until the new owner assigns a plan.', 'directorist-claim-listing' ) . '</p></div>';
        }
        $claim = get_post();
        if ( $claim && 'dcl_claim_listing' === $claim->post_type && 'pending' === get_post_meta( $claim->ID, '_claim_status', true )
            && get_post_meta( $claim->ID, '_dcl_payment_review_order', true ) && current_user_can( 'edit_post', $claim->ID ) ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'A paid order needs review. Check the order and plan entitlement before approving this claim.', 'directorist-claim-listing' ) . '</p></div>';
        }
    }

    public static function listing_save_notice(): void {
        if ( ! isset( $_GET['dcl_claim_save_error'] ) ) {
            return;
        }

        $screen = get_current_screen();
        if ( ! $screen || 'post' !== $screen->base || ATBDP_POST_TYPE !== $screen->post_type ) {
            return;
        }

        $next_step = __( 'Review Claim Details and update the listing again.', 'directorist-claim-listing' );
        switch ( sanitize_key( wp_unslash( $_GET['dcl_claim_save_error'] ) ) ) {
            case 'approval_author':
                $message = __( 'The listing was saved. Its author and Claim Details were kept because approval is in progress.', 'directorist-claim-listing' );
                break;
            case 'approval_settings':
                $message = __( 'The listing was saved. Claim Details were skipped because an unfinished approval could not be cleared.', 'directorist-claim-listing' );
                break;
            case 'approval_pending':
                $message = __( 'The listing was saved. Claim Details were kept because approval is in progress.', 'directorist-claim-listing' );
                break;
            case 'approval_visibility':
                $message = __( 'The listing visibility was saved. Review the interrupted claim before retrying its approval.', 'directorist-claim-listing' );
                break;
            case 'approval_status_skipped':
                $message = __( 'The listing was saved. Its publication status was kept because the change could affect an interrupted claim approval.', 'directorist-claim-listing' );
                $next_step = __( 'Review the interrupted claim before changing the publication status again.', 'directorist-claim-listing' );
                break;
            case 'invalid_mode':
                $message = __( 'The listing was saved. Claim Details were skipped because the claim method was invalid.', 'directorist-claim-listing' );
                break;
            case '_claim_fee':
                $message = __( 'The listing was saved. The claim method could not be saved. The remaining Claim Details fields were skipped.', 'directorist-claim-listing' );
                break;
            case '_claim_charge':
                $message = __( 'The listing and claim method were saved. The fee amount could not be saved, and the Mark as Claimed setting was skipped.', 'directorist-claim-listing' );
                break;
            case 'fee_amount_first':
                $message = __( 'The listing was saved. The fee amount could not be saved. The claim method and the Mark as Claimed setting were skipped.', 'directorist-claim-listing' );
                break;
            case 'fee_method_after_amount':
                $message = __( 'The listing and fee amount were saved. The claim method could not be saved, and the Mark as Claimed setting was skipped.', 'directorist-claim-listing' );
                break;
            case '_claimed_by_admin':
                $message = __( 'The listing, claim method, and fee amount were saved. The Mark as Claimed setting could not be saved.', 'directorist-claim-listing' );
                break;
            default:
                return;
        }

        printf( '<div class="notice notice-error"><p>%s %s</p></div>', esc_html( $message ), esc_html( $next_step ) );
    }

    private static function redirect_listing_save_notice( int $id, string $error ): void {
        // Carry the outcome through the editor redirect without a database write for the notice.
        add_filter( 'redirect_post_location', static function ( $location, $post_id ) use ( $id, $error ) {
            if ( $id === (int) $post_id ) {
                $location = add_query_arg( 'dcl_claim_save_error', $error, remove_query_arg( 'message', $location ) );
            }
            return $location;
        }, in_array( $error, [ 'approval_author', 'approval_visibility', 'approval_status_skipped' ], true ) ? 11 : 10, 2 );
    }

    public static function save_listing( int $id, $post ): int {
        if ( ! $post || ATBDP_POST_TYPE !== $post->post_type || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! isset( $_POST['dcl_listing_claim_details_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dcl_listing_claim_details_nonce'] ) ), 'dcl_save_listing_claim_details' ) || ! DCL_Claim_Service::admin() || ! current_user_can( 'edit_post', $id ) ) { return $id; }
        // WordPress already saved the listing before this hook. Keep its claim
        // metabox writes in the same native save flow. A new transaction here
        // cannot include the preceding post write and unnecessarily requires
        // every participating table to use InnoDB.
        DCL_Claim_Service::touch( $id );
        // Native listing edits cannot erase an ownership approval made through a claim.
        if ( get_post_meta( $id, '_dcl_approved_claim', true ) || 'claim_approved' === get_post_meta( $id, '_claim_fee', true ) ) { return $id; }
        [ , $checkpoint ] = self::approval_for_post( $post );
        if ( $checkpoint ) {
            if ( ! self::can_discard_approval( $id, $checkpoint ) ) {
                self::redirect_listing_save_notice( $id, 'approval_pending' );
                return $id;
            }
            try {
                DCL_Claim_Service::clear_approval( $id, $checkpoint );
            } catch ( Throwable $error ) {
                self::redirect_listing_save_notice( $id, 'approval_settings' );
                return $id;
            }
        }
        $mode = sanitize_text_field( wp_unslash( $_POST['claim_fee'] ?? '' ) );
        if ( ! in_array( $mode, [ '', 'free_claim', 'static_fee', 'pricing_plan' ], true ) ) {
            self::redirect_listing_save_notice( $id, 'invalid_mode' );
            return $id;
        }

        $amount = absint( $_POST['claim_charge'] ?? 0 );
        $effective_mode = '' === $mode ? get_directorist_option( 'claim_charge_by', 'free_claim' ) : $mode;
        // Save the amount before enabling paid claims. When disabling them, save the method first.
        $enable_fee = 'static_fee' === $effective_mode && 'static_fee' !== DCL_Claim_Service::mode( $id );
        $settings = $enable_fee
            ? [ '_claim_charge' => $amount, '_claim_fee' => $mode ]
            : [ '_claim_fee' => $mode, '_claim_charge' => $amount ];
        $settings['_claimed_by_admin'] = empty( $_POST['claimed_by_admin'] ) ? '' : 1;
        foreach ( $settings as $key => $value ) {
            try {
                DCL_Claim_Service::meta( $id, $key, $value );
            } catch ( Throwable $error ) {
                $fee_errors = [ '_claim_charge' => 'fee_amount_first', '_claim_fee' => 'fee_method_after_amount' ];
                self::redirect_listing_save_notice( $id, $enable_fee ? ( $fee_errors[ $key ] ?? $key ) : $key );
                break;
            }
        }
        return $id;
    }

    /** A gateway callback never supplies the winning claimant, plan or featured flag. */
    public static function paid_order( int $order_id ): void {
        $retry_hook = 'directorist_claim_retry_paid_order';
        $retry_args = [ $order_id ];
        // Retain another attempt before running the writer. The Core paid event is emitted once.
        if ( ! wp_next_scheduled( $retry_hook, $retry_args ) ) {
            wp_schedule_single_event( time() + 120, $retry_hook, $retry_args );
        }
        $claim_id = 0;
        try {
            DCL_Claim_Service::write( static function () use ( $order_id, &$claim_id ): array {
                global $wpdb;
                $order = DCL_Claim_Service::native_order( $order_id );
                if ( ! $order || 'paid' !== $order->status || 'pricing_plan' !== $order->ref_type || empty( $order->listing_id ) || empty( $order->user_id ) ) { return []; }
                $id = (int) $order->listing_id;
                $claim_id = DCL_Claim_Service::pending( $id, (int) $order->user_id );
                DCL_Claim_Service::check( '' === $wpdb->last_error, 'Could not look up the pending claim. Approval will be retried.', 'operation_failed' );
                if ( ! $claim_id ) {
                    $checkpoint = get_post_meta( $id, DCL_Claim_Service::APPROVAL_CHECKPOINT, true );
                    if ( ! empty( $checkpoint['system'] ) && (int) $order->user_id === $checkpoint['claimant'] ) {
                        $claim_id = (int) $checkpoint['claim_id'];
                    }
                }
                if ( ! $claim_id || 'woocommerce' === get_post_meta( $claim_id, '_dcl_plan_provider', true )
                    || 'pricing_plan' !== get_post_meta( $claim_id, '_dcl_policy', true )
                    || ! DCL_Claim_Service::order_matches_claim( $order_id, $claim_id ) ) {
                    $claim_id = 0;
                    return [];
                }
                DCL_Claim_Service::touch( $id, $claim_id, (int) $order->user_id );
                DCL_Claim_Service::check( (int) get_post_meta( $claim_id, '_dcl_plan_id', true ) === (int) $order->ref, 'Paid order plan does not match the submitted claim.' );
                // Persist the server-resolved reference without changing an earlier supplied reference.
                $previous = (int) get_post_meta( $claim_id, '_dcl_order_id', true );
                DCL_Claim_Service::check( ! $previous || $previous === $order_id, 'Claim already has a different purchase reference.' );
                DCL_Claim_Service::meta( $claim_id, '_dcl_order_id', $order_id );
                DCL_Claim_Service::review( [ 'claim_id' => $claim_id, 'decision' => 'approved', 'reason' => '' ], true );
                return [];
            } );
        } catch ( Throwable $error ) {
            do_action( 'directorist_claim_payment_review_required', $order_id );
            if ( $claim_id && 'pending' === get_post_meta( $claim_id, '_claim_status', true ) ) {
                update_post_meta( $claim_id, '_dcl_payment_review_order', $order_id );
            }
            if ( ! $error instanceof \Directorist\MCP\Support\Failure || in_array( $error->reason, [ 'operation_failed', 'operation_in_progress', 'write_storage_unavailable' ], true ) ) {
                return;
            }
        }
        wp_clear_scheduled_hook( $retry_hook, $retry_args );
    }
}

add_filter( 'wp_insert_post_data', [ DCL_Claim_Native::class, 'before_post' ], 0, 2 );
add_action( 'directorist_claim_retry_paid_order', [ DCL_Claim_Native::class, 'paid_order' ] );
add_action( 'post_updated', [ DCL_Claim_Native::class, 'reconcile_post_update' ], 10, 3 );
add_filter( 'pre_trash_post', [ DCL_Claim_Native::class, 'before_remove_claim' ], 10, 2 );
add_filter( 'pre_delete_post', [ DCL_Claim_Native::class, 'before_remove_claim' ], 10, 2 );
add_action( 'admin_notices', [ DCL_Claim_Native::class, 'notice' ] );
add_action( 'admin_notices', [ DCL_Claim_Native::class, 'listing_save_notice' ] );
add_action( 'admin_init', [ DCL_Claim_Native::class, 'admin_write' ], 0 );
add_filter( 'rest_request_before_callbacks', [ DCL_Claim_Native::class, 'rest_write' ], 0, 3 );
add_action( 'atbdp_before_processing_submitted_listing_frontend', [ DCL_Claim_Native::class, 'lock_request' ], 0 );
