
LiteBLOG 是一个轻量 PHP + MySQL/ 博客/论坛程序，提供主题讨论、分区管理、用户管理、内容审核、审计日志、模板和扩展管理功能。

仓库合并公告，以后统一使用这个仓库  https://github.com/Lfreepayzz/LiteBBS

重大改版：升级以后数据库配置文件夹private修改为database ，database必须包含最新数据库，后台升级数据库

## 演示

[博客演示地址](https://forum.lxi.be/)

[论坛演示地址](https://bolgk.eu.org/)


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


## 截图

![LiteBLOG Screenshot 1](https://raw.githubusercontent.com/Lfreepayzz/LiteBLOG/refs/heads/main/img/1.png)

![LiteBLOG Screenshot 2](https://raw.githubusercontent.com/Lfreepayzz/LiteBLOG/refs/heads/main/img/2.png)


