<?php
namespace Perfmatters\Cache;

if(!defined('ABSPATH')) {
	exit;
}

class Config
{
	//initialize option hooks
	public static function init()
	{
		add_action('update_option_perfmatters_options', array(__CLASS__, 'options_updated'), 10, 2);
		//drop-in / htaccess read trailing_slash from page-config — refresh when permalinks change
		add_action('permalink_structure_changed', array(__CLASS__, 'permalink_structure_changed'));
		//a new subdirectory site has no page-config yet. the root file must stop matching its path.
		add_action('wp_insert_site', array(__CLASS__, 'site_inserted'));
		add_action('wp_update_site', array(__CLASS__, 'site_updated'), 10, 2);
		add_action('wp_delete_site', array(__CLASS__, 'site_deleted'));
	}

	//Settings → Permalinks: rewrite page-config + slash redirect rules when disk cache is on
	public static function permalink_structure_changed()
	{
		if(!\Perfmatters\Cache::disk_enabled()) {
			return;
		}

		self::write();
		Htaccess::update();
	}

	//null when plain permalinks (no slash policy); otherwise match permalink_structure
	public static function uses_trailing_slash()
	{
		$structure = (string) get_option('permalink_structure');

		if($structure === '') {
			return null;
		}

		return substr($structure, -1) === '/';
	}

	//run drop-in / warmer / Cloudflare side effects only when the cache slice changed
	public static function options_updated($old, $value)
	{
		$old_cache = (isset($old['cache']) && is_array($old['cache'])) ? $old['cache'] : array();

		if(!isset($value['cache']) || !is_array($value['cache'])) {
			return;
		}

		$new_cache = $value['cache'];

		//API token lives outside the cache option — a token-only save still needs CF sync
		if($old_cache === $new_cache) {
			if(Cloudflare::token_was_updated()) {
				\Perfmatters\Config::$options['cache'] = $new_cache;
				Cloudflare::after_settings_save($old_cache, $new_cache);
			}

			return;
		}

		self::updated($old_cache, $new_cache);
	}

	//Cache Expires presets. keys are TTL seconds; '' means age-based expiry is off
	public static function cache_ttl_choices()
	{
		return array(
			'' => __('Never', 'perfmatters') . ' (' . __('Default', 'perfmatters') . ')',
			(2 * HOUR_IN_SECONDS) => __('2 hours', 'perfmatters'),
			(6 * HOUR_IN_SECONDS) => __('6 hours', 'perfmatters'),
			(12 * HOUR_IN_SECONDS) => __('12 hours', 'perfmatters'),
			DAY_IN_SECONDS => __('24 hours', 'perfmatters'),
			WEEK_IN_SECONDS => __('7 days', 'perfmatters'),
			(30 * DAY_IN_SECONDS) => __('30 days', 'perfmatters'),
			YEAR_IN_SECONDS => __('1 year', 'perfmatters')
		);
	}

	//public custom post types the warmer can expose as their own sources
	public static function warmer_post_types()
	{
		$types = get_post_types(array(
			'public' => true,
			'_builtin' => false
		), 'objects');

		//variations are not standalone URLs; products are warmed like other public CPTs
		unset($types['product_variation']);

		return $types;
	}

	//pre-compressed html files. filter off to leave plain files for the host or CDN
	public static function is_gzip_enabled()
	{
		return (bool) apply_filters('perfmatters_cache_gzip', true);
	}

	//browser HTML freshness in seconds (not CDN-Cache-Control). '' = no-cache; baked into page-config + .htaccess on save
	public static function browser_ttl()
	{
		$ttl = apply_filters('perfmatters_cache_browser_ttl', '');

		if(!is_numeric($ttl)) {
			return '';
		}

		$ttl = (int) $ttl;

		return $ttl < 0 ? '' : $ttl;
	}

	//Cache-Control for cached HTML HITs / Cloudflare bless — built from browser_ttl()
	public static function browser_cache_control()
	{
		$ttl = self::browser_ttl();

		if($ttl === '') {
			return 'no-cache, must-revalidate';
		}

		return 'max-age=' . (int) $ttl . ', must-revalidate';
	}

