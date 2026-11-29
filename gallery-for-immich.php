<?php
/**
 * Plugin Name: Gallery for Immich
 * Plugin URI: https://github.com/vogon1/immich-wordpress-plugin
 * Description: Show Immich albums and photos in a WordPress site. Requires Immich server with API access.
 * Version: 0.11.0
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author: Sietse Visser
 * Author URI: https://github.com/vogon1
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: gallery-for-immich
 * Domain Path: /languages
 */

// Plugin description for translations - WordPress will pick this up
if (!function_exists('gallery_for_immich_get_plugin_description')) {
    function gallery_for_immich_get_plugin_description() {
        return __('Show Immich albums and photos in a WordPress site using shortcodes. Requires Immich server with API access.', 'gallery-for-immich');
    }
}

if (!defined('ABSPATH')) exit;

define('GALLERY_FOR_IMMICH_FILE', __FILE__);

require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-api.php';
require_once __DIR__ . '/includes/class-proxy.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-gallery.php';

/**
 * @return Gallery_For_Immich The plugin instance.
 */
function gallery_for_immich() {
    return Gallery_For_Immich::instance();
}

gallery_for_immich();
