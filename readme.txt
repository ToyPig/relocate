=== ToyPig Relocate – Site Migration & Sync ===
Contributors: jordantrainor
Tags: migration, duplicate, staging, deploy, backup
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Copy a whole WordPress site to a new host with a standalone installer, then push later changes from one site to the other.

== Description ==

ToyPig Relocate does two jobs.

**Full copy.** Pack every file and the whole database into one archive plus a standalone `installer.php`. Upload both to the new host, open the installer, enter the install key and database details, and the site is rebuilt there. Addresses and folder paths are replaced everywhere, including inside serialized and JSON data, and a failed import leaves the database as it was.

**Send changes.** After the first move, send only what you pick: changed theme, plugin and upload files, chosen pages and posts (with their images, custom fields and terms), menus, and site settings. Posts are matched across sites even when IDs differ. Deliver the changes as a download-and-upload change file, or push them straight to a connected site over signed REST requests.

Users, comments, form entries and content that only exists on the other site are never sent or overwritten.

**Settings.** List your own folders and files to ignore. Export the list as a file, import it on another site, or send it straight to the connected site.

WP-CLI commands are included: `wp relocate package`, `list`, `changes` and `apply`.

= Connecting two sites =

ToyPig Relocate never contacts any outside service. When you connect a second site and press Test connection, Send settings or Push changes, it sends a signed request to the address you entered, and only to that address. A push carries the files, posts, menus and settings you picked. Receiving is off until you turn it on, and each site checks every request against the connection key you shared between them.

Packages, change files and other working files are kept in a private, randomly named folder inside your uploads folder.

Source code and development: [github.com/ToyPig/relocate](https://github.com/ToyPig/relocate)

== Installation ==

1. In WordPress, go to Plugins → Add New, search for ToyPig Relocate, then install and activate it.
2. Open Tools → Relocate.

== Frequently Asked Questions ==

= Does it work on multisite? =

No. Single sites only for now.

= Will it work on a large site? =

Everything runs in one request, so very large sites may hit the host's time limit. Small and medium sites are fine.

= Is the package safe to leave on the server? =

No. Packages contain the full database, including password hashes. Delete old packages, and always delete the installer files after a move.

== Changelog ==

= 0.4.2 =
* Security: a pushed bundle can only change the options that belong to the settings groups it names (site title and tagline, reading, permalinks, site icon, and the active theme's Customizer settings).
* Installer: wp-config.php settings are updated with PHP's tokenizer, so define() and const declarations, conditional and computed values are all replaced. The result is checked to be valid PHP before it is written.
* Installer: wp-config.php and .htaccess are written without following symbolic links.
* Installer: no longer changes PHP's error reporting or display settings.

= 0.4.1 =
* Security: keys and salts are removed from the packaged wp-config.php however they are declared (any define() style or const). If one cannot be removed, the package leaves wp-config.php out and the installer starts from wp-config-sample.php.

= 0.4.0 =
* Changed: renamed to ToyPig Relocate – Site Migration & Sync (slug `toypig-relocate`).
* Security: packages no longer contain the site's authentication keys and salts (from wp-config.php or the database) or users' login sessions.
* Security: the installer checks a form token on every request, sanitizes and validates all input, and only lifts the time limit while installing.
* Security: extracting files never follows symbolic links out of the target folder.
* Changed: plugins, themes, must-use plugins and uploads are found where WordPress reports them, including outside the WordPress or content folder.
* Changed: `wp relocate package` no longer takes `--dir`; packages stay in the private storage folder.
* Changed: the `relocate_excludes` filter is now `relocate_exclude_paths` and takes full paths.

= 0.3.2 =
* Changed: explained why long-running jobs lift the PHP time limit, so Plugin Check no longer flags it.

= 0.3.1 =
* Removed: leftover code for carrying over settings from an older plugin name.

= 0.3.0 =
* Changed: WP-CLI command `wp relocate` and REST route `relocate/v1`. Update both connected sites together.
* Changed: packages and change files are stored in a private, randomly named folder inside uploads.
* Fix: error messages are escaped, uploads go through the WordPress upload handler, and the screen's styles and script load the WordPress way.

= 0.2.0 =
* Fix: buttons on the Relocate screen did nothing in 0.1.0.
* New: Settings tab to list your own folders and files to ignore.
* New: export, import or send those settings to a connected site.
* Changed: no default exclusions for other plugins' folders.

= 0.1.0 =
* First release: full-site packages with a standalone installer, and change files or signed pushes between connected sites.
