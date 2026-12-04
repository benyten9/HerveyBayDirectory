<?php
namespace Perfmatters;

if(!defined('ABSPATH')) {
	exit;
}

use WP_Admin_Bar;

class Config
{
	public static $options;
	public static $tools;
	public static $code_disabled = false;
	public static $cache_disabled = false;
	public static $database_disabled = false;

	//folder name under cache/perfmatters/ for every stored file (page, minify, css, fonts).
	//example.com, or example.com/blog. home URL, so Bedrock's /wp is not part of it.
	public static function cache_folder()
	{
		$parsed = wp_parse_url(home_url());

		if(!is_array($parsed)) {
			return '';
		}

		$host = isset($parsed['host']) ? strtolower((string) $parsed['host']) : '';
		$path = isset($parsed['path']) ? untrailingslashit((string) $parsed['path']) : '';

		if($host === '' || strpos($path, '..') !== false || strpos($path, '\\') !== false) {
			return '';
		}

		return $host . $path;
	}

	//initialize config
	public static function init()
	{
		//load plugin options
		self::$options = get_option('perfmatters_options');
		self::$tools = get_option('perfmatters_tools');

		//ensure one-per-line options are arrays
		if(is_array(self::$options)) {
			perfmatters_normalize_one_per_line_options(self::$options);
		}

		//actions
		add_action('admin_bar_menu', array('Perfmatters\Config', 'admin_bar_menu'), 500);
		add_action('wp', array('Perfmatters\Config', 'queue'));
		//after the admin bar, including the wp_footer fallback render at 1000
		add_action('admin_footer', array('Perfmatters\Config', 'admin_bar_clear_script'), 1001);
		add_action('wp_footer', array('Perfmatters\Config', 'admin_bar_clear_script'), 1001);

		//full Code module off (constant and/or filter)
		if((defined('PERFMATTERS_DISABLE_CODE') && PERFMATTERS_DISABLE_CODE) || !apply_filters('perfmatters_code', true)) {
			self::$code_disabled = true;
		}

		//full Cache module off (constant and/or filter)
		if((defined('PERFMATTERS_DISABLE_CACHE') && PERFMATTERS_DISABLE_CACHE) || !apply_filters('perfmatters_cache', true)) {
			self::$cache_disabled = true;
		}

		//Database optimization off (constant and/or filter)
		if((defined('PERFMATTERS_DISABLE_DATABASE') && PERFMATTERS_DISABLE_DATABASE) || !apply_filters('perfmatters_database', true)) {
			self::$database_disabled = true;
		}
	}

	//setup admin bar menu
	public static function admin_bar_menu(WP_Admin_Bar $wp_admin_bar) 
	{

		if(!current_user_can('manage_options') || !perfmatters_network_access() || !empty(self::$tools['hide_admin_bar_menu'])) {
			return;
		}

		//add top level menu item
		$wp_admin_bar->add_menu(array(
			'id'    => 'perfmatters',
			'title' => 'Perfmatters',
			'href'  => admin_url('options-general.php?page=perfmatters')
		));
	}

	//safe mode admin notice
	public static function safe_mode_notice() {

		if(is_network_admin() || empty(self::$tools['safe_mode'])) {
			return;
		}

		$tools_url = admin_url('options-general.php?page=perfmatters#tools');

		echo '<div class="notice notice-warning">';
			echo '<p>';
				echo '<strong>' . esc_html__('Perfmatters Warning', 'perfmatters') . ':</strong> ';
				echo esc_html__('Safe Mode is enabled. Performance optimizations are currently disabled.', 'perfmatters') . ' ';
				echo '<a href="' . esc_url($tools_url) . '">' . esc_html__('Manage Safe Mode', 'perfmatters') . '</a>';
			echo '</p>';
		echo '</div>';
	}

	//run the queue
	public static function queue() {

		//inital checks
        if(is_admin() || Utilities::is_dynamic_request() || Utilities::is_page_builder() || isset($_GET['perfmatters']) || Utilities::is_perfmatters_off()) {
            return;
        }

        //logged in check
        if(!empty(self::$tools['disable_logged_in']) && is_user_logged_in()) {
            return;
        }

        //user agent check
        if(!empty($_SERVER['HTTP_USER_AGENT'])) {
            $excluded_agents = array(
                'usercentrics'
            );
            foreach($excluded_agents as $agent) {
                if(stripos($_SERVER['HTTP_USER_AGENT'], $agent) !== false) {
                    return;
                }
            }
        }

		do_action('perfmatters_queue');
	}

	//full clears from the admin bar, without loading perfmatters.js outside settings
	public static function admin_bar_clear_script() {

		if(!is_admin_bar_showing() || !current_user_can('manage_options') || !perfmatters_network_access()) {
			return;
		}

		$config = array(
			'ajaxUrl' => admin_url('admin-ajax.php'),
			'nonce' => wp_create_nonce('perfmatters-nonce'),
			'clearing' => __('Clearing...', 'perfmatters'),
			'cleared' => __('Cleared', 'perfmatters'),
		);

		$script = '(function() {
			var cfg = ' . wp_json_encode($config) . ';

			document.querySelectorAll("#wp-admin-bar-perfmatters-clear-used-css > a, #wp-admin-bar-perfmatters-clear-minified > a, #wp-admin-bar-perfmatters-cache-clear > a").forEach(function(link) {
				var action = (link.href.match(/[?&]action=([^&#]+)/) || [])[1];

				if(!action) {
					return;
				}

				link.addEventListener("click", function(e) {
					if(e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
						return;
					}

					e.preventDefault();
					link.blur();

					if(link.matches(".pm-ab-clearing, .pm-ab-cleared")) {
						return;
					}

					var label = link.textContent;
					link.classList.add("pm-ab-clearing");
					link.textContent = cfg.clearing;

					function restore() {
						link.textContent = label;
						link.classList.remove("pm-ab-clearing", "pm-ab-cleared");
					}

					fetch(cfg.ajaxUrl, {
						method: "POST",
						body: new URLSearchParams({action: action, nonce: cfg.nonce})
					}).then(function(response) {
						return response.json();
					}).then(function(payload) {
						if(!payload || !payload.success) {
							restore();
							return;
						}

						link.classList.replace("pm-ab-clearing", "pm-ab-cleared");
						link.textContent = cfg.cleared;
						setTimeout(restore, 2000);
					}).catch(restore);
				});
			});
		})();';

		echo '<style>
			#wpadminbar li .ab-item:is(.pm-ab-clearing, .pm-ab-cleared) {
				padding-left: 32px;
				margin-right: -22px;
			}
			#wpadminbar .quicklinks .menupop li .ab-item:is(.pm-ab-clearing, .pm-ab-cleared)::before {
				position: absolute;
				top: 3px;
				left: 10px;
				padding: 0;
				color: inherit;
			}
			#wpadminbar li .pm-ab-clearing.ab-item::before {
				content: "\f463";
				animation: pm-ab-spin 2s linear infinite;
			}
			#wpadminbar li .pm-ab-cleared.ab-item::before {
				content: "\f147";
			}
			@keyframes pm-ab-spin { to { transform: rotate(360deg); } }
			@media (prefers-reduced-motion: reduce) {
				#wpadminbar li .pm-ab-clearing.ab-item::before { animation: none; }
			}
		</style>';
		wp_print_inline_script_tag($script);
	}
}