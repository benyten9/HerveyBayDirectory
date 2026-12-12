<?php
/**
 * Contact form completion adapter for outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Events\Providers;

use Directorist\Modules\Webhook\Contracts\Event_Provider;
use Directorist\Modules\Webhook\Events\Event_Registry;
use Directorist\Modules\Webhook\Events\Event_Dispatcher;

defined( 'ABSPATH' ) || exit();

final class Contact_Events implements Event_Provider {
    private Listing_Events $listings;

    private Event_Dispatcher $dispatcher;

    public function __construct( Listing_Events $listings ) {
        $this->listings = $listings;
    }

    public function register_events( Event_Registry $registry ): void {
        $fields = [
            'id'            => 'string',
            'listing_id'    => 'integer',
            'sender_name'   => 'string',
            'sender_email'  => 'string',
            'message'       => 'string',
            'submitted_at'  => 'string',
        ];
        $registry->register( 'contact.submitted', __( 'Contact Form Submitted', 'directorist' ), [] );
        $this->listings->register_context( $registry, 'contact.submitted' );
        $registry->register_group(
            'contact.submitted', 'contact', __( 'Contact Forms', 'directorist' ), static function () use ( $fields ): array {
                return Event_Registry::describe( $fields );
            }, [
                'id' => '00000000-0000-4000-8000-000000000001',
                'listing_id' => 123,
                'sender_name' => 'Example visitor',
                'sender_email' => 'visitor@example.com',
                'message' => 'I would like more information about this listing.',
                'submitted_at' => '2026-01-01T00:00:00Z',
            ]
        );
    }

    public function register_hooks( Event_Dispatcher $dispatcher ): void {
        $this->dispatcher = $dispatcher;

        // The completion hook fires once, after all configured notifications succeed.
        add_action( 'atbdp_listing_contact_owner_submitted', [$this, 'submitted'], 20, 1 );
    }

    public function submitted( $submission = null ): void {
        if ( ! is_array( $submission ) || ! $this->dispatcher->enabled() ) {
            return;
        }

        try {
            $listing_id = filter_var( $submission['listing_id'] ?? 0, FILTER_VALIDATE_INT );
            if ( ! $listing_id || $listing_id < 1 ) {
                return;
            }

            foreach ( ['sender_name', 'sender_email', 'message'] as $field ) {
                if ( ! is_string( $submission[$field] ?? null ) ) {
                    return;
                }
            }

            $email   = sanitize_email( $submission['sender_email'] );
            $message = sanitize_textarea_field( $submission['message'] );
            if ( ! is_email( $email ) || '' === trim( $message ) ) {
                return;
            }

            $listing = $this->listings->snapshot( (int) $listing_id );
            if ( ! $listing ) {
                return;
            }

            $data = [
                'id'            => wp_generate_uuid4(),
                'listing_id'    => (int) $listing_id,
                'sender_name'   => sanitize_text_field( $submission['sender_name'] ),
                'sender_email'  => $email,
                'message'       => $message,
                'submitted_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
            ];
            $this->dispatcher->dispatch(
                'contact.submitted',
                [ 'contact' => $data ] + $listing,
                $listing['listing']['directory_id'],
            );
        } catch ( \Throwable $error ) {
            // Webhook storage and extension failures must not fail a contact submission.
            $this->dispatcher->report( $error );
        }
    }
}
