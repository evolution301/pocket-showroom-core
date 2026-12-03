# AGENTS.md — Pocket Showroom Core

## Runtime Context

- **Language:** PHP 7.4+ (strict types declared in all modules; tested up to PHP 8.4)
- **Platform:** WordPress plugin (requires WordPress 5.0–6.7+, loaded via `ABSPATH` guard)
- **Plugin slug:** `pocket-showroom`
- **Text domain:** `pocket-showroom`
- **Custom Post Type:** `ps_item`
- **Custom Taxonomy:** `ps_category`
- **REST namespace:** `pocket-showroom/v1`
- **License:** GPLv2 or later (`LICENSE`)
- **Mini-app runtime:** WeChat Mini Program (WXML/WXSS/JS, cloud functions)

---

## Project Structure

```
pocket-showroom-core/
├── pocket-showroom-core.php   # Plugin entry point; constants, file loader, bootstrap
├── includes/                  # Core PHP modules (singleton pattern)
│   ├── index.php
│   ├── class-cpt-registry.php
│   ├── class-meta-fields.php
│   ├── class-rest-api.php
│   ├── class-frontend-gallery.php
│   ├── class-settings.php
│   ├── class-csv-importer.php
│   ├── class-image-watermarker.php
│   ├── class-social-share.php
│   └── class-plugin-updater.php
├── templates/                 # Admin PHP templates
│   ├── admin-settings.php
│   └── meta-boxes.php
├── assets/                    # Frontend & admin CSS/JS/sample data
│   ├── gallery-style.css
│   ├── gallery-script.js
│   ├── admin-script.js
│   ├── admin-edit.css
│   ├── admin-settings-v3.css
│   ├── admin-shared.css
│   └── sample-import.csv
├── languages/                 # i18n POT file
│   └── pocket-showroom.pot
├── tests/                     # PHPUnit suite & lightweight WP stubs
│   ├── bootstrap.php
│   ├── CsvImporterTest.php
│   └── RestApiTest.php
├── .github/workflows/         # CI & strict-allowlist release packaging
│   ├── ci.yml                 # PHP 7.4 lint, PHP 8.2/8.4 PHPUnit matrix, miniapp JSON check
│   └── release.yml            # Tag-triggered lint + PHPUnit + allowlist ZIP + GitHub Release
├── pocket-showroom-miniapp/   # WeChat Mini Program (separate runtime, excluded from WP ZIP)
│   ├── app.js / app.json / app.wxss
│   ├── config.js
│   ├── pages/                 # Mini-app pages (index, store, detail, category, register, mine)
│   ├── components/            # Reusable components (product-card)
│   ├── cloud/                 # Cloud functions (getOpenId, proxyApi, syncImages)
│   └── utils/                 # api.js, biz.js, imgcache.js, i18n.js
├── uninstall.php              # Cleanup on plugin uninstall
├── LICENSE                    # GNU General Public License v2.0
├── README.md                  # GitHub repository documentation
└── readme.txt                 # WordPress.org plugin readme & changelog
```

---

## Core Module Responsibilities (`includes/`)

| Module | Class | Responsibility |
|--------|-------|----------------|
| `class-cpt-registry.php` | `PS_CPT_Registry` | Registers `ps_item` CPT and `ps_category` taxonomy; sets labels, supports, REST visibility |
| `class-meta-fields.php` | `PS_Meta_Fields` | Manages all `_ps_*` post meta (model, material, MOQ, price, gallery images, size variants, dynamic specs, visibility toggles); renders full-page edit UI |
| `class-rest-api.php` | `PS_REST_API` | Exposes `pocket-showroom/v1` REST endpoints for the mini-app and external consumers; handles optional API key auth, scoped CORS, visibility toggles, SKU search, and fixed-window rate limiting |
| `class-frontend-gallery.php` | `PS_Frontend_Gallery` | Renders `[pocket_showroom]` and `[ps_collection]` shortcodes; zero-dependency vanilla JS AJAX product modal, live `data-search` filtering, load-more, nonce self-heal, single-product override, configurable CTA/eyebrow, WebP optimization, and B2B access control hook |
| `class-settings.php` | `PS_Settings` | Admin settings page (banner, watermark, colors, API keys, customizable showroom branding/CTA options); registers and sanitizes all `ps_*` options via Settings API |
| `class-csv-importer.php` | `PS_CSV_Importer` | 2-phase AJAX batch CSV import (upload validation → cursor-based batch processing of 10 rows with Batch 0 idempotency); two-pass no-dual-map header matcher, partial-update preservation, paginated export with formula-injection neutralization, and real AJAX cancel cleanup |
| `class-image-watermarker.php` | `PS_Image_Watermarker` | Hooks `wp_generate_attachment_metadata` to burn JPEG/PNG/WebP text/logo watermarks with alpha preservation onto showroom product images only |
| `class-social-share.php` | `PS_Social_Share` | Outputs Open Graph and Twitter Card meta tags for `ps_item` single views (auto-skips when Rank Math / Yoast / AIOSEO / SEOPress is active) |
| `class-plugin-updater.php` | `PocketShowroom_Core_Updater` | GitHub-based auto-update checker (HTTPS GitHub domain allowlist, `upgrader_source_selection` folder normalization, transient + negative caching) |

