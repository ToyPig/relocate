=== WP Site Mover ===
Contributors: jordantrainor
Tags: migration, duplicate, staging, deploy, backup
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Copy a whole WordPress site to a new host with a standalone installer, then push later changes from one site to the other.

== Description ==

WP Site Mover does two jobs.

**Full copy.** Pack every file and the whole database into one archive plus a standalone `installer.php`. Upload both to the new host, open the installer, enter the install key and database details, and the site is rebuilt there. Addresses and folder paths are replaced everywhere, including inside serialized and JSON data, and a failed import leaves the database as it was.

**Send changes.** After the first move, send only what you pick: changed theme, plugin and upload files, chosen pages and posts (with their images, custom fields and terms), menus, and site settings. Posts are matched across sites even when IDs differ. Deliver the changes as a download-and-upload change file, or push them straight to a connected site over signed REST requests.

Users, comments, form entries and content that only exists on the other site are never sent or overwritten.

**Settings.** List your own folders and files to ignore. Export the list as a file, import it on another site, or send it straight to the connected site.

WP-CLI commands are included: `wp site-mover package`, `list`, `changes` and `apply`.

== Installation ==

1. Download `wp-site-mover-x.y.z.zip` from the GitHub releases page.
2. In WordPress, go to Plugins → Add New → Upload Plugin and upload the zip, then activate it.
3. Open Tools → WP Site Mover.

== Frequently Asked Questions ==

= Does it work on multisite? =

No. Single sites only for now.

= Will it work on a large site? =

Everything runs in one request, so very large sites may hit the host's time limit. Small and medium sites are fine.

= Is the package safe to leave on the server? =

No. Packages contain the full database, including password hashes. Delete old packages, and always delete the installer files after a move.

== Changelog ==

= 0.2.0 =
* Fix: buttons on the WP Site Mover screen did nothing in 0.1.0.
* New: Settings tab to list your own folders and files to ignore.
* New: export, import or send those settings to a connected site.
* Changed: no default exclusions for other plugins' folders.

= 0.1.0 =
* First release: full-site packages with a standalone installer, and change files or signed pushes between connected sites.
