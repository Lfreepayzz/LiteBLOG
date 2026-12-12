
LiteBLOG 是一个轻量 PHP + MySQL/ 博客/论坛程序，提供主题讨论、分区管理、用户管理、内容审核、审计日志、模板和扩展管理功能。

仓库合并公告，以后统一使用这个仓库  https://github.com/Lfreepayzz/LiteBBS

## 演示

[博客演示地址](https://forum.lxi.be/)

## 优点
- 体积极小，极致轻量化：源码仅  100KB左右，没有大量冗余代码、臃肿依赖包，
- 占用资源极低。  访问速度快：低配虚拟主机、小服务器也能流畅跑，负载压力小。
- 部署简单：PHP+MySQL  环境要求低，上传源码、即可快速搭建，上手门槛低。
- 支持模板  +  扩展机制：自带模板管理、扩展接口，方便改界面、按需加功能，不用改动核心代码。
- 开源：源码开放、私有化部署，数据自己掌控，  界面清爽简约：原生适配移动端，没有繁杂多余组件。   

## 环境要求

- PHP 8.1 或更高版本
- MySQL 8.0+ 或 MariaDB 10.6 或 sqlite
- PHP 扩展：`pdo_mysql`、`mbstring`、`json`、`fileinfo`、`zip`
- 扩展市场清单签名需要 `openssl`。在线更新通过 PHP 的 HTTPS 流读取 GitHub，需启用 `allow_url_fopen` 和 OpenSSL 支持。
- HTTP 或 HTTPS Web 站点（生产环境建议使用 HTTPS）

登录状态（300 次/页，单位 ms）

| 页面 | SQLite p50 / p95 / p99 | MySQL p50 / p95 / p99 |
| --- | --- | --- |
| / | 3.54 / 4.13 / 5.34 | 3.19 / 4.40 / 5.11 |
| /forum-2 | 3.89 / 6.13 / 8.27 | 3.57 / 5.18 / 6.68 |
| /c/1 | 3.57 / 4.02 / 5.09 | 3.40 / 4.39 / 5.51 |
| /category-1-2 | 3.35 / 4.07 / 5.91 | 3.39 / 3.77 / 4.01 |
| /t/1 | 3.47 / 4.80 / 5.42 | 3.28 / 3.75 / 3.89 |
| /u/member3 | 3.52 / 4.01 / 5.21 | 3.21 / 3.70 / 3.85 |
| /u/member3/tab-posts-2 | 3.43 / 4.30 / 6.20 | 3.33 / 4.01 / 5.03 |
| /me | 3.42 / 3.86 / 4.97 | 3.37 / 3.72 / 5.23 |
| /me?tab=profile | 3.24 / 3.81 / 5.26 | 3.12 / 3.66 / 3.90 |
| /me?tab=security | 3.44 / 4.37 / 5.07 | 2.92 / 3.40 / 3.52 |
| /me?tab=notifications | 3.59 / 5.02 / 6.79 | 2.92 / 3.42 / 3.56 |
| /me?tab=bookmarks | 3.42 / 3.91 / 4.60 | 2.88 / 3.21 / 3.56 |
| /me?tab=blocks | 3.46 / 3.95 / 5.20 | 2.90 / 3.34 / 3.78 |
| /messages | 2.97 / 3.47 / 4.09 | 2.88 / 3.17 / 3.43 |
| /messages?to=member3 | 3.33 / 4.51 / 8.87 | 2.92 / 3.29 / 3.60 |
| /search?q=LiteBBS | 3.55 / 5.43 / 6.90 | 2.93 / 3.27 / 3.59 |
| /market | 3.46 / 5.05 / 6.51 | 2.89 / 3.20 / 3.57 |

## 截图

![LiteBLOG Screenshot 1](https://raw.githubusercontent.com/Lfreepayzz/LiteBLOG/refs/heads/main/img/1.png)

![LiteBLOG Screenshot 2](https://raw.githubusercontent.com/Lfreepayzz/LiteBLOG/refs/heads/main/img/2.png)


