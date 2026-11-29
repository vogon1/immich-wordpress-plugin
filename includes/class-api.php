<?php
/**
 * The Immich API: requests, caching, version detection, search and shared links.
 *
 * @package Gallery_For_Immich
 */

if (!defined('ABSPATH')) exit;

class Gallery_For_Immich_Api {
    /**
     * Invalidate all cached Immich responses at once by moving to a new cache generation; the
     * old entries simply expire. This also works with a persistent object cache, where
     * transients cannot be listed.
     */
    public function clear_cache() {
        update_option('gallery_for_immich_cache_gen', (int) get_option('gallery_for_immich_cache_gen', 1) + 1);
        delete_transient($this->version_cache_key());
    }

    /**
     * @return int Lifetime of cached Immich responses in seconds; 0 = caching off.
     */
    public function cache_ttl() {
        $options = Gallery_For_Immich::options();
        return isset($options['cache_ttl']) ? absint($options['cache_ttl']) : Gallery_For_Immich::DEFAULT_CACHE_TTL;
    }

    /**
     * Return a cached Immich response, or fetch and cache it. Errors are never cached, so a
     * failing Immich is retried on the next page view.
     *
     * The key covers the server URL and API key, so changing either starts with an empty cache.
     *
     * @param array    $parts What identifies the request (endpoint and parameters).
     * @param callable $fetch Performs the request; returns data or an API error array.
     * @return array
     */
    private function cached($parts, $fetch) {
        $ttl = $this->cache_ttl();
        if ($ttl <= 0) {
            return $fetch();
        }

        $options = Gallery_For_Immich::options();
        $key = 'gallery_for_immich_c_' . md5(wp_json_encode([
            (int) get_option('gallery_for_immich_cache_gen', 1),
            $options['server_url'] ?? '',
            $options['api_key'] ?? '',
            $parts,
        ]));

        $value = get_transient($key);
        if (is_array($value)) {
            return $value;
        }

        $value = $fetch();
        if (is_array($value) && !$this->is_api_error($value)) {
            set_transient($key, $value, $ttl);
        }
        return $value;
    }

    /* --- Immich API --- */

