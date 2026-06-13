# Pocket Showroom Core | 数字化产品展厅核心插件

[![GitHub release](https://img.shields.io/github/v/release/evolution301/pocket-showroom-core?include_prereleases&color=007bff)](https://github.com/evolution301/pocket-showroom-core/releases)
[![WordPress](https://img.shields.io/badge/WordPress-5.0%2B-blue)](https://wordpress.org/)
[![License](https://img.shields.io/github/license/evolution301/pocket-showroom-core)](LICENSE)

**English** | [中文文档](#中文文档)

一款专为家具出口商、批发商和制造商设计的现代 B2B 产品目录 WordPress 插件。用交互式在线展厅体验彻底替代沉重的 PDF 目录。

---

## 💎 核心价值 (Core Features)

- **🚀 极速导入**：内置工业级 CSV 引擎，智能识别复杂 Excel 表头，数秒内上架千款产品。
- **📱 跨端联动**：完美适配移动端触控，内置 REST API 原生支持微信小程序集成。
- **🛡️ 资产保护**：自动图片水印保护，防范产品设计被随意盗用。
- **✨ 商业级体验**：瀑布流网格布局、无刷新 AJAX 弹窗详情、智能分享二维码。
- **🔄 自动持续進化**：支持从 GitHub 直接获取自动更新，始终运行在性能巅峰。

---

## 🛠️ 安装指引 (Installation)

### 推荐方式：直接下载最新包
1. Download the latest release from GitHub: [pocket-showroom-core-v3.4.10.zip](https://github.com/evolution301/pocket-showroom-core/releases/latest/download/pocket-showroom-core.zip)
2. 在 WordPress 后台 -> **插件** -> **安装插件** -> **上传插件**
3. 激活并开启您的数字化展厅之旅。

---

## 📈 更新日志 (Changelog)

### v3.4.10 (2026-06-13) - 保数据安全升级
- **🛡️ 默认保留数据**: 删除插件时默认不再清空 `ps_item`、`ps_category` 和 `_ps_*` 业务数据，只有在 `wp-config.php` 显式开启 `PS_CORE_DELETE_DATA_ON_UNINSTALL` 时才会执行彻底清理。
- **🔗 旧版数据兼容**: 新版本继续直接读取 `4.7` 时代的 `ps_item / ps_category / _ps_*` 数据结构，升级后无需重导入几千条产品。
- **📦 标准升级包**: 重新按标准 WordPress 目录结构打包，并验证核心 `includes/*.php` 文件在 ZIP 中完整可达。

### v3.4.9 (2026-06-13) - 安装包兼容性修复
- **📦 安装包重打**: 重新生成适用于 Linux/WordPress 的安装包，修复 Windows 打包导致的 ZIP 内部路径分隔符问题。
- **🛡️ 安装容错**: 主加载链在核心文件缺失时不再直接整站 fatal，而是给出后台错误提示，便于定位不完整上传。
- **🔄 版本统一**: 同步更新插件头、常量、README 与 `readme.txt`，确保版本号与安装包文件名一致。

### v3.4.8 (2026-06-13) - 稳定性与权限边界修复
- **🧱 导入防重**: 为 CSV 批量导入补上批次锁与 SKU 锁，修复网络重试或并发请求导致的重复产品问题；空 SKU 现在会直接报错而不是误建产品。
- **🔐 权限收口**: 私密展厅的保护范围扩展到前台短码、AJAX 与 REST 接口，避免页面受限但数据仍可被旁路读取。
- **🛒 报价链路修复**: 修复产品页报价入口、数量提交和脏数据过滤问题，保证报价车流程可正常落单与打印。
- **🖼️ 展示一致性**: 统一尺寸/自定义字段总开关、水印与旧字段兼容逻辑，前台、后台与 REST 返回保持一致。
- **⚙️ 模块与升级器修复**: 修复模块开关残留、销售代表令牌安全性、展会二维码真实跳转，以及升级器初始化与安装后目录处理问题。

### v3.4.3 (2026-03-14) - 小程序接口热修复
- **🔌 接口通行**:移除了商品列表等公共接口的强制 API Key 验证，恢复了微信小程序的正常数据读取，同时保留了基础频率限制以防恶意遍历。

### v3.4.2 (2026-03-13) - 工业级稳定性修复
- **🛡️ 状态化计数 (Transient Stats)**: 将导入统计从前端移至服务器端。彻底修复网络波动引发的 AJAX 重试导致的"175成功但实际115行"的计数翻倍问题。
- **📋 自动分行检测 (Delimiter Auto-Detect)**: 支持自动识别分号（;）或逗号（,）分隔的 CSV，完美适配各国 Excel 导出格式。
- **🔍 深度审计日志 (Import Log)**: 在 `wp-content/uploads/ps-imports/` 下实时生成 `import.log`，记录每一行产品的处理命运（新建/更新/失败及原因），确保数据透明可靠。
- **🏷️ 全能表头识别**: 极大丰富了关键词库（Item #, 款名, 型号, Code等），确保您的 Excel 列能被 100% 正确识别。
- **✨ 强制置顶 (Visibility Fix)**: 导入的产品会强制更新发布日期为当前，确保它们立即可见于后台列表首位，不再被"埋没"。

### v3.3.9 (2026-03-13) - 威力加强版
- **🚀 性能巅峰**: 重构了 CSV 解析核心，现在能完美处理包含换行符的复杂 Excel 数据，不再因格式偏差导致导入失败。
- **⚡ 界面优化**: 导入进度条刷新频率提升 500%，在大批量操作时提供更实时的视觉回馈。
- **🔒 安全加固**: 强化了 SSRF 防护机制，保护您的服务器免受恶意内网扫描攻击。
- **🎨 文档美化**: 全面升级了 README 展示，提升商业级质感。

---

## 中文文档

### 为什么选择 Pocket Showroom？
在这个数字化的时代，传统的 PDF 目录已经无法满足 B2B 客户的需求。Pocket Showroom 让您的产品能够以最直观、最现代化的方式展现在全球客户面前。

### 快速上手
1. **创建分类**：在“产品系列”中添加您的产品线（如：现代沙发、欧式餐桌）。
2. **添加产品**：填写型号、尺寸、起订量（MOQ）等关键商业参数。
3. **一键展示**：在任何页面粘贴短代码 `[pocket_showroom]` 即可生成专业展厅。

### 技术支持
如果您在使用中遇到任何问题，或需要定制化开发，请通过 GitHub Issues 联系我们。

---
⭐ 如果这个项目帮到了您，请点击右上角的 **Star** 支持我们！
