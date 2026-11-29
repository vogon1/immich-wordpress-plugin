<?php
/**
 * The shortcode and the block: attribute parsing, rendering, front-end assets and the
 * album list for the block editor.
 *
 * @package Gallery_For_Immich
 */

if (!defined('ABSPATH')) exit;

class Gallery_For_Immich_Gallery {
    /** @var Gallery_For_Immich_Api */
    private $api;

    /** @var Gallery_For_Immich_Proxy */
    private $proxy;

    public function __construct(Gallery_For_Immich_Api $api, Gallery_For_Immich_Proxy $proxy) {
        $this->api = $api;
        $this->proxy = $proxy;
    }

    /* --- Scripts and CSS for Lightbox --- */

    /**
     * Register the front-end assets, and load them right away on a post or page that holds a
     * gallery, so the styles are in the <head>. Galleries elsewhere (widgets, templates) load
     * them while rendering, through enqueue_assets().
     */
    public function enqueue_scripts() {
        $this->register_assets();

        $post = is_singular() ? get_post() : null;
        if ($post && (has_shortcode($post->post_content, 'gallery_for_immich') || has_block('gallery-for-immich/gallery', $post))) {
            $this->enqueue_assets();
        }
    }

    /**
     * Register the lightbox and gallery assets once. Block themes render the content before
     * wp_enqueue_scripts runs, so enqueue_assets() may need them earlier.
     */
    private function register_assets() {
        if (wp_script_is('gallery-for-immich', 'registered')) {
            return;
        }
        wp_register_style('glightbox-css', plugins_url('assets/glightbox/css/glightbox.min.css', GALLERY_FOR_IMMICH_FILE), [], '3.3.1');
        wp_register_script('glightbox-js', plugins_url('assets/glightbox/js/glightbox.min.js', GALLERY_FOR_IMMICH_FILE), [], '3.3.1', true);

        wp_register_script('gallery-for-immich', plugins_url('assets/js/gallery.js', GALLERY_FOR_IMMICH_FILE), ['glightbox-js'], $this->asset_version('assets/js/gallery.js'), true);
        wp_add_inline_script('gallery-for-immich', 'var immichLivePhotoUrl = ' . wp_json_encode(rest_url('gallery-for-immich/v1/live-photo-url')) . '; var immichNonce = ' . wp_json_encode(wp_create_nonce('wp_rest')) . ';', 'before');

        // Lightbox, Live Photo and grid styles
        wp_register_style('gallery-for-immich', plugins_url('assets/css/gallery.css', GALLERY_FOR_IMMICH_FILE), ['glightbox-css'], $this->asset_version('assets/css/gallery.css'));
    }

    /**
     * Load the front-end assets for a gallery on this page.
     */
    public function enqueue_assets() {
        $this->register_assets();
        wp_enqueue_style('gallery-for-immich');
        wp_enqueue_script('gallery-for-immich');
    }

    /**
     * Version for an asset URL: the file's modification time, so a changed file is fetched again.
     *
     * @param string $path Path relative to the plugin folder.
     * @return string
     */
    public function asset_version($path) {
        $file = plugin_dir_path(GALLERY_FOR_IMMICH_FILE) . $path;
        return file_exists($file) ? (string) filemtime($file) : '1';
    }

    /* --- Gutenberg block registration --- */
    public function register_block() {
        // Register the block - translation loading happens in enqueue_block_editor_assets
        register_block_type(dirname(GALLERY_FOR_IMMICH_FILE) . '/block.json', [
            'render_callback' => [$this, 'render_block']
        ]);
    }
    
    /**
     * Enqueue block editor assets and set up translations
     * This runs when the block editor is loaded, ensuring proper timing for translation setup
     */
    public function enqueue_block_editor_assets() {
        // Get the webpack build hash from the asset file
        $asset_file = plugin_dir_path(GALLERY_FOR_IMMICH_FILE) . 'build/index.asset.php';
        $asset = file_exists($asset_file) ? require $asset_file : ['version' => filemtime(plugin_dir_path(GALLERY_FOR_IMMICH_FILE) . 'build/index.js')];
        
        // block.json loads build/index.js through its editorScript; enqueueing it here as well
        // registered the block twice ("Block ... is already registered").
        $handle = generate_block_asset_handle('gallery-for-immich/gallery', 'editorScript');

        // Load translations inline - must use wp.i18n API correctly
        $locale = determine_locale();
        $json_file = plugin_dir_path(GALLERY_FOR_IMMICH_FILE) . 'languages/gallery-for-immich-' . $locale . '-' . $asset['version'] . '.json';
        
        if (file_exists($json_file)) {
            $translations = file_get_contents($json_file);
            $json_data = json_decode($translations, true);
            
            // Use the correct wp.i18n API
            if (isset($json_data['locale_data']['messages'])) {
                wp_add_inline_script(
                    $handle,
                    sprintf(
                        'wp.domReady(function() { wp.i18n.setLocaleData(%s, "gallery-for-immich"); });',
                        wp_json_encode($json_data['locale_data']['messages'])
                    ),
                    'before'
                );
            }
        }
    }
    
