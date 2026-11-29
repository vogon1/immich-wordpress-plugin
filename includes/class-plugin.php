<?php
/**
 * The plugin: creates the parts and registers their hooks.
 *
 * @package Gallery_For_Immich
 */

if (!defined('ABSPATH')) exit;

class Gallery_For_Immich {
    /** Option that holds the settings (server_url, api_key, video_mode, cache_ttl). */
    const OPTION = 'gallery_for_immich_settings';

    /** Default lifetime of cached Immich API responses, in seconds. */
    const DEFAULT_CACHE_TTL = 900;

    /** @var Gallery_For_Immich|null */
    private static $instance = null;

    /** @var Gallery_For_Immich_Api */
    public $api;

    /** @var Gallery_For_Immich_Proxy */
    public $proxy;

    /** @var Gallery_For_Immich_Admin */
    public $admin;

    /** @var Gallery_For_Immich_Gallery */
    public $gallery;

    /**
     * @return Gallery_For_Immich The one instance, created and hooked in on first use.
     */
    public static function instance() {
        if (!self::$instance) {
            self::$instance = new self();
            self::$instance->add_hooks();
        }
        return self::$instance;
    }

    /**
     * @return array The plugin settings; empty when they were never saved.
     */
    public static function options() {
        $options = get_option(self::OPTION);
        return is_array($options) ? $options : [];
    }

    private function __construct() {
        $this->api     = new Gallery_For_Immich_Api();
        $this->proxy   = new Gallery_For_Immich_Proxy($this->api);
        $this->admin   = new Gallery_For_Immich_Admin($this->api);
        $this->gallery = new Gallery_For_Immich_Gallery($this->api, $this->proxy);
    }

    private function add_hooks() {
        // The proxy runs once init is complete, so access filters that other plugins register
        // during init (gallery_for_immich_can_view) are in place.
        add_action('wp_loaded', [$this->proxy, 'handle_image_proxy']);
        // Load text domain for translations (required for JavaScript translations)
        add_action('init', [$this, 'load_textdomain']);
        add_action('admin_menu', [$this->admin, 'add_admin_menu']);
        add_action('admin_init', [$this->admin, 'settings_init']);
        add_shortcode('gallery_for_immich', [$this->gallery, 'render_gallery']);
        add_action('wp_enqueue_scripts', [$this->gallery, 'enqueue_scripts']);
        add_action('gallery_for_immich_cleanup_shared_link', [$this->api, 'cleanup_shared_link']);

        // Gutenberg block support
        add_action('init', [$this->gallery, 'register_block']);
        add_action('enqueue_block_editor_assets', [$this->gallery, 'enqueue_block_editor_assets']);
        add_action('rest_api_init', [$this->gallery, 'register_rest_routes']);
        add_action('rest_api_init', [$this->proxy, 'register_rest_routes']);

        // Settings page: its scripts, the connection test (AJAX) and clearing the cache
        add_action('admin_enqueue_scripts', [$this->admin, 'enqueue_scripts']);
        add_action('wp_ajax_gallery_for_immich_test_connection', [$this->admin, 'ajax_test_connection']);
        add_action('admin_post_gallery_for_immich_clear_cache', [$this->admin, 'handle_clear_cache']);

        // Plugin description translation for plugin list
        add_filter('all_plugins', [$this, 'translate_plugin_description']);
    }

    public function load_textdomain() {
        // Load plugin translations with explicit path
        // This ensures translations work correctly for standalone installations
        $mofile = plugin_dir_path(GALLERY_FOR_IMMICH_FILE) . 'languages/gallery-for-immich-' . determine_locale() . '.mo';
        load_textdomain('gallery-for-immich', $mofile);
    }

    public function translate_plugin_description($plugins) {
        $plugin_file = plugin_basename(GALLERY_FOR_IMMICH_FILE);

        if (isset($plugins[$plugin_file])) {
            // Translate the description
            $plugins[$plugin_file]['Description'] = __('Show Immich albums and photos in a WordPress site using shortcodes. Requires Immich server with API access.', 'gallery-for-immich');
        }

        return $plugins;
    }
}
