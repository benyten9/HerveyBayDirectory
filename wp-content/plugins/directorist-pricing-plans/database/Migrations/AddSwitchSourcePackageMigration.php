<?php

namespace DirectoristPricingPlan\Database\Migrations;

defined( 'ABSPATH' ) || exit;

use DirectoristPricingPlan\WpMVC\Contracts\Migration;

class AddSwitchSourcePackageMigration implements Migration {
    public function more_than_version() {
        return '4.2.99';
    }

    public function execute(): bool {
        global $wpdb;
        $table = "{$wpdb->prefix}directorist_plan_order_meta";

        if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'switch_source_package_id'" )
            && false === $wpdb->query( "ALTER TABLE `{$table}` ADD switch_source_package_id BIGINT UNSIGNED NULL" )
        ) {
            return false;
        }

        return (bool) $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_dpp_plan_order_switch_source'" )
            || false !== $wpdb->query( "ALTER TABLE `{$table}` ADD INDEX idx_dpp_plan_order_switch_source (switch_source_package_id)" );
    }
}
