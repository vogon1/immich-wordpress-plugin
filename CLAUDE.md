# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Language

All text in files in this repository must be written in **English** — code comments, documentation, commit messages, etc.

## Commands

```bash
# Build the Gutenberg block (webpack + sync translation hashes)
npm run build

# Watch mode during development
npm run start

# Full translation pipeline: generate POT → update PO → compile MO + JSON
npm run translate

# Test suite against wp-env (needs a configured Immich; see TESTING.md)
npm run test

# Plugin Check, all checks incl. runtime, on the .distignore-filtered release contents (RELEASE.md step 9)
npm run plugin-check

# wp-env test environment (isolated Docker, WordPress + plugin pre-installed)
npm run wp-env:start    # starts at http://localhost:8888 (admin / password)
npm run wp-env:stop
npm run wp-env:destroy  # wipe and start fresh

# Configure plugin settings in wp-env after a destroy:
npx wp-env run cli wp option update gallery_for_immich_settings \
  '{"server_url":"https://fotos.sietse.nl","api_key":"YOUR_KEY","video_mode":"shared"}' \
  --format=json
```

## Architecture

The plugin has two layers that work together.

**PHP** — `gallery-for-immich.php` holds only the header and loads the classes in `includes/`. `Gallery_For_Immich` (`class-plugin.php`) is a singleton (`gallery_for_immich()`) that creates the parts below and registers all hooks; it also holds the option name (`Gallery_For_Immich::OPTION`) and `Gallery_For_Immich::options()`. Paths and URLs go through the `GALLERY_FOR_IMMICH_FILE` constant, not `__FILE__`, since the classes live in a subfolder.

