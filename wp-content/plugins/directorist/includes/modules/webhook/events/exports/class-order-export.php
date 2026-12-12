<?php
/** Typed export for every column in Directorist's orders table. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events\Exports;

use Directorist\Modules\Webhook\Events\Event_Registry;

defined( 'ABSPATH' ) || exit();

final class Order_Export {
    public static function fields(): array {
        return [
            'id' => 'integer', 'legacy_id' => 'integer', 'subscription_id' => 'integer',
            'user_id' => 'integer', 'listing_id' => 'integer', 'is_featured_listing' => 'integer',
            'ref' => 'string', 'ref_type' => 'string', 'amount' => 'string', 'currency' => 'string',
            'coupon_code' => 'string', 'coupon_discount' => 'string', 'coupon_discount_type' => 'string',
            'tax_rate' => 'string', 'tax_type' => 'string', 'sub_total' => 'string', 'status' => 'string',
            'expires_at' => 'string', 'created_at' => 'string', 'updated_at' => 'string',
        ];
    }

    public static function snapshot( array $row ): array {
        $data = [];
        $fields = self::fields() + array_fill_keys( array_keys( $row ), 'string' );
        foreach ( $fields as $column => $type ) {
            $value = $row[$column] ?? null;
            $data[$column] = null === $value ? null : ( 'integer' === $type ? (int) $value : (string) $value );
        }
        return $data;
    }

    /** Discover added order columns only while serving the management catalogue. */
    public static function catalogue(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'directorist_orders';
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM $table" );
        return Event_Registry::describe( self::fields() + array_fill_keys( $columns, 'string' ) );
    }
}
