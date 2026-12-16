=== TinyKon Optimizer ===
Contributors: arb195
Tags: image optimization, compress images, webp, avif, resize
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 3.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Compress Media Library images and convert them to WebP or AVIF with the TinyKon service. Bulk and automatic optimization, backups and restore.

== Description ==

TinyKon Optimizer makes the images on your site smaller so pages load faster. It sends each image to the TinyKon image optimization service (https://tinykon.ir), receives the optimized file and saves it in place of the original, with a backup you can restore at any time.

The plugin interface is in Persian (Farsi).

= Features =

* **Bulk optimization** of the whole Media Library: the original image and every thumbnail size, with a progress bar and pause/resume.
* **Automatic optimization** of new uploads in the background (can be turned off).
* **Three compression levels**: light (best quality), balanced (recommended) and strong (smallest files).
* **WebP and AVIF**: create a modern copy next to each image and serve it to browsers that support it (via `.htaccess` rules or `<picture>` tags), or replace the images completely and update the links in your posts.
* **Backups**: originals are kept in a private folder under `wp-content/uploads/tinykon-optimizer/` (random folder name, direct access denied) and can be restored per image with one click.
* **Resize** very large photos (for example, anything wider than 2560 px).
* **Optional metadata removal** (EXIF, GPS location).
* A status column in the Media Library showing how much each image was reduced.
* WP-CLI commands for large sites: `wp tinykon optimize`, `wp tinykon restore`, `wp tinykon stats`.

= How it works =

1. Create a free account on https://tinykon.ir/dashboard/ and copy your API key.
2. Paste the key in **Settings → TinyKon** and press **Test connection**.
3. Go to **Media → Bulk optimization** and press **Start**, or simply upload new images.

A free account includes a monthly allowance of images, shared by all API keys of the account. Each image size (the original and each thumbnail) counts as one image. Above the allowance, images can be paid for from a prepaid wallet on tinykon.ir; the settings page shows your remaining allowance and balance before every run. All features of the plugin are available with a free account.

== External services ==

This plugin connects to the **TinyKon image optimization service** at `https://tinykon.ir`. The service does the actual compression and format conversion; without it the plugin cannot optimize images.

Nothing is sent to the service until you enter an API key in **Settings → TinyKon**.

What is sent, and when:

* **When an image is optimized** (when you press Optimize or Start bulk optimization, or when you upload an image while automatic optimization is turned on): the image file of each size, your API key, and the options you chose (compression level, output format, resize limits, keep metadata) are sent to `https://tinykon.ir/api/v1/shrink`. The optimized image is returned in the same response and saved on your site.
* **When you open the plugin's settings or bulk optimization pages, or press Test connection**: your API key is sent to `https://tinykon.ir/api/v1/usage` to show your monthly allowance and wallet balance.

The service deletes the uploaded image right after processing and does not keep the optimized copy for requests made by this plugin. It records the number and size of processed images for your account, which is used for the monthly allowance and billing.

* Terms of use: https://tinykon.ir/terms/
* Privacy policy: https://tinykon.ir/privacy/

You can point the plugin at your own TinyKon server by changing the API address in **Settings → TinyKon**.

== Installation ==

1. Install the plugin from **Plugins → Add New**, or upload the ZIP file in **Plugins → Add New → Upload Plugin**, then activate it.
2. Create a free account on https://tinykon.ir/dashboard/ and copy your API key.
3. Go to **Settings → TinyKon**, paste the key and press **Test connection**.
4. Go to **Media → Bulk optimization** and press **Start**.

== Frequently Asked Questions ==

= Are the backups private? =

Backups and temporary work files live in `wp-content/uploads/tinykon-optimizer/`, inside folders with a random per-site name that is never shown anywhere. Each folder has `.htaccess` deny rules (Apache, LiteSpeed) and an `index.php` against directory listing. Nginx ignores `.htaccess`: the plugin detects this and shows a warning on its settings page with the rule to add:

`location ^~ /wp-content/uploads/tinykon-optimizer/ { deny all; }`

= Do I need an account? =

Yes. The images are processed by the TinyKon service, which needs an API key. Accounts are free and include a monthly allowance.

= Will the quality of my images drop? =

At the default "balanced" level the difference is not visible to the eye. Choose "light" if quality matters most to you.

= Can I undo the optimization? =

Yes, as long as backups are turned on (the default). Use **Restore original** next to the image in the Media Library, or run `wp tinykon restore --id=<attachment ID>`.

= What happens if an image cannot be made smaller? =

When the format stays the same, the original file is kept. When WebP/AVIF copies are created next to the originals, a copy that turns out larger than the original is discarded.

= Does it work with WebP and AVIF? =

Yes. JPEG, PNG, WebP, GIF and AVIF images are supported, and the plugin can create WebP or AVIF copies (AVIF depends on the support of the TinyKon server).

= What does uninstalling remove? =

The plugin settings and statistics. Optimized images and backups stay on disk; you can delete `wp-content/uploads/tinykon-optimizer` yourself if you no longer need the originals.

== Changelog ==

= 3.6.2 =
* Temporary work files are created in the plugin's own private folder (`uploads/tinykon-optimizer/tmp-<random>/`) instead of next to media files, and leftovers are cleaned up automatically.
* The settings page detects servers that ignore `.htaccess` (Nginx) and explains how to protect the backup folder.

= 3.6.1 =
* Backups moved to a private, randomly named folder under `uploads/tinykon-optimizer/` (older backups are still found and restored).
* Restore puts every original back before deleting anything; a failed copy keeps the backups intact.
* Optimize / restore require permission to edit that particular image; the bulk list only contains images the user may edit.
* The side `.webp` / `.avif` file never overwrites a file the plugin did not create.

= 3.6.0 =
* Prepared for the WordPress.org plugin directory: updates now come from WordPress.org (the built-in updater was removed).
* English readme with a section describing the external service.

= 3.5.0 =
* Account box (free allowance, wallet balance, price per image, top-up link) on the settings and bulk pages.
* Estimate of requests and wallet cost before a bulk run; cost per image in the log and totals.
* Clear message with a top-up link when the wallet is empty.

= 3.3.0 =
* Works with paid usage: wallet balance shown; bulk stops with a clear message when the wallet is empty.

= 3.2.0 =
* Default API address uses the new path (/api/v1).

= 3.0.0 =
* Renamed to TinyKon. New slug tinykon-optimizer, API namespace tinykon/v1, keys start with tkn_.

= 2.0.0 =
* WebP/AVIF conversion (alongside or full replacement) with .htaccess or <picture> delivery.

= 1.2.0 =
* First release.

== Upgrade Notice ==

= 3.6.2 =
Temporary files moved to the plugin's private folder; backup folder exposure check.

= 3.6.1 =
Safer backups and restore, and per-image permission checks.

= 3.6.0 =
Updates are now delivered by WordPress.org.
