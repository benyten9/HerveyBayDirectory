<?php
/** Durable, per-claim notification intents. Delivery never repeats the claim writer. */
defined( 'ABSPATH' ) || exit;

final class DCL_Claim_Outbox {
    const PREFIX = '_directorist_claim_mail_';
    private const PENDING_NOTICES = [
        'submitted' => '_dcl_submission_notice_pending',
        'declined'  => '_dcl_decline_notice_pending',
        'approved'  => '_dcl_approval_notice_pending',
    ];

    public static function boot(): void {
        add_action( 'init', [ self::class, 'schedule' ] );
        add_action( 'directorist_claim_deliver', [ self::class, 'deliver' ] );
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( 'directorist_claim_deliver' ) ) {
            wp_schedule_event( time() + 60, 'hourly', 'directorist_claim_deliver' );
        }
    }

    /** Safe roles only; preview discloses no email addresses or competing evidence. */
    public static function recipients( string $event ): array {
        if ( get_directorist_option( 'disable_email_notification' ) ) { return []; }
        if ( 'submitted' !== $event ) {
            $enabled = function_exists( 'directorist_is_owner_notifiable_event' ) ? directorist_is_owner_notifiable_event( 'claim_confirmation' ) : in_array( 'claim_confirmation', (array) get_directorist_option( 'notify_user', [ 'claim_confirmation' ] ), true );
            return $enabled ? [ 'claimant' ] : [];
        }
        $roles = [];
        if ( function_exists( 'directorist_is_owner_notifiable_event' ) ? directorist_is_owner_notifiable_event( 'new_claim_submitted' ) : in_array( 'new_claim_submitted', (array) get_directorist_option( 'notify_user', [ 'new_claim_submitted' ] ), true ) ) { $roles[] = 'claimant'; }
        if ( function_exists( 'directorist_is_admin_notifiable_event' ) ? directorist_is_admin_notifiable_event( 'new_claim_submitted' ) : in_array( 'new_claim_submitted', (array) get_directorist_option( 'notify_admin', [ 'new_claim_submitted' ] ), true ) ) { $roles[] = 'site_reviewers'; }
        return $roles;
    }

    public static function enqueue( int $claim_id, string $event ): void {
        $user_id = (int) get_post_meta( $claim_id, '_listing_claimer', true );
        $user = get_userdata( $user_id );
        $listing_id = (int) get_post_meta( $claim_id, '_claimed_listing', true );
        $title = get_the_title( $listing_id );
        $url = get_permalink( $listing_id );
        $plan_required = false;
        if ( 'approved' === $event ) {
            $listing = get_post( $listing_id );
            $plan_required = $listing && DCL_Claim_Service::plan_purchase_required( false, $listing );
            if ( $plan_required ) {
                $url = ATBDP_Permalink::get_dashboard_page_link() . '#dashboard_my_listings';
            }
        }
        $site = get_bloginfo( 'name' );
        $site_url = get_bloginfo( 'url' );
        $name = (string) get_post_meta( $claim_id, '_claimer_name', true );
        $phone = (string) get_post_meta( $claim_id, '_claimer_phone', true );
        $details = (string) get_post_meta( $claim_id, '_claimer_details', true );
        foreach ( self::recipients( $event ) as $role ) {
            if ( 'claimant' === $role && ! $user ) { continue; }
            $key = self::PREFIX . $claim_id . '_' . $event . '_' . $role;
            if ( get_option( $key ) ) { continue; }
            $template = 'submitted' === $event ? 'new_claim' : $event . '_claim';
            $subject = get_directorist_option( 'email_sub_' . $template, '[==SITE_NAME==] Claim ' . $event . ': ==LISTING_TITLE==', true );
            $body = get_directorist_option( 'email_tmpl_' . $template, 'Dear ==NAME==, your claim for ==LISTING_TITLE== is ' . $event . '. ==LISTING_URL==', true );
            if ( 'site_reviewers' === $role ) {
                $subject = '[==SITE_NAME==] New claim: ==LISTING_TITLE==';
                $body = 'A claim was submitted for ==LISTING_LINK==.<br>Name: ==SENDER_NAME==<br>Phone: ==SENDER_PHONE==<br>Details: ==MESSAGE==';
            }
            $values = [
                '==NAME==' => esc_html( $user->display_name ?? '' ), '==USERNAME==' => esc_html( $user->user_login ?? '' ), '==SITE_NAME==' => esc_html( $site ),
                '==SITE_LINK==' => sprintf( '<a href="%s">%s</a>', esc_url( $site_url ), esc_html( $site ) ), '==SITE_URL==' => esc_url( $site_url ),
                '==LISTING_TITLE==' => esc_html( $title ), '==LISTING_LINK==' => sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( $title ) ), '==LISTING_URL==' => esc_url( $url ),
                '==SENDER_NAME==' => esc_html( $name ?: $site ), '==SENDER_PHONE==' => esc_html( $phone ), '==MESSAGE==' => esc_html( $details ),
                '==TODAY==' => date_i18n( get_option( 'date_format' ) ), '==NOW==' => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
            ];
            $to = 'claimant' === $role ? $user->user_email : ATBDP()->email->get_admin_email_list();
            if ( ! $to ) { $to = get_bloginfo( 'admin_email' ); }
            $message = nl2br( strtr( $body, $values ) );
            if ( $plan_required && 'claimant' === $role ) {
                $message .= '<p>' . esc_html__( 'Your listing will stay pending until you assign a plan. Open My Listings and choose Assign Plan for this listing.', 'directorist-claim-listing' )
                    . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Open My Listings', 'directorist-claim-listing' ) . '</a></p>';
            }
            $intent = [ 'state' => 'pending', 'attempts' => 0, 'next_attempt' => time(), 'claim_id' => $claim_id, 'event' => $event, 'role' => $role, 'to' => $to, 'subject' => wp_strip_all_tags( strtr( $subject, $values ) ), 'message' => $message, 'headers' => ATBDP()->email->get_email_headers() ];
            DCL_Claim_Service::check( add_option( $key, $intent, '', false ), 'Could not persist claim notification intent.', 'operation_failed' );
        }
        // The periodic sweep also recovers notification intents if scheduling is missed.
        if ( ! wp_next_scheduled( 'directorist_claim_deliver' ) || wp_next_scheduled( 'directorist_claim_deliver' ) > time() + 15 ) {
            wp_schedule_single_event( time() + 10, 'directorist_claim_deliver' );
        }
    }

    public static function mark_notice_pending( int $claim_id, string $event, array $details = [] ): void {
        $value = 'approved' === $event ? $details + [ 'order_id' => 0 ] : 1;
        DCL_Claim_Service::meta( $claim_id, self::PENDING_NOTICES[ $event ], $value );
    }

    public static function has_pending_notice( int $claim_id, string $event ): bool {
        return isset( self::PENDING_NOTICES[ $event ] ) && metadata_exists( 'post', $claim_id, self::PENDING_NOTICES[ $event ] );
    }

    public static function enqueue_pending_notice( int $claim_id, string $event ): void {
        $marker = self::PENDING_NOTICES[ $event ];
        $pending = get_post_meta( $claim_id, $marker, true );
        if ( ! $pending ) {
            return;
        }
        self::enqueue( $claim_id, $event );
        if ( 'submitted' === $event ) {
            self::enqueue_event( $claim_id );
        } elseif ( 'approved' === $event ) {
            if ( ! empty( $pending['order_id'] ) ) {
                self::enqueue_paid_event( $claim_id, (int) $pending['order_id'] );
            }
            if ( ! empty( $pending['assignment'] ) ) {
                $key = self::PREFIX . $claim_id . '_assignment_event';
                $intent = [ 'state' => 'pending', 'kind' => 'assignment_event', 'claim_id' => $claim_id, 'assignment' => $pending['assignment'], 'next_attempt' => time() ];
                DCL_Claim_Service::check( get_option( $key ) || add_option( $key, $intent, '', false ), 'Could not persist the plan assignment event.', 'operation_failed' );
            }
        }
        if ( 'submitted' !== $event ) {
            $listing_id = (int) get_post_meta( $claim_id, '_claimed_listing', true );
            $checkpoint = (array) get_post_meta( $listing_id, DCL_Claim_Service::APPROVAL_CHECKPOINT, true );
            if ( $claim_id === (int) ( $checkpoint['claim_id'] ?? 0 ) && $event === get_post_meta( $claim_id, '_claim_status', true ) ) {
                DCL_Claim_Service::clear_approval( $listing_id, $checkpoint );
            }
        }
        delete_post_meta( $claim_id, $marker );
    }

    /** Recover committed changes whose notifications could not be queued during the write. */
    private static function recover_pending_notices(): void {
        foreach ( self::PENDING_NOTICES as $event => $marker ) {
            $meta_query = [ [ 'key' => $marker, 'compare' => 'EXISTS' ] ];
            if ( 'submitted' !== $event ) {
                $meta_query[] = [ 'key' => '_claim_status', 'value' => $event ];
            }
            $claims = get_posts( [
                'post_type'              => 'dcl_claim_listing',
                'post_status'            => 'submitted' === $event ? 'publish' : array_values( get_post_stati() ),
                'fields'                 => 'ids',
                'numberposts'            => -1,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
                'meta_query'             => $meta_query,
            ] );
            foreach ( $claims as $claim_id ) {
                try {
                    self::enqueue_pending_notice( $claim_id, $event );
                } catch ( Throwable $error ) {
                    // Keep the marker for the next sweep and continue recovering other claims.
                }
            }
        }
    }

    /** Queue the native insertion hook for delivery after the claim write. */
    public static function enqueue_event( int $claim_id ): void {
        $key = self::PREFIX . $claim_id . '_native_event';
        DCL_Claim_Service::check( get_option( $key ) || add_option( $key, [ 'state' => 'pending', 'kind' => 'inserted_event', 'claim_id' => $claim_id, 'next_attempt' => time() ], '', false ), 'Could not persist the native claim event.', 'operation_failed' );
    }

    public static function enqueue_paid_event( int $claim_id, int $order_id ): void {
        $key = self::PREFIX . $claim_id . '_paid_event';
        if ( get_option( $key ) ) {
            return;
        }
        $order = directorist_order_repository()->get_by_id( $order_id );
        DCL_Claim_Service::check( $order && add_option( $key, [ 'state' => 'pending', 'kind' => 'paid_event', 'claim_id' => $claim_id, 'order' => (array) $order, 'next_attempt' => time() ], '', false ), 'Could not persist the paid claim event.', 'operation_failed' );
    }

    /** Capture incidental native status mail while the claim is being written. */
    public static function capture( int $claim_id, string $event, callable $writer ): array {
        $index = 0;
        $capture = static function ( $return, array $mail ) use ( $claim_id, $event, &$index ) {
            $key = self::PREFIX . $claim_id . '_' . $event . '_native_' . ++$index;
            if ( ! get_option( $key ) ) {
                DCL_Claim_Service::check( add_option( $key, $mail + [ 'state' => 'pending', 'attempts' => 0, 'next_attempt' => time(), 'claim_id' => $claim_id, 'event' => $event, 'role' => 'native_listing_notifications' ], '', false ), 'Could not persist native status notification.', 'operation_failed' );
            }
            return true;
        };
        add_filter( 'pre_wp_mail', $capture, PHP_INT_MIN, 2 );
        try { return $writer(); } finally { remove_filter( 'pre_wp_mail', $capture, PHP_INT_MIN ); }
    }

    private static function deliver_event( string $key, array $intent ): void {
        // Unknown hook outcomes require reconciliation; never rerun arbitrary hook side effects.
        $intent['state'] = 'dispatching';
        if ( ! update_option( $key, $intent, false ) ) { return; }
        $index = 0;
        $capture = static function ( $return, array $mail ) use ( $key, &$index ) {
            $mail_key = $key . '_mail_' . ++$index;
            $entry = $mail + [ 'state' => 'pending', 'attempts' => 0, 'next_attempt' => time() ];
            if ( ! get_option( $mail_key ) ) { DCL_Claim_Service::check( add_option( $mail_key, $entry, '', false ), 'Could not persist native event mail.' ); }
            return true;
        };
        add_filter( 'pre_wp_mail', $capture, PHP_INT_MIN, 2 );
        try {
            if ( 'paid_event' === $intent['kind'] ) {
                $claim_id = (int) $intent['claim_id'];
                do_action( 'directorist_claim_listing_paid_claim_approved', $claim_id, (int) get_post_meta( $claim_id, '_claimed_listing', true ), (int) get_post_meta( $claim_id, '_listing_claimer', true ), directorist_order_repository()->to_dto( (object) $intent['order'] ) );
            } elseif ( 'assignment_event' === $intent['kind'] ) {
                do_action( 'directorist_listing_plan_reassigned', ...$intent['assignment'] );
            } else { do_action( 'atbdp_new_claim_inserted', (int) $intent['claim_id'] ); }
            update_option( $key, [ 'state' => 'sent', 'claim_id' => $intent['claim_id'], 'kind' => $intent['kind'] ], false );
        } finally { remove_filter( 'pre_wp_mail', $capture, PHP_INT_MIN ); }
    }

    public static function deliver(): void {
        if ( ! class_exists( '\Directorist\MCP\Safety\Write_Lock' ) || DCL_Claim_Service::is_writing() ) { return; }
        DCL_Claim_Service::lock();
        try {
            self::recover_pending_notices();
            global $wpdb;
            $keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC", $wpdb->esc_like( self::PREFIX ) . '%' ) );
            $delivered = 0;
            foreach ( $keys as $key ) {
                $intent = get_option( $key );
                if ( ! is_array( $intent ) || 'pending' !== $intent['state'] || $intent['next_attempt'] > time() ) { continue; }
                if ( in_array( $intent['kind'] ?? '', [ 'inserted_event', 'paid_event', 'assignment_event' ], true ) ) {
                    try { self::deliver_event( $key, $intent ); } catch ( Throwable $error ) { /* Retain dispatching intent for reconciliation. */ }
                    continue;
                }
                try {
                    $sent = ATBDP()->email->send_mail( $intent['to'], $intent['subject'], $intent['message'], $intent['headers'] );
                } catch ( Throwable $error ) { $sent = false; }
                $notification = $intent;
                ++$intent['attempts'];
                if ( $sent ) {
                    // Retain only a deduplication tombstone after successful delivery.
                    $intent = [ 'state' => 'sent', 'claim_id' => $intent['claim_id'] ?? 0, 'event' => $intent['event'] ?? 'native_event', 'role' => $intent['role'] ?? 'native_event_recipient' ];
                } else {
                    $intent['next_attempt'] = time() + 300;
                    wp_schedule_single_event( time() + 300, 'directorist_claim_deliver' );
                }
                update_option( $key, $intent, false );
                if ( 'approved' === ( $notification['event'] ?? '' ) && 'claimant' === ( $notification['role'] ?? '' ) ) {
                    try {
                        do_action( 'directorist_claim_listing_email_on_claim_confirmation', [ 'is_sent' => (bool) $sent, 'to_email' => $notification['to'], 'subject' => $notification['subject'], 'message' => $notification['message'], 'headers' => $notification['headers'], 'listing_id' => (int) get_post_meta( $notification['claim_id'], '_claimed_listing', true ), 'claimer_id' => (int) get_post_meta( $notification['claim_id'], '_listing_claimer', true ) ] );
                    } catch ( Throwable $error ) { /* Observational listeners cannot replay the ownership writer. */ }
                }
                if ( ++$delivered >= 50 ) { wp_schedule_single_event( time() + 60, 'directorist_claim_deliver' ); break; }
            }
        } finally { \Directorist\MCP\Safety\Write_Lock::unlock(); }
    }
}

DCL_Claim_Outbox::boot();