    /**
     * One request to the Immich API, without caching.
     *
     * @param string     $method   'GET' or 'POST'.
     * @param string     $endpoint Path below /api/, e.g. 'albums'.
     * @param array|null $body     JSON body.
     * @return array Decoded JSON, or an API error array (see api_error()).
     */
    private function api_call($method, $endpoint, $body = null) {
        $options = Gallery_For_Immich::options();

        // Validate options exist
        if (empty($options['server_url']) || empty($options['api_key'])) {
            return $this->api_error(0, __('Plugin not configured. Please set Server URL and API Key in settings.', 'gallery-for-immich'));
        }

        $args = [
            'method'    => $method,
            'headers'   => [
                'x-api-key'  => $options['api_key'],
                'User-Agent' => 'WordPress-Gallery-for-Immich/' . get_bloginfo('version'),
            ],
            'timeout'   => 15,
            'sslverify' => true, // Enforce SSL verification
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request(rtrim($options['server_url'], '/') . '/api/' . ltrim($endpoint, '/'), $args);

        $error = $this->response_error($response, [200]);
        if ($error) {
            return $error;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            // E.g. a login page from a reverse proxy in front of Immich.
            return $this->api_error(200, __('The response is not valid JSON. Is there a proxy or login page in front of Immich?', 'gallery-for-immich'));
        }
        return $data;
    }

    /**
     * Cached GET request. $slim reduces a successful response to the fields the plugin uses
     * before it is cached, so the cache holds no more than needed (no owner e-mail addresses,
     * no GPS data).
     *
     * @param string        $endpoint Path below /api/.
     * @param callable|null $slim     Applied to a successful response.
     * @return array
     */
    private function api_request($endpoint, $slim = null) {
        return $this->cached(['GET', $endpoint, $slim ? 'slim' : 'full'], function () use ($endpoint, $slim) {
            $result = $this->api_call('GET', $endpoint);
            return ($slim && !$this->is_api_error($result)) ? $slim($result) : $result;
        });
    }

    /** @return array The album list, reduced to the fields the plugin uses. */
    public function get_albums() {
        return $this->api_request('albums', function ($albums) {
            return array_map([$this, 'slim_album'], $albums);
        });
    }

    public function get_album($album_id) {
        return $this->api_request('albums/' . $album_id, [$this, 'slim_album']);
    }

    public function get_asset($asset_id) {
        return $this->api_request('assets/' . $asset_id, [$this, 'slim_asset']);
    }

    /**
     * Keep only the album fields the gallery and the block editor use.
     */
    private function slim_album($album) {
        return [
            'id'                    => $album['id'] ?? '',
            'albumName'             => $album['albumName'] ?? '',
            'description'           => $album['description'] ?? '',
            'albumThumbnailAssetId' => $album['albumThumbnailAssetId'] ?? null,
            'endDate'               => $album['endDate'] ?? '',
            'updatedAt'             => $album['updatedAt'] ?? '',
        ];
    }

    /**
     * @param int    $status  HTTP status, or 0 when Immich could not be reached.
     * @param string $message What went wrong.
     * @return array
     */
    private function api_error($status, $message) {
        return ['error' => true, 'status' => (int) $status, 'message' => (string) $message];
    }

    public function is_api_error($result) {
        return is_array($result) && ($result['error'] ?? null) === true && isset($result['status']);
    }

    /**
     * Turn a failed HTTP response into an API error, using the message from Immich's JSON
     * error body ({"message": "..."}) when there is one.
     *
     * @param array|WP_Error $response  Response from the WordPress HTTP API.
     * @param int[]          $ok_codes  Status codes that are not an error.
     * @return array|null API error, or null when the status is one of $ok_codes.
     */
    public function response_error($response, $ok_codes) {
        if (is_wp_error($response)) {
            return $this->api_error(0, $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if (in_array($status, $ok_codes, true)) {
            return null;
        }

        $json = json_decode(wp_remote_retrieve_body($response), true);
        $message = is_array($json) ? ($json['message'] ?? '') : '';
        if (is_array($message)) {
            // Validation errors come as a list of messages.
            $message = implode('; ', array_filter($message, 'is_string'));
        }
        if (!is_string($message) || $message === '') {
            $message = wp_remote_retrieve_response_message($response);
        }

        return $this->api_error($status, mb_substr($message, 0, 300));
    }

    /**
     * @param array $error API error.
     * @return string E.g. "HTTP 403: Missing required permission: asset.read".
     */
    public function format_api_error($error) {
        return $error['status'] > 0 ? sprintf('HTTP %d: %s', $error['status'], $error['message']) : $error['message'];
    }

    private function version_cache_key() {
        $options = Gallery_For_Immich::options();
        return 'gallery_for_immich_version_' . md5($options['server_url'] ?? '');
    }

    /**
     * Immich server version, cached for six hours (or ten minutes when it could not be read).
     *
     * @param bool $refresh Ask Immich again instead of using the cache.
     * @return array|null ['major' => int, 'minor' => int, 'patch' => int], or null when unknown.
     */
    public function immich_version($refresh = false) {
        $key = $this->version_cache_key();
        $version = $refresh ? false : get_transient($key);

        if (!is_array($version)) {
            $data = $this->api_call('GET', 'server/version');
            if ($this->is_api_error($data) || !isset($data['major'], $data['minor'])) {
                $version = ['known' => false];
                set_transient($key, $version, 10 * MINUTE_IN_SECONDS);
            } else {
                $version = [
                    'known' => true,
                    'major' => (int) $data['major'],
                    'minor' => (int) $data['minor'],
                    'patch' => (int) ($data['patch'] ?? 0),
                ];
                set_transient($key, $version, 6 * HOUR_IN_SECONDS);
            }
        }

        return empty($version['known']) ? null : $version;
    }

    /**
     * Immich 3.2 introduced a structured search API (filter, orderBy, cursor) and deprecated the
     * flat fields (albumIds, type, order, page), which Immich 4 removes (PR #30179). Older
     * servers only know the flat fields; an unknown version uses them too.
     */
    private function use_structured_search() {
        $version = $this->immich_version();
        return $version && ($version['major'] > 3 || ($version['major'] === 3 && $version['minor'] >= 2));
    }

    /**
     * Search the assets of one album via POST /api/search/metadata or /api/search/random.
     *
     * @param string $endpoint 'search/metadata' or 'search/random'.
     * @param array  $query {
     *     @type string      $album_id    Album UUID.
     *     @type bool        $images_only Leave out videos.
     *     @type int         $size        Page size (max. 1000).
     *     @type string|null $order       'asc' or 'desc' by date taken (metadata only).
     *     @type string|null $next        Page token from a previous result (metadata only).
     * }
     * @return array ['items' => array, 'next' => string|null], or an API error.
     */
    private function search_album_assets($endpoint, $query) {
        $query += ['images_only' => false, 'order' => null, 'next' => null];

        $fetch = function () use ($endpoint, $query) {
            $structured = $this->use_structured_search();
            $result = $this->api_call('POST', $endpoint, $this->search_body($endpoint, $query, $structured));

            // A 400 on the flat fields may mean Immich was upgraded since its version was cached.
            if (!$structured && $this->is_api_error($result) && $result['status'] === 400
                && $this->immich_version(true) && $this->use_structured_search()) {
                $result = $this->api_call('POST', $endpoint, $this->search_body($endpoint, $query, true));
            }

            if ($this->is_api_error($result)) {
                return $result;
            }

            if ($endpoint === 'search/random') {
                // Returns a plain array of assets rather than a paged result.
                return ['items' => array_map([$this, 'slim_asset'], $result), 'next' => null];
            }

            $next = $result['assets']['nextCursor'] ?? ($result['assets']['nextPage'] ?? null);
            return [
                'items' => array_map([$this, 'slim_asset'], $result['assets']['items'] ?? []),
                'next'  => $next !== null ? (string) $next : null,
            ];
        };

        // A random selection must differ per page view, so it is never cached.
        return $endpoint === 'search/random' ? $fetch() : $this->cached([$endpoint, $query], $fetch);
    }

    /**
     * Request body for a search, in the structured form (Immich 3.2+) or the flat form.
     */
    private function search_body($endpoint, $query, $structured) {
        $body = ['withExif' => true, 'size' => (int) $query['size']];

        if ($structured) {
            // Unlike the flat form, the structured form does not leave out trashed assets by itself.
            $filter = ['albumIds' => ['any' => [$query['album_id']]], 'trashedAt' => ['eq' => null]];
            if ($query['images_only']) {
                $filter['type'] = ['eq' => 'IMAGE'];
            }
            $body['filter'] = $filter;
            if ($endpoint === 'search/metadata') {
                if ($query['order']) {
                    $body['orderBy'] = ['field' => 'fileCreatedAt', 'direction' => $query['order']];
                }
                if ($query['next']) {
                    $body['cursor'] = $query['next'];
                }
            }
            return $body;
        }

        $body['albumIds'] = [$query['album_id']];
        if ($query['images_only']) {
            $body['type'] = 'IMAGE';
        }
        if ($endpoint === 'search/metadata') {
            if ($query['order']) {
                // Immich orders search results by the date the asset was taken.
                $body['order'] = $query['order'];
            }
            if ($query['next']) {
                $body['page'] = (int) $query['next'];
            }
        }
        return $body;
    }

    /**
     * Keep only the asset fields the gallery uses, so cached album contents stay small and hold
     * no location or camera data.
     */
    private function slim_asset($asset) {
        return [
            'id'               => $asset['id'] ?? '',
            'type'             => $asset['type'] ?? '',
            'originalFileName' => $asset['originalFileName'] ?? '',
            'updatedAt'        => $asset['updatedAt'] ?? '',
            'fileModifiedAt'   => $asset['fileModifiedAt'] ?? '',
            'livePhotoVideoId' => $asset['livePhotoVideoId'] ?? null,
            // Displayed size (Immich 2+), for the width and height of a single photo.
            'width'            => isset($asset['width']) ? (int) $asset['width'] : null,
            'height'           => isset($asset['height']) ? (int) $asset['height'] : null,
            'exifInfo'         => [
                'description'      => $asset['exifInfo']['description'] ?? '',
                'dateTimeOriginal' => $asset['exifInfo']['dateTimeOriginal'] ?? '',
            ],
        ];
    }

    /**
     * All assets of an album.
     *
     * @return array Assets, or an API error when not even the first page could be fetched.
     */
    public function get_album_assets($album_id, $images_only = false) {
        $assets = [];
        $next = null;
        $pages = 0;
        $max_pages = 20; // Safety cap: Immich's max page size is 1000, so this covers up to 20,000 assets.

        do {
            $result = $this->search_album_assets('search/metadata', [
                'album_id'    => $album_id,
                'images_only' => $images_only,
                'size'        => 1000,
                'next'        => $next,
            ]);

            if ($this->is_api_error($result)) {
                // Show what we have when a later page fails.
                return $assets ? $assets : $result;
            }

            $assets = array_merge($assets, $result['items']);
            $next = $result['next'];
        } while ($next && ++$pages < $max_pages);

        return $assets;
    }

    /**
     * Fetch at most $limit assets of an album, letting Immich do the limiting where it can,
     * so a `limit=10` on a large album costs one small request instead of fetching everything.
     *
     * Returns null when the combination cannot be limited server-side (description sorting);
     * the caller then fetches all assets and applies limit_items() after sorting.
     *
     * @param string $album_id    Album UUID.
     * @param int    $limit       Maximum number of assets (1–1000).
     * @param string $pick        'first' or 'random'.
     * @param string $order       Sanitized order parameter.
     * @param bool   $images_only Skip videos (video mode 'ignore').
     * @return array|null Assets (unsorted for 'random'), an API error, or null when not limitable server-side.
     */
    public function get_album_assets_limited($album_id, $limit, $pick, $order, $images_only) {
        $query = [
            'album_id'    => $album_id,
            'images_only' => $images_only,
            'size'        => $limit,
        ];

        if ($pick === 'random') {
            $result = $this->search_album_assets('search/random', $query);
        } elseif (in_array($order, ['date_asc', 'date_desc'], true)) {
            $query['order'] = $order === 'date_asc' ? 'asc' : 'desc';
            $result = $this->search_album_assets('search/metadata', $query);
        } else {
            return null;
        }

        return $this->is_api_error($result) ? $result : $result['items'];
    }

    /**
     * Create a temporary Immich shared link so the browser can stream a video directly.
     *
     * Immich only allows shared links for assets the API key's user owns. For albums that are
     * merely shared with that user the call fails, which is a normal situation rather than a
     * fatal error — the caller is expected to fall back to showing just the thumbnail.
     *
     * @param array $asset_data Asset data from the Immich API.
     * @return string|null Playable video URL, or null when no shared link could be created.
     */
    public function get_video_url_with_shared_link($asset_data) {
        $options = Gallery_For_Immich::options();

        // Reuse one shared link per asset while it is still valid, instead of creating a new
        // link (plus a cleanup event) on every page view or Live Photo request. The link lives
        // 10 minutes and is reused for 8, so a returned URL always has 2 minutes left.
        $cache_key = 'gallery_for_immich_link_' . strtolower($asset_data['id']);
        $cached_url = get_transient($cache_key);
        if ($cached_url) {
            return $cached_url;
        }

        $expiresAt = gmdate('c', time() + 600); // 10 minutes

        $share_response = wp_remote_post(
            rtrim($options['server_url'], '/') . '/api/shared-links',
            [
                'headers' => [
                    'x-api-key'    => $options['api_key'],
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'type'       => 'INDIVIDUAL',
                    'assetIds'   => [$asset_data['id']],
                    'expiresAt'  => $expiresAt,
                    'allowDownload' => false,
                    // Without this the link key also reads the video's GPS position, place and
                    // original file path from Immich.
                    'showMetadata'  => false,
                ]),
                'timeout' => 10,
            ]
        );

        // Never abort the page render here: a single unshareable video used to kill the whole
        // gallery halfway through the HTML output. Return null and let the caller degrade.
        if (is_wp_error($share_response)) {
            return null;
        }

        $code = wp_remote_retrieve_response_code($share_response);
        if ($code !== 201 && $code !== 200) {
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($share_response), true);
        if (empty($data['key'])) {
            return null;
        }

        if (!empty($data['id'])) {
            $this->schedule_shared_link_cleanup($data['id'], $expiresAt);
        }

        $video_url = rtrim($options['server_url'], '/') . '/api/assets/' . $asset_data['id'] . '/video/playback?key=' . $data['key'];
        set_transient($cache_key, $video_url, 8 * MINUTE_IN_SECONDS);
        return $video_url;
    }

    private function schedule_shared_link_cleanup($shared_link_id, $expiresAtIso) {
        $shared_link_id = sanitize_text_field($shared_link_id);
        if (empty($shared_link_id)) {
            return;
        }

        $expires_ts = strtotime($expiresAtIso);
        if (!$expires_ts) {
            $expires_ts = time() + 600;
        }

        $delete_at = $expires_ts + 60; // Buffer to allow expiry on Immich side.
        $transient_key = 'gallery_for_immich_cleanup_' . $shared_link_id;

        if (!get_transient($transient_key)) {
            set_transient($transient_key, 1, 2 * HOUR_IN_SECONDS);
            wp_schedule_single_event($delete_at, 'gallery_for_immich_cleanup_shared_link', [$shared_link_id]);
        }
    }

    public function cleanup_shared_link($shared_link_id) {
        $shared_link_id = sanitize_text_field($shared_link_id);
        if (empty($shared_link_id)) {
            return;
        }

        $options = Gallery_For_Immich::options();
        if (empty($options['server_url']) || empty($options['api_key'])) {
            return;
        }

        $url = rtrim($options['server_url'], '/') . '/api/shared-links/' . $shared_link_id;

        $response = wp_remote_request($url, [
            'method' => 'DELETE',
            'headers' => [
                'x-api-key' => $options['api_key'],
            ],
            'timeout' => 10,
            'sslverify' => true,
        ]);

        // Log the result for debugging
        if (is_wp_error($response)) {
            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                // error_log('Gallery for Immich: Failed to delete shared link ' . $shared_link_id . ': ' . $response->get_error_message());
            }
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            if ($status_code !== 204 && $status_code !== 200) {
                if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                    // error_log('Gallery for Immich: Delete shared link returned status ' . $status_code . ' for ' . $shared_link_id);
                }
            }
        }
    }
}
