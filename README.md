# Gallery for Immich

This plugin allows you to easily integrate photos and albums from [Immich](https://immich.app/) into your WordPress site.  
A simple way to display galleries without uploading images manually.

**Security & Privacy:** The Immich API key is stored securely in your WordPress database and is only used server-side to fetch photos from your Immich server. The API key is never exposed to website visitors or sent to their browsers. All image requests are proxied through WordPress, keeping your Immich server credentials completely private. Every image URL is signed for the page it is shown on, so the proxy only serves photos your site actually displays, and photos on password-protected or private pages stay behind that password.

**Access Control:** The plugin displays photos and albums based on the permissions of the Immich user account that owns the API key. Only photos and albums that are visible to this specific Immich user will be accessible in WordPress. This means if your Immich server has multiple users, each with their own private collections, only the albums shared with or owned by the API key's user account can be displayed on your WordPress site.

**Using a separate display user:** You can point the plugin at a secondary Immich account that only has albums shared with it — this keeps your main account's API key off the WordPress server. One caveat: Immich only allows *shared links* to be created for assets a user actually **owns**, not for assets merely shared with them. Photos always work, but videos in the default **Shared links** mode will not play for a display user. Choose video mode **Stream through WordPress** or **Ignore videos** in that case. The connection test on the settings page flags this situation explicitly.

## ✨ Features

- Display list of albums from Immich
- Display entire albums from Immich
- Flexible sorting options (date/name, ascending/descending)
- Limit the number of albums or photos shown, either the first ones or a random selection
- Beautiful responsive grid layouts with integrated lightbox
- **Apple Live Photos** - Play the video component of Live Photos directly in the lightbox
- Video playback modes (shared links, stream through WordPress, or ignore videos)
- **Password-protected and private pages** - Photos and videos on such pages are only served to visitors who may see the page
- **Caching** - Album lists, album contents and photo details are cached (15 minutes by default), with a button to clear the cache
- **Single photo embedding** - Display one photo with alignment (left/right/center) and configurable link behavior (lightbox, no link, or custom URL)
- Configure Immich server URL and API key in the WordPress admin panel
- **Connection & permissions check** - Test your API key and verify all required permissions from the settings page; a failed check shows what Immich actually answered
- **Gutenberg Block Editor** - Visual block for selecting albums, photos and settings
- **Shortcode Support** - Classic `[gallery_for_immich]` shortcode works in any editor
- Multi-language support (Dutch, German, French)

## 📦 Installation

Requires WordPress 6.3 or later and PHP 7.4 or later.

### From WordPress.org (Recommended)

1. In WordPress, go to **Plugins > Add New**
2. Search for "Gallery for Immich"
3. Click **Install Now** and then **Activate**

### Manual Installation

1. Download the [latest release](https://github.com/vogon1/immich-wordpress-plugin/releases).
2. In WordPress, go to **Plugins > Add New > Upload Plugin**.
3. Upload the `.zip` file and activate the plugin.

### 🔑 Creating and installing an Immich API Key

1. Log in to your Immich server with the user account whose photos you want to display
1. Go to **Account Settings** (click your profile picture in the top right)
1. Navigate to **API Keys** tab
1. Click **New API Key**
1. Give it a descriptive name (e.g., "WordPress Plugin")
1. Set the following **minimum required permissions**:
   - `album.read` - Required to list and view albums
   - `asset.read` - Required to access photo metadata (EXIF data, descriptions, dates)
   - `asset.view` - Required to retrieve photo thumbnails
   - `sharedLink.create` - Required when using video mode 'Shared Link'
   - `sharedLink.delete` - Required when using video mode 'Shared Link'

   **Note:** The plugin only needs read-only access. Never grant write permissions for security reasons.

   **Note:** `sharedLink.create` and `sharedLink.delete` only work for photos and videos this Immich user **owns**. If you use a separate display user with albums shared to it, pick a different video mode (see *Video playback modes* below).

1. Click **Create** and copy the generated API key
1. In WordPress, go to **Settings > Gallery for Immich** and enter:
   - Your Immich server URL (e.g., `https://immich.example.com`)
   - The API key you just created
1. Save the settings. The key is not shown again: the field stays empty, and leaving it empty keeps the saved key. To change the key, paste a new one.

### Video playback modes

Configure **Settings > Gallery for Immich > Video playback**:

- **Shared links (default):** creates temporary shared links on Immich. Videos stream directly from Immich and links expire automatically. Requires that the API key's Immich user **owns** the videos — this mode does not work for albums that are only shared with that user.
- **Stream through WordPress:** streams videos through your WordPress site, so they also play for albums that are only shared with the API key's user. Uses the bandwidth of your WordPress server and needs `allow_url_fopen` enabled in PHP, which some hosts turn off; if videos do not play, choose **Shared links**.
- **Ignore videos:** hides videos from galleries and only shows photos.

On password-protected and private pages, videos are always streamed through WordPress, whatever the mode: a shared link cannot be protected by the page's password.

### Caching

To keep pages fast, the plugin keeps the album list, album contents and photo details it gets from Immich for a while. Configure the time at **Settings > Gallery for Immich > Cache**: off, 5 minutes, 15 minutes (default), 1 hour, 6 hours or 1 day.

- A change in Immich, such as a photo added to an album or a renamed album, shows up on your site after the cache time. Click **Clear cache** on the settings page to show it right away.
- Only the fields the plugin needs are cached, stored as transients in the WordPress database (or in your object cache, such as Redis, if you use one). About 400 bytes per photo.
- Images and videos themselves are not cached by the plugin; visitors' browsers keep them. A random selection (`pick="random"`) is never cached.

### Password-protected and private pages

Photos and videos on a password-protected page are only served to visitors who entered that page's password; on a private page or a draft, only to logged-in users who may read it. Copying an image URL from such a page does not get around this. These images are sent with `Cache-Control: private`, so a CDN or page cache does not store them; the visitor's own browser still does.

This protects the page, not the album: if the same album is also shown on a public page, it can be seen there.

Developers can add their own rule, e.g. for a membership plugin, with the `gallery_for_immich_can_view` filter:

```php
add_filter('gallery_for_immich_can_view', function ($allowed, $post_id, $asset_id) {
    return $allowed && my_membership_allows(get_current_user_id(), $post_id);
}, 10, 3);
```

### Troubleshooting

- **Test connection & permissions** on the settings page shows, for every failed check, the HTTP status and message Immich (or a proxy in front of it) returned.
- When Immich returns an error while a gallery is shown, administrators see that error below the gallery's message; visitors only see the message.

## 🖼️ Usage

### Using the Gutenberg Block Editor (Recommended)

The easiest way to add an Immich gallery is through the Gutenberg block editor:

1. Add a new block and search for **"Gallery for Immich"**
2. Select your display mode:
   - **All albums overview** - Show all albums from your Immich server
   - **Single album** - Display photos from one specific album
   - **Multiple albums** - Show a curated selection of albums
   - **Single photo** - Display a single image
3. Configure display options in the sidebar:
   - **Album**: In **Single album**, type part of an album name or a date to find it; in **Multiple albums**, search the list and tick albums. Both list the newest albums first; the list in **Multiple albums** can also be sorted A–Z
   - **Show options**: Choose what to display (defaults: album name, asset description). For album overviews, turn off **Same on album page** to choose different texts for the page that opens when an album is clicked
   - **Sort order**: Control the sorting of albums/photos
   - **Maximum number** (albums/photos): Limit how many are shown, taking the first ones in sort order or a random selection
   - **Thumbnail size** (albums) / **Max width** (single photo): Adjust size (default: 200px)
   - **Text sizes**: Customize title, description, and date font sizes
   - **Alignment** (single photo): Place the photo left, right, or center for text wrapping
   - **Link behavior** (single photo and single album): Lightbox (default), no link, or custom URL — with a toggle to open the custom URL in a new tab (default) or the same tab
4. The preview shows the shortcode that will be used

### Using Shortcodes

You can also use shortcodes directly in your content:

**Basic Usage:**

```text
[gallery_for_immich]
```

Shows a list of all albums with thumbnails.

**Display specific albums:**

```text
[gallery_for_immich albums=3c874076-ba9e-410a-8501-ef3cca897bcb,3c874076-ba9e-410a-8501-ef3cca897bcc]
```

**Display single album:**

```text
[gallery_for_immich album=3c874076-ba9e-410a-8501-ef3cca897bcc]
```

**Display single photo:**

```text
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd]
```

**Single photo — alignment (wrap text around the photo):**

```text
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd align="left"]
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd align="right"]
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd align="center"]
```

Available `align` values: `left`, `right`, `center` (default: no float).

**Single photo — link behavior:**

```text
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd link="none"]
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd link="https://example.com/my-page"]
```

Available `link` values:

- *(omit)* or `lightbox` — opens the full-size photo in a lightbox overlay (default)
- `none` — displays the photo without any link
- `https://...` — wraps the photo in a link to your URL

**Single photo — link target (custom URL only):**

```text
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd link="https://example.com/my-page" link_target="same"]
```

Available `link_target` values:

- `new` — opens the link in a new tab (default)
- `same` — opens the link in the current tab, e.g. for a visual menu to other pages on your own site

**Customize display options:**

```text
[gallery_for_immich show="album_name,asset_description"]
```

Available show options (no defaults - must be explicitly specified):

- `album_name` - Show the name of the album
- `album_description` - Show description of the album
- `asset_description` - Show description of photo/video
- `asset_date` - Show date the photo/video was taken

Before 0.11 the album options were called `gallery_name` and `gallery_description`; those names keep working.

**Note:** If the `show` parameter is not specified, only thumbnails are displayed without any text.

**Different texts on the album page:**

```text
[gallery_for_immich show="album_name" detail_show="album_name,album_description,asset_date"]
```

When a visitor clicks an album in an overview, the album opens on the same page with the same `show` options. `detail_show` sets different options for that album page — here the overview shows only album names, and the album page adds the description and photo dates. It takes the same values as `show`; `detail_show=""` shows no text on the album page. Without `detail_show`, `show` applies to both.

**Customize sizes:**

```text
[gallery_for_immich size="300" title_size="18" description_size="15" date_size="12"]
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd width="600"]
```

Size options:

- `size` - Thumbnail size in pixels for albums (100–500, default: 200)
- `width` - Maximum width in pixels of a single photo (100–1200, default: 200). Before 0.11 this was `size`, which still works for single photos when `width` is not given.
- `title_size` - Title font size (10-30, default: 16)
- `description_size` - Description font size (10-30, default: 14)
- `date_size` - Date font size (10-30, default: 13)

**Sorting options:**

```text
[gallery_for_immich order="date_desc"]
```

Available order options:

- `date_desc` - Newest first (default for albums)
- `date_asc` - Oldest first (default for photos - chronological order)
- `name_asc` - Alphabetically A-Z (albums only)
- `name_desc` - Alphabetically Z-A (albums only)
- `description_asc` - Alphabetically A-Z by description (photos only)
- `description_desc` - Alphabetically Z-A by description (photos only)

**Note:** Name sorting is only available for album lists. Photos can be sorted by date or description.

**Limit the number of albums or photos:**

```text
[gallery_for_immich album=3c874076-ba9e-410a-8501-ef3cca897bcd limit="10" order="date_desc"]
[gallery_for_immich limit="3" pick="random"]
```

- `limit` - Maximum number of albums (overview) or photos (album), 1–1000. Omit to show all.
- `pick` - Which ones to show when `limit` is set: `first` (default) takes the first ones in the sort order, `random` shows a random selection, still displayed in the sort order.

For albums sorted by date, or with `pick="random"`, only the requested photos are fetched from Immich — a `limit="10"` on a large album is one small request. Sorting by description still needs the whole album to be fetched first.

`limit` applies to the level the shortcode defines: on an overview it limits the number of albums, and an album opened from that overview shows all of its photos.

**Album — link behavior:**

The `link` and `link_target` attributes also work for albums, with the same values as for single photos. Combined with `limit`, this shows e.g. the latest photo of an album on your home page, linking to your full gallery page:

```text
[gallery_for_immich album=3c874076-ba9e-410a-8501-ef3cca897bcd limit="1" order="date_desc" link="https://example.com/gallery" link_target="same"]
```

A custom URL applies to every photo in the album. `link` does not affect album overviews, and an album opened from an overview always uses the lightbox.

### Styling with your theme

Galleries have no inline styles, so a theme or the **Additional CSS** of the Customizer can change every part without `!important`. The plugin's rules use one or two classes each.

| Class | Element |
|---|---|
| `immich-gallery` | Outer element of every gallery, with `immich-album-overview`, `immich-album-page` or `immich-single-photo` |
| `immich-grid` | The grid of albums or photos; `immich-album-grid` for photos |
| `immich-album` | One album in an overview, with `immich-album-text` around its name and description |
| `immich-photo` | One photo, with `immich-align-left`, `-right` or `-center` for an aligned single photo |
| `immich-thumb`, `immich-image` | A thumbnail in a grid; the image of a single photo |
| `immich-album-title`, `immich-album-description` | Album name and description |
| `immich-date`, `immich-description` | Date and description of a photo |
| `immich-back` | The "Return to gallery" link |

Sizes from the shortcode or block reach the stylesheet as CSS custom properties: `--immich-size`, `--immich-width`, `--immich-title-size`, `--immich-description-size` and `--immich-date-size`. You can set them yourself as well, for every gallery that uses the default size:

```css
.immich-gallery { --immich-size: 240px; }
.immich-album-grid .immich-photo { border-radius: 0; box-shadow: none; }
```

The lightbox scripts and styles are only loaded on pages with a gallery.

## Examples

Sort albums alphabetically:

```text
[gallery_for_immich order="name_asc"]
```

Show photos in chronological order (oldest first):

```text
[gallery_for_immich album=3c874076-ba9e-410a-8501-ef3cca897bcd order=date_asc]
```

Use the shortcode below to display just one photo:

```text
[gallery_for_immich asset=3c874076-ba9e-410a-8501-ef3cca897bcd]
```

## 📋 Changelog

### 0.11.0

- Tested against WordPress 7.1.5 and Immich v3.4.2.
- Requires WordPress 6.3 or later (was 5.8).
- Changed: galleries no longer carry inline styles. Every part has a CSS class, and sizes from the shortcode or block reach the stylesheet as custom properties (`--immich-size`, `--immich-width`, …), so a theme can restyle a gallery without `!important`. See *Styling with your theme*. If you styled galleries with your own CSS, check that it still applies.
- Changed: the `show` values are now called `album_name` and `album_description`, and the width of a single photo is set with `width=`. The old `gallery_name`, `gallery_description` and `size=` on a single photo keep working.
- Improved: in the block editor, a single album is picked from a list you can search by name or date, newest albums first. For multiple albums there is a search field and a newest first / A–Z order for the list. Clearer labels, and the block has its own icon.
- Improved: the lightbox scripts and styles only load on pages with a gallery, and no longer need jQuery.
- Improved: every image has `alt`, `width` and `height`, so the page no longer jumps while photos load. A photo without a description no longer leaves an empty element.
- Improved: videos in the lightbox start and stop on the lightbox's own events instead of a timer. All videos play in one shared video element, so on an iPhone the next video starts by itself when you swipe to it.
- Fix: a portrait video ran off the screen in the lightbox.
- Fix: after a click on a video control, such as the sound button, the arrow keys no longer moved through the album.
- Fix: album links in an overview did not work with plain permalinks.
- Fix: the block was registered twice in the editor, which gave a warning in the browser console.
- Security: the temporary Immich shared links for videos no longer give access to the video's location, place name and original file path.
- Security: the settings page no longer puts the API key in the page source. The field stays empty; leaving it empty keeps the saved key.

### 0.10.0

- Tested against WordPress 7.1.3 and Immich v3.3.3.
- New: photos and videos on password-protected and private pages are protected too. Image URLs are signed for the page they are shown on, and the image proxy only serves them to visitors who may see that page. These images are sent with `Cache-Control: private`. Videos on such pages always stream through WordPress, also in the *Shared links* mode. Membership plugins can add their own rule with the `gallery_for_immich_can_view` filter.
- New: caching of the album list, album contents and photo details from Immich, 15 minutes by default, configurable, with a *Clear cache* button. Only the fields the plugin uses are cached.
- New: support for the structured search API of Immich 3.2 and later, which Immich 4 will require. Older Immich versions keep using the previous search fields; the plugin detects the server version.
- Improved: the connection & permissions check shows what Immich actually answered for a failed check, e.g. *Failed (HTTP 502: Bad Gateway)* instead of only *Missing*, and the Immich server version.
- Improved: when Immich returns an error, administrators see the HTTP status and Immich's message on the gallery; visitors see a plain message instead of the raw error.
- Improved: the image proxy passes on the real image type (thumbnails are WebP), and answers 502 when Immich cannot be reached instead of 404.
- Changed: the video mode *Proxy via fopen* is now called *Stream through WordPress*. The setting itself is unchanged.
- Security: every image and video URL is signed, so the proxy only serves what your site displays.
- Fix: in Safari, the seek bar of a video in the lightbox did not work: dragging it moved the whole slide, and once grabbed it did not let go.
- Fix: album overviews showed "Error from Immich API: 1: …" when Immich returned an error.
- Fix: Live Photos did not play on sites with plain permalinks.
- Fix: the video proxy passed an error page from Immich on as a video.
- Uninstalling the plugin now also removes its cached data.
- **After updating:** if you use a page cache, clear it. Cached pages still contain the old, unsigned image URLs, which no longer work.

### 0.9.0

- Tested against WordPress 7.1.2 and Immich v3.2.2.
- New: `limit=` and `pick=` — show only a number of albums or photos, the first ones in the sort order or a random selection. For albums sorted by date, or with `pick="random"`, only the requested photos are fetched from Immich. (issue #13)
- New: `detail_show=` — choose different texts for the album page that opens when a visitor clicks an album in an overview.
- New: `link=` also works for albums, so e.g. the latest photo of an album can link to your full gallery page.
- New: `link_target=` — open a custom link in the same tab or a new tab (default). (issue #6)
- Improved: the block editor only offers the sort options that apply to the chosen display mode, and explains that "Multiple albums" keeps the order in which you select them.
- Security: an album page opened from a URL is now limited to the albums the shortcode actually shows.
- Security: the Live Photo endpoint only serves videos of photos shown on the site, and shared links for videos are reused instead of created on every page view.
- Security: the image proxy no longer serves original files, and only streams videos in the *Proxy via fopen* mode.
- Fix: block editor translations could fall back to an older version after a build.

### 0.8.2

- Tested against WordPress 7.1 and Immich v3.1.
- Fix: Photos that were rotated, cropped or filtered in Immich were displayed in their original, unedited form. The plugin now asks Immich for the edited render (`edited=true`, supported since Immich v2.5). (issue #15)
- Fix: Because proxied images carry a one-year browser cache header, an edited photo stayed stale for visitors who had already seen it. Image URLs now include the asset's modification timestamp, giving every version its own URL.
- Fix: When Immich refused to create a shared link for a video, the plugin aborted the page render with a 502 halfway through the HTML. It now falls back to showing the thumbnail without a lightbox link.
- Fix: The connection & permissions check reported `sharedLink.create` as missing when the API key's Immich user can view an album but does not own it. That is now a warning with an explanation rather than a false negative.

### 0.8.1

- Fix: Album detail pages showed "No photos found" on Immich v3+, because Immich removed the `assets` property from the album API response. Assets are now fetched via the metadata search endpoint instead. Tested against Immich v2.7.5 and v3.0.1. (issue #14)

### 0.8.0

- New: `link=` attribute for single photos — choose between lightbox (default), no link, or a custom URL
- New: Single photos now always display the Immich preview image (web-optimised); `size` controls max-width (up to 1200px)
- New: `align=` attribute for single photos — float left, right, or center for text wrapping
- Fix: Image proxy output buffering issue and CSS typos (PR #11)
- Fix: Connection test false negatives on Immich v2.7+ (PR #12)

### 0.7.0

- Added Apple Live Photos support: a play button appears in the lightbox for photos that have a Live Photo video component
- Added connection & permissions check button on the settings page
- HTTP server URLs are now allowed (with a confirmation warning)
- Removed `asset.download` as a required API permission (no longer needed)