	//same value advanced-cache.php sends on a disk HIT. the first render is what a shared cache stores.
	public static function vary_header()
	{
		if(!empty(\Perfmatters\Config::$options['cache']['page_mobile'])) {
			return 'Accept-Encoding, User-Agent, Sec-CH-UA-Mobile';
		}

		return 'Accept-Encoding';
	}

	public static function send_vary_header()
	{
		if(headers_sent()) {
			return;
		}

		header('Vary: ' . self::vary_header(), true);
	}

	//shared root next to host folders: runtime.php for the drop-in (page-config lives per site)
	//parent of every PERFMATTERS_CACHE_DIR site folder (wp-content/cache/perfmatters)
	public static function bootstrap_dir()
	{
		$path = trim(str_replace('\\', '/', (string) apply_filters('perfmatters_cache_path', 'cache')), '/');

		if($path === '') {
			$path = 'cache';
		}

		return rtrim(WP_CONTENT_DIR . '/' . $path . '/perfmatters', '/\\');
	}

	//host(+path) folder that holds page-config, page/, minify/, css/, …
	public static function site_dir()
	{
		return dirname(self::cache_dir());
	}

	//html files only — sibling of minify/css/fonts
	public static function cache_dir()
	{
		//the constant is the site that booted this request. switch_to_blog (Apply Defaults)
		//must follow the current site or the subsite's config lands in the first site's folder.
		if(defined('PERFMATTERS_CACHE_DIR') && !(function_exists('ms_is_switched') && ms_is_switched())) {
			$dir = rtrim(PERFMATTERS_CACHE_DIR, '/\\') . '/page';
		}
		else {
			$folder = \Perfmatters\Config::cache_folder();
			$dir = self::bootstrap_dir() . ($folder !== '' ? '/' . $folder : '') . '/page';
		}

		return rtrim((string) apply_filters('perfmatters_cache_dir', $dir), '/\\');
	}

	//request host that may read/write this site's page files
	public static function site_host()
	{
		$host = wp_parse_url(home_url(), PHP_URL_HOST);

		return is_string($host) ? strtolower($host) : '';
	}

	//home URL path without trailing slash (/blog). empty when WordPress is at domain root
	public static function home_path()
	{
		$path = wp_parse_url(home_url('/'), PHP_URL_PATH);

		if(!is_string($path) || $path === '' || $path === '/') {
			return '';
		}

		return untrailingslashit($path);
	}

	//query args that reuse the cached file for the path
	public static function ignored_queries()
	{
		$ignored = array(
			'utm_source',
			'utm_medium',
			'utm_campaign',
			'utm_term',
			'utm_content',
			'utm_id',
			'fbclid',
			'gclid',
			'gbraid',
			'wbraid',
			'msclkid',
			'mc_cid',
			'mc_eid',
			'_ga',
			'_gl',
			'gad_source',
			'gad_campaignid',
			'ref',
			'yclid',
			'perfmatters_warmer'
		);

		$ignored = apply_filters('perfmatters_cache_ignored_queries', $ignored);

		return is_array($ignored) ? array_values($ignored) : array();
	}

	//built-in prefixes plus the ones saved on the settings screen
	public static function cookie_prefixes($options = null)
	{
		$cookies = array(
			'wordpress_logged_in_',
			'wp-postpass_',
			'comment_author_',
			'woocommerce_items_in_cart',
			'woocommerce_cart_hash',
			//session exists before cart cookies; skip so personalized HTML is not stored or served
			'wp_woocommerce_session_'
		);

		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		if(!empty($options['bypass_cookies']) && is_array($options['bypass_cookies'])) {
			$cookies = array_merge($cookies, $options['bypass_cookies']);
		}

		$merged = $cookies;
		$cookies = apply_filters('perfmatters_cache_bypass_cookies', $cookies);

		if(!is_array($cookies)) {
			$cookies = $merged;
		}

		$prefixes = array();

		foreach($cookies as $prefix) {
			$prefix = trim((string) $prefix);

			if($prefix !== '') {
				$prefixes[] = $prefix;
			}
		}

		return array_values(array_unique($prefixes));
	}

