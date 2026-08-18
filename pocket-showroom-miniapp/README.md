# Pocket Showroom 微信小程序

## 简介

基于微信云开发的多店铺产品图册展示小程序。业务员可以注册并绑定自己的 WordPress 网站（需安装 Pocket Showroom 插件），然后将专属展厅链接分享给客户浏览产品。

## 项目结构

```
pocket-showroom-miniapp/
├── app.js                          # 全局入口（云开发初始化）
├── app.json                        # 页面路由 + TabBar
├── app.wxss                        # 全局样式
├── project.config.json             # 项目配置（⚠️ 需替换 AppID）
├── sitemap.json
├── utils/
│   └── api.js                      # WordPress REST API 请求封装
├── cloud/
│   └── getOpenId/                  # 云函数：获取用户身份
├── images/                         # TabBar 图标（需用户提供）
├── pages/
│   ├── index/                      # 首页：注册引导 / 我的展厅入口
│   ├── store/                      # 店铺展厅：Banner + 产品网格
│   ├── detail/                     # 产品详情：图片轮播 + 规格
│   ├── category/                   # 分类筛选
│   ├── register/                   # 注册/编辑店铺信息
│   └── mine/                       # 我的：管理店铺 + 分享
```

## 使用前准备

### 1. 替换 AppID

打开 `project.config.json`，将 `YOUR_APPID_HERE` 替换为你的微信小程序 AppID。

### 2. 导入项目

打开**微信开发者工具** → 导入项目 → 选择 `pocket-showroom-miniapp` 文件夹。

### 3. 开通云开发

在微信开发者工具中：
1. 点击左上角「云开发」按钮
2. 开通云开发环境（选免费额度即可）
3. 记住云开发环境 ID

### 4. 创建数据库集合

在云开发控制台 → 数据库 → 创建集合：
- 集合名称：`stores`
- 权限设置：`所有用户可读，仅创建者可写`

### 5. 部署云函数

在微信开发者工具中：
- 右键点击 `cloud/getOpenId` → 上传并部署（云端安装依赖）

### 6. 添加 TabBar 图标

在 `images/` 目录放入 4 个图标文件：
- `tab-home.png` / `tab-home-active.png`
- `tab-mine.png` / `tab-mine-active.png`

推荐尺寸：81x81px

### 7. 配置合法域名

在小程序后台 → 开发管理 → 服务器域名 → request 合法域名中添加你的网站域名，如：
```
https://evergocasa.com
```

### 8. WordPress 端部署

将更新后的 `pocket-showroom-core` 插件重新打包上传到 WordPress。新增的 REST API 会自动生效。

## API 接口

小程序通过以下接口获取产品数据（替换为实际域名）：

| 接口 | 地址 |
|------|------|
| 健康检查 | `GET /wp-json/ps/v1/ping` |
| 产品列表 | `GET /wp-json/ps/v1/products?page=1&per_page=12&category=slug&search=keyword` |
| 产品详情 | `GET /wp-json/ps/v1/products/{id}` |
| 分类列表 | `GET /wp-json/ps/v1/categories` |
| Banner | `GET /wp-json/ps/v1/banner` |