    public function render_block($attributes) {
        // Convert block attributes to shortcode attributes
        $shortcode_atts = [];
        
        if (!empty($attributes['asset'])) {
            $shortcode_atts['asset'] = $attributes['asset'];
        }
        
        if (!empty($attributes['album'])) {
            $shortcode_atts['album'] = $attributes['album'];
        }
        
        if (!empty($attributes['albums']) && is_array($attributes['albums'])) {
            $shortcode_atts['albums'] = implode(',', $attributes['albums']);
        }
        
        if (!empty($attributes['show']) && is_array($attributes['show'])) {
            $shortcode_atts['show'] = implode(',', $attributes['show']);
        }

        // An empty array is meaningful here (show nothing on the album page), so test isset().
        if (isset($attributes['detail_show']) && is_array($attributes['detail_show'])) {
            $shortcode_atts['detail_show'] = implode(',', $attributes['detail_show']);
        }
        
        if (!empty($attributes['order'])) {
            $shortcode_atts['order'] = $attributes['order'];
        }
        
        if (!empty($attributes['size'])) {
            $shortcode_atts['size'] = $attributes['size'];
        }
        
        if (!empty($attributes['width'])) {
            $shortcode_atts['width'] = $attributes['width'];
        }

        if (!empty($attributes['title_size'])) {
            $shortcode_atts['title_size'] = $attributes['title_size'];
        }
        
        if (!empty($attributes['description_size'])) {
            $shortcode_atts['description_size'] = $attributes['description_size'];
        }
        
        if (!empty($attributes['date_size'])) {
            $shortcode_atts['date_size'] = $attributes['date_size'];
        }
        
        if (!empty($attributes['align'])) {
            $shortcode_atts['align'] = $attributes['align'];
        }

        if (!empty($attributes['link'])) {
            $shortcode_atts['link'] = $attributes['link'];
        }

        // link_url is used when link === 'custom'; pass the URL directly as the link value
        // so render_gallery() can detect it as a URL via filter_var(FILTER_VALIDATE_URL).
        if ( isset( $attributes['link'] ) && $attributes['link'] === 'custom'
             && !empty( $attributes['link_url'] ) ) {
            $shortcode_atts['link'] = $attributes['link_url'];
        }

        if (!empty($attributes['link_target'])) {
            $shortcode_atts['link_target'] = $attributes['link_target'];
        }

        if (!empty($attributes['limit'])) {
            $shortcode_atts['limit'] = $attributes['limit'];
        }

        if (!empty($attributes['pick'])) {
            $shortcode_atts['pick'] = $attributes['pick'];
        }

        return $this->render_gallery($shortcode_atts);
    }
    