	//paths and urls that are purged with every post, limited to this site
	public static function purge_urls($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		$lines = (!empty($options['purge_urls']) && is_array($options['purge_urls'])) ? $options['purge_urls'] : array();
		$urls = array();

		foreach($lines as $line) {
			$line = trim((string) $line);

			if($line === '') {
				continue;
			}

			if(strpos($line, '://') !== false) {
				$urls[] = $line;
			}
			else {
				$urls[] = home_url($line);
			}
		}

		$host = self::site_host();

		return array_values(array_filter(Warmer::normalize_urls($urls), function($url) use ($host) {
			return strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === $host;
		}));
	}

	//user agent fragments that skip the cache
	public static function bypass_agents()
	{
		$agents = apply_filters('perfmatters_cache_bypass_agents', array());

		if(!is_array($agents)) {
			return array();
		}

		$kept = array();

		foreach($agents as $agent) {
			$agent = trim((string) $agent);

			if($agent !== '') {
				$kept[] = $agent;
			}
		}

		return array_values(array_unique($kept));
	}

	//parts for the Pages cached card meta row (situational status only; size is separate)
	public static function pages_cached_meta_parts($page_count)
	{
		$enabled = \Perfmatters\Cache::disk_enabled();

		if(!$enabled && $page_count > 0) {
			return array(
				'status' => __('Files still on disk', 'perfmatters')
			);
		}

		if($enabled && $page_count < 1) {
			return array(
				'status' => __('Nothing stored yet', 'perfmatters')
			);
		}

		return array(
			'status' => ''
		);
	}

	//effective Cache Expires in seconds. 0 means never expire by age
	public static function cache_ttl($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		$expires = '';

		if(isset($options['page_ttl']) && $options['page_ttl'] !== '') {
			$expires = is_numeric($options['page_ttl']) ? (int) $options['page_ttl'] : $options['page_ttl'];
		}

		$expires = apply_filters('perfmatters_cache_page_ttl', $expires);

		if(!is_numeric($expires)) {
			return 0;
		}

		$expires = (int) $expires;

		return $expires < 0 ? 0 : $expires;
	}

	//cookie names whose values get their own file. bypass cookies are left out
	public static function vary_cookies($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		$names = apply_filters('perfmatters_cache_vary_cookies', array());

		if(!is_array($names)) {
			return array();
		}

		$prefixes = self::cookie_prefixes($options);
		$kept = array();

		foreach($names as $name) {
			$name = trim((string) $name);

			if($name === '') {
				continue;
			}

			foreach($prefixes as $prefix) {
				if($prefix !== '' && stripos($name, $prefix) === 0) {
					continue 2;
				}
			}

			$kept[] = $name;
		}

		$kept = array_values(array_unique($kept));
		sort($kept, SORT_STRING);

		return $kept;
	}

	//parameter names that are stored as their own file. other args still skip the cache
	public static function cache_queries($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		$names = (!empty($options['query_strings']) && is_array($options['query_strings'])) ? $options['query_strings'] : array();
		$names = apply_filters('perfmatters_cache_query_strings', $names);

		if(!is_array($names)) {
			return array();
		}

		$kept = array();

		foreach($names as $name) {
			$name = trim((string) $name);

			if($name !== '') {
				$kept[] = $name;
			}
		}

		return array_values(array_unique($kept));
	}

	//user exclusions plus the commerce paths that are never shared
	public static function excluded_paths($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		$paths = (!empty($options['excluded_urls']) && is_array($options['excluded_urls'])) ? $options['excluded_urls'] : array();

		foreach(array('cart', 'checkout', 'myaccount') as $page) {
			$slug = self::woocommerce_slug($page);

			if($slug !== '') {
				$paths[] = '/' . $slug . '/';
			}
		}

		if(empty($paths) && class_exists('WooCommerce')) {
			$paths = array('/cart/', '/checkout/', '/my-account/');
		}

		return array_values(array_unique($paths));
	}

