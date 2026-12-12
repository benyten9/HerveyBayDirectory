<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Admin;

use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Storage\Schema;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Storage\Event_Repository;
use Directorist\Utils\Enqueue\Enqueue;

defined('ABSPATH') || exit();

final class Admin_Page {
    public function register(): void {
        add_action('admin_menu', function (): void {
            if (Settings::enabled()) {
                add_submenu_page(
                    'edit.php?post_type=at_biz_dir',
                    __('Webhook', 'directorist'),
                    __('Webhook', 'directorist'),
                    'manage_options',
                    'directorist-webhooks',
                    [$this, 'render'],
                );
            }
        });

        add_action('admin_enqueue_scripts', [$this, 'assets']);

        add_action('admin_notices', [$this, 'notices']);
    }
    public function render(): void {
        if (!current_user_can('manage_options') || !Settings::enabled()) {
            wp_die(
                esc_html__('Webhook management is unavailable.', 'directorist'),
            );
        }
        echo '<div class="wrap"><div id="directorist-webhooks"></div></div>';
    }
    public function assets(string $hook): void {
        if (
            'at_biz_dir_page_directorist-webhooks' !== $hook ||
            !current_user_can('manage_options') ||
            !Settings::enabled()
        ) {
            return;
        }
        Enqueue::script(
            'directorist-webhooks',
            'build/js/react/admin/webhooks',
            [],
            true,
        );

        Enqueue::style(
            'directorist-webhooks',
            'build/js/react/admin/webhooks',
            ['wp-components'],
        );

        wp_set_script_translations(
            'directorist-webhooks',
            'directorist',
            ATBDP_DIR . 'languages',
        );
    }
    public function notices(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = get_current_screen();

        if (!$screen || false === strpos($screen->id, 'at_biz_dir')) {
            return;
        }
        $diagnostic = get_option('directorist_webhook_error', []);

        if (
            $diagnostic &&
            (int) $diagnostic['time'] > time() - DAY_IN_SECONDS
        ) {
            echo '<div class="notice notice-error"><p>' .
                esc_html((string) $diagnostic['message']) .
                '</p></div>';
        }
        if (
            Settings::enabled() &&
            Schema::ready() &&
            ((new Delivery_Repository())->overdue() || (new Event_Repository())->overdue())
        ) {
            echo '<div class="notice notice-warning"><p>' .
                esc_html__(
                    'Webhook event processing failed or work is overdue. Check WP-Cron or configure a system cron to run WordPress scheduled events.',
                    'directorist',
                ) .
                '</p></div>';
        }
    }
}
