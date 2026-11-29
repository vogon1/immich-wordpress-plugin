<?php
/**
 * The image/video proxy, its signed URLs, access checks for protected posts, and the
 * Live Photo endpoint.
 *
 * @package Gallery_For_Immich
 */

if (!defined('ABSPATH')) exit;

class Gallery_For_Immich_Proxy {
    /** @var Gallery_For_Immich_Api */
    private $api;

    public function __construct(Gallery_For_Immich_Api $api) {
        $this->api = $api;
    }

    /* --- Image proxy handler --- */
    public function handle_image_proxy() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public image proxy endpoint
        if (!isset($_GET['gallery_for_immich_proxy'])) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public proxy; every request is authorised by the HMAC signature below instead.
        $type    = sanitize_text_field(wp_unslash($_GET['gallery_for_immich_proxy']));
        $id      = isset($_GET['id']) ? sanitize_text_field(wp_unslash($_GET['id'])) : '';
        $post_id = isset($_GET['post']) ? absint($_GET['post']) : 0;
        $sig     = isset($_GET['sig']) ? sanitize_text_field(wp_unslash($_GET['sig'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        // Validate type with strict whitelist. Only the renders the plugin itself links to are
        // served: no originals (full resolution with all EXIF data, including GPS location).
        if (!in_array($type, ['thumbnail', 'preview', 'video'], true)) {
            status_header(400);
            exit('Invalid type');
        }

        // Validate ID: must be UUID format
        if (!$id || !preg_match('/^[a-f0-9\-]{36}$/i', $id)) {
            status_header(400);
            exit('Invalid ID format');
        }

        $options = Gallery_For_Immich::options();
        
        // Validate plugin is configured
        if (empty($options['server_url']) || empty($options['api_key'])) {
            status_header(503);
            exit('Plugin not configured');
        }

        // Only assets this site rendered carry a valid signature. It binds the asset to the post it
        // was shown on, so a URL copied from a protected page cannot be turned into a public one.
        if (!preg_match('/^[a-f0-9]{64}$/', $sig) || !hash_equals($this->proxy_signature($id, $post_id), $sig)) {
            nocache_headers();
            status_header(403);
            exit('Invalid signature');
        }

        // The page the asset was shown on decides who may see it: a password-protected page needs
        // its password cookie, a private page or draft needs a user who can read it.
        if ($post_id && !$this->visitor_can_view_post($post_id, $id)) {
            nocache_headers();
            status_header(403);
            exit('Not allowed');
        }

        // Shared caches (CDN, reverse proxy, page cache) must not store an asset whose visibility
        // depends on the visitor. The visitor's own browser may, so the URL stays stable.
        $cache_scope   = ($this->is_protected_post($post_id) || has_filter('gallery_for_immich_can_view')) ? 'private' : 'public';
        $cache_control = 'Cache-Control: ' . $cache_scope . ', max-age=31536000';

        if ($type === 'video' && ($options['video_mode'] ?? 'shared') === 'ignore') {
            nocache_headers();
            status_header(403);
            exit('Video streaming disabled');
        }

        // Build URL based on type.
        // `edited=true` returns the edited render for assets that were rotated, cropped or
        // filtered in Immich (non-destructive editing, Immich v2.5+). Older Immich versions
        // ignore unknown query parameters, so this is a safe no-op there.
        if ($type === 'thumbnail') {
            $url = rtrim($options['server_url'], '/') . '/api/assets/' . $id . '/thumbnail?size=thumbnail&edited=true';
            $timeout = 10;
        } elseif ($type === 'preview') {
            $url = rtrim($options['server_url'], '/') . '/api/assets/' . $id . '/thumbnail?size=preview&edited=true';
            $timeout = 20;
        } else {
            $this->stream_video(rtrim($options['server_url'], '/') . '/api/assets/' . $id . '/video/playback', $options['api_key'], $cache_control);
            exit;
        }

        // For images, use wp_remote_get
        $resp = wp_remote_get($url, [
            'headers' => ['x-api-key' => $options['api_key']],
            'timeout' => $timeout,
            'sslverify' => true
        ]);

        // 502 when Immich could not be reached at all, so it is not mistaken for a missing asset.
        if (is_wp_error($resp)) {
            status_header(502);
            exit('Immich not reachable');
        }
        if (wp_remote_retrieve_response_code($resp) != 200) {
            status_header(404);
            exit('Asset not found');
        }

        // Kill ALL output buffering to prevent stray bytes corrupting binary image output.
        // Servers with output_buffering enabled in php.ini (common on shared hosts) accumulate
        // buffered output during WordPress bootstrap, which prepends garbage bytes to the image
        // data and breaks the JPEG header. This mirrors the pattern already used for video streaming.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Security headers. Immich serves thumbnails as WebP and previews as JPEG; pass the real
        // type on, but only for raster formats (an SVG could carry script on this site's origin).
        header('Content-Type: ' . $this->safe_media_type(wp_remote_retrieve_header($resp, 'content-type'), 'image', 'image/jpeg'));
        header('X-Content-Type-Options: nosniff');
        header($cache_control);
        
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary image data
        echo wp_remote_retrieve_body($resp);
        exit;
    }

    /**
     * Media type to send for a proxied response, from an allow list per kind.
     *
     * @param string|array $content_type Content-Type header from Immich.
     * @param string       $kind         'image' or 'video'.
     * @param string       $fallback     Type to use when Immich's type is not on the list.
     * @return string
     */
    private function safe_media_type($content_type, $kind, $fallback) {
        $allowed = [
            'image' => ['image/jpeg', 'image/webp', 'image/png', 'image/avif', 'image/gif'],
            'video' => ['video/mp4', 'video/webm', 'video/quicktime'],
        ];
        $type = strtolower(trim(explode(';', is_array($content_type) ? (string) reset($content_type) : (string) $content_type)[0]));

        return in_array($type, $allowed[$kind] ?? [], true) ? $type : $fallback;
    }

    /**
     * Stream a video from Immich to the browser, passing Range requests through so seeking works.
     *
     * Uses fopen: wp_remote_get() cannot be used, it buffers the whole video in memory. cURL was
     * tried and rejected: under streaming load it made the network of a Docker Desktop VM hang
     * (virtio_net "NETDEV WATCHDOG: transmit queue timed out"), taking every container down.
     *
     * @param string $url           Immich playback URL.
     * @param string $api_key       Immich API key.
     * @param string $cache_control Cache-Control header line for a successful response.
     */
    private function stream_video($url, $api_key, $cache_control) {
        if (headers_sent()) {
            return;
        }

        // Kill ALL output buffering
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (function_exists('set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long-lived streaming request; prevents premature termination.
            @set_time_limit(0);
        }
        ignore_user_abort(false);

        $headers = ['x-api-key: ' . $api_key];

        if (isset($_SERVER['HTTP_RANGE'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- HTTP Range header is protocol-level input; validated via strict regex instead of sanitization.
            $raw_range = wp_unslash($_SERVER['HTTP_RANGE']);

            if (preg_match('/^bytes=\d*-\d*(,\d*-\d*)*$/', $raw_range)) {
                $headers[] = 'Range: ' . $raw_range;
            }
        }

        if (!ini_get('allow_url_fopen')) {
            status_header(501);
            echo 'Video streaming needs allow_url_fopen';
            return;
        }

        $streamed = $this->stream_video_fopen($url, $headers, $cache_control);

        if ($streamed === null) {
            status_header(502);
            echo 'Immich not reachable';
        } elseif (!$streamed) {
            status_header(404);
            echo 'Video not found';
        }
    }

    /**
     * Send the status line and the response headers worth passing on, once Immich has answered.
     *
     * @param int    $status          200 or 206.
     * @param array  $remote_headers  Raw header lines from Immich.
     * @param string $cache_control   Cache-Control header line.
     */
    private function send_video_headers($status, $remote_headers, $cache_control) {
        status_header($status);
        $type = 'video/mp4';
        foreach ($remote_headers as $line) {
            if (preg_match('/^Content-Type:\s*(.+)$/i', $line, $m)) {
                $type = $this->safe_media_type($m[1], 'video', 'video/mp4');
            } elseif (preg_match('/^(Content-Length|Content-Range|Accept-Ranges):/i', $line)) {
                header($line);
            }
        }
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header($cache_control);
    }

    /**
     * Stream through PHP's HTTP stream wrapper; requires allow_url_fopen.
     *
     * @return bool|null Whether Immich answered with video data (200 or 206); null when Immich
     *                   could not be reached.
     */
    private function stream_video_fopen($url, $headers, $cache_control) {
        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout'       => 60,
            ]
        ]);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming remote HTTP resource; WP_Filesystem is not suitable for chunked streaming with backpressure.
        $remote = @fopen($url, 'rb', false, $context);
        if (!$remote) {
            // With ignore_errors, an HTTP error status still opens the stream; failing means no connection.
            return null;
        }

        $meta = stream_get_meta_data($remote);
        $status = 0;
        foreach ($meta['wrapper_data'] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }

        if (!in_array($status, [200, 206], true)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required to explicitly close HTTP stream resource.
            fclose($remote);
            return false;
        }

        $this->send_video_headers($status, $meta['wrapper_data'], $cache_control);

        // Stream in small chunks with backpressure
        while (!feof($remote)) {
            if (connection_aborted()) {
                break;
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Required for safe chunked streaming; WP_Filesystem does not support backpressure.
            $buffer = fread($remote, 8192);
            if ($buffer === false) {
                break;
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary video data; escaping would corrupt output. Safe streaming to client.
            echo $buffer;
            flush();
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Required to explicitly close HTTP stream resource; WP_Filesystem does not manage stream lifecycles.
        fclose($remote);
        return true;
    }

    /* --- REST API endpoint for Live Photos --- */
    public function register_rest_routes() {
        register_rest_route('gallery-for-immich/v1', '/live-photo-url', [
            'methods' => 'GET',
            'callback' => [$this, 'rest_get_video_url'],
            'permission_callback' => '__return_true',
            'args' => [
                'asset_id' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function($value) {
                        return (bool) preg_match('/^[a-f0-9\-]{36}$/i', $value);
                    },
                ],
                'sig' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function($value) {
                        return (bool) preg_match('/^[a-f0-9]{64}$/', $value);
                    },
                ],
                'post' => [
                    'required'          => false,
                    'default'           => 0,
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);
    }

    public function rest_get_video_url($request) {
        $asset_id = sanitize_text_field($request['asset_id']);
        
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $asset_id)) {
            return new WP_Error('invalid_id', 'Invalid asset ID', ['status' => 400]);
        }

        $post_id = absint($request['post']);

        // Only Live Photo videos of photos rendered by this site carry a valid signature.
        if (!hash_equals($this->live_photo_signature($asset_id, $post_id), (string) $request['sig'])) {
            return new WP_Error('invalid_signature', 'Invalid signature', ['status' => 403]);
        }

        if ($post_id && !$this->visitor_can_view_post($post_id, $asset_id)) {
            return new WP_Error('not_allowed', 'Not allowed', ['status' => 403]);
        }
        
        // For REST API, only block if we're in admin/preview context (not public page loads)
        if (is_admin()) {
            return new WP_Error('preview_mode', 'Cannot generate video URL in preview mode', ['status' => 403]);
        }
        
        // Get asset data
        $asset_data = $this->api->get_asset($asset_id);
        if (!$asset_data || $this->api->is_api_error($asset_data)) {
            return new WP_Error('not_found', 'Asset not found', ['status' => 404]);
        }
        
        // Generate shared link
        $options = Gallery_For_Immich::options();
        $video_mode = $options['video_mode'] ?? 'shared';

        if ($video_mode === 'ignore') {
            return new WP_Error('videos_disabled', 'Video playback is disabled', ['status' => 403]);
        }

        if ($this->video_via_proxy($post_id)) {
            $video_url = $this->proxy_url('video', $asset_id, $post_id);
        } else {
            // Generate shared link on demand
            $video_url = $this->api->get_video_url_with_shared_link($asset_data);
        }

        if (null === $video_url) {
            return new WP_Error('shared_link_failed', 'Could not create a shared link for this asset', ['status' => 502]);
        }

        return ['url' => $video_url];
    }

    /**
     * Signature for a Live Photo video ID, rendered next to the ID in the page.
     *
     * The public live-photo-url endpoint creates an Immich shared link, so it must only serve
     * Live Photo videos of photos this site actually displays. Only the server can compute this
     * signature, and it does not expire, so it also works on cached pages.
     *
     * @param string $asset_id Live Photo video asset ID.
     * @param int    $post_id  Post the photo is shown on; 0 outside a post.
     * @return string
     */
    private function live_photo_signature($asset_id, $post_id = 0) {
        // Without a post the message is the same as in 0.9, so cached pages keep working.
        $message = 'live-photo|' . strtolower($asset_id) . ($post_id ? '|' . (int) $post_id : '');
        return hash_hmac('sha256', $message, wp_salt('auth'));
    }

    /**
     * Signature for a proxy URL. Binding the asset to the post it is shown on means the proxy only
     * serves assets this site displays, and a URL from a protected page only works for visitors
     * who may see that page.
     *
     * @param string $asset_id Asset UUID.
     * @param int    $post_id  Post the asset is shown on; 0 outside a post.
     * @return string
     */
    private function proxy_signature($asset_id, $post_id) {
        return hash_hmac('sha256', 'proxy|' . strtolower($asset_id) . '|' . (int) $post_id, wp_salt('auth'));
    }

    /**
     * Signed URL of the image/video proxy.
     *
     * @param string $type     'thumbnail', 'preview' or 'video'.
     * @param string $asset_id Asset UUID.
     * @param int    $post_id  Post the asset is shown on; 0 outside a post.
     * @param array  $data     Asset or album data for the cache version, if known.
     * @return string
     */
    public function proxy_url($type, $asset_id, $post_id, $data = null) {
        $args = ['gallery_for_immich_proxy' => $type, 'id' => $asset_id];

        $version = $data ? $this->cache_version($data) : 0;
        if ($version) {
            $args['v'] = $version;
        }
        if ($post_id) {
            $args['post'] = (int) $post_id;
        }
        $args['sig'] = $this->proxy_signature($asset_id, $post_id);

        return add_query_arg($args, home_url('/'));
    }

    /**
     * Whether a post is hidden from some visitors: it has a password or is not published
     * (private, draft, scheduled).
     */
    private function is_protected_post($post_id) {
        $post = $post_id ? get_post($post_id) : null;
        if (!$post) {
            return false;
        }
        return $post->post_password !== '' || get_post_status($post) !== 'publish';
    }

    /**
     * Whether the current visitor may see the content of a post, and so the photos on it.
     */
    private function visitor_can_view_post($post_id, $asset_id) {
        $post = get_post($post_id);
        if (!$post) {
            $allowed = false;
        } elseif (post_password_required($post)) {
            $allowed = false;
        } elseif (get_post_status($post) === 'publish') {
            $allowed = true;
        } else {
            $allowed = current_user_can('read_post', $post->ID);
        }

        /**
         * Filters whether the current visitor may see a photo or video shown on a post.
         *
         * Lets membership plugins apply their own access rules. While a callback is attached,
         * proxied images are sent with `Cache-Control: private`, so shared caches do not store them.
         *
         * @param bool   $allowed  Whether the visitor may see the post's content.
         * @param int    $post_id  Post the asset is shown on.
         * @param string $asset_id Immich asset ID.
         */
        return (bool) apply_filters('gallery_for_immich_can_view', $allowed, (int) $post_id, $asset_id);
    }

    /**
     * Videos go through the proxy in the "Stream through WordPress" mode, and always on protected
     * posts: an Immich shared link would let anyone with the link watch the video.
     */
    public function video_via_proxy($post_id) {
        $options = Gallery_For_Immich::options();
        return ($options['video_mode'] ?? 'shared') === 'fopen' || $this->is_protected_post($post_id);
    }

    /**
     * Data attributes the lightbox script uses to play a Live Photo.
     *
     * @param string $live_photo_id Live Photo video asset ID, or '' for none.
     * @param int    $post_id       Post the photo is shown on.
     * @return string HTML attributes with a leading space, or ''.
     */
    public function live_photo_attributes($live_photo_id, $post_id) {
        if (!$live_photo_id) {
            return '';
        }
        return ' data-live-photo-id="' . esc_attr($live_photo_id) . '"'
            . ' data-live-photo-sig="' . esc_attr($this->live_photo_signature($live_photo_id, $post_id)) . '"'
            . ($post_id ? ' data-live-photo-post="' . esc_attr($post_id) . '"' : '');
    }

    /**
     * Cache-busting suffix for proxy URLs.
     *
     * Proxy responses carry a one-year Cache-Control header, so an asset that is edited in
     * Immich would otherwise keep showing its old render in visitors' browsers. Appending the
     * asset's `updatedAt` timestamp gives every version of an asset its own URL.
     *
     * @param array $data Asset or album data from the Immich API.
     * @return int Timestamp for the `v` parameter, or 0 when no timestamp is known.
     */
    private function cache_version($data) {
        $stamp = $data['updatedAt'] ?? ($data['fileModifiedAt'] ?? '');
        $timestamp = $stamp ? strtotime($stamp) : false;

        return $timestamp ? (int) $timestamp : 0;
    }
}
