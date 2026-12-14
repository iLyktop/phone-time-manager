<div align="center">

# 📱 手机管理器 · Phone Time Manager

**一款轻量开源的孩子手机使用时间管理程序（家庭“时间银行”）**

*用“赚取时长 + 消耗记录 + 透明账本”的方式，帮助家长科学、温和地管理孩子的手机使用时间*

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg?style=flat-square)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B%20%7C%20SQLite-777BB4?style=flat-square&logo=php&logoColor=white)](#方案一单文件-php--sqlite-部署推荐)
[![Android](https://img.shields.io/badge/Android-7.0%2B%20(Material%203)-3DDC84?style=flat-square&logo=android&logoColor=white)](https://github.com/iLyktop/phone-time-manager/releases/latest)
[![Cloudflare](https://img.shields.io/badge/Cloudflare-Pages%20%2B%20D1-F38020?style=flat-square&logo=cloudflare&logoColor=white)](#方案二cloudflare-pages--d1-部署)
[![Live Demo](https://img.shields.io/badge/在线演示-www.ilyk.top/shouji-2563EB?style=flat-square)](https://www.ilyk.top/shouji)

[在线演示](https://www.ilyk.top/shouji) · [下载 Android APK](https://github.com/iLyktop/phone-time-manager/releases/latest) · [快速部署](#-自部署教程) · [从 D1 迁移](#-从-cloudflare-d1-一键迁移)

</div>

---

## 💡 这是什么？适合什么场景？

**手机管理器（Phone Time Manager）** 是一套专为家庭打造的**开源孩子手机时长管理系统**，核心理念是 **“时间银行”**：

- **攒时间（正向激励）**：孩子完成作业、按时作息、帮忙做家务或表现优秀时，家长为其 **增加** 可用手机时长，并写下备注（如 `独立完成数学作业 +30分钟`）。
- **花时间（透明消耗）**：孩子使用手机看视频、玩游戏后，按实际时长 **扣除** 余额，系统自动校验余额（防超扣成负数）并生成明细账单。
- **可追溯、少争执**：每一笔加减都有精确时间戳与备注记录，孩子和家长都能随时查看剩余时长与历史流水；管理员后台调整余额也会自动生成 `[管理员调整]` 留痕记录，账目清清楚楚。

---

## ✨ 核心特点

| 模块 | 亮点特性 |
| :--- | :--- |
| 🚀 **极简单文件架构** | PHP 版仅需 **单个 `index.php`**，内置 SQLite（`pdo_sqlite`），**无需 MySQL、无需 Composer、无需配置伪静态**，上传即用，虚拟主机 / 宝塔 / VPS / Serv00 通吃。 |
| 📱 **原生 Android 客户端** | 采用 **Kotlin + Jetpack Compose + Material 3** 原生构建（包名 `top.ilyk.phone.management`），安装包仅 **1.3 MB**，支持深色/浅色主题自适应、下拉刷新、今日增减统计与自定义服务器地址。 |
| ⏱️ **原子防并发超扣** | 时长增减与流水写入在 SQLite `BEGIN IMMEDIATE` 事务内原子完成，杜绝弱网连点或并发请求导致的重复加减与负数余额。 |
| 🔍 **完整流水与备注管理** | 支持按关键词搜索历史备注、分页 / 加载更多双模式切换，随时补充或修改单条记录备注（最长 200 字）。 |
| 🛡️ **完善的安全机制** | 独立数据库随机 64 位会话 Token、滑动自动续期、`HttpOnly` Cookie + 移动端 `X-Auth-Token` 双认证、密码常量时间比对、连续 5 次输错自动锁定 15 分钟防暴力破解。 |
| 🧑‍💼 **独立家长管理后台** | 查看所有孩子账号与总时长汇总、快捷搜索、一键显隐密码、修改账号/密码/余额（自动写入 `[管理员调整]` 流水并强制旧设备重登）、查阅与编辑任意用户历史记录。 |
| 🔄 **全能备份与跨平台迁移** | 内置 JSON 备份导入/导出、支持直接导入 `wrangler d1 export` 导出的 `.sql` 文件，还支持**直连 Cloudflare D1 REST API 拉取**与**旧 Worker 一键在线推送迁移**。 |

---

## 📱 原生 Android 客户端（APK）

在 [Releases 页面](https://github.com/iLyktop/phone-time-manager/releases/latest) 可直接下载已签名的正式版安装包 **`app.apk`**（支持 Android 7.0 及以上）：

- **包名**：`top.ilyk.phone.management`
- **视觉与交互**：
  - 蓝紫渐变卡片大号等宽数字展示剩余时长，带数值平滑过渡动画
  - 内置 **今日增加 / 今日消耗 / 累计记录** 实时统计条
  - 底部弹窗支持 **`15分 / 30分 / 1小时 / 2小时`** 一键快捷选择、步进微调，并**实时预览操作后的剩余时长**
  - 点击任意历史记录即可快速编辑或清空备注
  - 支持在登录页底部或「设置」中**自由修改服务器地址**，可直接连接你自己部署的 PHP 后端！

---

## 🛠️ 自部署教程

本项目提供 **单文件 PHP + SQLite（推荐）** 和 **Cloudflare Pages + D1** 两种后端部署方式，按需任选其一即可。

### 方案一：单文件 PHP + SQLite 部署（推荐）

> **环境要求**：PHP `>= 7.4`，开启 `pdo_sqlite` 扩展（常见 PHP 环境均默认开启）；若需使用「直连 CF D1 拉取」，建议同时开启 `curl` 或 `openssl`。

#### 1. 获取文件并配置后台密码

下载仓库根目录的 [`index.php`](index.php)，打开文件顶部的配置区（第 19–22 行）：

```php
const DEFAULT_ADMIN_USERNAME = 'admin';                                // 后台账号
const DEFAULT_ADMIN_PASSWORD = '请改成你的强密码';                        // 后台密码（留空则禁用后台）
const DEFAULT_DB_PATH        = __DIR__ . '/data/phone_manager.sqlite'; // SQLite 数据库路径
const DEFAULT_TRUST_PROXY_IP = false;                                  // 若经过 Cloudflare / Nginx 反代可设为 true
```

> 也可以不改代码，直接通过服务器环境变量 `ADMIN_USERNAME`、`ADMIN_PASSWORD`、`DB_PATH`、`TRUST_PROXY_IP` 覆盖上述配置（环境变量优先级高于代码常量）。

#### 2. 上传到服务器

将 `index.php` 上传至网站根目录或任意子目录（例如 `/shouji/index.php`），确保目录对 PHP 进程可写。首次访问时程序会自动创建 `data/phone_manager.sqlite` 并初始化全部数据表。

- **用户端访问地址**：`https://你的域名/shouji/`（或 `https://你的域名/index.php`）
- **后台管理入口**：`https://你的域名/shouji/?admin`（若配置了伪静态，也可直接访问 `/admin`）

#### 3. 数据库文件安全保护（重要）

程序会自动在默认的 `data/` 目录下生成 Apache 用的 `.htaccess` 禁止外网访问。
**如果你使用的是 Nginx**，请务必在站点配置中添加禁止访问数据库文件的规则（或直接把 `DEFAULT_DB_PATH` 改到网站根目录之外）：

```nginx
location ~* \.(sqlite|sqlite3|db|db-wal|db-shm)$ {
    deny all;
}
```

#### 4. 本地快速体验

如果你本机已安装 PHP，只需一行命令即可本地跑起来：

```bash
ADMIN_PASSWORD=your_strong_pass php -S 127.0.0.1:8080 index.php
# 浏览器打开 http://127.0.0.1:8080 （后台：http://127.0.0.1:8080/?admin）
```

---

### 方案二：Cloudflare Pages + D1 部署

仓库 [`cloudflare/_worker.js`](cloudflare/_worker.js) 保留了完整的 Cloudflare Pages + D1 版本：

1. 在 Cloudflare 控制台创建一个 D1 数据库。
2. 新建 Cloudflare Pages 项目，将 [`cloudflare/_worker.js`](cloudflare/_worker.js) 放在部署目录根路径下。
3. 进入 Pages 项目 **Settings → Bindings**，添加 D1 数据库绑定，变量名填写 **`DB`**。
4. 进入 **Settings → Environment variables**，配置：
   - `ADMIN_PASSWORD`：后台密码（必填）
   - `ADMIN_USERNAME`：后台账号（选填，默认 `admin`）
5. 重新部署即可访问 `/`（用户端）与 `/admin`（管理后台）。

---

### 方案三：自行编译 Android 客户端

如果你想修改默认服务器地址或自定义包名/图标后重新打包 APK：

1. 修改 [`android-app/app/src/main/java/top/ilyk/phone/management/data/SessionStore.kt`](android-app/app/src/main/java/top/ilyk/phone/management/data/SessionStore.kt) 中的 `DEFAULT_SERVER_URL`。
2. 在 `android-app/` 目录下执行构建（需要 JDK 17+ 与 Android SDK 35）：

```bash
cd android-app
# 方式 A：使用调试签名快速构建
gradle assembleRelease

# 方式 B：使用自定义签名证书构建正式版
KEYSTORE_FILE=/path/to/release.jks \
KEYSTORE_PASSWORD=your_store_pass \
KEY_ALIAS=your_alias \
KEY_PASSWORD=your_key_pass \
gradle assembleRelease
```

编译产物位于 `android-app/app/build/outputs/apk/release/app-release.apk`。

---

## 🔄 从 Cloudflare D1 一键迁移

如果你之前部署在 Cloudflare Pages + D1，现在想迁移到单文件 PHP（哪怕 Worker 已经触发每日限额），本程序内置了 **三种无缝迁移方案**（均完整保留原用户 ID、原日志 ID、毫秒级时间戳与未过期的用户登录状态）：

1. **直连 CF D1 API 拉取（推荐，完全绕开 Worker 限额）**：
   - 登录新 PHP 后台 → 点击右上角 **「数据导入/备份」** → **「直连 CF D1 拉取」**。
   - 填入 Cloudflare `Account ID`、`D1 Database ID` 和仅含 `Account → D1 → Read` 权限的临时 API Token，一键拉取并原子写入。
2. **离线导入 `.sql` / `.json` 文件**：
   - 从 Cloudflare 控制台 D1 页面导出 `.sql`（或执行 `npx wrangler d1 export <DB名> --remote --output=backup.sql`），直接在 PHP 后台 **「导入 JSON / SQL」** 上传导入（隔离内存库解析，自动过滤 `_cf_KV` 等无关表）。
3. **旧 Worker 后台一键推送**：
   - 使用 [`cloudflare/_worker.js`](cloudflare/_worker.js) 部署后，登录旧站 `/admin` → **「迁移到 PHP / 导出」**，填入新 PHP 站点地址与后台账密即可分批推送迁移。

---

## 📁 目录结构

```text
phone-time-manager/
├── index.php                  # 单文件 PHP + SQLite 主程序（用户端 + 管理后台 + 迁移工具）
├── cloudflare/
│   └── _worker.js             # Cloudflare Pages + D1 经典版（含一键迁移与 JSON 导出）
├── android-app/               # 原生 Kotlin + Jetpack Compose Android 客户端源码
├── LICENSE                    # MIT 开源协议
└── README.md                  # 项目说明与部署文档
```

---

## 📄 开源协议

本项目基于 [MIT License](LICENSE) 开源，欢迎 Star、Fork 与提交 Issue / PR！
