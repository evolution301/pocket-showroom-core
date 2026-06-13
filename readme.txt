=== Pocket Showroom Core ===
Contributors: Evolution301
Tags: b2b, catalog, product showroom, csv import, gallery, furniture, wholesale
Requires at least: 5.0
Tested up to: 6.4
Requires PHP: 7.4
Stable tag: 3.4.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A modern B2B product catalog with CSV import, multi-image gallery, and interactive frontend.

== Description ==

Pocket Showroom Core is a WordPress plugin designed for B2B furniture exporters and wholesalers. It replaces traditional PDF catalogs with an interactive online product showroom experience.

**Key Features:**

* **Interactive Product Gallery** - Modern grid layout with category filtering and search
* **CSV Bulk Import/Export** - Import hundreds of products instantly
* **Multi-Image Gallery** - Drag-and-drop image upload with sorting
* **Social Sharing** - Beautiful Open Graph cards for WhatsApp/WeChat sharing
* **Image Watermarking** - Automatic watermark on uploaded images
* **AJAX-powered Details** - Product details in modal without page refresh
* **Responsive Design** - Perfect on mobile, tablet, and desktop

== Installation ==

1. Upload `pocket-showroom-core` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **Pocket Showroom** -> **Settings** to configure
4. Use shortcode `[pocket_showroom]` on any page

== Frequently Asked Questions ==

= How do I add products? =

Go to **Pocket Showroom** -> **Add New** in the WordPress admin. Fill in product details and upload images.

= Can I import products from CSV? =

Yes! Go to **Pocket Showroom** -> **Import/Export**, download the CSV template, fill it with your data, and upload.

= How do I display the showroom on my site? =

Simply add the shortcode `[pocket_showroom]` to any page or post.

== Screenshots ==

1. Frontend product gallery with grid layout
2. Product detail modal with all specifications
3. Admin settings page
4. CSV import interface

== Changelog ==

= 3.4.10 =
* Fix: Preserve existing showroom data during plugin deletion by default; full cleanup now requires an explicit wp-config.php flag.
* Improvement: Keep 4.7 data compatibility by continuing to read the existing ps_item, ps_category, and _ps_* storage structure.
* Improvement: Rebuilt the upgrade ZIP as a standard WordPress package with a single pocket-showroom-core root folder and validated core file paths.

= 3.4.9 =
* Fix: Rebuilt the WordPress installation ZIP with Linux-safe forward-slash archive paths.
* Fix: Prevented install-time site fatals when a partial upload leaves required core files missing.
* Improvement: Unified plugin version metadata across the main file, README, and readme.txt.

= 3.4.8 =
* Fix: Added batch-level and SKU-level locking to prevent duplicate products during CSV import retries or concurrent requests.
* Fix: Empty SKU rows now fail safely instead of creating unintended products.
* Security: Expanded private showroom protection to shortcode, AJAX, and REST endpoints.
* Fix: Restored quotation flow on product pages, including quantity submission and invalid item filtering.
* Improvement: Unified dimension fields, custom fields, watermark handling, and legacy field compatibility across admin, frontend, and REST.
* Fix: Corrected module toggle persistence, sales rep token security, fair-mode QR destinations, and updater bootstrap timing.

= 3.4.5 =
* Fix: PHP fatal error in REST API permissions.

= 3.4.3 =
* Fix: Restored public product APIs for Mini App access while keeping basic rate limiting.

= 3.4.2 =
* Fix: Moved import stats to server-side transient storage to stop retry-related double counting.
* Improvement: Added automatic delimiter detection for semicolon and comma CSV files.
* Improvement: Added detailed import logging under `wp-content/uploads/ps-imports/`.
* Improvement: Expanded fuzzy header recognition for Excel exports.
* Improvement: Imported products are moved to the top of the admin list immediately after import.

= 3.3.9 =
* Feature: Refactored CSV parsing engine to handle complex multi-line Excel fields.
* Improvement: Increased import progress update frequency for smoother UI experience.
* Security: Enhanced SSRF protection for intranet address patterns.
* Docs: Completely redesigned README for a premium business experience.

== Upgrade Notice ==

= 3.4.9 =
Recommended update for import stability, private showroom protection, quotation flow recovery, and GitHub updater consistency.