- **`Gallery_For_Immich_Api`** (`class-api.php`) — the Immich API layer: `api_call()` does one request and returns decoded JSON or an error array (`api_error()`: `status` + Immich's `message`); `cached()` keeps successful responses in transients for the configured `cache_ttl`, reduced first to the fields the plugin uses (`slim_album()`, `slim_asset()`; use `get_albums()`, `get_album()`, `get_asset()` rather than raw endpoints) (cache generation option `gallery_for_immich_cache_gen`, bumped by "Clear cache"). `search_album_assets()` uses the structured search API (`filter`/`orderBy`/`cursor`) from Immich 3.2 and the deprecated flat fields below that, based on the cached `server/version` (`use_structured_search()`). Also the temporary shared links for videos and their cleanup (WP cron).
- **`Gallery_For_Immich_Proxy`** (`class-proxy.php`) — the image/video proxy (`handle_image_proxy`, on `wp_loaded`): intercepts `?gallery_for_immich_proxy=` requests and streams assets from Immich. The Immich API key never reaches the browser. Only `thumbnail`, `preview` and `video` are served — never originals. Every proxy URL is built by `proxy_url()` and carries an HMAC (`proxy_signature()`) over the asset ID and the post it is shown on (`post=`); unsigned URLs get 403. For a post with a password or a non-public status, the proxy checks `visitor_can_view_post()` (filterable via `gallery_for_immich_can_view`) and sends `Cache-Control: private`. Videos stream via fopen (`stream_video_fopen`, needs `allow_url_fopen`) — **not cURL**: cURL streaming made the Docker Desktop VM network hang (`NETDEV WATCHDOG: transmit queue timed out`), taking all containers down. Immich's `Content-Type` is passed on from an allow list. Also the public REST endpoint `/gallery-for-immich/v1/live-photo-url`: because it creates Immich shared links, it requires an HMAC signature (`live_photo_signature()`, over the ID and the post) that is rendered next to each Live Photo ID; shared links are reused per asset via a transient.
- **`Gallery_For_Immich_Admin`** (`class-admin.php`) — the settings page, the connection test (AJAX) and "Clear cache". Its JavaScript is `assets/js/admin.js`, with texts and settings passed in `gfiAdmin`.
- **`Gallery_For_Immich_Gallery`** (`class-gallery.php`) — the shortcode and the block. `parse_attributes()` sanitizes the attributes, separate from rendering, so the tests can check them directly (`gallery_name`/`gallery_description` are aliases of `album_name`/`album_description`; `width` is the single-photo width, falling back to `size`). `render_gallery()` picks one of three modes — `render_asset()` (single asset), `render_album()` (album detail), `render_overview()` — from `album=`, `asset=`, or neither, plus `?gallery_for_immich=` in the URL. The REST endpoint `/gallery-for-immich/v1/albums` (block editor, auth required) lists albums with `endDate`. Galleries show API errors through `error_html()`: a plain message for visitors, the Immich error for administrators.
- **Album from the URL** (`?gallery_for_immich=`): only honoured by an overview shortcode, and with `albums=` only for an album in that list — never by `album=` or `asset=` shortcodes. Album links are built with `add_query_arg()`, so they work with plain permalinks.
- **Video modes**: `shared` creates temporary Immich shared links; `fopen` ("Stream through WordPress") streams through the proxy; `ignore` skips videos entirely. On protected posts videos always go through the proxy (`video_via_proxy()`), because a shared link cannot be protected.
- **`should_create_shared_links()`**: gates any Immich API write calls — returns false in REST/admin contexts to avoid shared link creation during block editor previews.

**Markup and styles** — galleries carry no inline styles: every part has a class (`immich-gallery`, `immich-grid`, `immich-album`, `immich-photo`, `immich-thumb`, `immich-image`, `immich-album-title`, `immich-date`, …; the list is in README.md), styled by `assets/css/gallery.css` with rules of one or two classes, so themes can override them without `!important`. Sizes from the shortcode that differ from the default are passed as CSS custom properties (`--immich-size`, `--immich-width`, `--immich-title-size`, `--immich-description-size`, `--immich-date-size`) in the one `style` attribute of `.immich-gallery`. Every `<img>` has `alt`, `width` and `height`. This markup is the theme-facing interface that 1.0 freezes: change it deliberately.

**JavaScript (`src/index.js`)** — React Gutenberg block (compiled to `build/`, loaded through `editorScript` in `block.json`; `enqueue_block_editor_assets()` only adds the translations to that handle):
- `babel.config.js` keeps JSX on the classic runtime (`createElement` from `react`): `@wordpress/scripts` 28+ compiles to the automatic runtime, whose `react-jsx-runtime` script WordPress only ships from 6.6, while the plugin supports 6.3. A unit test checks `build/index.asset.php` for it. Remove the config only together with raising *Requires at least* to 6.6.
- `save: () => null` — the block is server-side rendered; the block only stores attributes and shows a shortcode preview in the editor.
- Fetches available albums via the REST API on mount. "Single album" is a `ComboboxControl` (search by name or date, newest albums first), "Multiple albums" a searchable checkbox list that can be sorted newest first or A–Z (only the list in the editor; not saved). Old `show` values are read with their new names (`normalizeShow()`).
- Icon: `src/icon.js`, after the plugin icon. `block.json` carries the same SVG as a string, because WordPress.org shows that one in the "Blocks" list of the plugin page (after `wp_kses` with its own list of SVG tags: keep to `svg` and `rect`, or check that list); the editor uses the one from `src/icon.js`. Tests compare the two.

**Frontend JS (`assets/js/gallery.js`)** — loaded only on pages with a gallery: `enqueue_scripts()` checks the post content for the shortcode or block, and `render_gallery()` enqueues it as well (galleries in patterns, widgets or templates; block themes render content before `wp_head`). Needs GLightbox, not jQuery.
- Initialises GLightbox (from `assets/glightbox/`).
- All lightbox videos play through **one shared `<video>` element** (`.immich-shared-video`) that moves to the slide being shown and takes the source of that slide's own video (rendered with `preload="none"` and hidden). iOS only lets a video start with sound from a tap, and lifts that rule per element once it has been started that way; Chrome on iOS refuses even muted playback without it. With one element, the next videos then start by themselves, also when swiping.
- Video playback through GLightbox events, no polling: `slide_before_change` plays the next slide's video while the swipe is still being handled (iOS only allows sound then), `slide_changed` and `slide_after_load` catch videos that were not loaded yet, and a refused play() is retried muted. A mute set by that fallback (`mutedByFallback`, not one set by the viewer) is undone when a lightbox link is clicked, since a tap may play with sound. Find the slide through `lightbox.index` (`activeSlide()`), never through the event data: GLightbox passes the slide being left as `slideNode` in its change events, and `slide_changed` arrives after the animation, so late for a slide the viewer has already left. Every video on another slide is stopped. Focus that a mouse click gives the video (e.g. the sound button) is handed back, because Chrome then keeps the arrow keys from the page and GLightbox stops moving on; Chrome does not pass on the click itself, only `focus`, so the check is `:focus-visible` (keyboard focus stays).
- Live Photos: builds a map of `asset_id → livePhotoVideoId` from `data-live-photo-id` attributes, fetches the video URL on demand via the REST endpoint, and overlays a `<video>` element in the lightbox.

## Translation workflow

JSON translation files for the block editor must match the webpack build hash. `scripts/sync-translations.js` (run automatically by `npm run build` and `npm run translate`) reads the hash from `build/index.asset.php` and renames/copies the locale JSON files to match: `gallery-for-immich-{locale}-{hash}.json`. Never manually rename these files.

Supported locales: `nl_NL`, `de_DE`, `fr_FR`.

## Version bumping

Four files must be updated together on every release: `gallery-for-immich.php` (plugin header), `readme.txt` (`Stable tag`), `package.json`, `block.json` (`version`); `npm run test` checks that they agree. See `RELEASE.md` for the full release checklist. The final `npm run translate` before a release must run **after** bumping the version, because the `.pot` header carries the plugin version. Compiling translations earlier during development is fine.

## Test environment

`.wp-env.json` pins the WordPress version for compatibility testing. To test against a different version, update `"core"` to e.g. `"https://wordpress.org/wordpress-7.0.zip"`. See `TESTING.md` for the manual checklist and the test suite (`tests/`): PHP internals (`unit.php`), HTTP checks (`run.js`) and browser tests with Playwright (`browser.js`: lightbox, video in Chrome and WebKit, Live Photo, settings page, block editor). The tests call private methods through `gfi_test_call()` (`tests/bootstrap.php`), which finds the method on whichever part of the plugin has it. To test another WordPress version without touching the main wp-env, start a second wp-env in another folder that maps this plugin and run `WP_ENV_DIR=<folder> BASE_URL=http://localhost:<port> node tests/run.js`.