	//config array read by the drop-in
	public static function to_file_array($options = null)
	{
		if(!is_array($options)) {
			$options = \Perfmatters\Config::$options['cache'] ?? array();
		}

		//only bless the edge when credentials exist — orphan Cache Rules must not keep getting CDN-Cache-Control
		$cloudflare = !empty($options['cloudflare']) && Cloudflare::has_token();

		return array(
			'page' => !empty($options['page']),
			'page_mobile' => !empty($options['page_mobile']),
			//drop-in / htaccess HIT paths need this — plugins are not loaded yet
			'cloudflare' => $cloudflare,
			'cf_edge_ttl' => $cloudflare ? Cloudflare::edge_ttl() : 0,
			'browser_ttl' => self::browser_ttl(),
			'gzip' => self::is_gzip_enabled(),
			'cache_dir' => self::cache_dir(),
			'host' => self::site_host(),
			'home_path' => self::home_path(),
			//other sites on this host. empty home_path would otherwise match every URL.
			'exclude_paths' => self::exclude_paths(),
			//null = plain permalinks (skip slash gate); bool = pretty permalink slash policy
			'trailing_slash' => self::uses_trailing_slash(),
			'excluded' => self::excluded_paths($options),
			'cookies' => self::cookie_prefixes($options),
			'ignored_queries' => self::ignored_queries(),
			'query_strings' => self::cache_queries($options),
			'bypass_agents' => self::bypass_agents(),
			'vary_cookies' => self::vary_cookies($options),
			'page_ttl' => self::cache_ttl($options)
		);
	}

	//subdirectory sites on this host. a root config's empty home_path matches every URL without this list.
	public static function exclude_paths()
	{
		if(!is_multisite() || self::home_path() !== '') {
			return array();
		}

		return self::paths_for_host(self::site_host());
	}

	//host + path segment used for the cache folder (forgemedia.dev/site2, or sub.forgemedia.dev)
	private static function site_segment($site)
	{
		if(!($site instanceof \WP_Site)) {
			return '';
		}

		$path = isset($site->path) ? untrailingslashit((string) $site->path) : '';

		if($path === '/') {
			$path = '';
		}

		$domain = self::normalize_host(isset($site->domain) ? $site->domain : '');

		if($domain === '') {
			return '';
		}

		return $domain . $path;
	}

	//drop the site's page-config and HTML. leaves sibling sites under the same host.
	private static function forget_site_config($site)
	{
		$segment = self::site_segment($site);

		if($segment === '') {
			return;
		}

		$base = self::bootstrap_dir() . '/' . $segment;
		$file = $base . '/page-config.php';

		if(is_file($file)) {
			@unlink($file);
		}

		self::delete_path($base . '/page');

		if(is_dir($base) && self::directory_is_empty($base)) {
			@rmdir($base);
		}
	}

	//domain or path edit: keep the HTML by moving page/ and rewriting host, home path, and cache dir
	private static function move_site_config($from, $to, $site)
	{
		$bootstrap = self::bootstrap_dir();
		$old_base = $bootstrap . '/' . $from;
		$new_base = $bootstrap . '/' . $to;
		$old_file = $old_base . '/page-config.php';

		if(!is_file($old_file)) {
			self::ensure_disabled_config($site);
			return;
		}

		if((!is_dir($new_base) && !wp_mkdir_p($new_base))) {
			return;
		}

		$loaded = self::read_file_array($old_file);
		$path = isset($site->path) ? untrailingslashit((string) $site->path) : '';

		if($path === '/') {
			$path = '';
		}

		$old_page = $old_base . '/page';
		$new_page = $new_base . '/page';

		if(is_dir($old_page) && !file_exists($new_page)) {
			@rename($old_page, $new_page);
		}

		if(!is_dir($new_page)) {
			wp_mkdir_p($new_page);
		}

		$loaded['host'] = self::normalize_host(isset($site->domain) ? $site->domain : '');
		$loaded['home_path'] = $path;
		$loaded['cache_dir'] = $new_page;
		$contents = "<?php\nif(!defined('ABSPATH')) {\n\texit;\n}\n\nreturn " . var_export($loaded, true) . ";\n";
		self::put($new_base . '/page-config.php', $contents);

		if($old_file !== $new_base . '/page-config.php' && is_file($old_file)) {
			@unlink($old_file);
		}

		if(is_dir($old_base) && self::directory_is_empty($old_base)) {
			@rmdir($old_base);
		}
	}

