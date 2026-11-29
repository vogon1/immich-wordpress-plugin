<?php
/**
 * The settings page: settings, connection test and clearing the cache.
 *
 * @package Gallery_For_Immich
 */

if (!defined('ABSPATH')) exit;

class Gallery_For_Immich_Admin {
    /** @var Gallery_For_Immich_Api */
    private $api;

    public function __construct(Gallery_For_Immich_Api $api) {
        $this->api = $api;
    }

    /* --- Admin settings --- */
    public function add_admin_menu() {
        add_options_page(
            __('Gallery for Immich', 'gallery-for-immich'),
            __('Gallery for Immich', 'gallery-for-immich'),
            'manage_options',
            'gallery_for_immich',
            [$this, 'options_page']
        );
    }

    public function settings_init() {
        register_setting('gallery_for_immich', Gallery_For_Immich::OPTION, [
            'sanitize_callback' => [$this, 'sanitize_settings'],
        ]);

        add_settings_section('gallery_for_immich_section', __('Settings', 'gallery-for-immich'), null, 'gallery_for_immich');

        add_settings_field('server_url', __('Immich server URL', 'gallery-for-immich'), [$this, 'field_server_url'], 'gallery_for_immich', 'gallery_for_immich_section');
        add_settings_field('api_key', __('API Key', 'gallery-for-immich'), [$this, 'field_api_key'], 'gallery_for_immich', 'gallery_for_immich_section');
        add_settings_field('video_mode', __('Video playback', 'gallery-for-immich'), [$this, 'field_video_mode'], 'gallery_for_immich', 'gallery_for_immich_section');
        add_settings_field('cache_ttl', __('Cache', 'gallery-for-immich'), [$this, 'field_cache_ttl'], 'gallery_for_immich', 'gallery_for_immich_section');
    }

    public function sanitize_settings($input) {
        $sanitized = [];
        
        // Sanitize and validate server URL
        if (!empty($input['server_url'])) {
            $url = esc_url_raw($input['server_url'], ['http', 'https']);
            if (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0) {
                $sanitized['server_url'] = rtrim($url, '/');
            } else {
                add_settings_error(
                    Gallery_For_Immich::OPTION,
                    'invalid_url',
                    __('Server URL must start with http:// or https://.', 'gallery-for-immich')
                );
            }
        }
        
        // API key: the field is always shown empty (the key never goes back to the browser), so
        // an empty field keeps the saved key, as does a key that is refused.
        $saved_key = Gallery_For_Immich::options()['api_key'] ?? '';
        $api_key = isset($input['api_key']) ? trim(sanitize_text_field($input['api_key'])) : '';
        if ($api_key === '') {
            $api_key = $saved_key;
        } elseif (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $api_key)) {
            add_settings_error(
                Gallery_For_Immich::OPTION,
                'invalid_api_key',
                __('API Key contains invalid characters.', 'gallery-for-immich')
            );
            $api_key = $saved_key;
        }
        if ($api_key !== '') {
            $sanitized['api_key'] = $api_key;
        }

        // Sanitize video mode
        if (!empty($input['video_mode'])) {
            $video_mode = sanitize_text_field($input['video_mode']);
            if (in_array($video_mode, ['shared', 'fopen', 'ignore'], true)) {
                $sanitized['video_mode'] = $video_mode;
            }
        }

        // Sanitize cache lifetime: one of the offered choices, in seconds (0 = off)
        if (isset($input['cache_ttl'])) {
            $cache_ttl = absint($input['cache_ttl']);
            if (array_key_exists($cache_ttl, $this->cache_ttl_choices())) {
                $sanitized['cache_ttl'] = $cache_ttl;
            }
        }
        
