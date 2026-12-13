# Relocate

A WordPress plugin that copies a whole site to another host and then keeps pushing later changes from one site to the other.

## Install

Download `relocate-x.y.z.zip` from the [releases page](https://github.com/jordantrainor/relocate/releases), then upload it under **Plugins → Add New → Upload Plugin** and activate it.

### Coming from WP Site Mover

Relocate is the new name of WP Site Mover (0.2.0 and earlier). Install Relocate, then delete the old plugin. Your connection settings, ignore list and post matching carry over automatically. Old packages don't, so build a new one, and delete `wp-content/wp-site-mover-data` by hand. Update both connected sites at the same time, because 0.2.0 and 0.3.0 can't push to each other.

## 1. Full copy (first move)

**Tools → Relocate → Full copy → Build package** packs every file and the whole database into one archive, and writes a standalone `installer.php`. Each package has an **install key** shown next to it.

On the new host:

1. Create an empty MySQL database and user in the hosting panel.
2. Upload the archive (`…_archive.zip`) and `installer.php` to the site's empty folder (usually `public_html`).
3. Open `https://your-domain/installer.php`, enter the install key, the database details and the new address, and press **Install site**.
4. Log in with your usual username and password and press **Delete installer files**.

What the installer does:

- extracts the files (leaving out the installer and archive),
- imports the database into temporary tables, then swaps them in, so a failed import leaves the database as it was,
- replaces the old address and folder path with the new ones everywhere, including inside serialized and JSON data (PHP objects keep their class and private/protected properties),
- supports a different table prefix (and fixes the user role keys that depend on it),
- swaps MySQL 8 collations for ones MariaDB hosts know,
- writes `wp-config.php` with the new database details, fresh security keys, `WP_ENVIRONMENT_TYPE` (production by default) and `WP_DEBUG` off.

Left out of packages: `.git`, `node_modules`, `wp-content/cache`, `wp-content/upgrade`, `debug.log` and Relocate's own storage. Add your own under **Settings** (see below) or with the `relocate_excludes` filter.

## 2. Send changes (after the first move)

**Tools → Relocate → Send changes** sends only what you pick:

- **Files**: changed files in the themes, plugins and uploads you tick, counted since the last package or send. Files deleted here are deleted there too (themes, plugins, uploads only).
- **Pages, posts and blocks**: the ones you tick (recently edited ones are ticked for you), with their images, featured images, custom fields, categories/tags and parent pages. A post is matched to the same post on the other site even when the IDs differ, and image and block references in the content are rewritten to the other site's IDs.
- **Menus**: rebuilt with the same items, classes (e.g. `menu-item--cta`) and locations.
- **Settings**: site title and tagline, homepage settings, permalinks, Customizer settings (logo, footer details), site icon.

Never sent or overwritten: users, comments, form entries, donations, and any content that only exists on the other site.

Two ways to deliver:

- **Push** (connected): on the receiving site, open **Receive changes**, tick **Allow pushes** and copy the connection key. Paste it, with that site's address, under **Connected site** here. Requests are signed with the key (HMAC-SHA256), must be under 5 minutes old and only work once. Turn receiving off when you are not using it.
- **Change file**: press **Download change file**, then upload it on the other site under **Receive changes**.

## 3. Settings

**Tools → Relocate → Settings** holds a list of folders and files to ignore, one per line, relative to the WordPress folder (for example `wp-content/uploads/big-videos`). A folder covers everything inside it. Ignored paths are left out of full packages and change files, and a site never writes or deletes anything on its own list when it receives changes.

To use the same list on another site, **Export settings file** and import it there, or press **Send to …** to send it to the connected site. Connection addresses and keys are never included.

## WP-CLI

```
wp relocate package [--dir=<folder>]      # build a full package
wp relocate list
wp relocate changes --areas=themes/my-theme,uploads --posts=12,15 --menus=3 --options=identity,customizer [--push]
wp relocate apply <change-file.zip>
```

## Limits (v0.1)

- Everything runs in one request. Fine for small and medium sites; very large sites may hit the host's time limit.
- The change-file upload is limited by the receiving server's upload size; pushing has no such limit beyond `post_max_size`.
- Single sites only (not multisite). Block themes' templates (`wp_template`) are not sent yet. Classic themes are fully supported.
- Packages contain the database, including password hashes. Delete old packages and always delete the installer after use.

## Releasing

1. Bump the version in `relocate.php` (header and `RELOCATE_VERSION`) and the `Stable tag` in `readme.txt`, and add a changelog entry.
2. Commit, then tag and push: `git tag v0.1.0 && git push origin main --tags`.
3. The Release workflow checks the versions match, builds `relocate-<version>.zip` with `git archive` and publishes a GitHub release.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