	private static function directory_is_empty($dir)
	{
		if(!is_dir($dir)) {
			return false;
		}

		$items = scandir($dir);

		return is_array($items) && count($items) <= 2;
	}

	private static function delete_path($path)
	{
		if(is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}

		if(!is_dir($path)) {
			return;
		}

		$items = scandir($path);

		if(!is_array($items)) {
			return;
		}

		foreach($items as $item) {
			if($item === '.' || $item === '..') {
				continue;
			}

			self::delete_path($path . '/' . $item);
		}

		@rmdir($path);
	}

	//a site that has never saved cache still owns its path, so the root config cannot serve it
	public static function ensure_disabled_config($site)
	{
		if(!($site instanceof \WP_Site)) {
			return;
		}

		$segment = self::site_segment($site);

		if($segment === '') {
			return;
		}

		$path = isset($site->path) ? untrailingslashit((string) $site->path) : '';

		if($path === '/') {
			$path = '';
		}

		$domain = self::normalize_host(isset($site->domain) ? $site->domain : '');
		$file = self::bootstrap_dir() . '/' . $segment . '/page-config.php';

		if(is_file($file)) {
			return;
		}

		$dir = self::bootstrap_dir() . '/' . $segment . '/page';

		if((!is_dir(dirname($file)) && !wp_mkdir_p(dirname($file))) || (!is_dir($dir) && !wp_mkdir_p($dir))) {
			return;
		}

		$data = array(
			'page' => false,
			'host' => $domain,
			'home_path' => $path,
			'cache_dir' => $dir,
			'exclude_paths' => array()
		);
		$contents = "<?php\nif(!defined('ABSPATH')) {\n\texit;\n}\n\nreturn " . var_export($data, true) . ";\n";
		self::put($file, $contents);
	}

	//rewrite exclude_paths on root page-configs for these hosts. no-op when the list is already current.
	public static function refresh_exclude_paths($domains = null)
	{
		if(!is_multisite()) {
			return;
		}

		$bootstrap = self::bootstrap_dir();

		if(!is_dir($bootstrap)) {
			return;
		}

		if(!is_array($domains)) {
			$domains = array();
		}

		foreach($domains as $domain) {
			$domain = strtolower((string) $domain);

			if($domain === '' || strpos($domain, '/') !== false || strpos($domain, '\\') !== false) {
				continue;
			}

			$file = $bootstrap . '/' . $domain . '/page-config.php';

			if(!is_file($file)) {
				continue;
			}

			$loaded = self::read_file_array($file);

			if(!$loaded) {
				continue;
			}

			$home = isset($loaded['home_path']) ? (string) $loaded['home_path'] : '';

			if($home !== '' && $home !== '/') {
				continue;
			}

			$paths = self::paths_for_host($domain);
			$current = (isset($loaded['exclude_paths']) && is_array($loaded['exclude_paths'])) ? array_values($loaded['exclude_paths']) : array();

			if($current === $paths) {
				continue;
			}

			$loaded['exclude_paths'] = $paths;
			$contents = "<?php\nif(!defined('ABSPATH')) {\n\texit;\n}\n\nreturn " . var_export($loaded, true) . ";\n";
			self::put($file, $contents);
		}
	}

	public static function site_inserted($new_site)
	{
		$domain = ($new_site instanceof \WP_Site) ? $new_site->domain : '';
		self::refresh_exclude_paths(array($domain));
		self::ensure_disabled_config($new_site);
	}