        return $sanitized;
    }

    public function field_server_url() {
        $options = Gallery_For_Immich::options();
        ?>
        <input type="url" id="gfi-server-url" name="<?php echo esc_attr(Gallery_For_Immich::OPTION); ?>[server_url]" value="<?php echo esc_attr($options['server_url'] ?? ''); ?>" style="width:400px;" placeholder="https://immich.example.com">

        <!-- HTTP warning modal -->
        <div id="gfi-http-modal" style="display:none;position:fixed;inset:0;z-index:100000;align-items:center;justify-content:center;">
            <div style="position:absolute;inset:0;background:rgba(0,0,0,.5);"></div>
            <div style="position:relative;background:#fff;border-radius:8px;box-shadow:0 8px 32px rgba(0,0,0,.25);max-width:480px;width:calc(100% - 40px);padding:28px 32px;font-family:inherit;">
                <div style="display:flex;align-items:center;gap:14px;margin-bottom:16px;">
                    <span style="font-size:32px;line-height:1;">⚠️</span>
                    <h2 style="margin:0;font-size:17px;font-weight:600;color:#1d2327;"><?php echo esc_html__('Unencrypted connection', 'gallery-for-immich'); ?></h2>
                </div>
                <p style="margin:0 0 8px;color:#3c434a;line-height:1.6;"><?php echo esc_html__('You are using an unencrypted HTTP connection.', 'gallery-for-immich'); ?></p>
                <p style="margin:0 0 24px;color:#3c434a;line-height:1.6;"><?php echo esc_html__('Your API key and photo data will be transmitted without encryption. This is not recommended unless you are on a private local network.', 'gallery-for-immich'); ?></p>
                <div style="display:flex;gap:10px;justify-content:flex-end;">
                    <button id="gfi-http-cancel" type="button" class="button"><?php echo esc_html__('Cancel', 'gallery-for-immich'); ?></button>
                    <button id="gfi-http-confirm" type="button" class="button" style="background:#d63638;border-color:#d63638;color:#fff;"><?php echo esc_html__('Continue with HTTP', 'gallery-for-immich'); ?></button>
                </div>
            </div>
        </div>

        <?php
    }

    public function field_api_key() {
        $options = Gallery_For_Immich::options();
        // Never print the saved key: it would be in the page source, and password managers fill in
        // or offer to save a password field that has a value.
        ?>
        <input type="password" id="gfi-api-key" name="<?php echo esc_attr(Gallery_For_Immich::OPTION); ?>[api_key]" value="" style="width:400px;" autocomplete="new-password" data-1p-ignore data-lpignore="true" placeholder="<?php echo esc_attr(empty($options['api_key']) ? __('From Immich: Account Settings > API Keys', 'gallery-for-immich') : __('Saved; leave empty to keep it', 'gallery-for-immich')); ?>">
        <?php
    }

    public function field_video_mode() {
        $options = Gallery_For_Immich::options();
        $current = $options['video_mode'] ?? 'shared';
        ?>
        <select name="<?php echo esc_attr(Gallery_For_Immich::OPTION); ?>[video_mode]">
            <option value="shared" <?php selected($current, 'shared'); ?>><?php echo esc_html__('Shared links (default)', 'gallery-for-immich'); ?></option>
            <option value="fopen" <?php selected($current, 'fopen'); ?>><?php echo esc_html__('Stream through WordPress', 'gallery-for-immich'); ?></option>
            <option value="ignore" <?php selected($current, 'ignore'); ?>><?php echo esc_html__('Ignore videos', 'gallery-for-immich'); ?></option>
        </select>
        <p style="margin-top: 8px; font-size: 13px; color: #666;">
            <strong><?php echo esc_html__('How it works:', 'gallery-for-immich'); ?></strong><br>
            <?php echo esc_html__('Stream through WordPress: Videos are streamed through this WordPress site, so they also play for albums that are only shared with the API key\'s user. Uses the bandwidth of your WordPress server, and needs allow_url_fopen in PHP; if videos do not play, choose Shared links.', 'gallery-for-immich'); ?><br>
            <?php echo esc_html__('Shared links: Creates temporary shared links on Immich (bypasses WordPress server). The temporary links expire after a short period and will be removed from Immich.', 'gallery-for-immich'); ?><br>
            <?php echo esc_html__('Ignore videos: Videos will not be displayed in galleries.', 'gallery-for-immich'); ?><br>
            <?php echo esc_html__('On password-protected and private pages, videos are always streamed through WordPress, because a shared link cannot be protected.', 'gallery-for-immich'); ?>
        </p>
        <?php
    }

    /**
     * @return array Cache lifetimes in seconds => label.
     */
    private function cache_ttl_choices() {
        return [
            0     => __('Off', 'gallery-for-immich'),
            300   => __('5 minutes', 'gallery-for-immich'),
            900   => __('15 minutes (default)', 'gallery-for-immich'),
            3600  => __('1 hour', 'gallery-for-immich'),
            21600 => __('6 hours', 'gallery-for-immich'),
            86400 => __('1 day', 'gallery-for-immich'),
        ];
    }

    public function field_cache_ttl() {
        $current = $this->api->cache_ttl();
        ?>
        <select name="<?php echo esc_attr(Gallery_For_Immich::OPTION); ?>[cache_ttl]">
            <?php foreach ($this->cache_ttl_choices() as $seconds => $label) : ?>
                <option value="<?php echo esc_attr($seconds); ?>" <?php selected($current, $seconds); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <p style="margin-top: 8px; font-size: 13px; color: #666;">
            <?php echo esc_html__('How long album lists, album contents and photo details from Immich are kept before they are fetched again. A change in Immich shows up on the site after this time, or right away when you clear the cache below.', 'gallery-for-immich'); ?>
        </p>
        <?php
    }

    /**
     * Scripts of the settings page, with their texts and settings in gfiAdmin.
     *
     * @param string $hook_suffix Current admin page.
     */
    public function enqueue_scripts($hook_suffix) {
        if ($hook_suffix !== 'settings_page_gallery_for_immich') {
            return;
        }
        wp_enqueue_script('gallery-for-immich-admin', plugins_url('assets/js/admin.js', GALLERY_FOR_IMMICH_FILE), [], gallery_for_immich()->gallery->asset_version('assets/js/admin.js'), true);

        $options = Gallery_For_Immich::options();
        wp_add_inline_script('gallery-for-immich-admin', 'var gfiAdmin = ' . wp_json_encode([
            'labels'    => [
                'check'          => __('Test connection & permissions', 'gallery-for-immich'),
                'checking'       => __('Testing…', 'gallery-for-immich'),
                'connection'     => __('Connection', 'gallery-for-immich'),
                'permission'     => __('Permission', 'gallery-for-immich'),
                'status'         => __('Status', 'gallery-for-immich'),
                'ok'             => __('OK', 'gallery-for-immich'),
                'missing'        => __('Missing', 'gallery-for-immich'),
                'failed'         => __('Failed', 'gallery-for-immich'),
                'unknown'        => __('Could not test (no assets on server)', 'gallery-for-immich'),
                'notOwned'       => __('Permission is set, but the test photo is not owned by this user', 'gallery-for-immich'),
                'allOk'          => __('All required permissions are set.', 'gallery-for-immich'),
                'someKo'         => __('One or more required permissions are missing.', 'gallery-for-immich'),
                'someFailed'     => __('One or more checks failed. The table shows what Immich answered.', 'gallery-for-immich'),
                'version'        => __('Immich server version:', 'gallery-for-immich'),
                'versionUnknown' => __('unknown', 'gallery-for-immich'),
                'someWarn'       => __('All required permissions are set, but one check could not be completed.', 'gallery-for-immich'),
                'notOwnedHelp'   => __('Immich only allows shared links for photos owned by the API key\'s user. If your albums are shared with this user instead of owned by them, videos will not play in video mode "Shared links" — choose "Stream through WordPress" or "Ignore videos" instead. Photos are unaffected.', 'gallery-for-immich'),
            ],
            'nonce'     => wp_create_nonce('gallery_for_immich_test'),
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'videoMode' => $options['video_mode'] ?? 'shared',
        ]) . ';', 'before');
    }

    public function options_page() {
        // Double-check user capabilities
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'gallery-for-immich'));
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by handle_clear_cache() after its own nonce check
        $cache_cleared = isset($_GET['gallery_for_immich_cache_cleared']);
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Gallery for Immich', 'gallery-for-immich'); ?></h1>
            <?php if ($cache_cleared) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo esc_html__('Cache cleared. Galleries now show the current state of Immich.', 'gallery-for-immich'); ?></p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php
                settings_fields('gallery_for_immich');
                do_settings_sections('gallery_for_immich');
                submit_button();
                ?>
            </form>

            <hr>
            <h2><?php echo esc_html__('Test connection & permissions', 'gallery-for-immich'); ?></h2>
            <p><?php echo esc_html__('After saving your settings, click the button below to verify that your API key works and has all required permissions.', 'gallery-for-immich'); ?></p>
            <button id="gfi-test-btn" class="button button-secondary"><?php echo esc_html__('Test connection & permissions', 'gallery-for-immich'); ?></button>
            <div id="gfi-test-results" style="margin-top:15px;"></div>

            <hr>
            <h2><?php echo esc_html__('Clear cache', 'gallery-for-immich'); ?></h2>
            <p><?php echo esc_html__('Added photos to an album, or renamed one? Clear the cache to show the change right away instead of after the cache time.', 'gallery-for-immich'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="gallery_for_immich_clear_cache">
                <?php wp_nonce_field('gallery_for_immich_clear_cache'); ?>
                <?php submit_button(__('Clear cache', 'gallery-for-immich'), 'secondary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    /* --- AJAX: test Immich connection and permissions --- */
    public function ajax_test_connection() {
        check_ajax_referer('gallery_for_immich_test', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Unauthorized', 'gallery-for-immich')]);
            return;
        }

        $options = Gallery_For_Immich::options();
        if (empty($options['server_url']) || empty($options['api_key'])) {
            wp_send_json_error(['message' => __('Please save your Server URL and API Key first.', 'gallery-for-immich')]);
            return;
        }

        $server_url = rtrim($options['server_url'], '/');
        $api_key    = $options['api_key'];
        $results    = [];
        $details    = [];
        $asset_id   = null;

        // What Immich answered for a failed check, so the settings page can show the real reason
        // (e.g. a reverse proxy in between) instead of only "Missing".
        $detail = function ($response) {
            $error = $this->api->response_error($response, []);
            return ['status' => $error['status'], 'text' => $this->api->format_api_error($error)];
        };

        // 1. Test basic connectivity + album.read simultaneously.
        //    GET /api/albums: 200 = connected + album.read OK
        //                     401 = invalid API key (fail early)
        //                     403 = connected but album.read missing
        //    Using /api/albums avoids needing `user.read` permission which is not required.
        $album_response = wp_remote_get($server_url . '/api/albums', [
            'headers'   => ['x-api-key' => $api_key],
            'timeout'   => 10,
            'sslverify' => true,
        ]);
        $album_code = is_wp_error($album_response) ? 0 : wp_remote_retrieve_response_code($album_response);

        // 401 / 0 means connection failed or token is completely invalid
        if ($album_code === 401 || $album_code === 0) {
            $error_msg = $this->api->format_api_error($this->api->response_error($album_response, []));
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: %s: error description */
                    __('Connection failed: %s', 'gallery-for-immich'),
                    $error_msg
                ),
                'results' => [],
            ]);
            return;
        }

        $results['connection']  = true;
        $results['album.read']  = ($album_code === 200);
        if (!$results['album.read']) {
            $details['album.read'] = $detail($album_response);
        }

        // Refresh the cached server version; it decides which search API the galleries use.
        $version = $this->api->immich_version(true);
        $version_label = $version ? sprintf('v%d.%d.%d', $version['major'], $version['minor'], $version['patch']) : '';

        // Extract a real asset ID from the album thumbnail — needed for subsequent probes.
        // Iterate all albums because the first album(s) may be empty folders with a null thumbnail.
        if ($results['album.read']) {
            $albums_data = json_decode(wp_remote_retrieve_body($album_response), true);
            if (is_array($albums_data)) {
                foreach ($albums_data as $album) {
                    if (!empty($album['albumThumbnailAssetId'])) {
                        $asset_id = $album['albumThumbnailAssetId'];
                        break;
                    }
                }
            }
        }

        // 2. asset.read: GET /api/assets/{id}
        //    This is the exact endpoint the plugin uses to read asset metadata.
        //    200 = permission OK (real asset); 400/404 = permission OK (fake/missing asset);
        //    403 = permission missing.
        //    Note: Immich v2.7+ returns 400 (not 404) for UUIDs that fail server-side validation,
        //    so we must accept 400 as a "permission granted" signal when using a fallback probe ID.
        //    The fallback UUID must be a valid v4 UUID format to avoid a different 400 from format
        //    validation (Immich rejects non-v4 UUIDs like 00000000-0000-0000-0000-000000000001).
        $probe_id = $asset_id ?? 'a4138866-79fa-4e8a-af6a-1708463301b4';
        $asset_read_response = wp_remote_get($server_url . '/api/assets/' . $probe_id, [
            'headers'   => ['x-api-key' => $api_key],
            'timeout'   => 10,
            'sslverify' => true,
        ]);
        $asset_read_code = is_wp_error($asset_read_response) ? 0 : wp_remote_retrieve_response_code($asset_read_response);
        $results['asset.read'] = $asset_id ? ($asset_read_code === 200) : in_array($asset_read_code, [200, 400, 404], true);
        if (!$results['asset.read']) {
            $details['asset.read'] = $detail($asset_read_response);
        }

        // 3. asset.view — 200 = OK (real asset); 400/404 = OK (fake/missing asset); 403 = missing.
        $view_response = wp_remote_get($server_url . '/api/assets/' . $probe_id . '/thumbnail', [
            'headers'             => ['x-api-key' => $api_key],
            'timeout'             => 10,
            'sslverify'           => true,
            'limit_response_size' => 1024,
        ]);
        $view_code = is_wp_error($view_response) ? 0 : wp_remote_retrieve_response_code($view_response);
        $results['asset.view'] = $asset_id ? ($view_code === 200) : in_array($view_code, [200, 400, 404], true);
        if (!$results['asset.view']) {
            $details['asset.view'] = $detail($view_response);
        }

        // 6 & 7. sharedLink.create / sharedLink.delete — only needed for 'shared' video mode
        $video_mode = $options['video_mode'] ?? 'shared';
        if ($video_mode !== 'shared') {
            wp_send_json_success(['results' => $results, 'details' => $details, 'version' => $version_label]);
            return;
        }

        $link_body = $asset_id
            ? ['type' => 'INDIVIDUAL', 'assetIds' => [$asset_id], 'expiresAt' => gmdate('c', time() + 60), 'allowDownload' => false, 'showMetadata' => false]
            : ['type' => 'INDIVIDUAL', 'assetIds' => []];

        $create_response = wp_remote_post($server_url . '/api/shared-links', [
            'headers'   => ['x-api-key' => $api_key, 'Content-Type' => 'application/json'],
            'body'      => wp_json_encode($link_body),
            'timeout'   => 10,
            'sslverify' => true,
        ]);
        $create_code = is_wp_error($create_response) ? 0 : wp_remote_retrieve_response_code($create_response);

        if ($asset_id) {
            if (in_array($create_code, [200, 201], true)) {
                $results['sharedLink.create'] = true;
            } elseif (in_array($create_code, [400, 404, 422], true)) {
                // The API key does hold the permission — a missing permission is rejected by the
                // auth guard with 403 before the request ever reaches the shared link service.
                // Immich refuses the link because this user does not *own* the probe asset, which
                // is the normal situation for an album that is shared with a secondary
                // "display user" rather than owned by them. Report this as a warning, not a
                // missing permission, so the settings page stops giving a false negative.
                $results['sharedLink.create'] = 'not_owned';
            } else {
                $results['sharedLink.create'] = false;
            }
        } else {
            // 400/422 = permission OK but bad input (no assets); 403 = permission missing
            $results['sharedLink.create'] = in_array($create_code, [200, 201, 400, 422], true);
        }
        if ($results['sharedLink.create'] === false) {
            $details['sharedLink.create'] = $detail($create_response);
        }

        if (in_array($create_code, [200, 201], true)) {
            // A real link was created — delete it immediately
            $link_data = json_decode(wp_remote_retrieve_body($create_response), true);
            if (!empty($link_data['id'])) {
                $delete_response = wp_remote_request($server_url . '/api/shared-links/' . $link_data['id'], [
                    'method'    => 'DELETE',
                    'headers'   => ['x-api-key' => $api_key],
                    'timeout'   => 10,
                    'sslverify' => true,
                ]);
                $delete_code = is_wp_error($delete_response) ? 0 : wp_remote_retrieve_response_code($delete_response);
                $results['sharedLink.delete'] = in_array($delete_code, [200, 204], true);
                if (!$results['sharedLink.delete']) {
                    $details['sharedLink.delete'] = $detail($delete_response);
                }
            } else {
                $results['sharedLink.delete'] = null;
            }
        } else {
            // Probe with fake link ID: 400/404 = permission OK; 403 = permission missing.
            // Immich v2.7+ returns 400 for UUIDs that pass format validation but don't exist,
            // so accept 400 alongside 404. Use a valid v4 UUID to avoid format-level rejection.
            $delete_response = wp_remote_request($server_url . '/api/shared-links/a4138866-79fa-4e8a-af6a-1708463301b4', [
                'method'    => 'DELETE',
                'headers'   => ['x-api-key' => $api_key],
                'timeout'   => 10,
                'sslverify' => true,
            ]);
            $delete_code = is_wp_error($delete_response) ? 0 : wp_remote_retrieve_response_code($delete_response);
            $results['sharedLink.delete'] = in_array($delete_code, [200, 204, 400, 404], true);
            if (!$results['sharedLink.delete']) {
                $details['sharedLink.delete'] = $detail($delete_response);
            }
        }

        wp_send_json_success(['results' => $results, 'details' => $details, 'version' => $version_label]);
    }

    public function handle_clear_cache() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'gallery-for-immich'));
        }
        check_admin_referer('gallery_for_immich_clear_cache');

        $this->api->clear_cache();

        wp_safe_redirect(add_query_arg(
            ['page' => 'gallery_for_immich', 'gallery_for_immich_cache_cleared' => 1],
            admin_url('options-general.php')
        ));
        exit;
    }
}
