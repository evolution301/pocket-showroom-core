# Pocket Showroom — Architecture Summary

> Generated: 2026-08-18 | Skill: system-modeler | Scope: current-state

## System Boundary

Pocket Showroom 是一个面向 B2B 场景的轻量级产品目录展示系统，由两个独立但互通的客户端组成：

1. **WordPress 插件** (v3.4.21) — 核心后端 + 前端画廊渲染
2. **微信小程序** (v2.0.8) — 移动端买家浏览界面

系统不包含交易/支付功能，定位为"展示 → 询盘"链路。

## Key Actors

| Actor | Role | Entry Point |
|---|---|---|
| WordPress Admin | B2B 商家，管理产品、分类、设置、CSV 导入 | WP Admin Dashboard |
| Site Visitor | B2B 买家，通过网站浏览产品 | Frontend shortcode `[pocket_showroom]` |
| Mini App User | 微信端买家，通过小程序浏览产品 | WeChat Mini Program |

## Architecture Overview

```
┌─────────────────────────────────────────────────────────┐
│                    WordPress Runtime                     │
│  ┌─────────────────────────────────────────────────┐    │
│  │          Pocket Showroom Core Plugin              │    │
│  │  ┌──────────┐ ┌──────────┐ ┌──────────────────┐ │    │
│  │  │ CPT +    │ │ Meta     │ │ Frontend Gallery │ │    │
│  │  │ Taxonomy │ │ Fields   │ │ (shortcode/AJAX) │ │    │
│  │  └────┬─────┘ └────┬─────┘ └────────┬─────────┘ │    │
│  │       │             │                │            │    │
│  │  ┌────┴─────────────┴────────────────┴─────────┐ │    │
│  │  │              REST API (wp-json)               │ │    │
│  │  │         pocket-showroom/v1/*                  │ │    │
│  │  └───────────────────┬──────────────────────────┘ │    │
│  │                      │                             │    │
│  │  ┌──────────┐ ┌──────┴───┐ ┌──────────────────┐  │    │
│  │  │ CSV      │ │ Settings │ │ Image Watermarker│  │    │
│  │  │ Importer │ │          │ │                  │  │    │
│  │  └──────────┘ └──────────┘ └──────────────────┘  │    │
│  └─────────────────────────────────────────────────┘    │
│                         │                                │
│              ┌──────────┴──────────┐                    │
│              │   MySQL Database    │                    │
│              └─────────────────────┘                    │
└─────────────────────────────────────────────────────────┘
                         ▲
                         │ HTTPS (REST API)
                         │
         ┌───────────────┴───────────────┐
         │   WeChat Cloud Functions       │
         │   ┌───────────┐ ┌───────────┐ │
         │   │ proxyApi  │ │ getOpenId │ │
         │   └───────────┘ └───────────┘ │
         └───────────────┬───────────────┘
                         │ wx.cloud
                         │
         ┌───────────────┴───────────────┐
         │   WeChat Mini Program          │
         │   pages: index, store, detail, │
         │   category, register, mine     │
         └───────────────────────────────┘
```

## Module Responsibilities

| Module | Responsibility | Key Hooks |
|---|---|---|
| **PS_CPT_Registry** | 注册 `ps_item` 自定义文章类型和 `ps_category` 分类法 | `init` |
| **PS_Meta_Fields** | 产品编辑页全幅 UI、保存产品元数据（价格/图片/变体/规格） | `add_meta_boxes`, `edit_form_after_title`, `save_post` |
| **PS_Frontend_Gallery** | 前端产品画廊 shortcode 渲染、AJAX 加载更多、产品详情弹窗 | `wp_ajax_*`, `shortcode` |
| **PS_REST_API** | 对外 REST 端点（产品/分类/Banner/Ping）、CORS、API Key 鉴权 | `rest_api_init` |
| **PS_CSV_Importer** | 两阶段 AJAX 批量 CSV 导入（上传 → 分批处理 30 行/批） | `wp_ajax_ps_process_batch` |
| **PS_Settings** | 插件设置页（Banner/水印/API 白名单/社交分享开关） | `admin_init` |
| **PS_Image_Watermarker** | 图片上传时自动添加文字水印 | `wp_generate_attachment_metadata` |
| **PS_Social_Share** | 产品页 Open Graph / Twitter Card meta 标签输出 | `wp_head` |
| **PocketShowroom_Core_Updater** | 从 GitHub Releases 检查并推送插件自动更新 | `plugins_loaded` |

## Data Flow — Key Paths

### 1. 商家管理产品 (Admin → Plugin → DB)
Admin 通过 WP 后台创建/编辑 `ps_item`，Meta Fields 模块保存产品元数据到 `wp_postmeta`。

### 2. 网站访客浏览产品 (Visitor → Shortcode → Gallery → DB)
前端页面嵌入 `[pocket_showroom]` shortcode → Gallery 模块查询 `ps_item`  posts → 渲染画廊 + AJAX 分页。

### 3. 微信用户浏览产品 (MiniApp → Cloud → REST API → DB)
小程序通过 `proxyApi` 云函数代理请求 → 调用 WP REST API `/pocket-showroom/v1/products` → 返回 JSON → 小程序渲染列表。

### 4. CSV 批量导入 (Admin → CSV → Batch → DB)
上传 CSV → 两阶段 AJAX：Phase 1 保存文件，Phase 2 每批 30 行通过 `wp_ajax_ps_process_batch` 处理，创建 `ps_item` 并设置元数据。

## Evidence Strength

- **High confidence**: 所有模块边界、钩子注册、REST 端点、小程序页面结构均有直接代码证据
- **Medium confidence**: CORS 白名单具体值、产品 meta key 完整列表（存储于运行时 option/meta 中）
- **Unknown**: 数据库 schema 细节（无 migration 文件）、支付/交易功能（不存在）、用户认证细节（getOpenId 云函数内部逻辑）

## Validation Gaps

1. **REST API 端点完整列表** — 需要读取 `class-rest-api.php` 的 `register_routes()` 方法确认所有路由
2. **产品 meta key 全量枚举** — 分散在 `class-meta-fields.php` 和 `class-rest-api.php` 中
3. **小程序 getOpenId 云函数** — 仅看到入口，具体微信登录流程未完全确认
4. **CSV 导入字段映射** — 需要确认 CSV 列名到 meta key 的完整映射表

## Artifacts

| File | Purpose |
|---|---|
| `docs/architecture/system-context.mmd` | 系统上下文图 (Mermaid) — 可在 Qoder Canvas 预览 |
| `docs/architecture/module-dependencies.dot` | 模块依赖图 (Graphviz DOT) — 可在 Qoder Canvas 预览 |
| `docs/architecture/system-model.evidence.md` | 证据索引 — 节点/边/假设/未知项 |
| `docs/architecture/system-model.summary.md` | 本文件 — 可读架构摘要 |