    /* --- REST API endpoint for block editor --- */
    public function register_rest_routes() {
        register_rest_route('gallery-for-immich/v1', '/albums', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_albums'],
            'permission_callback' => function() {
                return current_user_can('edit_posts');
            }
        ]);


    }
    
    public function rest_get_albums() {
        $immich_albums = $this->api->get_albums();
        
        if ($this->api->is_api_error($immich_albums)) {
            return new WP_Error('api_error', $this->api->format_api_error($immich_albums), ['status' => 500]);
        }
        
        if (!$immich_albums) {
            return ['albums' => []];
        }
        
        // Format albums for the block editor
        $formatted_albums = array_map(function($album) {
            return [
                'id'      => $album['id'],
                'name'    => $album['albumName'] ?? __('Untitled Album', 'gallery-for-immich'),
                // Date of the album's newest photo, so the editor can list the newest albums first.
                'endDate' => $album['endDate'] ?? '',
            ];
        }, $immich_albums);
        
        return ['albums' => $formatted_albums];
    }

    /* --- API request helper --- */
    private function should_create_shared_links() {
        // Don't create shared links in preview/editor mode to avoid unnecessary API calls
        // REST requests (block editor, REST API) should not create real shared links
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }
        // Also check for other preview contexts
        if (is_admin() && !wp_doing_ajax()) {
            return false;
        }
        return true;
    }

    /**
     * Message for an Immich API failure in a gallery. Visitors get the friendly text;
     * administrators also see what Immich answered, so a broken key or a reverse proxy in front
     * of Immich is not mistaken for an empty album.
     *
     * @param string $visitor_message Text for everyone.
     * @param array  $error           API error.
     * @return string HTML.
     */
    private function error_html($visitor_message, $error) {
        $html = '<p>' . esc_html($visitor_message) . '</p>';

        if ($this->api->is_api_error($error) && current_user_can('manage_options')) {
            $html .= '<p class="immich-admin-error">'
                . esc_html(sprintf(
                    /* translators: %s: error from Immich, e.g. "HTTP 403: Missing required permission: asset.read" */
                    __('Only visible to administrators — Immich error: %s', 'gallery-for-immich'),
                    $this->api->format_api_error($error)
                ))
                . '</p>';
        }

        return $html;
    }

    /**
     * Reduce an already sorted list to $limit items: the first ones, or a random
     * selection that keeps the original order.
     *
     * @param array  $items Sorted items.
     * @param int    $limit Maximum number of items; 0 means no limit.
     * @param string $pick  'first' or 'random'.
     * @return array
     */
    private function limit_items($items, $limit, $pick) {
        $items = array_values($items);
        if ($limit < 1 || count($items) <= $limit) {
            return $items;
        }
        if ($pick === 'random') {
            // array_rand() returns the keys in their original order, so the sort order is kept.
            $keys = (array) array_rand($items, $limit);
            return array_values(array_intersect_key($items, array_flip($keys)));
        }
        return array_slice($items, 0, $limit);
    }

    /**
     * Sanitize and validate the shortcode attributes.
     *
     * @param array  $atts        Shortcode attributes.
     * @param string $album_param Album ID from the URL (?gallery_for_immich=), sanitized.
     * @return array Normalized values; see the compact() call at the end.
     */
    private function parse_attributes($atts, $album_param) {
        // Sanitize and validate all input parameters
        $albums = $atts['albums'] ?? [];
        if ($albums) {
            $albums = array_map('sanitize_text_field', explode(',', $albums));
            // Validate each album ID is UUID format
            $albums = array_filter($albums, function($id) {
                return preg_match('/^[a-f0-9\-]{36}$/i', trim($id));
            });
        }
        
        // Album from the shortcode, or from the URL when a visitor clicks an album in an overview.
        $album = sanitize_text_field($atts['album'] ?? '');
        if ($album && !preg_match('/^[a-f0-9\-]{36}$/i', $album)) {
            $album = ''; // Invalid format, ignore
        }

        // The URL parameter is only honoured by an overview shortcode, and only for an album that
        // overview actually lists. Otherwise any visitor who knows an album ID could open any album
        // the API key can see, on any page that carries the shortcode.
        $album_from_url = false;
        if ($album_param && preg_match('/^[a-f0-9\-]{36}$/i', $album_param)
            && !$album && empty($atts['asset'])
            && (!$albums || in_array(strtolower($album_param), array_map('strtolower', $albums), true))) {
            $album = $album_param;
            $album_from_url = true;
        }
        
        // Validate asset parameter
        $asset = sanitize_text_field($atts['asset'] ?? '');
        $asset_requested = !empty($asset); // Remember if asset was explicitly requested
        if ($asset && !preg_match('/^[a-f0-9\-]{36}$/i', $asset)) {
            $asset = ''; // Invalid format, ignore
        }
        
        // Sanitize show parameter - only allow specific values. gallery_name and
        // gallery_description are the names from before 0.11, kept as aliases.
        $parse_show = function($value) {
            if (!$value) {
                return [];
            }
            $aliases = ['gallery_name' => 'album_name', 'gallery_description' => 'album_description'];
            $allowed_show = ['album_name', 'album_description', 'asset_date', 'asset_description'];
            $items = array_map('trim', array_map('sanitize_text_field', explode(',', $value)));
            $items = array_map(function($item) use ($aliases) {
                return $aliases[$item] ?? $item;
            }, $items);
            return array_values(array_unique(array_filter($items, function($item) use ($allowed_show) {
                return in_array($item, $allowed_show, true);
            })));
        };
        $show = $parse_show($atts['show'] ?? '');

        // detail_show replaces show on an album page opened from an overview
        // (?gallery_for_immich=), so the overview and the album page can show different
        // texts. When omitted, show applies to both; an empty value shows nothing.
        $opened_from_overview = $album_from_url;
        if ($opened_from_overview && isset($atts['detail_show'])) {
            $show = $parse_show($atts['detail_show']);
        }
        
        // Sanitize order parameter - only allow specific sort options
        // Default: date_desc for albums (newest first), date_asc for photos (oldest first/chronological)
        $default_order = $album ? 'date_asc' : 'date_desc';
        $order = sanitize_text_field($atts['order'] ?? $default_order);
        if (!in_array($order, ['date_asc', 'date_desc', 'name_asc', 'name_desc', 'description_asc', 'description_desc'])) {
            $order = $default_order;
        }
        
        // Thumbnail size in pixels for album grids (100–500).
        $size = intval($atts['size'] ?? 200);
        if ($size < 100 || $size > 500) {
            $size = 200;
        }

        // Maximum width of a single photo in pixels (100–1200). Before 0.11 this was size=,
        // which still works when width= is not given.
        $width = intval($atts['width'] ?? ($atts['size'] ?? 200));
        if ($width < 100 || $width > 1200) {
            $width = 200;
        }
        
        // Sanitize text size parameters - font sizes in pixels
        // Defaults: title=16, description=14, date=13
        $title_size = intval($atts['title_size'] ?? 16);
        if ($title_size < 10 || $title_size > 30) {
            $title_size = 16;
        }
        
        $description_size = intval($atts['description_size'] ?? 14);
        if ($description_size < 10 || $description_size > 30) {
            $description_size = 14;
        }
        
        $date_size = intval($atts['date_size'] ?? 13);
        if ($date_size < 10 || $date_size > 30) {
            $date_size = 13;
        }
        
        // Sanitize align parameter for single photos - allows text wrapping
        // Options: left, right, center, none (default)
        $align = sanitize_text_field($atts['align'] ?? 'none');
        if (!in_array($align, ['left', 'right', 'center', 'none'])) {
            $align = 'none';
        }

        // Sanitize link parameter for single photos and albums.
        // Accepted: 'lightbox' (default), 'none', or a valid URL (custom link).
        $link_raw = sanitize_text_field( $atts['link'] ?? 'lightbox' );
        if ( in_array( $link_raw, [ 'lightbox', 'none' ], true ) ) {
            $link_type    = $link_raw;
            $link_url_val = '';
        } elseif ( filter_var( $link_raw, FILTER_VALIDATE_URL ) ) {
            $link_type    = 'custom';
            $link_url_val = esc_url( $link_raw );
        } else {
            $link_type    = 'lightbox'; // Unknown value → safe default.
            $link_url_val = '';
        }

        // Sanitize link_target for custom links: 'new' (default) opens a new tab,
        // 'same' opens in the current tab (e.g. a visual menu to pages on the same site).
        $link_target = sanitize_text_field( $atts['link_target'] ?? 'new' );
        if ( ! in_array( $link_target, [ 'new', 'same' ], true ) ) {
            $link_target = 'new';
        }
        $link_target_attr = $link_target === 'new' ? ' target="_blank" rel="noopener noreferrer"' : '';

        // Sanitize limit (maximum number of albums or photos, 1–1000; 0 = no limit)
        // and pick ('first' in sort order, or a 'random' selection).
        $limit = intval($atts['limit'] ?? 0);
        if ($limit < 1 || $limit > 1000) {
            $limit = 0;
        }
        $pick = sanitize_text_field($atts['pick'] ?? 'first');
        if (!in_array($pick, ['first', 'random'], true)) {
            $pick = 'first';
        }
        // limit/pick apply to the level the shortcode itself defines. An album opened from
        // an overview (?gallery_for_immich=) shows all its photos, unless the shortcode
        // itself is for that album.
        if ($opened_from_overview) {
            $limit = 0;
            // Likewise, photos on an album page opened from an overview open in the lightbox.
            $link_type = 'lightbox';
        }

        return compact(
            'albums',
            'album',
            'album_from_url',
            'asset',
            'asset_requested',
            'show',
            'order',
            'size',
            'width',
            'title_size',
            'description_size',
            'date_size',
            'align',
            'link_type',
            'link_url_val',
            'link_target_attr',
            'limit',
            'pick'
        );
    }

    /* --- Shortcode: overview + detail --- */
    public function render_gallery($atts) {
        // A shortcode without attributes passes an empty string.
        $atts = is_array($atts) ? $atts : [];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public gallery view, no privileged action
        $album_param = sanitize_text_field(wp_unslash($_GET['gallery_for_immich'] ?? ''));

        $a = $this->parse_attributes($atts, $album_param);

        // In preview/editor mode, show a placeholder instead of calling Immich for every photo.
        if (!$this->should_create_shared_links()) {
            return $a['asset_requested'] ? $this->render_asset_placeholder($a) : $this->placeholder_html();
        }

        $this->enqueue_assets();

        if ($a['asset_requested']) {
            $html = $this->render_asset($a);
        } elseif ($a['album']) {
            $html = $this->render_album($a);
        } else {
            $html = $this->render_overview($a);
        }

        return $html;
    }

    /**
     * Placeholder in the block editor and other REST/admin contexts.
     */
    private function placeholder_html() {
        return '<div style="background:#f0f0f0;padding:40px;text-align:center;border-radius:6px;color:#999;">' .
            esc_html__('Gallery preview not available in editor. This will display on the published page.', 'gallery-for-immich') .
            '</div>';
    }

    private function render_asset_placeholder($a) {
        $asset_data = $this->api->get_asset($a['asset']);
        if (!$asset_data || empty($asset_data['id'])) {
            return $this->error_html(__('Asset not found.', 'gallery-for-immich'), $asset_data);
        }
        return '<div style="background:#f0f0f0;padding:20px;text-align:center;border-radius:6px;color:#999;">' .
            ($asset_data['type'] === 'VIDEO' ? '🎬 ' : '🖼 ') .
            esc_html($asset_data['originalFileName'] ?? 'Asset') .
            '</div>';
    }

    /**
     * Opening tag of a gallery. Sizes that differ from the defaults are passed to the stylesheet
     * as CSS custom properties, so a theme can still restyle every part through the classes, and
     * can set the properties itself for galleries that use the defaults.
     *
     * @param string $classes Classes after "immich-gallery".
     * @param array  $a       Parsed attributes.
     * @param array  $sizes   Which sizes this gallery uses: size, width, title_size, description_size, date_size.
     * @return string
     */
    private function open_gallery($classes, $a, $sizes) {
        $defaults = ['size' => 200, 'width' => 200, 'title_size' => 16, 'description_size' => 14, 'date_size' => 13];
        $vars = '';
        foreach ($sizes as $key) {
            if ($a[$key] !== $defaults[$key]) {
                $vars .= '--immich-' . str_replace('_', '-', $key) . ':' . (int) $a[$key] . 'px;';
            }
        }
        return '<div class="immich-gallery ' . esc_attr($classes) . '"' . ($vars ? ' style="' . esc_attr($vars) . '"' : '') . '>';
    }

    /**
     * An <img> for a proxied asset.
     *
     * @param string   $url    Image URL.
     * @param string   $alt    Text alternative; '' for a decorative image.
     * @param int|null $width  Intrinsic width, if known.
     * @param int|null $height Intrinsic height, if known.
     * @param string   $class  Class of the image.
     * @return string
     */
    private function img_html($url, $alt, $width, $height, $class) {
        $size = ($width && $height) ? ' width="' . (int) $width . '" height="' . (int) $height . '"' : '';
        return '<img class="' . esc_attr($class) . '" src="' . esc_url($url) . '" alt="' . esc_attr($alt) . '"' . $size . ' loading="lazy">';
    }

    /**
     * Text alternative of a photo: its description in Immich, else the given fallback.
     */
    private function asset_alt($asset, $fallback = '') {
        $description = trim((string) ($asset['exifInfo']['description'] ?? ''));
        return $description !== '' ? $description : $fallback;
    }

    /**
     * Date and description below a photo, as far as `show` asks for them and they are set.
     */
    private function asset_text_html($asset, $show) {
        $html = '';
        if (in_array('asset_date', $show, true) && !empty($asset['exifInfo']['dateTimeOriginal'])) {
            $date = wp_date('Y-m-d', strtotime($asset['exifInfo']['dateTimeOriginal']));
            $html .= '<div class="immich-date">' . esc_html($date) . '</div>';
        }
        $description = (string) ($asset['exifInfo']['description'] ?? '');
        if (in_array('asset_description', $show, true) && $description !== '') {
            $html .= '<div class="immich-description">' . esc_html($description) . '</div>';
        }
        return $html;
    }

    /**
     * Playable URL of a video in the lightbox, or null when there is none (typically an album
     * shared with, not owned by, the API key's Immich user in the mode "Shared links").
     */
    private function video_url($asset, $post_id) {
        if ($this->proxy->video_via_proxy($post_id)) {
            return $this->proxy->proxy_url('video', $asset['id'], $post_id);
        }
        return $this->api->get_video_url_with_shared_link($asset);
    }

    /**
     * Lightbox link that plays a video, around the given thumbnail.
     */
    private function video_link_html($video_url, $gallery, $img) {
        // The lightbox script plays every video through one shared <video> element (see
        // assets/js/gallery.js), so this one only carries the source and loads nothing itself.
        // `nodrag` keeps GLightbox's slide dragging off the video, so the player's own seek bar
        // works (Safari otherwise drags the whole slide).
        $video_html = '<video class="gvideo-local nodrag" controls="controls" controlsList="" playsinline preload="none">'
            . '<source src="' . esc_url($video_url) . '" type="video/mp4">'
            . '</video>';

        return '<a href="#" class="immich-lightbox immich-video-thumb" data-video="true" data-gallery="' . esc_attr($gallery) . '" data-content="' . esc_attr($video_html) . '" data-width="90vw" data-height="90vh">'
            . $img
            . '</a>';
    }

    /**
     * Data attributes for a Live Photo, or '' for a photo without one.
     */
    private function live_attr($asset, $post_id) {
        $options = Gallery_For_Immich::options();
        $live_photo_id = '';
        if (($options['video_mode'] ?? 'shared') !== 'ignore' && !empty($asset['livePhotoVideoId']) && preg_match('/^[a-f0-9\-]{36}$/i', $asset['livePhotoVideoId'])) {
            $live_photo_id = $asset['livePhotoVideoId'];
        }
        return $this->proxy->live_photo_attributes($live_photo_id, $post_id);
    }

    /**
     * A custom link around an image, opening in a new tab or the same one per link_target.
     */
    private function custom_link_html($a, $img) {
        return '<a href="' . esc_url($a['link_url_val']) . '"' . $a['link_target_attr'] . '>' . $img . '</a>';
    }

    /**
     * Single photo or video (asset=).
     */
    private function render_asset($a) {
        $asset_data = $this->api->get_asset($a['asset']);

        if (!$asset_data || empty($asset_data['id'])) {
            return $this->error_html(__('Asset not found.', 'gallery-for-immich'), $asset_data);
        }

        $options = Gallery_For_Immich::options();
        $post_id = (int) get_the_ID();
        $is_video = ($asset_data['type'] === 'VIDEO');

        if ($is_video && ($options['video_mode'] ?? 'shared') === 'ignore') {
            return '<p>' . esc_html__('Video is not displayed.', 'gallery-for-immich') . '</p>';
        }

        $alt    = $this->asset_alt($asset_data);
        $width  = $asset_data['width'] ?? null;
        $height = $asset_data['height'] ?? null;

        // Videos show their thumbnail; photos always show the preview (not the small thumbnail).
        // link= controls only the click behaviour: lightbox (default), none, or a custom URL.
        $image_url = $this->proxy->proxy_url($is_video ? 'thumbnail' : 'preview', $asset_data['id'], $post_id, $asset_data);
        $img = $this->img_html($image_url, $alt, $width, $height, 'immich-image');

        if ($a['link_type'] === 'none') {
            $media = $img;
        } elseif ($a['link_type'] === 'custom') {
            $media = $this->custom_link_html($a, $img);
        } elseif ($is_video) {
            $video_url = $this->video_url($asset_data, $post_id);
            $media = $video_url === null ? $img : $this->video_link_html($video_url, 'asset-' . $asset_data['id'], $img);
        } else {
            $media = '<a href="' . esc_url($image_url) . '" class="immich-lightbox"' . $this->live_attr($asset_data, $post_id)
                . ' data-gallery="asset-' . esc_attr($asset_data['id']) . '">' . $img . '</a>';
        }

        $align = $a['align'] !== 'none' ? ' immich-align-' . $a['align'] : '';

        return $this->open_gallery('immich-single-photo', $a, ['width'])
            . '<div class="immich-photo' . esc_attr($align) . '">'
            . $media
            . $this->asset_text_html($asset_data, $a['show'])
            . '</div></div>';
    }

    /**
     * Photos of one album (album=, or an album opened from an overview).
     */
    private function render_album($a) {
        $album = $this->api->get_album($a['album']);

        if (!$album || empty($album['id'])) {
            return $this->error_html(__('No photos found in this album.', 'gallery-for-immich'), $album);
        }

        $options = Gallery_For_Immich::options();
        $images_only = (($options['video_mode'] ?? 'shared') === 'ignore');
        $limit = $a['limit'];
        $pick  = $a['pick'];
        $order = $a['order'];

        $assets_to_render = $limit
            ? $this->api->get_album_assets_limited($album['id'], $limit, $pick, $order, $images_only)
            : null;
        $needs_limit = ($assets_to_render === null);
        if ($needs_limit) {
            $assets_to_render = $this->api->get_album_assets($album['id'], $images_only);
        }

        if (empty($assets_to_render) || $this->api->is_api_error($assets_to_render)) {
            return $this->error_html(__('No photos found in this album.', 'gallery-for-immich'), $assets_to_render);
        }

        // Sort album photos based on order parameter
        // date_asc: oldest first (chronological), date_desc: newest first
        // description_asc: A-Z by description, description_desc: Z-A by description
        usort($assets_to_render, function($x, $y) use ($order) {
            $by_description = ($order === 'description_asc' || $order === 'description_desc');
            $vx = $by_description ? ($x['exifInfo']['description'] ?? '') : ($x['exifInfo']['dateTimeOriginal'] ?? '');
            $vy = $by_description ? ($y['exifInfo']['description'] ?? '') : ($y['exifInfo']['dateTimeOriginal'] ?? '');

            if ($vx && $vy) {
                $comparison = $by_description ? strcasecmp($vx, $vy) : strcmp($vx, $vy);
                return ($order === 'description_asc' || $order === 'date_asc') ? $comparison : -$comparison;
            }
            if ($vx && !$vy) return -1;
            if (!$vx && $vy) return 1;
            return 0;
        });

        if ($needs_limit) {
            $assets_to_render = $this->limit_items($assets_to_render, $limit, $pick);
        }

        $post_id = (int) get_the_ID();
        $show    = $a['show'];
        $size    = $a['size'];
        $gallery = 'album-' . $album['id'];

        $html = $this->open_gallery('immich-album-page', $a, ['size', 'title_size', 'description_size', 'date_size']);
        if (in_array('album_name', $show, true)) {
            $html .= '<h2 class="immich-album-title">' . esc_html($album['albumName']) . '</h2>';
        }
        if (in_array('album_description', $show, true) && !empty($album['description'])) {
            $html .= '<p class="immich-album-description">' . esc_html($album['description']) . '</p>';
        }
        $html .= '<div class="immich-grid immich-album-grid">';

        foreach ($assets_to_render as $asset) {
            if (empty($asset['id'])) continue;

            $is_video = ($asset['type'] === 'VIDEO');
            if ($is_video && $images_only) {
                continue;
            }

            // Thumbnails are cropped to a square of the thumbnail size.
            $thumb_url = $this->proxy->proxy_url('thumbnail', $asset['id'], $post_id, $asset);
            $img = $this->img_html($thumb_url, $this->asset_alt($asset, $album['albumName'] ?? ''), $size, $size, 'immich-thumb');

            if ($a['link_type'] === 'none') {
                $media = $img;
            } elseif ($a['link_type'] === 'custom') {
                // E.g. a single latest photo on a home page that links to the full gallery.
                $media = $this->custom_link_html($a, $img);
            } elseif ($is_video) {
                $video_url = $this->video_url($asset, $post_id);
                $media = $video_url === null ? $img : $this->video_link_html($video_url, $gallery, $img);
            } else {
                $full_url = $this->proxy->proxy_url('preview', $asset['id'], $post_id, $asset);
                $media = '<a href="' . esc_url($full_url) . '" class="immich-lightbox"' . $this->live_attr($asset, $post_id)
                    . ' data-gallery="' . esc_attr($gallery) . '">' . $img . '</a>';
            }

            $html .= '<div class="immich-photo">' . $media . $this->asset_text_html($asset, $show) . '</div>';
        }
        $html .= '</div>';

        // Only show "back to gallery" link if album was accessed via URL parameter
        // (meaning user navigated from a gallery overview on the same page)
        if ($a['album_from_url']) {
            $html .= '<p class="immich-back"><a href="' . esc_url(get_permalink()) . '">&larr; ' . esc_html__('Return to gallery', 'gallery-for-immich') . '</a></p>';
        }

        return $html . '</div>';
    }

    /**
     * Album overview: all albums, or the ones in albums=.
     */
    private function render_overview($a) {
        $immich_albums = $this->api->get_albums();

        if ($this->api->is_api_error($immich_albums)) {
            return $this->error_html(__('No albums found.', 'gallery-for-immich'), $immich_albums);
        }

        if (!$immich_albums) {
            return '<p>' . esc_html__('No albums found.', 'gallery-for-immich') . '</p>';
        }

        $albums = $a['albums'];
        $order  = $a['order'];
        $albums_to_render = [];
        if (is_array($albums) && count($albums) > 0) {
            // Render albums in the order specified in $albums array
            foreach ($albums as $album_id) {
                foreach ($immich_albums as $immich_album) {
                    if ($immich_album['id'] === $album_id) {
                        $albums_to_render[] = $immich_album;
                        break;
                    }
                }
            }
        } else {
            // Show all albums from Immich, sorted based on order parameter
            // date_asc: oldest first, date_desc: newest first
            // name_asc: A-Z, name_desc: Z-A
            $albums_to_render = $immich_albums;

            usort($albums_to_render, function($x, $y) use ($order) {
                $by_name = ($order === 'name_asc' || $order === 'name_desc');
                $vx = $by_name ? ($x['albumName'] ?? '') : ($x['endDate'] ?? '');
                $vy = $by_name ? ($y['albumName'] ?? '') : ($y['endDate'] ?? '');

                if ($vx && $vy) {
                    $comparison = $by_name ? strcasecmp($vx, $vy) : strcmp($vx, $vy);
                    return ($order === 'name_asc' || $order === 'date_asc') ? $comparison : -$comparison;
                }
                if ($vx && !$vy) return -1;
                if (!$vx && $vy) return 1;
                return 0;
            });
        }

        // Albums without a thumbnail are not rendered, so leave them out before limiting.
        $albums_to_render = array_filter($albums_to_render, function($album) {
            return !empty($album['albumThumbnailAssetId']);
        });
        $albums_to_render = $this->limit_items($albums_to_render, $a['limit'], $a['pick']);

        $post_id   = (int) get_the_ID();
        $show      = $a['show'];
        $size      = $a['size'];
        $permalink = get_permalink();

        $html = $this->open_gallery('immich-album-overview', $a, ['size', 'title_size', 'description_size']);
        $html .= '<div class="immich-grid">';

        foreach ($albums_to_render as $album) {
            // The album list carries no per-asset timestamp, so the album's own `updatedAt`
            // is used as a best-effort cache version for its thumbnail.
            $thumb_url = $this->proxy->proxy_url('thumbnail', $album['albumThumbnailAssetId'], $post_id, $album);
            $album_url = add_query_arg('gallery_for_immich', $album['id'], $permalink);
            $name = $album['albumName'] ?? '';
            $show_name = in_array('album_name', $show, true);
            $show_description = in_array('album_description', $show, true) && !empty($album['description']);

            $html .= '<div class="immich-album">';
            // With the name shown as a link below, the image link repeats it; it still needs a
            // name of its own, so it gets the album name as its alt text.
            $html .= '<a href="' . esc_url($album_url) . '">' . $this->img_html($thumb_url, $name, $size, $size, 'immich-thumb') . '</a>';

            if ($show_name || $show_description) {
                $html .= '<div class="immich-album-text">';
                if ($show_name) {
                    $html .= '<a class="immich-album-title" href="' . esc_url($album_url) . '">' . esc_html($name) . '</a>';
                }
                if ($show_description) {
                    $html .= '<div class="immich-album-description">' . esc_html($album['description']) . '</div>';
                }
                $html .= '</div>';
            }

            $html .= '</div>';
        }

        return $html . '</div></div>';
    }
}
