<?php

namespace DirectoristPricingPlan\Database\Migrations;

defined( 'ABSPATH' ) || exit;

use DirectoristPricingPlan\WpMVC\Contracts\Migration;

class AddPlanOrderExtensionDaysMigration implements Migration {
    public function more_than_version() {
        return '4.1.9';
    }

    public function execute(): bool {
        global $wpdb;

        $table = "{$wpdb->prefix}directorist_plan_order_meta";

        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return false;
        }

        // Checkout writes both columns, but the migration runner applies one migration per request.
        if ( ! ( new AddSwitchSourcePackageMigration() )->execute() ) {
            return false;
        }

        // The identifier contains only the WordPress table prefix and a fixed suffix.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'extension_days'" ) ) {
            return true;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table identifier; supports WordPress versions before the %i placeholder.
        return false !== $wpdb->query( "ALTER TABLE {$table} ADD extension_days INT NOT NULL DEFAULT 0 AFTER interval_count" );
    }
}