	public static function site_updated($new_site, $old_site)
	{
		$domains = array();

		if($new_site instanceof \WP_Site) {
			$domains[] = $new_site->domain;
		}

		if($old_site instanceof \WP_Site) {
			$domains[] = $old_site->domain;
		}

		if($new_site instanceof \WP_Site && $old_site instanceof \WP_Site) {
			$from = self::site_segment($old_site);
			$to = self::site_segment($new_site);

			if($from !== '' && $from !== $to) {
				self::move_site_config($from, $to, $new_site);
			}
		}

		self::refresh_exclude_paths($domains);
	}

	public static function site_deleted($old_site)
	{
		$domain = ($old_site instanceof \WP_Site) ? $old_site->domain : '';
		//the path belongs to the main site again. a leftover config would force a miss forever.
		self::forget_site_config($old_site);
		self::refresh_exclude_paths(array($domain));
	}

	private static function normalize_host($host)
	{
		$host = strtolower(preg_replace('/:\d+$/', '', trim((string) $host, " \t.")));

		if($host === '' || strpos($host, '/') !== false || strpos($host, '\\') !== false || strpos($host, '..') !== false) {
			return '';
		}

		return $host;
	}

	//paths of other sites on $host, longest-stable order. skips the root site.
	private static function paths_for_host($host)
	{
		$host = strtolower((string) $host);
		$paths = array();

		if($host === '' || !function_exists('get_sites')) {
			return $paths;
		}

		foreach(get_sites(array('number' => 0, 'deleted' => 0, 'domain' => $host)) as $site) {
			$path = isset($site->path) ? untrailingslashit((string) $site->path) : '';

			if($path === '' || $path === '/') {
				continue;
			}

			$paths[] = $path;
		}

		$paths = array_values(array_unique($paths));
		sort($paths);

		return $paths;
	}

	//per-site drop-in config (beside page/, minify/, css/ under the host+path segment)
	public static function config_file()
	{
		return self::site_dir() . '/page-config.php';
	}

	//true when some other site's page-config still has page cache on. save/uninstall only, not the request path.
	public static function other_sites_page_enabled()
	{
		if(!is_multisite()) {
			return false;
		}

		return self::page_config_enabled_under(self::bootstrap_dir(), wp_normalize_path(self::config_file()));
	}

	//walk host/path folders. skip page/, minify/, css/, and fonts/ so a large cache is not scanned.
	private static function page_config_enabled_under($dir, $except)
	{
		if(!is_dir($dir)) {
			return false;
		}

		$items = scandir($dir);

		if(!is_array($items)) {
			return false;
		}

		foreach($items as $item) {
			if($item === '.' || $item === '..') {
				continue;
			}

			$path = $dir . '/' . $item;

			if(is_dir($path)) {
				if($item === 'page' || $item === 'minify' || $item === 'css' || $item === 'fonts') {
					continue;
				}

				if(self::page_config_enabled_under($path, $except)) {
					return true;
				}

				continue;
			}

			if($item !== 'page-config.php' || wp_normalize_path($path) === $except) {
				continue;
			}

			$loaded = include $path;

			if(is_array($loaded) && !empty($loaded['page'])) {
				return true;
			}
		}

		return false;
	}

	//true when on-disk page-config differs from live to_file_array() (filter/settings bake drift)
	//Cache settings screen only — Reinstall / save rewrites page-config + .htaccess
	public static function is_stale($options = null)
	{
		$file = self::config_file();

		if(!is_file($file)) {
			return true;
		}

		return self::read_file_array($file) !== self::to_file_array($options);
	}

