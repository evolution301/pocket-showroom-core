# Pocket Showroom Core | 数字化产品展厅核心插件

[![GitHub release](https://img.shields.io/github/v/release/evolution301/pocket-showroom-core?include_prereleases&color=007bff)](https://github.com/evolution301/pocket-showroom-core/releases)
[![WordPress](https://img.shields.io/badge/WordPress-5.0--6.7-blue)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4--8.4-777bb4)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-GPLv2%2B-green)](LICENSE)

**English** | [中文文档](#中文文档)

一款专为家具出口商、批发商和制造商设计的现代 B2B 产品目录 WordPress 插件。用零依赖的交互式在线展厅体验彻底替代沉重的 PDF 目录。

---

## 💎 核心特性 (Core Features)

- **⚡ 零依赖交互展厅**：原生 JS 驱动的无刷新产品网格、实时搜索、分类筛选、AJAX 弹窗详情与 Nonce 自愈机制，无惧缓存与脚本优化插件干扰。
- **🚀 工业级 CSV 批量导入导出**：双阶段分批 AJAX 导入（幂等防重、增量局部更新不覆盖未上传字段、两阶段防冲突表头映射），分页安全导出自带表格公式注入防护。
- **🎨 可配置品牌与询盘入口**：后台设置直接配置展厅眉标、询盘链接、WhatsApp 联系入口/问候语、CTA 提示文案与归档跳转路径，同时开放 WordPress Filter 钩子定制。
- **🛡️ 智能资产保护**：仅针对展厅产品图及 CSV 导入图片添加 GD 水印，原生支持 JPEG / 透明 PNG / WebP，保护品牌视觉同时绝不误伤站点其他媒体。
- **📱 跨端联动 (REST API & 小程序)**：内置 `/wp-json/pocket-showroom/v1/` 接口，支持型号搜索、字段可见性开关同步、可选 API Key 鉴权、精确 CORS 作用域与固定窗口限流，原生适配微信小程序。
- **🔄 安全自动更新**：基于 GitHub Releases 的安全自动升级链路（仅允许官方 GitHub HTTPS 包源，升级前自动规范目录名）。

---

## 🛠️ 安装指引 (Installation)

### 推荐方式：直接下载最新稳定包 (`v3.8.1`)
1. 从 GitHub 下载最新发行包：[pocket-showroom-core.zip (v3.8.1)](https://github.com/evolution301/pocket-showroom-core/releases/latest/download/pocket-showroom-core.zip)
2. 在 WordPress 后台进入 **插件 -> 安装插件 -> 上传插件**，上传 ZIP 包并激活。
3. 进入 **Pocket Showroom -> Settings** 配置主题色、横幅、水印、API 及展厅询盘链接。
4. 在任意页面粘贴短代码 `[pocket_showroom]` 或 `[ps_collection category="slug"]` 即可上线展厅。

---

## 🧪 开发测试与发版部署 (Testing & Release)

### 本地运行单元测试与语法检查

```bash
# 安装测试依赖（需 PHP 8.2+ 与 Composer）
composer install --no-interaction --prefer-dist

# 运行 PHPUnit 测试套件（含弃用/警告严格模式）
vendor/bin/phpunit --display-deprecations --display-warnings --display-notices

# PHP 语法检查（CI 同时在 PHP 7.4 下全量校验插件 PHP 文件）
php -l pocket-showroom-core.php
```

### 干净打包与自动发版

仓库通过 GitHub Actions 提供完整的持续集成与白名单发版流程：
- **CI (`.github/workflows/ci.yml`)**：在 `main` 分支 push 与 PR 时自动执行 PHP 7.4 全量语法检查、PHP 8.2/8.4 PHPUnit 矩阵测试以及 `pocket-showroom-miniapp/` 全部 JSON 合法性校验。
- **Release (`.github/workflows/release.yml`)**：推送 `v*` 标签（如 `git tag v3.8.0 && git push origin v3.8.0`）时，先通过 PHP 7.4 Lint 与 PHP 8.4 PHPUnit 门禁，再按严格白名单（仅包含 `pocket-showroom-core.php`、`uninstall.php`、`readme.txt`、`README.md`、`LICENSE`、`includes/`、`templates/`、`assets/`、`languages/`）构建标准 WordPress 插件 ZIP 并发布 GitHub Release，杜绝 `vendor/`、`tests/`、`docs/` 或小程序源码泄漏进生产安装包。

---

## 📈 更新日志 (Changelog)

### v3.8.1 (2026-12-04) - GitHub 自动更新双通道与原生推送提示强化
- **🔄 双通道防限流更新检测**：优先调用 GitHub Releases API，在共享主机遇到 `api.github.com` 403/429 限流时自动降级到免限流 `github.com/.../releases/latest` JSON 通道，确保任意站点稳定收到新版更新提醒。
- **⚡ 原生“重新检查”秒同步**：补全 `Update URI` 插件头与 `update_plugins_github.com` 钩子；默认缓存缩短至 1 小时，并与 WordPress「仪表盘 → 更新 → 重新检查」联动清缓存。
- **🩺 后台可视化更新诊断**：在 Settings → Troubleshooting 展示当前版本与 GitHub 最新版实时状态，支持一键检查更新与可选 GitHub Token 配置。

### v3.8.0 (2026-12-03) - 商业级稳定性、安全与 PHP 8.4 全链路升级
- **🔄 升级器防误删修复**：使用 `upgrader_source_selection` 在安装前规范 GitHub 解压目录名，根治 `after_install()` 误删插件目录风险；强化仅允许 HTTPS 官方 GitHub 下载源与失败负缓存。
- **🎨 颜色与水印底层修复**：修复颜色校验器对 `rgb/rgba` 通道范围与非空兜底的处理；修复 GD 水印对透明 PNG / WebP 的 Alpha 通道保留、坐标取整（兼容 PHP 8 `strict_types=1`）与边界裁剪。
- **📦 CSV 引擎全面加固**：修复 Batch 0 重试重复导入、消除全部 PHP 8.4 `fgetcsv/fputcsv` 与 `auto_detect_line_endings` 弃用警告；表头映射升级为两阶段防冲突算法；增量更新保护既有字段与开关；导出升级为 200 条分页 + 原始标题/内容 + 规格/参数导出 + 公式注入转义；打通取消导入 AJAX 清理。
- **🔎 前台体验与品牌解耦**：修复画廊实时搜索（`data-search`）、服务端输出 `?pshare=1` 分享态类名；展厅眉标、询盘链接、WhatsApp 按钮/问候语、CTA 说明及归档跳转全部配置化与 Filter 化。
- **🔐 REST API & 后台安全**：REST 全面遵循 `_ps_show_*` 可见性开关、支持可选 `ps_api_require_key`、`hash_equals` 校验、精确 CORS 作用域、固定窗口限流与型号搜索；修复设置页 DOM XSS 与重复 ID；`load_plugin_textdomain()` 迁移至 `init` 钩子兼容 WP 6.7+。
- **✅ CI / 白名单打包与仓库清理**：新增 GPLv2 `LICENSE`、多版本 CI 工作流与严格白名单发版打包，移除废弃遗留静态文件。

### v3.7.0 – v3.7.4 (2026-09 ~ 2026-11) - 零依赖前端重构与性能飞跃
- **⚡ 零依赖原生 JS 重写**：移除前端 jQuery 依赖，引入 `data-ps-config` 属性注入、看门狗自愈脚本、`ps_refresh_nonce` 过期自愈端点与脚本防优化标记，彻底免疫缓存插件导致的交互失效。
- **🖼️ 单品页与 LCP 优化**：新增响应式 520w WebP 懒生成与首屏预加载提示、关键布局内联 CSS 与单品竖排图库重构。

### v3.6.7 – v3.6.10 (2026-08 ~ 2026-09) - 安全审计加固与移动端打磨
- **🔒 全量安全收口**：为 CSV 批处理/取消/模板下载补齐 `manage_options` 权限与文件名白名单，保护 `uploads/ps-imports/` 暂存目录；为全部设置项注册 `sanitize_callback`；前台卡片/弹窗/单品标题全量输出转义；隐藏 REST 500 内部异常细节。
- **🛡️ 水印与 SEO 修复**：水印限定仅作用于 `ps_item` 附件与 CSV 导入图片；自动检测 Rank Math / Yoast / AIOSEO / SEOPress 避免重复输出 OG 标签；修复产品卡片触控热区与移动端横向溢出。

### v3.5.0 (2026-07) - 宽屏布局与滚动渲染优化
- **🖥️ 宽屏体验**：展厅主容器拓展至 1400px、横幅内容拓宽至 1100px。
- **🚀 渲染提速**：引入 `content-visibility: auto` 与 `contain-intrinsic-size`，收窄悬停过渡属性降低重绘开销。

### v3.4.10 (2026-06-13) - 保数据安全升级
- **🛡️ 默认保留数据**：删除插件时默认不再清空 `ps_item`、`ps_category` 和 `_ps_*` 业务数据，仅在 `wp-config.php` 显式开启 `PS_CORE_DELETE_DATA_ON_UNINSTALL` 时执行彻底清理。
- **🔗 旧版数据兼容**：继续直接读取既有 `ps_item / ps_category / _ps_*` 数据结构，升级后无需重导入产品。

### v3.4.8 – v3.4.9 (2026-06-13) - 稳定性与安装包兼容性修复
- **🧱 导入防重与权限收口**：引入批次锁与 SKU 锁防重、私密展厅覆盖短码/AJAX/REST、安装缺失文件降级提示并修复 Linux 路径分隔符打包。

### v3.3.9 – v3.4.5 (2026-03) - 工业级批处理引擎与小程序接口修复
- **🛡️ 状态化批处理**：服务端瞬态计数防重、分号/逗号自动识别、逐行审计日志与 REST API 小程序访问恢复。

---

## 中文文档

### 为什么选择 Pocket Showroom？
在这个数字化的时代，传统的 PDF 目录已经无法满足 B2B 客户的需求。Pocket Showroom 让您的产品能够以最直观、最现代化的方式展现在全球客户面前。

### 快速上手
1. **创建分类**：在“产品系列”中添加您的产品线（如：现代沙发、欧式餐桌）。
2. **添加产品**：填写型号、尺寸、起订量（MOQ）等关键商业参数，或通过 CSV 模板批量导入。
3. **一键展示**：在任何页面粘贴短代码 `[pocket_showroom]` 即可生成专业展厅。

### 技术支持
如果您在使用中遇到任何问题，或需要定制化开发，请通过 GitHub Issues 联系我们。

---
⭐ 如果这个项目帮到了您，请点击右上角的 **Star** 支持我们！
