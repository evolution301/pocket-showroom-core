# AGENTS.md — Pocket Showroom Core

## Runtime Context

- **Language:** PHP 7.4+ (strict types declared in all modules)
- **Platform:** WordPress plugin (requires WordPress core, loaded via `ABSPATH` guard)
- **Plugin slug:** `pocket-showroom`
- **Text domain:** `pocket-showroom`
- **Custom Post Type:** `ps_item`
- **Custom Taxonomy:** `ps_category`
- **REST namespace:** `pocket-showroom/v1`
- **Mini-app runtime:** WeChat Mini Program (WXML/WXSS/JS, cloud functions)

---

## Project Structure

```
pocket-showroom-core/
├── pocket-showroom-core.php   # Plugin entry point; constants, file loader, bootstrap
├── includes/                  # Core PHP modules (singleton pattern)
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
├── assets/                    # Frontend & admin CSS/JS/images
│   ├── gallery-style.css
│   ├── gallery-script.js
│   ├── admin-style.css
│   ├── admin-script.js
│   ├── admin-edit.css
│   ├── admin-settings-v3.css
│   ├── admin-shared.css
│   ├── b2b-style.css
│   └── placeholder-furniture.jpg
├── languages/                 # i18n POT file
│   └── pocket-showroom.pot
├── pocket-showroom-miniapp/   # WeChat Mini Program (separate runtime)
│   ├── app.js / app.json / app.wxss
│   ├── config.js
│   ├── pages/                 # Mini-app pages (index, store, detail, category, register, mine)
│   ├── components/            # Reusable components (product-card)
│   ├── cloud/                 # Cloud functions (getOpenId, proxyApi)
│   └── utils/                 # api.js, biz.js
├── uninstall.php              # Cleanup on plugin uninstall
└── readme.txt                 # WordPress.org readme
```

---

## Core Module Responsibilities (`includes/`)

| Module | Class | Responsibility |
|--------|-------|----------------|
| `class-cpt-registry.php` | `PS_CPT_Registry` | Registers `ps_item` CPT and `ps_category` taxonomy; sets labels, supports, REST visibility |
| `class-meta-fields.php` | `PS_Meta_Fields` | Manages all `_ps_*` post meta (model, material, MOQ, price, gallery images, size variants, dynamic specs, visibility toggles); renders full-page edit UI |
| `class-rest-api.php` | `PS_REST_API` | Exposes `pocket-showroom/v1` REST endpoints for the mini-app and external consumers; handles API key auth and CORS |
| `class-frontend-gallery.php` | `PS_Frontend_Gallery` | Renders `[pocket_showroom]` and `[ps_collection]` shortcodes; AJAX product modal, load-more, single-product override, share sheet, B2B access control hook |
| `class-settings.php` | `PS_Settings` | Admin settings page (banner, watermark, colors, API keys, module toggles); registers all `ps_*` options via Settings API |
| `class-csv-importer.php` | `PS_CSV_Importer` | 2-phase AJAX batch CSV import (upload → cursor-based batch processing of 30 rows); smart header mapping, auto delimiter detection |
| `class-image-watermarker.php` | `PS_Image_Watermarker` | Hooks `wp_generate_attachment_metadata` to burn text/image watermarks into uploaded images |
| `class-social-share.php` | `PS_Social_Share` | Outputs Open Graph and Twitter Card meta tags for `ps_item` single views |
| `class-plugin-updater.php` | `PocketShowroom_Core_Updater` | GitHub-based auto-update checker (release tag comparison, transient-cached) |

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
| `pages/index/` | Home — product grid with banner |
| `pages/store/` | Store info page |
| `pages/detail/` | Product detail view |
| `pages/category/` | Category browsing |
| `pages/register/` | B2B registration |
| `pages/mine/` | User profile / account |
| `components/product-card/` | Reusable product card component |
| `cloud/getOpenId/` | Cloud function — WeChat login → openid |
| `cloud/proxyApi/` | Cloud function — proxies REST API calls to WordPress |
| `utils/api.js` | HTTP request wrapper with retry and caching |
| `utils/biz.js` | Business logic helpers |
| `config.js` | Global config (cloud env ID, API namespace, cache TTL, UI colors) |

---

## Key Commands & Entry Points

### WordPress Plugin

| Action | How |
|--------|-----|
| Activate | Standard WordPress plugin activation; `ps_core_init_plugin()` runs on `plugins_loaded` |
| Frontend display | Place `[pocket_showroom]` or `[ps_collection category="slug"]` shortcode on any page |
| Admin settings | WP Admin → Pocket Showroom → Settings (`edit.php?post_type=ps_item&page=ps-settings`) |
| CSV import | WP Admin → Pocket Showroom → Import (2-phase AJAX batch) |
| REST API | `GET /wp-json/pocket-showroom/v1/products`, `/categories`, etc. |
| Auto-update | Checks GitHub releases for `evolution301/pocket-showroom-core` |
| Run tests | `vendor/bin/phpunit` (PHPUnit suite driven by WP function stubs in `tests/bootstrap.php`) |
| Import diagnostics | Batch import log at `uploads/ps-imports/import.log` (per-row processing/error trail written by `PS_CSV_Importer`) |

### Mini Program

| Action | How |
|--------|-----|
| Configure API endpoint | Edit `config.js` → `api.namespaces` |
| Deploy cloud functions | Right-click `cloud/` folders in WeChat DevTools → Upload & Deploy |
| Preview | WeChat DevTools → Preview / Upload for audit |

---

## Security Boundaries

1. **ABSPATH guard** — Every PHP file starts with `if (!defined('ABSPATH')) exit;` to prevent direct access.
2. **Nonce verification** — All AJAX handlers call `check_ajax_referer()` before processing.
3. **Capability checks** — Admin operations gated by `current_user_can()` checks.
4. **Output escaping** — All frontend output uses `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`.
5. **REST API auth** — API key validation via `ps_api_key` option; CORS controlled by `ps_api_allowed_origins`.
6. **Uninstall safety** — `uninstall.php` requires `WP_UNINSTALL_PLUGIN` constant; data deletion is opt-in via `PS_CORE_DELETE_DATA_ON_UNINSTALL`.
7. **No direct DB writes** — All data operations go through WordPress APIs (`update_option`, `update_post_meta`, `wp_insert_post`).
8. **File loading** — `ps_core_require_file()` prevents fatal errors from partial uploads; missing files surface as admin notices.
9. **Strict types** — All modules declare `strict_types=1`.
10. **Mini-app proxy** — Cloud functions act as the API proxy layer; the mini-app never connects to WordPress directly (avoids CORS and credential exposure).

---

## Architecture Notes

- **Singleton pattern** — All `includes/` classes use `get_instance()` with private constructors.
- **Bootstrap order** — Entry file loads classes → `plugins_loaded` fires → each module self-registers its hooks.
- **Data model** — `ps_item` post type with `_ps_*` meta keys; `ps_category` hierarchical taxonomy.
- **Dual-end architecture** — WordPress serves as the admin/data backend; the WeChat mini-app is a read-only client consuming REST API through cloud function proxy.
- **No payment/transaction** — The system is a "browse → inquiry" pipeline only.
