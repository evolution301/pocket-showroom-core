# Pocket Showroom — Architecture Evidence Index

> Generated: 2026-08-18 | Skill: system-modeler | Confidence policy: code + config evidence

## Nodes

| ID | Label | Type | State | Confidence | Source Refs |
|---|---|---|---|---|---|
| `actor.admin` | WordPress Admin (B2B 商家) | actor | current | high | `pocket-showroom-core.php:142-148` |
| `actor.visitor` | Site Visitor (B2B 买家) | actor | current | high | `includes/class-frontend-gallery.php:23` |
| `actor.mini-user` | WeChat Mini App User | actor | current | high | `pocket-showroom-miniapp/app.json:2-9` |
| `system.wp-core` | WordPress Core (CMS Runtime) | external-system | current | high | `pocket-showroom-core.php:13-15` |
| `system.plugin` | Pocket Showroom Core v3.4.21 | module | current | high | `pocket-showroom-core.php:18` |
| `system.miniapp` | Pocket Showroom Mini App v2.0.8 | module | current | high | `pocket-showroom-miniapp/config.js:10` |
| `system.github` | GitHub (evolution301/pocket-showroom-core) | external-system | current | high | `pocket-showroom-core.php:23-24` |
| `system.wx-cloud` | WeChat Cloud (Cloud Functions) | external-system | current | high | `pocket-showroom-miniapp/cloud/proxyApi/index.js` |
| `data.wpdb` | WordPress MySQL Database | database | current | high | `includes/class-cpt-registry.php:28-80` |
| `data.media` | WordPress Media Library | database | current | high | `includes/class-image-watermarker.php:23` |
| `mod.cpt` | PS_CPT_Registry | module | current | high | `includes/class-cpt-registry.php:8-115` |
| `mod.meta` | PS_Meta_Fields | module | current | high | `includes/class-meta-fields.php:8-449` |
| `mod.social` | PS_Social_Share | module | current | high | `includes/class-social-share.php:14-117` |
| `mod.csv` | PS_CSV_Importer | module | current | high | `includes/class-csv-importer.php:15-946` |
| `mod.gallery` | PS_Frontend_Gallery | module | current | high | `includes/class-frontend-gallery.php:8-1332` |
| `mod.settings` | PS_Settings | module | current | high | `includes/class-settings.php:7-186` |
| `mod.watermark` | PS_Image_Watermarker | module | current | high | `includes/class-image-watermarker.php:8-287` |
| `mod.rest` | PS_REST_API | module | current | high | `includes/class-rest-api.php:14-614` |
| `mod.updater` | PocketShowroom_Core_Updater | module | current | high | `includes/class-plugin-updater.php:18-345` |
| `mod.cloud-proxy` | cloud/proxyApi | module | current | high | `pocket-showroom-miniapp/cloud/proxyApi/index.js` |
| `mod.cloud-auth` | cloud/getOpenId | module | current | high | `pocket-showroom-miniapp/cloud/getOpenId/index.js` |
| `mod.miniapp-api` | utils/api.js | module | current | high | `pocket-showroom-miniapp/utils/api.js` |
| `mod.miniapp-pages` | pages/* (6 pages) | module | current | high | `pocket-showroom-miniapp/app.json:2-9` |

## Edges

| ID | From | To | Type | Sync | Protocol | Confidence | Source Refs |
|---|---|---|---|---|---|---|---|
| `e.admin-plugin` | actor.admin | system.plugin | calls | sync | HTTP | high | `pocket-showroom-core.php:73-81` |
| `e.visitor-wp` | actor.visitor | system.wp-core | calls | sync | HTTP | high | `includes/class-frontend-gallery.php:23` |
| `e.wp-plugin` | system.wp-core | system.plugin | calls | sync | in-process | high | `pocket-showroom-core.php:88-117` |
| `e.miniapp-cloud` | actor.mini-user | system.miniapp | calls | sync | WXML/WXSS | high | `pocket-showroom-miniapp/app.json` |
| `e.miniapp-wp` | system.miniapp | system.wp-core | calls | sync | HTTP/REST | high | `pocket-showroom-miniapp/utils/api.js:21-82` |
| `e.cloud-wp` | system.wx-cloud | system.wp-core | calls | sync | HTTP | high | `pocket-showroom-miniapp/cloud/proxyApi/index.js` |
| `e.plugin-db` | system.plugin | data.wpdb | reads/writes | sync | SQL | high | `includes/class-cpt-registry.php:28` |
| `e.plugin-media` | system.plugin | data.media | writes | sync | file | high | `includes/class-image-watermarker.php:23` |
| `e.plugin-github` | system.plugin | system.github | calls | async | HTTPS | high | `includes/class-plugin-updater.php:18-345` |
| `e.main-cpt` | mod.main | mod.cpt | depends-on | sync | in-process | high | `pocket-showroom-core.php:73` |
| `e.main-meta` | mod.main | mod.meta | depends-on | sync | in-process | high | `pocket-showroom-core.php:74` |
| `e.main-gallery` | mod.main | mod.gallery | depends-on | sync | in-process | high | `pocket-showroom-core.php:77` |
| `e.main-rest` | mod.main | mod.rest | depends-on | sync | in-process | high | `pocket-showroom-core.php:80` |
| `e.main-csv` | mod.main | mod.csv | depends-on | sync | in-process | high | `pocket-showroom-core.php:76` |
| `e.gallery-meta` | mod.gallery | mod.meta | reads | sync | in-process | high | `includes/class-frontend-gallery.php` |
| `e.gallery-cpt` | mod.gallery | mod.cpt | reads | sync | in-process | high | `includes/class-frontend-gallery.php:23` |
| `e.rest-cpt` | mod.rest | mod.cpt | reads | sync | in-process | high | `includes/class-rest-api.php:30` |
| `e.rest-meta` | mod.rest | mod.meta | reads | sync | in-process | high | `includes/class-rest-api.php` |
| `e.rest-settings` | mod.rest | mod.settings | reads | sync | in-process | high | `includes/class-rest-api.php` |
| `e.csv-cpt` | mod.csv | mod.cpt | writes | sync | in-process | high | `includes/class-csv-importer.php` |
| `e.csv-meta` | mod.csv | mod.meta | writes | sync | in-process | high | `includes/class-csv-importer.php` |
| `e.social-meta` | mod.social | mod.meta | reads | sync | in-process | high | `includes/class-social-share.php:28` |
| `e.watermark-meta` | mod.watermark | mod.meta | depends-on | sync | in-process | medium | `includes/class-image-watermarker.php:23` |
| `e.pages-proxy` | mod.miniapp-pages | mod.cloud-proxy | calls | sync | wx.cloud | high | `pocket-showroom-miniapp/utils/api.js:45` |
| `e.proxy-rest` | mod.cloud-proxy | mod.rest | calls | sync | HTTP/REST | high | `pocket-showroom-miniapp/cloud/proxyApi/index.js` |

## Assumptions & Unknowns

| Item | Type | Notes |
|---|---|---|
| Database schema details | unknown | No migration/schema files found; inferred from WP post_meta patterns |
| WeChat Cloud function internals | low | Only entry points visible; cloud env ID hardcoded in config.js |
| CORS allowed origins | medium | Configured via `ps_api_allowed_origins` option; runtime values unknown |
| Product meta field keys | medium | Inferred from class-meta-fields.php and class-rest-api.php; full key list not enumerated |
| Payment/transaction system | unknown | No evidence of e-commerce or payment integration |
| User authentication beyond WP | low | getOpenId cloud function suggests WeChat login; no WP-side auth module found |