---

## Templates (`templates/`)

| File | Purpose |
|------|---------|
| `admin-settings.php` | Settings page HTML rendered by `PS_Settings` |
| `meta-boxes.php` | Product edit screen meta boxes rendered by `PS_Meta_Fields` |

---

## Mini Program (`pocket-showroom-miniapp/`)

WeChat Mini Program that consumes the WordPress REST API via cloud function proxy (`proxyApi`).

| Directory | Purpose |
|-----------|---------|
| `pages/index/` | Home — product grid with banner & demo showroom entry |
| `pages/store/` | Store info page |
| `pages/detail/` | Product detail view |
| `pages/category/` | Category browsing |
| `pages/register/` | B2B registration |
| `pages/mine/` | User profile / account |
| `components/product-card/` | Reusable product card component |
| `cloud/getOpenId/` | Cloud function — WeChat login → openid |
| `cloud/proxyApi/` | Cloud function — proxies REST API calls to WordPress |
| `cloud/syncImages/` | Cloud function — syncs product images |
| `utils/api.js` | HTTP request wrapper with URL normalization, retry, and caching |
| `utils/biz.js` | Business logic helpers |
| `config.js` | Global config (cloud env ID, API namespace, cache TTL, UI colors) |

---

## Key Commands & Entry Points

### WordPress Plugin

| Action | How |
|--------|-----|
| Activate | Standard WordPress plugin activation; `ps_core_init_plugin()` runs on `plugins_loaded`, textdomain loads on `init` |
| Frontend display | Place `[pocket_showroom]` or `[ps_collection category="slug"]` shortcode on any page |
| Admin settings | WP Admin → Pocket Showroom → Settings (`edit.php?post_type=ps_item&page=ps-settings`) |
| CSV import / export | WP Admin → Pocket Showroom → Import / Export (2-phase AJAX batch & paginated CSV export) |
| REST API | `GET /wp-json/pocket-showroom/v1/products`, `/categories`, `/banner`, `/ping` |
| Auto-update | Checks GitHub releases for `evolution301/pocket-showroom-core` |
| Run tests | `vendor/bin/phpunit --display-deprecations --display-warnings --display-notices` (WP stubs in `tests/bootstrap.php`) |
| CI & Release | `.github/workflows/ci.yml` (push/PR lint + PHP 8.2/8.4 tests + miniapp JSON) & `.github/workflows/release.yml` (allowlist ZIP on `v*` tag) |
| Import diagnostics | Batch import log at `uploads/ps-imports/import.log` (per-row CSV line number & processing/error trail written by `PS_CSV_Importer`) |

### Mini Program

| Action | How |
|--------|-----|
| Configure API endpoint | Edit `config.js` → `api.namespaces` |
| Deploy cloud functions | Right-click `cloud/` folders in WeChat DevTools → Upload & Deploy |
| Preview | WeChat DevTools → Preview / Upload for audit |

---

## Security Boundaries

1. **ABSPATH guard** — Every PHP file starts with `if (!defined('ABSPATH')) exit;` to prevent direct access.
2. **Nonce verification** — All AJAX handlers call `check_ajax_referer()` before processing (except intentionally public `ps_refresh_nonce`).
3. **Capability checks** — Admin operations gated by `current_user_can()` checks.
4. **Output escaping** — All frontend and admin output uses `esc_html()`, `esc_attr()`, `esc_url()`, `esc_js()`, `wp_kses_post()`.
5. **REST API auth** — Optional API key validation via `ps_api_require_key` + `hash_equals` against `ps_api_key`; CORS strictly scoped to `/pocket-showroom/v1` and `ps_api_allowed_origins`.
6. **CSV import/export safety** — Staging directory protected by `.htaccess` + `index.php`, strict filename regex, 20 MB / `.csv` upload check, and spreadsheet formula-injection neutralization on export.
7. **Uninstall safety** — `uninstall.php` requires `WP_UNINSTALL_PLUGIN` constant; data deletion is opt-in via `PS_CORE_DELETE_DATA_ON_UNINSTALL`.
8. **No direct DB writes** — All business data operations go through WordPress APIs (`update_option`, `update_post_meta`, `wp_insert_post`).
9. **File loading** — `ps_core_require_file()` prevents fatal errors from partial uploads; missing files surface as admin notices.
10. **Strict types** — All modules declare `strict_types=1`.
11. **Mini-app proxy** — Cloud functions act as the API proxy layer; the mini-app never connects to WordPress directly (avoids CORS and credential exposure).

---

## Architecture Notes

- **Singleton pattern** — All `includes/` classes use `get_instance()` with private constructors.
- **Bootstrap order** — Entry file loads classes → `plugins_loaded` fires → each module self-registers its hooks (`init` loads textdomain).
- **Data model** — `ps_item` post type with `_ps_*` meta keys; `ps_category` hierarchical taxonomy.
- **Dual-end architecture** — WordPress serves as the admin/data backend; the WeChat mini-app is a read-only client consuming REST API through cloud function proxy.
- **No payment/transaction** — The system is a "browse → inquiry" pipeline only.