	//write the drop-in config (settings save, install/sync, uninstall). not on the request hot path
	public static function write($options = null)
	{
		$bootstrap = self::bootstrap_dir();
		$site = self::site_dir();
		$dir = self::cache_dir();

		if((!is_dir($bootstrap) && !wp_mkdir_p($bootstrap)) || (!is_dir($site) && !wp_mkdir_p($site)) || (!is_dir($dir) && !wp_mkdir_p($dir))) {
			return false;
		}

		$file = self::config_file();
		$next = self::to_file_array($options);
		$previous = self::read_file_array($file);
		$previous_cookies = (isset($previous['vary_cookies']) && is_array($previous['vary_cookies'])) ? $previous['vary_cookies'] : array();
		$previous_mobile = !empty($previous['page_mobile']);
		$previous_dir = isset($previous['cache_dir']) ? (string) $previous['cache_dir'] : '';

		//a stored page may already contain html rendered with the old cookie, device, or path layout
		if(is_file($file) && (
			$previous_cookies !== $next['vary_cookies']
			|| $previous_mobile !== !empty($next['page_mobile'])
			|| ($previous_dir !== '' && $previous_dir !== $next['cache_dir'])
		)) {
			Purge::clear();
		}

		$contents = "<?php\nif(!defined('ABSPATH')) {\n\texit;\n}\n\nreturn " . var_export($next, true) . ";\n";

		if(!self::put($file, $contents)) {
			return false;
		}

		return true;
	}

	//write a disabled config so a leftover drop-in does not serve files
	public static function write_disabled()
	{
		$options = \Perfmatters\Config::$options['cache'] ?? array();
		unset($options['page']);

		return self::write($options);
	}

	//sanitize the settings screen (CF token peels to its own option; rest mirrors other sections)
	public static function sanitize($input)
	{
		$input = is_array($input) ? $input : array();

		//password field name only — blank keeps Cloudflare::TOKEN_OPTION; a new value replaces it
		//wp-config PERFMATTERS_CLOUDFLARE_API_TOKEN wins; ignore posted values when it is defined
		$incoming_token = isset($input['cf_api_token']) ? trim((string) $input['cf_api_token']) : '';

		if($incoming_token !== '' && !Cloudflare::token_from_constant()) {
			Cloudflare::store_token($incoming_token);
		}

		unset($input['cf_api_token']);

		//Auto is the default. Choosing it clears a manual Zone ID so the next save reloads onto auto-detect.
		if(array_key_exists('cf_zone_mode', $input)) {
			$input['cf_zone_mode'] = ($input['cf_zone_mode'] === 'manual') ? 'manual' : '';

			if($input['cf_zone_mode'] !== 'manual') {
				$input['cf_zone_id'] = '';
			}
			elseif(isset($input['cf_zone_id'])) {
				$input['cf_zone_id'] = trim((string) $input['cf_zone_id']);
			}
		}

		//Edge Cache Expires select — '' is the 30-day default; unknown values reset to ''
		if(array_key_exists('cf_edge_ttl', $input)) {
			if($input['cf_edge_ttl'] === '' || $input['cf_edge_ttl'] === null) {
				$input['cf_edge_ttl'] = '';
			}
			else {
				$ttl = is_numeric($input['cf_edge_ttl']) ? (int) $input['cf_edge_ttl'] : 0;
				$choices = Cloudflare::edge_ttl_choices();
				$input['cf_edge_ttl'] = ($ttl > 0 && isset($choices[$ttl])) ? $ttl : '';
			}
		}

		//AJAX saves skip perfmatters_sanitize_options — still turn textareas into line arrays here
		foreach(array('excluded_urls', 'bypass_cookies', 'purge_urls', 'query_strings') as $key) {
			if(!empty($input[$key]) && function_exists('perfmatters_sanitize_one_per_line')) {
				perfmatters_sanitize_one_per_line($input[$key]);
			}
		}

		//unchecked boxes omit the key — store [] so a later migrator does not treat it as "never set"
		if(!array_key_exists('warmer_sources', $input) || !is_array($input['warmer_sources'])) {
			$input['warmer_sources'] = array();
		}

		//host cache or a foreign drop-in — disk cannot run; clear disk fields on save
		//query strings also decide which params the warmer requests, so keep them while it is on
		if(!\Perfmatters\Cache::disk_available()) {
			unset($input['page'], $input['page_mobile'], $input['page_ttl']);

			if(empty($input['warmer'])) {
				unset($input['query_strings']);
			}
		}

		return $input;
	}

