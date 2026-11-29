# Release Checklist

Follow these steps before tagging and publishing a new release.

---

## 1. Check WordPress version compatibility

- Go to https://wordpress.org/download/ and find the latest stable WP version.
- Test the plugin on that version (or check the changelog for breaking changes).
- Use the wp-env test environment: `npm run wp-env:start` (see [TESTING.md](TESTING.md) for the full checklist).
- If compatible, update **Tested up to** in:
  - `readme.txt` (line: `Tested up to: x.x`)
  - `gallery-for-immich.php` is not required to carry this field, but the value in `readme.txt` is authoritative for the WordPress plugin directory.

## 2. Check Immich version compatibility

- Go to https://github.com/immich-app/immich/releases and find the latest release.
- Check the API changelog for any breaking changes to endpoints the plugin uses:
  - `GET /api/albums`
  - `GET /api/albums/{id}`
  - `POST /api/search/metadata`
  - `GET /api/assets/{id}`
  - `GET /api/assets/{id}/thumbnail`
  - `GET /api/assets/{id}/video/playback`
  - `POST /api/shared-links`
  - `DELETE /api/shared-links/{id}`
- Test against the latest Immich version.
- Update the documented minimum/tested Immich version in `README.md` if applicable.

## 3. Check and update translations

- Generate the POT template and update all `.po` files with new/changed strings:

  ```bash
  npm run i18n:pot
  npm run i18n:update
  ```

- Review the `.po` files (nl_NL, de_DE, fr_FR) in `languages/` for untranslated strings (`msgstr ""`).
- Fill in any missing translations manually in the `.po` files.
- Compiling in between (`npm run i18n:build && node scripts/sync-translations.js`) is fine, e.g. to test translations during development. Only the final `.pot` generation has to wait until after the version bump in step 6.
- See `TRANSLATION.md` for the full translation workflow.

## 4. Update README.md

- Review and update sections that describe new features or changed behaviour.
- Check that the **required permissions** list is current.
- Update the **Changelog** section with the changes for this release.

## 5. Update readme.txt

- Mirror the same changelog entry in the `== Changelog ==` section.
- Update `Tested up to` if changed in step 1.
- Update `Stable tag` to the new version number.

## 6. Bump version numbers

Update the version in **all** of the following files:

| File | Field / location |
|---|---|
| `gallery-for-immich.php` | `* Version: x.x.x` (plugin header) |
| `readme.txt` | `Stable tag: x.x.x` |
| `package.json` | `"version": "x.x.x"` |
| `block.json` | `"version": "x.x.x"` |

There is no version field in `README.md` — the plugin header and `readme.txt` are authoritative. `npm run test` checks that the four agree.

## 7. Compile translations

Now that the version is bumped, run the full translation pipeline once more. `wp i18n make-pot` reads the plugin version into the `.pot` header (`Project-Id-Version`), so this final run must come after step 6. Nothing else in the pipeline depends on the version:

```bash
npm run translate
```

## 8. Verify release contents

Check that no development files end up in the ZIP. Run a dry-run of the rsync step locally:

```bash
rsync -av --dry-run --exclude-from=.distignore . /tmp/release-check/
```

Verify the output does **not** contain any of the following:

- `CLAUDE.md`, `TESTING.md`, `RELEASE.md`, `TRANSLATION.md`, `README.md`
- `.wp-env.json`, `.distignore`, `.gitignore`
- `src/`, `scripts/`, `node_modules/`
- `package.json`, `package-lock.json`
- `languages/*.po`, `languages/*.pot`
- `assets/screenshot-*` (they belong in SVN `assets/`, see step 12)

If any of these appear, add them to `.distignore` before continuing.

## 9. Run Plugin Check on the release contents

Run [Plugin Check](https://wordpress.org/plugins/plugin-check/) with every check enabled against exactly what ships, the same `.distignore`-filtered copy as in step 8:

```bash
npm run plugin-check
```

`scripts/plugin-check.sh` needs a running wp-env (`npm run wp-env:start`). It:

- copies the release contents to `dist/release-check/` (`dist/` itself is excluded from the release);
- installs and activates Plugin Check in wp-env if needed;
- puts the copy in wp-env as a separate plugin and activates it instead of the development copy, because the runtime checks (enqueued scripts and styles) only run for an active plugin and both copies define the same class;
- runs `wp plugin check` with `--mode=new` (the stricter mode for new submissions), `--include-experimental`, `--severity=1` (also the lowest-severity findings) and the runtime checks (`--require=…/plugin-check/cli.php`); only the AI analysis (`--ai`) is left out, it needs an external API key;
- always reactivates the development copy and removes the copy afterwards.

There must be no errors. Review every warning: fix it, or make sure it is a known and accepted one. Since 0.11.0 Plugin Check reports no warnings at all; the GLightbox warnings of 0.10.0 (loaded on every page, no `defer` strategy) were solved by loading the scripts only on pages with a gallery, in the footer.

## 10. Commit, tag and push

```bash
git add -A
git commit -m "Release vx.x.x"
git tag vx.x.x
git push origin main --tags
```

## 11. Release archive

The GitHub Action in `.github/workflows/release.yml` triggers automatically on any `v*` tag and builds + publishes the release ZIP. No manual steps needed.

## 12. Publish to the WordPress.org SVN repository

Prerequisite: a local SVN working copy of the plugin (e.g. `~/wp-svn`, containing `trunk/`, `tags/`, `assets/`).

1. Download and extract the release ZIP built in step 11 into a scratch directory, e.g. `~/gallery-for-immich`. The ZIP is already filtered per `.distignore`, so its contents are exactly what should ship.

2. Update the local SVN working copy first, to avoid conflicts:

   ```bash
   cd ~/wp-svn
   svn update
   ```

3. Sync the release contents into `trunk/`, **including deletions** of files removed in this release (plain `cp` won't remove files that no longer exist in the new version):

   ```bash
   rsync -a --delete --exclude='.svn' ~/gallery-for-immich/ ~/wp-svn/trunk/
   ```

4. Register additions and removals with SVN — copying files in does not automatically version new files or mark deleted ones:

   ```bash
   cd ~/wp-svn/trunk
   svn add --force .
   svn status | awk '/^!/ {print $2}' | xargs -r svn rm
   ```

5. Review the changes before committing:

   ```bash
   svn diff
   ```

6. Commit trunk:

   ```bash
   svn ci -m "Release vx.x.x"
   ```

7. Tag the release:

   ```bash
   cd ~/wp-svn
   svn cp trunk tags/x.x.x
   svn ci -m "Tagging version x.x.x"
   ```

**Screenshots/banners/icons:** `.distignore` excludes `assets/screenshot-*` (PNG and JPG) from the release ZIP on purpose — those belong in SVN's `assets/` directory, not `trunk/`. If a screenshot changed, sync them into `~/wp-svn/assets/` directly (from the git repo, not the ZIP) and commit separately:

```bash
cd ~/wp-svn/assets
svn update
rm -f screenshot-*
cp /path/to/gallery-for-immich/assets/screenshot-* .
svn add --force .
svn status | awk '/^!/ {print $2}' | xargs -r svn rm
svn propset svn:mime-type image/png *.png
svn propset svn:mime-type image/jpeg *.jpg
svn ci -m "Update screenshots"
```

The numbers must match the captions under `== Screenshots ==` in `readme.txt` (`screenshot-1` is caption 1). The MIME type makes browsers show the images instead of downloading them.
