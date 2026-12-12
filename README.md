# 数字名片

sunxiaohu.top 是一个个人数字名片站点：首页、文件库、音乐、游戏、留言板、统计看板、笔记等功能。

本仓库是站点的**完整源码与对接文档**，可直接用于学习、二次开发或自建同类型站点。

## 目录结构

| 路径 | 说明 |
|---|---|
| `api/` | 接口层（57 个 PHP 文件）：文件库、留言、文章、好友、蜜罐采集等 |
| `admin/` | 管理后台（约 30 个 PHP/CSS/JS 文件） |
| `ai/` | AI 看板子系统（采集脚本 + 看板页面 + 归档文档） |
| `ace/` | ACE 编辑器 / 监控页面 |
| `css/` `js/` | 前端样式与脚本（`js/vendor/` 为第三方库） |
| `data/` | 页面数据（地图 JSON、统计快照等） |
| `uploads/` | 上传目录占位 |
| `文档/` | 对接文档、方案文档、历史流水 |
| `*.html` | 19 个前台页面 |
| `feed.php` `sw.js` `manifest.webmanifest` | RSS、PWA 离线与安装 |
| `.htaccess` `.user.ini` | 站点配置 |

详细结构见 [网站源码/说明.md](网站源码/说明.md)。

## 重要声明：凭据已脱敏

仓库中的**服务器密码、数据库密码、后台密钥、服务器 IP** 全部替换为占位符：

```
<REDACTED-ROOT-PASSWORD>
<REDACTED-DB-PASSWORD>
<REDACTED-ADMIN-SECRET>
<REDACTED-SERVER-IP>
```

部署前必须在 `api/db.php` 中填入你自己的真实配置：

```php
define('ADMIN_SECRET', '你自己的后台密钥');
function db_config() {
    return [
        'host' => 'localhost',
        'user' => '你的数据库用户名',
        'pass' => '你的数据库密码',
        'name' => '你的数据库名',
    ];
}
```

> 占位符之外的代码逻辑与原站一致，未做删减。若发现有人把这些占位符替换成真实值再公开，请立即提 issue。

## 环境要求

- PHP 7.4+（兼容 5.6 ~ 8.x，使用 mysqli 过程式风格）
- Nginx 或 Apache（`.htaccess` 已配置安全响应头）
- 无需数据库也可运行大部分静态页面；`api/` 下的接口需要 MySQL

## 安全提示

源码公开意味着接口路径与后台结构完全可见。**部署到公网前请务必**：

1. 修改 `ADMIN_SECRET` 与数据库密码；
2. 把自身站点的真实 IP 交给 CDN 隐藏（Cloudflare 免费套餐 + 只放行 CF 回源段）；
3. 删除仓库中未被使用的 `*.bak-*` 备份文件（本仓库已清理）；
4. 给 `admin/`、`manage/` 加二次认证或 IP 白名单。

## 许可

代码仅供学习与个人自建使用；第三方库（`js/vendor/`）遵循其各自许可证。