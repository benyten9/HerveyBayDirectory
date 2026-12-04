<?php
namespace Perfmatters;

if(!defined('ABSPATH')) {
	exit;
}

use Perfmatters\Admin\CodeMirror;

class Ajax
{

	public function __construct() 
	{
		add_action('wp_ajax_perfmatters_save_settings', array('Perfmatters\Ajax', 'save_settings'));
		add_action('wp_ajax_perfmatters_restore_defaults', array('Perfmatters\Ajax', 'restore_defaults'));
		add_action('wp_ajax_perfmatters_export_settings', array('Perfmatters\Ajax', 'export_settings'));
		add_action('wp_ajax_perfmatters_import_settings', array('Perfmatters\Ajax', 'import_settings'));
		add_action('wp_ajax_perfmatters_close_cta', array('Perfmatters\Ajax', 'close_cta'));
	}

	//save settings ajax action
	public static function save_settings() {

		self::security_check();

		parse_str(stripslashes($_POST['form']), $form);
		$reload = false;
		$cache_progress = false;
		
		if(!empty($form['perfmatters_options'])) {

			//reload UI when the CodeMirror theme setting changes
			$current_options = get_option('perfmatters_options');
			if(!is_array($current_options)) {
				$current_options = array();
			}

			$options = $form['perfmatters_options'];

			$old_editor_theme = $current_options['code']['editor_theme'] ?? '';
			$new_editor_theme = $options['code']['editor_theme'] ?? '';
			if($old_editor_theme !== $new_editor_theme) {
				$reload = true;
			}

			//custom CodeMirror theme upload
			if(!empty($_FILES['code_custom_theme_file']['tmp_name'])) {
				$upload_result = CodeMirror::save_custom_theme_upload($_FILES['code_custom_theme_file']);
				if(is_wp_error($upload_result)) {
					wp_send_json_error(array('message' => $upload_result->get_error_message()));
				}
				$reload = true;
			}

			//cache lives under perfmatters_options[cache]; sanitize + keep stored slice if omitted
			$old_cache = (isset($current_options['cache']) && is_array($current_options['cache'])) ? $current_options['cache'] : array();

			if(isset($options['cache']) && is_array($options['cache'])) {
				$options['cache'] = \Perfmatters\Cache\Config::sanitize($options['cache']);

				//page / warmer / mobile / CF toggles and Zone ID reload; filter-only edits soft-refresh via progress
				if($old_cache !== $options['cache']) {
					if(self::cache_save_needs_reload($old_cache, $options['cache'])) {
						$reload = true;
					}
					else {
						$cache_progress = true;
					}
				}

				//CF token is stored outside the cache option — masked field / Sync Rules need a reload
				if(\Perfmatters\Cache\Cloudflare::token_was_updated()) {
					$reload = true;
					$cache_progress = false;
				}
			}
			elseif(!empty($old_cache)) {
				$options['cache'] = $old_cache;
			}

			//false when the array is unchanged — WP then skips update_option_perfmatters_options
			$options_updated = update_option('perfmatters_options', $options);

			//CF token lives outside this option; a token-only save never fires options_updated
			if($options_updated === false && \Perfmatters\Cache\Cloudflare::token_was_updated()) {
				$cache = (isset($options['cache']) && is_array($options['cache'])) ? $options['cache'] : array();
				Config::$options['cache'] = $cache;
				\Perfmatters\Cache\Cloudflare::after_settings_save($cache, $cache);
			}
		}
		
		if(!empty($form['perfmatters_tools'])) {
			update_option('perfmatters_tools', $form['perfmatters_tools']);
		}

		$response = array(
		    'message' => __('Settings saved.', 'perfmatters'),
		    'reload' => $reload
		);

		if($reload) {
			$response['message_key'] = 'save_settings';
		}
		elseif(!empty($cache_progress)) {
			$response['progress'] = \Perfmatters\Cache\Warmer::progress();
		}

		wp_send_json_success($response);
	}

