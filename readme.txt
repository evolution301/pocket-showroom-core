=== Pocket Showroom Core ===
Contributors: Evolution301
Tags: b2b, catalog, product showroom, csv import, gallery, furniture, wholesale
Requires at least: 5.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 3.8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A modern B2B product catalog with CSV import, multi-image gallery, and interactive frontend.

== Description ==

Pocket Showroom Core is a WordPress plugin designed for B2B furniture exporters and wholesalers. It replaces traditional PDF catalogs with an interactive online product showroom experience.

**Key Features:**

* **Zero-Dependency Interactive Gallery** - Responsive grid layout with live search, category filtering, and AJAX product modal
* **Industrial CSV Bulk Import/Export** - 2-phase AJAX batch importer with partial updates, two-pass header mapping, formula-injection protection, and paginated export
* **Customizable Showroom Branding** - Configure eyebrow label, inquiry URL, WhatsApp CTA, greeting, CTA note, and archive redirect directly from Settings or WordPress filters
* **Multi-Image Gallery** - Drag-and-drop image upload with sorting and responsive WebP optimization
* **Social Sharing** - Open Graph and Twitter Cards with automatic SEO plugin deduplication
* **Image Watermarking** - Automatic JPEG/PNG/WebP watermark with preserved alpha transparency on product images
* **REST API & Mini Program Ready** - Clean JSON endpoints with optional API key enforcement, CORS scoping, and fixed-window rate limiting

== Installation ==

1. Upload `pocket-showroom-core` folder to `/wp-content/plugins/` (or upload `pocket-showroom-core.zip` via **Plugins -> Add New -> Upload Plugin**)
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Go to **Pocket Showroom -> Settings** to configure colors, banner, watermark, API, and showroom CTA options
4. Use shortcode `[pocket_showroom]` or `[ps_collection category="slug"]` on any page

== Frequently Asked Questions ==

= How do I add products? =

Go to **Pocket Showroom -> Add New** in the WordPress admin. Fill in product details and upload images.

= Can I import or partially update products from CSV? =

Yes! Go to **Pocket Showroom -> Import / Export**, download the CSV template, fill it with your data, and upload. When updating existing SKUs, only columns present in your CSV are overwritten so omitted fields and visibility toggles remain intact.

= How do I display the showroom on my site? =

Simply add the shortcode `[pocket_showroom]` to any page or post, or `[ps_collection category="sofas"]` for a specific category.

== Screenshots ==

1. Frontend product gallery with grid layout
2. Product detail modal with all specifications
3. Admin settings page
4. CSV import interface

== Changelog ==

= 3.8.1 =
* Enhancement: Added `Update URI`, `Requires at least`, and `Requires PHP` plugin headers plus native WordPress 5.8+ `update_plugins_github.com` hook for rock-solid GitHub release detection without WordPress.org slug conflicts.
* Enhancement: Added automatic rate-limit-free GitHub web fallback (`github.com/.../releases/latest` JSON) when shared hosting hits `api.github.com` 403/429 rate limits, shortened default update check TTL to 1 hour, and synced cache invalidation with WordPress's native "Check Again" (`force-check=1`) and `delete_site_transient_update_plugins`.
* Enhancement: Added live GitHub Release status card, one-click "Check GitHub for Updates Now" trigger, and optional `ps_github_token` field under Troubleshooting settings.