	//install or remove the drop-in when the toggle changes. warmer is independent of disk cache
	public static function updated($old, $value)
	{
		//settings save still has the pre-save Config::$options in memory; Htaccess / Dropin read that
		\Perfmatters\Config::$options['cache'] = $value;

		$page_on = !empty($value['page']);
		$page_was_on = !empty($old['page']);

		//only tear down when page turns off — not on every cache-slice change while already off
		//(e.g. 2.7.0 warmer_sources migration must not mkdir / create the warmer table fleet-wide)
		if(!$page_on) {
			if($page_was_on) {
				Purge::unschedule_expire();
				//false = this site only. another site's page-config keeps the shared drop-in.
				Dropin::uninstall(false);
				Storage::delete_all(false);

				if(empty($value['warmer'])) {
					Warmer::cancel();
					Queue::clear_rows();
				}
			}
		}
		elseif(!\Perfmatters\Cache::disk_enabled($value)) {
			//host page cache or another plugin's drop-in — never install ours
			\Perfmatters\Cache::stand_aside();
		}
		else {
			$result = Dropin::install($value);

			if(is_wp_error($result)) {
				add_settings_error('perfmatters_cache', $result->get_error_code(), $result->get_error_message(), 'error');
				//rules before the warm, so the first fetch is not racing a rule delete
				Cloudflare::after_settings_save($old, $value);
				self::sync_warmer($old, $value);
				return;
			}

			Dropin::mark_files_current();

			//these rules decide which stored pages are still safe to serve
			$rules_changed = (($old['excluded_urls'] ?? array()) !== ($value['excluded_urls'] ?? array()))
				|| (($old['bypass_cookies'] ?? array()) !== ($value['bypass_cookies'] ?? array()))
				|| (!empty($old['page_mobile']) !== !empty($value['page_mobile']));

			if($rules_changed) {
				Purge::clear();
			}
		}

		//rules before the warm. Purge::clear() above starts its own warm on shutdown, also after this.
		Cloudflare::after_settings_save($old, $value);
		self::sync_warmer($old, $value);
	}

	//schedule and start/stop the crawler after any settings save
	private static function sync_warmer($old, $value)
	{
		if(empty($value['warmer'])) {
			//already off — skip cancel (Queue::release_in_progress installs the warmer table)
			if(!empty($old['warmer'])) {
				Warmer::cancel();
				Warmer::unschedule_recurring();
			}

			return;
		}

		Warmer::schedule_recurring();

		$sources_changed = ($old['warmer_sources'] ?? array()) !== ($value['warmer_sources'] ?? array());
		$mobile_changed = (!empty($old['page_mobile']) !== !empty($value['page_mobile']));

		//mobile (and any other rule change) already called Purge::clear(), which starts one warm on shutdown
		if((empty($old['warmer']) || $sources_changed || $mobile_changed) && !Purge::full_pending()) {
			Warmer::start();
		}
	}

	//woocommerce page slug, available before rewrite rules are ready
	private static function woocommerce_slug($page)
	{
		if(!function_exists('wc_get_page_id')) {
			return '';
		}

		$page_id = wc_get_page_id($page);

		if($page_id < 1) {
			return '';
		}

		$slug = get_post_field('post_name', $page_id);

		return is_string($slug) ? $slug : '';
	}

	//config array already on disk, or an empty array when the file is missing
	private static function read_file_array($file)
	{
		if(!is_file($file)) {
			return array();
		}

		$loaded = include $file;

		return is_array($loaded) ? $loaded : array();
	}

	//write only when the file changed, then drop it from opcache
	private static function put($file, $contents)
	{
		if(is_file($file) && file_get_contents($file) === $contents) {
			return true;
		}

		$written = file_put_contents($file, $contents, LOCK_EX);

		if($written === false) {
			return false;
		}

		if(function_exists('opcache_invalidate')) {
			opcache_invalidate($file, true);
		}

		return true;
	}
}