	//page / warmer / mobile / CF toggles and Zone ID need new PHP chrome; filter edits can soft-refresh
	private static function cache_save_needs_reload($old, $new)
	{
		foreach(array('page', 'warmer', 'page_mobile', 'cloudflare') as $key) {
			if(!empty($old[$key]) !== !empty($new[$key])) {
				return true;
			}
		}

		//Zone ID helper ("Using example.com (id)") is printed with the field and is not in the status-card payload
		$old_zone = isset($old['cf_zone_id']) ? trim((string) $old['cf_zone_id']) : '';
		$new_zone = isset($new['cf_zone_id']) ? trim((string) $new['cf_zone_id']) : '';

		if($old_zone !== $new_zone) {
			return true;
		}

		return false;
	}

	//restore defaults ajax action
	public static function restore_defaults() {

		self::security_check();

		$defaults = perfmatters_default_options();
		
		if(!empty($defaults)) {
			update_option("perfmatters_options", $defaults);
		}

		wp_send_json_success(array(
	    	'message' => __('Successfully restored default options.', 'perfmatters'),
	    	'reload' => true,
	    	'message_key' => 'restore_defaults'
		));
	}

	//export settings ajax settings
	public static function export_settings() {

		self::security_check();

		$settings = array();

		$settings['perfmatters_options'] = get_option('perfmatters_options');
		$settings['perfmatters_tools'] = get_option('perfmatters_tools');

		wp_send_json_success(array(
		    'message' => __('Settings exported.', 'perfmatters'), 
		    'export' => json_encode($settings)
		));
	}

	//import settings ajax action
	public static function import_settings() {

		self::security_check();

		if(!empty($_FILES)) {
			$import_file = $_FILES['perfmatters_import_settings_file']['tmp_name'];
		}

		//cancel if there's no file
		if(empty($import_file)) {
			wp_send_json_error(array(
		    	'message' => __('No import file given.', 'perfmatters')
			));
		}

		//check if uploaded file is valid
		$file_parts = explode('.', $_FILES['perfmatters_import_settings_file']['name']);
		$extension = end($file_parts);
		if($extension != 'json') {
			wp_send_json_error(array(
		    	'message' => __('Please upload a valid .json file.', 'perfmatters')
			));
		}

		//unpack settings from file
		$settings = json_decode(file_get_contents($import_file), true);

		if(json_last_error() !== JSON_ERROR_NONE || !is_array($settings)) {
			wp_send_json_error(array(
				'message' => __('Invalid JSON file.', 'perfmatters')
			));
		}

		//only a Perfmatters export carries these option arrays
		$has_options = isset($settings['perfmatters_options']) && is_array($settings['perfmatters_options']);
		$has_tools = isset($settings['perfmatters_tools']) && is_array($settings['perfmatters_tools']);

		if(!$has_options && !$has_tools) {
			wp_send_json_error(array(
				'message' => __('Please upload a valid Perfmatters settings file.', 'perfmatters')
			));
		}

		if($has_options) {
			update_option('perfmatters_options', $settings['perfmatters_options']);
		}

		if($has_tools) {
			update_option('perfmatters_tools', $settings['perfmatters_tools']);
		}

		wp_send_json_success(array(
	    	'message' => __('Successfully imported Perfmatters settings.', 'perfmatters'),
	    	'reload' => true,
	    	'message_key' => 'import_settings'
		));

	}

	//close cta ajax action
	public static function close_cta() {
		self::security_check();
		if(update_option('perfmatters_close_cta', 1, false)) {
			wp_send_json_success();
		}
	}

	//ajax security check
	public static function security_check($nonce = 'perfmatters-nonce') {

		if(!current_user_can('manage_options')) {

			wp_send_json_error(array(
		    	'message' => __('Permission denied.', 'perfmatters')
			));
		}

		if(!check_ajax_referer($nonce, 'nonce', false)) {

		    wp_send_json_error(array(
		    	'message' => __('Nonce is invalid.', 'perfmatters')
			));
		}
	}
}