= 3.8.0 =
* Fix (critical): Replaced broken GitHub updater `after_install()` folder deletion with `upgrader_source_selection` folder normalization, preventing accidental plugin self-deletion on update; enforced HTTPS-only package URLs and negative caching.
* Fix (critical): Fixed color sanitization (`#rgb`/`#rrggbb`/`rgb()`/`rgba()` with strict channel & alpha bounds) and added non-empty option fallbacks so empty color options no longer break frontend styling; updated admin color picker to emit hex when alpha >= 1.
* Fix (critical): Fixed GD watermarking for transparent PNG and WebP images (preserving alpha channel, rounding pixel coordinates to `int` for PHP 8 strict_types, clamping bounds, normalizing `'mc'` -> `'c'`, and adding `-90` rotation support).
* Fix (critical): Fixed CSV batch import Batch 0 replay double-import bug (preserving `$batch_position` key and only initializing stats when absent), eliminated all PHP 8.4 `fgetcsv`/`fputcsv` and `auto_detect_line_endings` deprecations, replaced `str_contains()` for PHP 7.4 compatibility, and fixed pathless URL `pathinfo()` `TypeError`.
* Fix (critical): Upgraded `auto_map_headers()` to two-pass specificity matching so one CSV column can never dual-map to two fields (e.g. `Category Name` vs `Product Title`, `Size Info`).
* Fix: CSV partial updates now only overwrite columns actually present in the uploaded CSV, preserving omitted descriptions, metadata, and visibility toggles; variant parsing uses `explode(':', ..., 2)` with `show => '1'`.
* Fix: CSV export now queries in 200-item pages, reads raw `post_title`/`post_content` without entity corruption, exports `Variants` and `Specs`, and neutralizes spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`).
* Fix: Wired CSV cancel button to AJAX `ps_cancel_import` (cleaning staged file, transient, and batch locks), added 20 MB / `.csv` upload validation, retry cap (5), and in-memory `image-url-map.json` caching.
* Fix: Fixed live gallery search (`data-search` attribute on cards), moved `?pshare=1` body class server-side via `body_class` filter, decoupled showroom branding/CTA/archive redirect strings into configurable settings + filters, and fixed admin settings DOM XSS & duplicate IDs.
* Security & API: REST API now enforces per-field `_ps_show_*` visibility toggles, supports optional `ps_api_require_key` (`hash_equals`), scopes CORS strictly to `/pocket-showroom/v1`, uses fixed 60-second rate-limit buckets, and supports SKU search.
* Compatibility: Moved `load_plugin_textdomain()` to `init` hook (WordPress 6.7+ compatible), added GPLv2 `LICENSE`, strict allowlist release ZIP packaging, GitHub Actions CI (PHP 7.4 lint + PHP 8.2/8.4 PHPUnit + Miniapp JSON validation), and cleaned obsolete legacy files.

= 3.7.4 =
* Improvement: Responsive WebP 520w lazy generation and high-priority preload hints on single product pages for faster mobile LCP.
* Improvement: Refined critical layout CSS and single-product vertical gallery presentation.

= 3.7.0 =
* Feature: Zero-dependency vanilla JavaScript rewrite of `gallery-script.js` (removed jQuery dependency so aggressive page optimizers and cache layers cannot break showroom interactions).
* Feature: Added uncached `ps_refresh_nonce` self-healing AJAX endpoint, `data-ps-config` attribute bootstrap, script tag hardening (`data-no-optimize`/`data-no-lazy`/`data-cfasync`), and runtime watchdog loader.
* Improvement: Added iOS touch fast-path and idempotent modal open handling.

= 3.6.10 =
* Fix: Hardened mobile box-sizing and container overflow rules across showroom gallery and filter bar.
* Improvement: Single product (`ps_item`) layout styling enqueue and CPT archive 301 redirect to showroom landing page.

= 3.6.9 =
* Improvement: Streamlined product card display to focus on product imagery and model code while fixing mobile card tap dead zones.

= 3.6.8 =
* Fix (critical, regression in 3.6.7): CSV batch import filename validation rejected mixed-case staging filenames generated by `wp_generate_password()`, which would have blocked ~99% of legitimate imports. Pattern now accepts `a-zA-Z0-9`.
* Security: Product card titles are output-escaped (`esc_html`) — closes a stored-XSS vector where HTML in a product name (e.g. via a third-party CSV) would execute for showroom visitors.
* Security: Every plugin setting now registers an explicit `sanitize_callback` (text fields, whitelists for type/position/rotation/ratio, `esc_url_raw` for the CTA link, hex/rgba-only colors, clamped scales and numeric ranges). No raw markup can be persisted via the settings form.
* Security: GitHub updater now refuses any update package URL that is not hosted on an official GitHub domain (github.com / *.githubusercontent.com / codeload) — supply-chain guard for the `package` field.
* Audit: full second-pass review of all AJAX endpoints (nonce matrix), REST input bounds, admin templates, meta save path, share-sheet surfaces and JS handlers — no further findings.

= 3.6.7 =
* Security: CSV batch AJAX handler now requires `manage_options` and validates the staging filename against a strict pattern (blocks path traversal via the `file` parameter).
* Security: Import cancel + template download endpoints now require nonce + administrator capability.
* Security: `wp-content/uploads/ps-imports/` staging directory is now protected with `index.php` + `.htaccess` (blocks direct HTTP access to import CSV/log/JSON business data).
* Security: REST API error responses no longer leak internal exception messages (full detail kept in the error log).
* Security: AJAX modal and single-product titles are now output escaped (`esc_html`).
* Fix: GD watermark no longer burns the watermark into EVERY image uploaded site-wide (blog images, logos, etc.) — it now only applies to images attached to showroom products or imported via CSV.
* Fix: Load More / category filter AJAX now includes child collections, matching the initial `[ps_collection]` render.
* Fix: Open Graph / Twitter meta no longer duplicates and conflicts with SEO plugins (Rank Math, Yoast, AIOSEO, SEOPress) — auto-detected, overridable via `ps_social_share_skip_og` filter.
* Improvement: Product card placeholder image is now a local inline SVG instead of the dead third-party `via.placeholder.com` service.
* Improvement: Single product gallery images use attachment alt text with indexed fallback (aligns with modal behavior, better for SEO audits).
* SEO: Product single page and modal titles refined for cleaner heading hierarchy with theme entry titles.

= 3.5.0 =
* Improvement: Gallery container width increased from 1200px to 1400px for wider layouts.
* Improvement: Banner content max-width increased from 800px to 1100px.
* Improvement: Banner description inline max-width increased from 500px to 900px.
* Performance: Card hover transition changed from `all` to `transform, box-shadow` to reduce paint cost.
* Performance: Added `content-visibility: auto` to product cards for faster scroll rendering.
* Performance: Added `contain-intrinsic-size` to prevent layout shift on lazy-loaded cards.
* Performance: Filter button transition optimized to specific properties instead of `all`.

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

= 3.8.0 =
Major stability, security, and PHP 8.4 compatibility release: fixes GitHub auto-updater directory handling, transparent PNG/WebP watermarking, color option sanitization, CSV Batch 0 replay & partial updates, live gallery search, and customizable showroom CTA settings. Recommended for all installations.

= 3.4.9 =
Recommended update for import stability, private showroom protection, quotation flow recovery, and GitHub updater consistency.
